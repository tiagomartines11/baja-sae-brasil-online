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
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Validacao\Ano;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * What the person did at Baja, on their own page (BAJAAPP-135).
 *
 * What they add is "declarado": they said so, and nobody checked. They may
 * correct or remove only what they added. About what we recorded they can
 * say "this is wrong", which HR reads and which changes nothing by itself.
 *
 * It is the history of the program, of those above it and of those under it.
 */
final class HistoricoProprio
{
    private const ROTULOS = [Historico::DECLARADO => 'Você informou', Historico::ALOCADO => 'Nos nossos registros', Historico::CONFIRMADO => 'Registrado no evento'];
    private const MAXIMO = 200;
    private const TEXTO_DO_EVENTO = 100;
    private const APONTAMENTO = 500;

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Cadastros $cadastros, private Historico $historico, private RegistroCadastro $registroCadastro, private Modelos $modelos, private Registro $registro)
    {
    }

    /**
     * @return array{
     *     fatos: list<array{historico_id: int, evento: string, evento_codigo: ?string, ano: int, dia: ?string, atividade: string, atividade_texto: ?string, atividade_catalogo_id: int, certeza: string, certeza_rotulo: string, resultado: ?string, minha: bool, apontada: bool, conferida: bool}>,
     *     eventos: int, novato: bool, nunca_participou: bool
     * } the newest first; evento_codigo: null for one that is not in the system; atividade_texto: what they answered to "Qual?"; minha: they wrote it, and may change or remove it; apontada: they said it is wrong and HR has not answered; conferida: HR answered that it is right;
     *   eventos: in how many they took part: the larger of the number they declared before and the events here;
     *   novato: nothing here, no number declared before, and "Nunca participei" ticked; nunca_participou: that box
     */
    public function ler(int $pessoaId, string $programaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $programas = $this->programas($programaId);
        [$em, $de] = [Banco::marcas($registros), Banco::marcas($programas)];
        $linhas = $this->banco->linhas(
            "SELECT h.*, e.titulo, e.nome, a.nome AS atividade,
                (SELECT p.respondido_em IS NULL FROM voluntario_historico_apontamento p WHERE p.historico_id = h.historico_id ORDER BY p.apontamento_id DESC LIMIT 1) AS aberto
             FROM voluntario_historico h JOIN atividade_catalogo a USING (atividade_catalogo_id) LEFT JOIN evento e ON e.evento_id = h.evento_id LEFT JOIN voluntario_historico c ON c.substitui_id = h.historico_id
             WHERE c.historico_id IS NULL AND h.tipo = 'fato' AND h.pessoa_id IN ($em) AND a.programa_id IN ($de) ORDER BY h.ano DESC, h.dia DESC, h.historico_id DESC",
            [...$registros, ...$programas]
        );
        $trabalhou = array_filter($linhas, static fn(array $h) => !Historico::faltou($h));
        $declarados = (int) $this->banco->valor("SELECT MAX(quantidade) FROM pessoa_participacoes WHERE pessoa_id IN ($em) AND programa_id IN ($de)", [...$registros, ...$programas]);
        $nunca = $linhas === [] && ($this->registroCadastro->vale($programaId, $pessoaId)['nunca_participou_em'] ?? null) !== null;
        return [
            'fatos' => array_map(static fn(array $h) => [
                'historico_id' => (int) $h['historico_id'], 'evento' => NomeEvento::de($h, $h['evento_texto'] ?? $h['evento_id']), 'evento_codigo' => $h['evento_id'], 'ano' => (int) $h['ano'], 'dia' => $h['dia'],
                'atividade' => $h['atividade'], 'atividade_texto' => $h['atividade_texto'], 'atividade_catalogo_id' => (int) $h['atividade_catalogo_id'], 'certeza' => $h['certeza'], 'certeza_rotulo' => self::ROTULOS[$h['certeza']], 'resultado' => $h['resultado'],
                'minha' => (bool) $h['da_pessoa'], 'apontada' => (bool) $h['aberto'], 'conferida' => $h['aberto'] !== null && !$h['aberto'],
            ], $linhas),
            'eventos' => max($declarados, count(array_unique(array_map(Historico::evento(...), $trabalhou)))),
            'novato' => $nunca && $declarados === 0, 'nunca_participou' => $nunca,
        ];
    }

    /**
     * What to choose from.
     *
     * @return array{eventos: list<array{codigo: string, nome: string, ano: int}>, atividades: list<array{atividade_catalogo_id: int, nome: string, nivel: int, pede_qual: bool}>}
     *         eventos: past ones, the newest first; atividades: a tree in order, nivel 0 for one with nothing above it; pede_qual: the answer has to say what it was
     */
    public function opcoes(string $programaId): array
    {
        return [
            'eventos' => array_map(static fn(array $e) => ['codigo' => $e['codigo'], 'nome' => NomeEvento::de($e, $e['codigo']), 'ano' => (int) $e['ano']], $this->eventosPassados($programaId)),
            'atividades' => $this->cadastros->catalogoEmOrdem($programaId),
        ];
    }

    /** @return list<array{codigo: string, titulo: ?string, nome: ?string, ano: int}> */
    private function eventosPassados(string $programaId): array
    {
        $programas = $this->programas($programaId);
        $hoje = $this->relogio->now();
        return $this->banco->linhas(
            'SELECT evento_id AS codigo, titulo, nome, ano FROM evento
             WHERE programa_id IN (' . Banco::marcas($programas) . ') AND teste = 0 AND ano IS NOT NULL AND ano <= ? AND IF(data_inicio IS NULL, ano < ? OR finalizado = 1, data_inicio <= ?) ORDER BY ano DESC, data_inicio DESC, evento_id',
            [...$programas, (int) $hoje->format('Y'), (int) $hoje->format('Y'), $hoje->format('Y-m-d')]
        );
    }

    /**
     * One event, with everything they did there: all of it is saved, or nothing.
     *
     * @param array{evento?: ?string, evento_texto?: ?string, ano?: int|string|null, atividades?: int[], atividade?: int, quais?: array<int, string>} $fato
     *        evento: a code of opcoes(); or evento_texto and ano, for one that is not there;
     *        atividades: one or more; or atividade, for only one;
     *        quais: atividade_catalogo_id => what it was, for each of them with pede_qual
     * @return int[] historico_id of each, in the same order
     * @throws RespostasInvalidas evento, evento_texto, ano, and atividades (or atividade, when that was sent); qual_12 for what to write about activity 12. The same event, year and activity only once
     */
    public function adicionar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $fato): array
    {
        return $this->banco->transacao(function () use ($pessoaId, $programaId, $fato): array {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            $novos = $this->conferir($pessoaId, $programaId, $fato, null);
            $this->marcarNunca($pessoaId, $programaId, false);
            return array_map(fn(array $novo) => $this->historico->registrar($pessoaId, $novo, null, daPessoa: true), $novos);
        }, concorrida: true);
    }

    /**
     * Only what they added. $fato is whole, as in adicionar(), with one atividade.
     *
     * @return int the new historico_id
     * @throws Recusado NAO_EXISTE also when it is ours, or somebody else's
     * @throws RespostasInvalidas
     */
    public function corrigir(int $pessoaId, string $programaId, int $historicoId, #[\SensitiveParameter] array $fato): int
    {
        return $this->banco->transacao(function () use ($pessoaId, $programaId, $historicoId, $fato): int {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            $this->fato($pessoaId, $historicoId, minha: true);
            return $this->historico->corrigir($historicoId, $this->conferir($pessoaId, $programaId, array_diff_key($fato, ['atividades' => 0]), $historicoId)[0], 'A pessoa corrigiu.', null, daPessoa: true);
        }, concorrida: true);
    }

    /** Only what they added. @throws Recusado NAO_EXISTE */
    public function remover(int $pessoaId, int $historicoId): void
    {
        $this->banco->transacao(function () use ($pessoaId, $historicoId): void {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            $this->fato($pessoaId, $historicoId, minha: true);
            $this->historico->anular($historicoId, 'A pessoa removeu.', null, daPessoa: true);
        }, concorrida: true);
    }

    /**
     * "Nunca participei": asked once, of somebody with nothing on record.
     * Adding something takes the mark away.
     *
     * @throws Recusado ESTADO when there is something on record
     */
    public function nuncaParticipei(int $pessoaId, string $programaId, bool $nunca): void
    {
        $this->banco->transacao(function () use ($pessoaId, $programaId, $nunca): void {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            if ($nunca && $this->ler($pessoaId, $programaId)['fatos'] !== []) {
                throw new Recusado(Recusado::ESTADO, 'Você já tem eventos no seu histórico.');
            }
            $this->marcarNunca($pessoaId, $programaId, $nunca);
        }, concorrida: true);
    }

    /**
     * "This is wrong", about something we recorded. Sent again, the new text
     * takes the place of the one HR has not answered.
     *
     * @throws Recusado NAO_EXISTE
     * @throws RespostasInvalidas texto: empty, or longer than 500 characters
     */
    public function apontarErro(int $pessoaId, int $historicoId, #[\SensitiveParameter] string $texto): void
    {
        $texto = Entrada::texto($texto, 'texto');
        if ($texto === '' || mb_strlen($texto) > self::APONTAMENTO) {
            throw Entrada::erro('texto', $texto === '' ? 'Escreva o que está errado.' : 'Use até ' . self::APONTAMENTO . ' letras.');
        }
        $this->banco->transacao(function () use ($pessoaId, $historicoId, $texto): void {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            $this->fato($pessoaId, $historicoId, minha: false);
            $this->banco->executar('DELETE FROM voluntario_historico_apontamento WHERE historico_id = ? AND respondido_em IS NULL', [$historicoId]);
            $this->banco->inserir('voluntario_historico_apontamento', ['historico_id' => $historicoId, 'texto' => $texto, 'criado_em' => $this->agora()]);
        }, concorrida: true);
    }

    /**
     * HR read it. $corrigido: they corrected it somewhere else. Correcting it
     * with HistoricoRh answers by itself. False: it is right as it is, and
     * the person sees that somebody looked. Needs
     * voluntario.manage in the program of the activity.
     *
     * @throws Recusado SEM_PERMISSAO; ESTADO when it was answered already
     */
    public function responder(int $apontamentoId, bool $corrigido, User $autor): void
    {
        $programa = $this->banco->valor('SELECT a.programa_id FROM voluntario_historico_apontamento p JOIN voluntario_historico h USING (historico_id) JOIN atividade_catalogo a USING (atividade_catalogo_id) WHERE p.apontamento_id = ?', [$apontamentoId]);
        if ($programa === null || !Authorization::can($autor, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa((string) $programa))) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a este histórico, ou ele não existe.');
        }
        if ($this->banco->executar('UPDATE voluntario_historico_apontamento SET respondido_em = ?, corrigido = ?, autor_id = ? WHERE apontamento_id = ? AND respondido_em IS NULL', [$this->agora(), (int) $corrigido, $autor->getUserId(), $apontamentoId]) !== 1) {
            throw new Recusado(Recusado::ESTADO, 'Alguém já respondeu. Recarregue a página.');
        }
    }

    /** @return non-empty-list<array<string, mixed>> for Historico, one for each activity */
    private function conferir(int $pessoaId, string $programaId, #[\SensitiveParameter] array $fato, ?int $menos): array
    {
        $catalogo = $this->cadastros->catalogoEmOrdem($programaId);
        $nomes = array_column($catalogo, 'nome', 'atividade_catalogo_id');
        $campo = array_key_exists('atividades', $fato) ? 'atividades' : 'atividade';
        $leituras = ['atividades' => static function () use ($fato, $campo, $nomes): array {
            $ids = $campo === 'atividade' ? [$fato['atividade'] ?? null] : Entrada::lista($fato['atividades'], $campo, count($nomes));
            foreach ($ids as $id) {
                if (!is_int($id) || !isset($nomes[$id])) {
                    throw Entrada::erro($campo, $campo === 'atividade' ? 'Escolha a atividade.' : 'Escolha as atividades da lista.');
                }
            }
            return $ids === [] ? throw Entrada::erro($campo, 'Escolha pelo menos uma atividade.') : array_values(array_unique($ids));
        }];
        $leituras['evento'] = fn(): array => $this->lerEvento($programaId, $fato);
        $marcadas = $campo === 'atividade' ? [$fato['atividade'] ?? null] : (array) $fato['atividades'];
        foreach ($catalogo as ['atividade_catalogo_id' => $id, 'pede_qual' => $pede]) {
            if ($pede && in_array($id, $marcadas, true)) {
                $leituras["qual_$id"] = static fn(): string => self::lerQual($fato['quais'] ?? null, $id);
            }
        }
        $v = Entrada::todas($leituras);
        $novo = $v['evento'] + ['certeza' => Historico::DECLARADO, 'dia' => null, 'rodada_id' => null, 'resultado' => null];
        $atuais = $this->historico->vigentes($pessoaId, Historico::CERTEZAS);
        $neste = array_filter($atuais, static fn(array $h) => (int) $h['historico_id'] !== $menos && Historico::evento($h) === Historico::evento($novo));
        $repetidas = array_intersect($v['atividades'], array_map(intval(...), array_column($neste, 'atividade_catalogo_id')));
        if ($repetidas !== []) {
            throw Entrada::erro($campo, $campo === 'atividade' ? 'Esta atividade, neste evento, já está no seu histórico.'
                : 'Já está no seu histórico, neste evento: ' . implode(', ', array_map(static fn(int $id) => $nomes[$id], $repetidas)) . '. Tire da lista, e salve o resto.');
        }
        if ($menos === null && count($atuais) + count($v['atividades']) > self::MAXIMO) {
            throw Entrada::erro('evento', 'O seu histórico está cheio.' . $this->modelos->escrevaPara($programaId, 'Para incluir mais'));
        }
        return array_map(static fn(int $id) => ['atividade_catalogo_id' => $id, 'atividade_texto' => $v["qual_$id"] ?? null] + $novo, $v['atividades']);
    }

    /**
     * What "Outra atividade" was. Which activities ask for it is a setting of the catalogue (pede_qual).
     *
     * @param mixed $quais atividade_catalogo_id => text, as the page sent it
     * @throws RespostasInvalidas qual_12, for activity 12
     */
    public static function lerQual(#[\SensitiveParameter] mixed $quais, int $atividadeId): string
    {
        $campo = "qual_$atividadeId";
        return Entrada::linha(is_array($quais) ? $quais[$atividadeId] ?? null : null, $campo, Historico::QUAL_ATE) ?? throw Entrada::erro($campo, 'Escreva qual foi a atividade.');
    }

    /**
     * Which event somebody means: one of the list, by its code; or the name
     * and the year they typed. A typed name that is in the list becomes that one.
     *
     * @param string|null $tambem a code that will do too, although it is not in the list
     * @return array{evento_id: ?string, evento_texto: ?string, ano: int}
     * @throws RespostasInvalidas evento, evento_texto or ano
     */
    public function lerEvento(string $programaId, #[\SensitiveParameter] array $fato, ?string $tambem = null): array
    {
        $eventos = array_column($this->eventosPassados($programaId), null, 'codigo');
        $codigo = Entrada::texto($fato['evento'] ?? null, 'evento');
        if ($codigo !== '') {
            $ano = $eventos[$codigo]['ano'] ?? ($codigo === $tambem ? $this->banco->valor('SELECT ano FROM evento WHERE evento_id = ?', [$codigo]) : null);
            return $ano === null ? throw Entrada::erro('evento', 'Escolha um evento da lista.') : ['evento_id' => $codigo, 'evento_texto' => null, 'ano' => (int) $ano];
        }
        $v = Entrada::todas([
            'evento_texto' => static fn() => Entrada::linha($fato['evento_texto'] ?? null, 'evento_texto', self::TEXTO_DO_EVENTO) ?? throw Entrada::erro('evento_texto', 'Escolha o evento, ou escreva o nome dele.'),
            'ano' => function () use ($fato): int {
                $ano = Ano::deEvento(Entrada::texto($fato['ano'] ?? null, 'ano'), (int) $this->relogio->now()->format('Y'));
                return $ano->erro === null ? (int) $ano->guardado : throw Entrada::erro('ano', $ano->erro);
            },
        ]);
        foreach ($eventos as $e) {
            $nomes = array_filter([NomeEvento::limpo($e['titulo']), NomeEvento::limpo($e['nome'])], static fn(?string $n) => $n !== null);
            if ((int) $e['ano'] === $v['ano'] && in_array(Historico::nomeSimples($v['evento_texto']), array_map(Historico::nomeSimples(...), $nomes), true)) {
                return ['evento_id' => $e['codigo'], 'evento_texto' => null, 'ano' => $v['ano']];
            }
        }
        return ['evento_id' => null, 'evento_texto' => $v['evento_texto'], 'ano' => $v['ano']];
    }

    /** The same words when it does not exist, when it was already corrected and when it is not theirs to do this with. */
    private function fato(int $pessoaId, int $historicoId, bool $minha): void
    {
        foreach ($this->historico->vigentes($pessoaId, Historico::CERTEZAS) as $h) {
            if ((int) $h['historico_id'] === $historicoId && (bool) $h['da_pessoa'] === $minha) {
                return;
            }
        }
        throw new Recusado(Recusado::NAO_EXISTE, 'Não encontramos este evento no seu histórico. Recarregue a página.');
    }

    private function marcarNunca(int $pessoaId, string $programaId, bool $nunca): void
    {
        $c = $this->registroCadastro->vale($programaId, $pessoaId);
        if ($c === null && !$nunca) {
            return;
        }
        $this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($c, $pessoaId, $programaId, $nunca): void {
            $id = $c['cadastro_id'] ?? $this->registroCadastro->criar($programaId, $pessoaId, EstadoCadastro::RASCUNHO, 'inscricao');
            $this->banco->executar('UPDATE voluntario_cadastro SET nunca_participou_em = ? WHERE cadastro_id = ?', [$nunca ? $this->agora() : null, $id]);
        });
    }

    /** @return string[] */
    private function programas(string $programaId): array
    {
        return array_values(array_unique([...$this->cadastros->programaEAcima($programaId), ...$this->cadastros->programasAbaixo($programaId)]));
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
