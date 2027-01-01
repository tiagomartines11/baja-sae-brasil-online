<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Registro\Quem;
use Baja\Registro\Registro;

/**
 * The rows of the registrations (BAJAAPP-119): which one counts, changing its
 * state, and what an import does. Pages use Voluntariado (the person) and
 * AnaliseCadastros (HR), which check who is asking.
 *
 * Somebody whose records were joined may have one registration on each. None
 * is touched by joining, so that it can be undone: ORDEM says which counts.
 * An approval, then a refusal, then the last one sent.
 */
final class RegistroCadastro
{
    public const ORDEM = "estado = 'aprovado' DESC, estado = 'recusado' DESC, estado = 'rascunho', enviado_em DESC, cadastro_id DESC";

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Cadastros $cadastros, private Programas $programas, private Registro $registro)
    {
    }

    /** The registration that counts for this program; null when there is none. */
    public function vale(string $programaId, int $pessoaId): ?array
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->linha(
            'SELECT * FROM voluntario_cadastro WHERE programa_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY ' . self::ORDEM . ' LIMIT 1',
            [$this->programas->doCadastro($programaId), ...$registros]
        );
    }

    /**
     * Whose registration for this program was sent, or came with an import,
     * and was not refused. Of two joined records, the one that counts says it.
     *
     * @return int[] of each record, also of the joined ones
     */
    public function pessoas(string $programaId): array
    {
        $ids = array_map(intval(...), $this->banco->coluna('SELECT DISTINCT pessoa_id FROM voluntario_cadastro WHERE programa_id = ?', [$this->programas->doCadastro($programaId)]));
        return array_values(array_filter($ids, fn(int $id): bool => !in_array($this->vale($programaId, $id)['estado'], [EstadoCadastro::RASCUNHO->value, EstadoCadastro::RECUSADO->value], true)));
    }

    public function criar(string $programaId, int $pessoaId, EstadoCadastro $estado, string $origem, ?string $motivo = null, ?int $autorId = null): int
    {
        $id = $this->banco->inserir('voluntario_cadastro', [
            'pessoa_id' => $pessoaId, 'programa_id' => $this->programas->doCadastro($programaId), 'estado' => $estado->value, 'origem' => $origem, 'criado_em' => $this->agora(),
        ]);
        if ($estado !== EstadoCadastro::RASCUNHO) {
            $this->anotar($id, null, $estado, $origem, $motivo, null, $autorId);
        }
        return $id;
    }

    /**
     * The only way to change a state. Writes down who, when and why.
     *
     * @param string|null $motivo   for HR only
     * @param string|null $mensagem for the person
     * @return int the change
     * @throws Recusado ESTADO when that change is not possible
     */
    public function mudar(int $cadastroId, EstadoCadastro $para, string $origem, ?string $motivo = null, ?string $mensagem = null, ?int $autorId = null): int
    {
        return $this->banco->transacao(function () use ($cadastroId, $para, $origem, $motivo, $mensagem, $autorId): int {
            // Locked: two people of HR deciding at once must not both succeed.
            $de = EstadoCadastro::from((string) ($this->banco->valor('SELECT estado FROM voluntario_cadastro WHERE cadastro_id = ? FOR UPDATE', [$cadastroId])
                ?? throw new Recusado(Recusado::NAO_EXISTE, 'Cadastro não encontrado.')));
            if (!in_array($para, $de->seguintes(), true)) {
                throw new Recusado(Recusado::ESTADO, "Este cadastro está \"{$de->rotulo()}\": não dá para passar para \"{$para->rotulo()}\". Recarregue a página.");
            }
            $this->banco->executar('UPDATE voluntario_cadastro SET estado = ? WHERE cadastro_id = ?', [$para->value, $cadastroId]);
            return $this->anotar($cadastroId, $de, $para, $origem, $motivo, $mensagem, $autorId);
        });
    }

    /**
     * People an import brought, or found: whoever worked (history as alocado
     * or confirmado) or has a rank is approved, the others wait for HR. One
     * who is waiting only because of an earlier import is approved when a
     * later one brings the history. What the person or HR did is not touched.
     *
     * WHOSE RANK HR HAS TO CHOOSE. The spreadsheet said "Comitê", which is not
     * a rank (Papel). With no other rank, they wait for HR even if they
     * worked, with the rank to suggest, whichever spreadsheet came first.
     *
     * @param int[] $pessoaIds
     * @param array<int, int> $sugestoes person => cargo_id to suggest to HR
     * @return array{aprovados: int, em_analise: int, sugeridos: int}
     */
    public function completarImportados(string $programaId, array $pessoaIds, ?int $autorId, array $sugestoes = []): array
    {
        $feito = ['aprovados' => 0, 'em_analise' => 0, 'sugeridos' => 0];
        $pessoas = array_values(array_unique(array_map($this->pessoas->sobrevivente(...), $pessoaIds)));
        if ($pessoas === []) {
            return $feito;
        }
        $programaId = $this->programas->doCadastro($programaId);
        $programas = [...$this->cadastros->programaEAcima($programaId), ...$this->cadastros->programasAbaixo($programaId)];
        [$em, $de] = [Banco::marcas($pessoas), Banco::marcas($programas)];
        $sugeridos = [];
        foreach ($sugestoes as $id => $cargoId) {
            $sugeridos[$this->pessoas->sobrevivente($id)] = $cargoId;
        }
        $comCargo = array_flip($this->banco->coluna(
            Pessoas::DONO . " SELECT DISTINCT d.raiz FROM dono d JOIN pessoa_cargo p ON p.pessoa_id = d.pessoa_id JOIN cargo k USING (cargo_id) WHERE d.raiz IN ($em) AND k.programa_id IN ($de)",
            [...$pessoas, ...$programas]
        ));
        $trabalharam = array_flip($this->banco->coluna(
            Pessoas::DONO . " SELECT DISTINCT d.raiz FROM dono d JOIN voluntario_historico h ON h.pessoa_id = d.pessoa_id JOIN atividade_catalogo a USING (atividade_catalogo_id)
               LEFT JOIN voluntario_historico c ON c.substitui_id = h.historico_id
               WHERE d.raiz IN ($em) AND c.historico_id IS NULL AND h.tipo = 'fato' AND h.certeza IN ('alocado', 'confirmado') AND a.programa_id IN ($de)",
            [...$pessoas, ...$programas]
        ));
        $tem = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . " SELECT d.raiz, c.cadastro_id, c.estado, c.enviado_em, c.origem, c.cargo_sugerido_id,
               EXISTS (SELECT 1 FROM voluntario_cadastro_mudanca m WHERE m.cadastro_id = c.cadastro_id AND m.origem = 'rh') AS rh_decidiu
             FROM voluntario_cadastro c JOIN dono d USING (pessoa_id) WHERE c.programa_id = ? AND d.raiz IN ($em) ORDER BY " . self::ORDEM,
            [$programaId, ...$pessoas]
        ) as $c) {
            $tem[$c['raiz']] ??= $c;
        }
        foreach ($pessoas as $pessoaId) {
            $c = $tem[$pessoaId] ?? null;
            $sugerido = isset($comCargo[$pessoaId]) ? null : $sugeridos[$pessoaId] ?? $c['cargo_sugerido_id'] ?? null;
            $conhecida = isset($comCargo[$pessoaId]) || (isset($trabalharam[$pessoaId]) && $sugerido === null);
            $motivo = match (true) {
                $sugerido !== null => 'Importação: estava como "Comitê", que não é um cargo. Falta o RH escolher o cargo.',
                $conhecida => 'Importação: já trabalhou, ou já tem cargo.',
                default => 'Importação: nunca foi selecionada.',
            };
            $id = $c === null ? $this->criar($programaId, $pessoaId, $conhecida ? EstadoCadastro::APROVADO : EstadoCadastro::EM_ANALISE, 'importacao', $motivo, $autorId) : (int) $c['cadastro_id'];
            if ($c === null) {
                $feito[$conhecida ? 'aprovados' : 'em_analise']++;
            } elseif ($c['rh_decidiu']) {
                // The state stays as HR left it.
            } elseif ($sugerido !== null && $c['estado'] === EstadoCadastro::APROVADO->value) {
                // An earlier import approved them, for their history. Nobody of HR has looked yet.
                $this->mudar($id, EstadoCadastro::EM_ANALISE, 'importacao', $motivo, null, $autorId);
                $feito['em_analise']++;
            } elseif ($conhecida && $c['estado'] === EstadoCadastro::EM_ANALISE->value && $c['origem'] === 'importacao' && $c['enviado_em'] === null) {
                $this->mudar($id, EstadoCadastro::APROVADO, 'importacao', $motivo, null, $autorId);
                $feito['aprovados']++;
            }
            if ($sugerido !== null && (int) $sugerido !== (int) ($c['cargo_sugerido_id'] ?? 0)) {
                $feito['sugeridos']++;
                $this->registro->pessoa($pessoaId, Quem::usuario($autorId), fn() => $this->banco->executar('UPDATE voluntario_cadastro SET cargo_sugerido_id = ? WHERE cadastro_id = ?', [$sugerido, $id]));
            }
        }
        return $feito;
    }

    private function anotar(int $cadastroId, ?EstadoCadastro $de, EstadoCadastro $para, string $origem, ?string $motivo, ?string $mensagem, ?int $autorId): int
    {
        return $this->banco->inserir('voluntario_cadastro_mudanca', [
            'cadastro_id' => $cadastroId, 'de' => $de?->value, 'para' => $para->value, 'origem' => $origem, 'motivo' => $motivo, 'mensagem' => $mensagem, 'autor_id' => $autorId, 'criado_em' => $this->agora(),
        ]);
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
