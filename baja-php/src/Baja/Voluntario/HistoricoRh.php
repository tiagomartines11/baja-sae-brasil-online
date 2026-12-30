<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Perfil\Entrada;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * HR corrects what WE recorded about somebody (BAJAAPP-135). Historico keeps
 * the rows and trusts who calls it. This is for a page: it checks who is
 * asking, and every value.
 *
 * WHO CORRECTS WHAT: with voluntario.manage in the program of the activity,
 * every line. HR of a regional, only the lines of its own events, and one it
 * corrects stays in an event of its own. It reads the others.
 *
 * What the person wrote themselves is theirs, and only they change it
 * (HistoricoProprio).
 *
 * Nothing is overwritten: the line gives place to a new one, with the reason
 * and who did it. If the person had said "this is wrong" about it, that is
 * answered at the same moment.
 */
final class HistoricoRh
{
    /** As HR reads them. */
    public const CERTEZAS = [Historico::DECLARADO => 'A pessoa informou', Historico::ALOCADO => 'Nos nossos registros', Historico::CONFIRMADO => 'Registrado no evento'];
    public const RESULTADOS = ['entregue' => 'Entregue', 'entregue_atrasado' => 'Entregue com atraso', 'nao_entregue' => 'Não entregue', 'presente' => 'Presente', 'ausente' => 'Ausente'];
    private const CAMPOS = ['evento', 'evento_texto', 'ano', 'atividade', 'quais', 'dia', 'certeza', 'resultado'];
    private const MOTIVO = 500;

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Cadastros $cadastros, private Historico $historico, private HistoricoProprio $proprio, private Programas $programas)
    {
    }

    /**
     * What to choose from.
     *
     * @return array{eventos: list<array{codigo: string, nome: string, ano: int}>, outro_evento: bool, atividades: list<array{atividade_catalogo_id: int, nome: string, nivel: int, pede_qual: bool}>, certezas: array<string, string>, resultados: array<string, string>}
     *         eventos and atividades as in HistoricoProprio::opcoes(); outro_evento: one that is not in the list may be typed; the others: code => words
     */
    public function opcoes(string $programaId, User $leitor): array
    {
        Authorization::can($leitor, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa($programaId)) || throw self::semAcesso();
        $opcoes = $this->proprio->opcoes($programaId);
        // The events they may move a line to. Whoever may do it anywhere may also type one that is not in the system.
        $qualquer = self::pode($leitor, $this->programas->doCadastro($programaId), null);
        $opcoes['eventos'] = $qualquer ? $opcoes['eventos'] : array_values(array_filter($opcoes['eventos'], static fn(array $e): bool => Authorization::can($leitor, Permission::VOLUNTARIO_MANAGE, ScopeNode::evento($e['codigo']))));
        return $opcoes + ['outro_evento' => $qualquer, 'certezas' => self::CERTEZAS, 'resultados' => self::RESULTADOS];
    }

    /**
     * @param array{evento?: ?string, evento_texto?: ?string, ano?: int|string|null, atividade?: int, quais?: array<int, string>, dia?: ?string, certeza?: string, resultado?: ?string} $dados
     *        what is not here stays as it is. evento: a code of opcoes(), and then evento_texto and ano are not read;
     *        or evento_texto and ano. quais: as in HistoricoProprio::adicionar(), when the activity becomes one with pede_qual. dia: AAAA-MM-DD; dia and resultado: null or "" when nobody knows
     * @param string $motivo for HR only, up to 500 characters
     * @return int the new historico_id
     * @throws RespostasInvalidas the key is the field, qual_12 (what to write about activity 12), or "motivo"
     * @throws Recusado SEM_PERMISSAO, also when it does not exist; ESTADO when the person wrote it; DESATUALIZADO when somebody corrected it meanwhile; VALOR_INVALIDO when nothing would change
     */
    public function corrigir(int $historicoId, #[\SensitiveParameter] array $dados, string $motivo, User $autor): int
    {
        return $this->mudar($historicoId, $motivo, $autor, function (array $linha, string $motivo) use ($historicoId, $dados, $autor): int {
            $novo = $this->conferir($linha, $dados, $autor);
            $mudou = array_filter($novo, static fn(mixed $v, string $campo) => (string) $v !== (string) $linha[$campo], ARRAY_FILTER_USE_BOTH);
            if ($mudou === []) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Nada mudou. Corrija algum campo antes de salvar.');
            }
            // The round they were in was of the event that was wrong.
            $outroEvento = Historico::evento($novo) !== Historico::evento($linha);
            return $this->historico->corrigir($historicoId, $novo + ($outroEvento ? ['rodada_id' => null] : []), $motivo, $autor->getUserId());
        });
    }

    /** It did not happen, and nothing takes its place. The same checks and refusals as corrigir(). */
    public function anular(int $historicoId, string $motivo, User $autor): void
    {
        $this->mudar($historicoId, $motivo, $autor, fn(array $linha, string $motivo): int => $this->historico->anular($historicoId, $motivo, $autor->getUserId()));
    }

    /** @param callable(array<string, mixed>, string): int $gravar */
    private function mudar(int $historicoId, string $motivo, User $autor, callable $gravar): int
    {
        return $this->banco->transacao(function () use ($historicoId, $motivo, $autor, $gravar): int {
            $linha = $this->banco->linha("SELECT h.*, a.programa_id FROM voluntario_historico h JOIN atividade_catalogo a USING (atividade_catalogo_id) WHERE h.historico_id = ? AND h.tipo = 'fato'", [$historicoId]);
            $linha !== null && self::pode($autor, (string) $linha['programa_id'], $linha['evento_id']) || throw self::semAcesso();
            if ($linha['da_pessoa']) {
                throw new Recusado(Recusado::ESTADO, 'Foi a própria pessoa que escreveu isto, e só ela pode mudar.');
            }
            $this->pessoas->travar((int) $linha['pessoa_id']);
            if ($this->banco->valor('SELECT 1 FROM voluntario_historico WHERE substitui_id = ?', [$historicoId]) !== null) {
                throw new Recusado(Recusado::DESATUALIZADO, 'Alguém já corrigiu este registro. Recarregue a página para ver como está agora.');
            }
            $motivo = Entrada::texto($motivo, 'motivo');
            if ($motivo === '' || mb_strlen($motivo) > self::MOTIVO) {
                throw Entrada::erro('motivo', 'Escreva o motivo, com até ' . self::MOTIVO . ' letras.');
            }
            $novoId = $gravar($linha, $motivo);
            $this->banco->executar(
                'UPDATE voluntario_historico_apontamento SET respondido_em = ?, corrigido = 1, autor_id = ? WHERE historico_id = ? AND respondido_em IS NULL',
                [$this->relogio->now()->format('Y-m-d H:i:s'), $autor->getUserId(), $historicoId]
            );
            return $novoId;
        }, concorrida: true);
    }

    /** @return array<string, mixed> the columns of the new line */
    private function conferir(array $linha, #[\SensitiveParameter] array $dados, User $autor): array
    {
        if (array_diff_key($dados, array_flip(self::CAMPOS)) !== []) {
            throw Entrada::erro((string) array_key_first(array_diff_key($dados, array_flip(self::CAMPOS))), 'Este campo não existe no histórico.');
        }
        $programa = (string) $linha['programa_id'];
        $campo = static fn(string $nome, mixed $atual): string => Entrada::texto(array_key_exists($nome, $dados) ? $dados[$nome] : $atual, $nome);
        $v = Entrada::todas([
            'evento' => function () use ($dados, $linha, $programa, $autor): array {
                if (array_intersect_key($dados, ['evento' => 0, 'evento_texto' => 0, 'ano' => 0]) === []) {
                    return ['evento_id' => $linha['evento_id'], 'evento_texto' => $linha['evento_texto'], 'ano' => (int) $linha['ano']];
                }
                $novo = $this->proprio->lerEvento($programa, $dados + ['evento_texto' => $linha['evento_texto'], 'ano' => (int) $linha['ano']], $linha['evento_id']);
                return self::pode($autor, $programa, $novo['evento_id']) ? $novo : throw Entrada::erro('evento', 'Escolha um evento do seu regional.');
            },
            'atividade' => fn(): array => $this->atividade($programa, $linha, $dados, $autor),
            'dia' => function () use ($campo, $linha): ?string {
                $dia = $campo('dia', $linha['dia']);
                return $dia === '' ? null : (Datas::valida($dia) && $dia <= $this->relogio->now()->format('Y-m-d') ? $dia : throw Entrada::erro('dia', 'Escolha um dia que já passou.'));
            },
            'certeza' => static function () use ($campo, $linha): string {
                $certeza = $campo('certeza', $linha['certeza']);
                return isset(self::CERTEZAS[$certeza]) ? $certeza : throw Entrada::erro('certeza', 'Escolha uma opção da lista.');
            },
            'resultado' => static function () use ($campo, $linha): ?string {
                $resultado = $campo('resultado', $linha['resultado']);
                return $resultado === '' ? null : (isset(self::RESULTADOS[$resultado]) ? $resultado : throw Entrada::erro('resultado', 'Escolha uma opção da lista.'));
            },
        ]);
        $novo = $v['evento'] + $v['atividade'] + ['dia' => $v['dia'], 'certeza' => $v['certeza'], 'resultado' => $v['resultado']];
        // Reports are written some months before their event, so the year before is right too.
        if ($novo['dia'] !== null && !in_array($novo['ano'] - (int) substr($novo['dia'], 0, 4), [0, 1], true)) {
            throw Entrada::erro('dia', "Este dia não combina com um evento de {$novo['ano']}.");
        }
        foreach ($this->historico->vigentes((int) $linha['pessoa_id'], [$novo['certeza']]) as $h) {
            if ((int) $h['historico_id'] !== (int) $linha['historico_id'] && (int) $h['atividade_catalogo_id'] === $novo['atividade_catalogo_id'] && $h['dia'] === $novo['dia'] && Historico::evento($h) === Historico::evento($novo)) {
                throw Entrada::erro('atividade', 'Já existe um registro igual a este no histórico da pessoa.');
            }
        }
        return $novo;
    }

    /**
     * One of the catalogue in use, and of a program where this user may do this too; or the one that is there, even if it is no longer in use.
     *
     * @return array{atividade_catalogo_id: int, atividade_texto: ?string}
     */
    private function atividade(string $programaId, array $linha, #[\SensitiveParameter] array $dados, User $autor): array
    {
        $atual = (int) $linha['atividade_catalogo_id'];
        $id = array_key_exists('atividade', $dados) ? $dados['atividade'] : $atual;
        $pede = array_column($this->cadastros->catalogoEmOrdem($programaId), 'pede_qual', 'atividade_catalogo_id');
        if (!is_int($id) || ($id !== $atual && !isset($pede[$id]))) {
            throw Entrada::erro('atividade', 'Escolha a atividade.');
        }
        if ($id === $atual) {
            // Our records came from spreadsheets, with no text. HR corrects a day without having to find out what it was.
            $texto = isset($dados['quais'][$id]) && ($pede[$id] ?? false) ? HistoricoProprio::lerQual($dados['quais'], $id) : $linha['atividade_texto'];
            return ['atividade_catalogo_id' => $atual, 'atividade_texto' => $texto];
        }
        self::pode($autor, (string) $this->banco->valor('SELECT programa_id FROM atividade_catalogo WHERE atividade_catalogo_id = ?', [$id]), $linha['evento_id']) || throw self::semAcesso();
        return ['atividade_catalogo_id' => $id, 'atividade_texto' => $pede[$id] ? HistoricoProprio::lerQual($dados['quais'] ?? null, $id) : null];
    }

    /**
     * May this user correct a line of ours, or answer what the person says about it?
     *
     * @param string      $programaId of the activity
     * @param string|null $eventoId   of the line; null for an event that is not in the system
     */
    public static function pode(User $usuario, string $programaId, ?string $eventoId): bool
    {
        return Authorization::can($usuario, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa($programaId))
            || ($eventoId !== null && Authorization::can($usuario, Permission::VOLUNTARIO_MANAGE, ScopeNode::evento($eventoId)));
    }

    /** The same words when it does not exist. */
    private static function semAcesso(): Recusado
    {
        return new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a este histórico, ou ele não existe.');
    }
}
