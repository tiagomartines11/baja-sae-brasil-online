<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Certificado\Nome;
use Baja\Model\User;
use Baja\Perfil\Entrada;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Formulario\Envios;
use Baja\Voluntario\Formulario\NomesCozinha;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * What the caterer cooks (BAJAAPP-119): every restriction of a round, how
 * many people have it on each day, and nobody's name.
 *
 * THE KITCHEN'S NAMES. People write the same thing in many ways: "amendoim",
 * "alergia a amendoim". So HR gives each free text one or more names, and the
 * list counts by these. The text itself never changes. A text with no name
 * yet is counted apart, so that no allergy is lost.
 *
 * NOTHING IS JOINED BY ITSELF. "Não gosto de amendoim" and "alergia a
 * amendoim" are not the same to a cook, and only a person can tell. A text
 * that is the same as another, letter by letter, gets its names as a
 * suggestion, which HR has to confirm.
 *
 * THREE PERMISSIONS, because one "alergia a camarão" may be enough to know who
 * it is:
 *
 *     totais()   voluntario.read_kitchen, or voluntario.read_sensitive. The totals
 *                of an item that asks about food are the same (ItensRh::totais)
 *     lista()    voluntario.read_sensitive: it has people's names
 *     nomear()   the same: to name a text is to read it
 *
 * Each reading is written down: of the totals in the record of every change,
 * and of the list one line for each person (pessoa_acesso_restrito).
 *
 * Only people with a place, after the result is published.
 */
final class Cozinha
{
    private const NOMES = 10;
    private const LETRAS = 60;

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private AcessoPessoa $acesso,
        private Envios $envios,
        private NomesCozinha $nomes,
        private Itens $itens,
        private Registro $registro,
    ) {
    }

    /**
     * The rounds whose list this user may read, the latest first. The caterer has a role on one event, and none of HR's lists to find it in.
     *
     * Only after the result is published: before that nobody has a place. It says nothing about people, so it is not written down.
     *
     * @return list<array{rodada_id: int, nome: string, campanha_nome: string, inicio: string, fim: string, pode_nomear: bool}> pode_nomear: may use lista() and nomear() too
     */
    public function rodadas(User $leitor): array
    {
        $rodadas = [];
        foreach ($this->banco->linhas('SELECT r.rodada_id, r.nome, r.inicio, r.fim, r.evento_id, c.programa_id, c.nome AS campanha_nome FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.resultado_publicado_em IS NOT NULL ORDER BY r.inicio DESC, r.rodada_id DESC') as $r) {
            $nomeia = self::pode($r, $leitor, Permission::VOLUNTARIO_READ_SENSITIVE);
            if ($nomeia || self::pode($r, $leitor, Permission::VOLUNTARIO_READ_KITCHEN)) {
                $rodadas[] = ['rodada_id' => (int) $r['rodada_id'], 'nome' => $r['nome'], 'campanha_nome' => $r['campanha_nome'], 'inicio' => $r['inicio'], 'fim' => $r['fim'], 'pode_nomear' => $nomeia];
            }
        }
        return $rodadas;
    }

    /**
     * The caterer's list.
     *
     * A person counts on the days they have work. On a day they are free they are not at the event, as far as we know.
     * Somebody with a place and no work yet is in "sem_dia", so nobody is missing: "pessoas" is everybody.
     *
     * @return array{dias: list<string>, total: Conta, linhas: list<array{nome: string, conta: Conta}>, sem_nome: Conta, sem_texto: Conta, sem_resposta: Conta, nao_confirmadas: int}
     *         where Conta is array{pessoas: int, dias: array<string, int>, sem_dia: int}, with every day of "dias"
     *         total: everybody with a place. linhas: each restriction, by name; somebody with two is in both
     *         sem_nome: wrote something that HR gave no name yet. sem_texto: ticked "Outra" and did not write what. sem_resposta: said nothing at all. Show the three beside the list: they are people the caterer does not know about
     *         nao_confirmadas: how many answered when they signed up and did not confirm yet. They are counted like the others
     * @throws Recusado SEM_PERMISSAO, SEM_CHAVE
     */
    public function totais(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::ler($this->banco, $rodadaId);
        if ($r === null || !$this->abrirTotais($r, $leitor)) {
            throw AcessoRodada::recusar();
        }
        $gente = $this->gente($r);
        $dias = array_values(array_unique([...($r['conclusao'] === 'presenca' ? LinhasDemanda::dias($r) : []), ...array_merge(...array_column($gente, 'dias'))]));
        sort($dias);
        $conta = static fn(callable $quem): array => self::conta($dias, array_filter($gente, $quem));
        $nomes = [];
        foreach ($gente as $p) {
            foreach ($p['nomes'] as $chave => $nome) {
                $nomes[$chave] ??= $nome;
            }
        }
        return [
            'dias' => $dias, 'total' => $conta(static fn(array $p) => true),
            'linhas' => array_map(static fn(string $chave) => ['nome' => $nomes[$chave], 'conta' => $conta(static fn(array $p) => isset($p['nomes'][$chave]))], self::porNome($nomes)),
            'sem_nome' => $conta(static fn(array $p) => $p['sem_nome']), 'sem_texto' => $conta(static fn(array $p) => $p['sem_texto']), 'sem_resposta' => $conta(static fn(array $p) => !$p['respondeu']),
            'nao_confirmadas' => count(array_filter($gente, static fn(array $p) => $p['respondeu'] && !$p['confirmada'])),
        ];
    }

    /**
     * Whether this user may read how many people have each restriction in this round. If so, it is written down that they did.
     *
     * @param array<string, mixed> $rodada its row, as AcessoRodada gives it
     */
    public function abrirTotais(array $rodada, User $leitor): bool
    {
        if (!self::pode($rodada, $leitor, Permission::VOLUNTARIO_READ_KITCHEN) && !self::pode($rodada, $leitor, Permission::VOLUNTARIO_READ_SENSITIVE)) {
            return false;
        }
        $this->registro->feito('cozinha.ver', Quem::usuario($leitor->getUserId()), static fn() => null, static fn() => [['alvo' => "{$rodada['campanha']}/{$rodada['codigo']}"]]);
        return true;
    }

    /**
     * Who cannot eat what, by name of the person, and where HR gives names to the texts.
     *
     * @param string $finalidade why it is read, up to 120 characters
     * @param bool $soSemNome only who wrote something that has no name yet
     * @return array{nomes: list<string>, pessoas: list<array{candidatura_id: int, pessoa_id: int, nome: string, dias: list<string>, confirmada: bool, opcoes: list<string>, sem_texto: bool,
     *             textos: list<array{envio_id: int, pergunta_id: int, texto: string, nomes: list<string>, sugestao: list<string>}>}>}
     *         nomes: to choose from: the ones in use in this round, and the options of the form. pessoas: who answered, by name. opcoes: what they ticked
     *         texto: as they wrote it. nomes: empty when it waits for HR. sugestao: the names of the same text of somebody else, when it has none: HR confirms with nomear()
     * @throws Recusado SEM_PERMISSAO, SEM_CHAVE
     */
    public function lista(int $rodadaId, User $leitor, string $finalidade, bool $soSemNome = false): array
    {
        $r = $this->exigir($rodadaId, $leitor);
        $gente = $this->gente($r);
        $dados = $this->conhecidos($gente);
        $mostrar = array_values(array_filter($gente, static fn(array $p) => $soSemNome ? $p['sem_nome'] : $p['respondeu']));
        $this->acesso->registrarLeituras(array_column($mostrar, 'pessoa_id'), 'resposta_sigilosa', $finalidade, $leitor);
        return ['nomes' => array_values($dados['nomes']), 'pessoas' => array_map(static fn(array $p) => [
            'candidatura_id' => $p['candidatura_id'], 'pessoa_id' => $p['pessoa_id'], 'nome' => $p['nome'], 'dias' => $p['dias'], 'confirmada' => $p['confirmada'], 'opcoes' => $p['opcoes'], 'sem_texto' => $p['sem_texto'],
            'textos' => array_map(static fn(array $t) => $t + ['sugestao' => $t['nomes'] === [] ? ($dados['textos'][self::chave($t['texto'])] ?? []) : []], $p['textos']),
        ], $mostrar)];
    }

    /**
     * HR says what the kitchen calls this text. One name or more: "camarão e amendoim" is two.
     *
     * @param int $envioId the text's, with $perguntaId, as in lista()
     * @param list<string> $nomes one in use, an option of the form, or a new one, up to 60 letters; the case does not make another one. Empty: it waits for a name again
     * @return list<string> the names as they were kept: one in use keeps the spelling it had
     * @throws Recusado SEM_PERMISSAO. DESATUALIZADO: the person changed the answer, or has no place any more. SEM_CHAVE
     * @throws RespostasInvalidas nomes
     */
    public function nomear(int $rodadaId, int $envioId, int $perguntaId, #[\SensitiveParameter] array $nomes, User $autor): array
    {
        $r = $this->exigir($rodadaId, $autor);
        $nomes = array_filter(array_map(static fn(mixed $n) => Entrada::linha($n, 'nomes', self::LETRAS), Entrada::lista($nomes, 'nomes', self::NOMES)), static fn(?string $n) => $n !== null);
        return $this->banco->transacao(function () use ($r, $envioId, $perguntaId, $nomes, $autor): array {
            // The person cannot change it while it gets its names.
            $this->banco->valor('SELECT 1 FROM voluntario_resposta_sigilosa WHERE envio_id = ? AND pergunta_id = ? FOR UPDATE', [$envioId, $perguntaId]);
            $gente = $this->gente($r);
            $dele = null;
            foreach ($gente as $p) {
                foreach ($p['textos'] as $t) {
                    $dele = $t['envio_id'] === $envioId && $t['pergunta_id'] === $perguntaId ? ['pessoa_id' => $p['pessoa_id'], 'nomes' => $t['nomes']] : $dele;
                }
            }
            if ($dele === null) {
                throw new Recusado(Recusado::DESATUALIZADO, 'Esta resposta mudou, ou a pessoa não tem mais lugar no evento. Abra a lista de novo.');
            }
            ['nomes' => $emUso, 'abrem' => $abrem] = $this->conhecidos($gente);
            $certos = [];
            foreach ($nomes as $nome) {
                $chave = self::chave($nome);
                if (isset($abrem[$chave])) {
                    throw Entrada::erro('nomes', "\"$abrem[$chave]\" não diz à cozinha o que é. Escolha outro nome.");
                }
                $certos[$chave] = $emUso[$chave] ?? $nome;
            }
            if (array_values($certos) === $dele['nomes']) {
                return $dele['nomes'];
            }
            $this->registro->feito($certos === [] ? 'cozinha.tirar_nome' : 'cozinha.nomear', Quem::usuario($autor->getUserId()), fn() => $certos === []
                ? $this->nomes->apagar($envioId, $perguntaId)
                : $this->nomes->guardar($envioId, $perguntaId, array_values($certos), $autor->getUserId(), $this->relogio->now()->format('Y-m-d H:i:s')), static fn() => [['alvo' => "{$r['campanha']}/{$r['codigo']}", 'pessoa' => $dele['pessoa_id']]]);
            return array_values($certos);
        }, concorrida: true);
    }

    /**
     * Everybody with a place in the round, and what they said about food.
     *
     * @return list<array{candidatura_id: int, pessoa_id: int, nome: string, dias: list<string>, respondeu: bool, confirmada: bool, opcoes: list<string>, textos: list<array{envio_id: int, pergunta_id: int, texto: string, nomes: list<string>}>,
     *         nomes: array<string, string>, sem_nome: bool, sem_texto: bool, oferecidas: array<string, string>, abrem: array<string, string>}>
     *         nomes: what the kitchen counts, ticked or named. abrem: the options that only ask for a text, such as "Outra"
     */
    private function gente(array $r): array
    {
        $pessoas = array_column($this->itens->comLugar((int) $r['rodada_id']), null, 'candidatura_id');
        $respostas = $this->envios->daRodada((int) $r['campanha_id'], (int) $r['rodada_id'], array_map(intval(...), array_column($pessoas, 'pessoa_id', 'candidatura_id')));
        $nomes = $this->nomes->ler(array_values(array_unique(array_column(array_merge(...array_map(array_values(...), array_values($respostas))), 'envio_id'))));
        $dias = $this->dias(array_keys($pessoas));
        $gente = [];
        foreach ($pessoas as $id => $p) {
            $delas = $respostas[$id] ?? [];
            $g = ['candidatura_id' => (int) $id, 'pessoa_id' => (int) $p['pessoa_id'], 'nome' => $p['nome'], 'dias' => $dias[$id] ?? [], 'confirmada' => array_filter($delas, static fn(array $q) => !$q['confirmada']) === [], 'opcoes' => [], 'textos' => [],
                // At the sign-up the question is optional, so a blank there says nothing. In the item it says "none".
                'respondeu' => array_filter($delas, static fn(array $q) => $q['confirmada'] || $q['valor'] !== null) !== [],
                'nomes' => [], 'sem_nome' => false, 'sem_texto' => false, 'oferecidas' => [], 'abrem' => []];
            foreach ($delas as $q) {
                foreach ($q['opcoes'] as $o) {
                    $g[$o['abre'] === null ? 'oferecidas' : 'abrem'][self::chave($o['rotulo'])] = $o['rotulo'];
                }
                if (is_string($q['valor'])) {
                    $dados = $nomes[$q['envio_id']][$q['pergunta_id']] ?? [];
                    $g['textos'][] = ['envio_id' => $q['envio_id'], 'pergunta_id' => $q['pergunta_id'], 'texto' => $q['valor'], 'nomes' => $dados];
                    $g['sem_nome'] = $g['sem_nome'] || $dados === [];
                    foreach ($dados as $nome) {
                        $g['nomes'][self::chave($nome)] = $nome;
                    }
                    continue;
                }
                $marcadas = match (true) {
                    $q['valor'] === true => [['codigo' => '', 'rotulo' => $q['enunciado']]], // A yes or no question: its words are the name.
                    is_array($q['valor']) => isset($q['valor']['codigo']) ? [$q['valor']] : $q['valor'],
                    default => [],
                };
                foreach ($marcadas as $o) {
                    $g['opcoes'][] = $o['rotulo'];
                    $texto = array_column($q['opcoes'], 'abre', 'codigo')[$o['codigo']] ?? null;
                    if ($texto === null) {
                        $g['nomes'][self::chave($o['rotulo'])] = $o['rotulo'];
                    } elseif (($delas[$texto]['valor'] ?? null) === null) {
                        $g['sem_texto'] = true;
                    }
                }
            }
            $gente[] = $g;
        }
        return $gente;
    }

    /**
     * What HR already said, to say it again in the same words.
     *
     * @return array{nomes: array<string, string>, textos: array<string, list<string>>, abrem: array<string, string>} nomes: the ones in use and the options, by name; textos: a text => its names
     */
    private function conhecidos(#[\SensitiveParameter] array $gente): array
    {
        $nomes = $textos = $abrem = [];
        foreach ($gente as $p) {
            $nomes = $p['oferecidas'] + $nomes; // The form's spelling wins.
            $abrem += $p['abrem'];
        }
        foreach ($gente as $p) {
            foreach ($p['textos'] as $t) {
                $nomes += array_combine(array_map(self::chave(...), $t['nomes']), $t['nomes']);
                $textos += $t['nomes'] === [] ? [] : [self::chave($t['texto']) => $t['nomes']];
            }
        }
        $nomes = array_diff_key($nomes, $abrem);
        return ['nomes' => array_replace(array_flip(self::porNome($nomes)), $nomes), 'textos' => $textos, 'abrem' => $abrem];
    }

    /** On which days they have work, also in a place they left in the middle of the day. @return array<int, list<string>> */
    private function dias(array $candidaturaIds): array
    {
        $dias = [];
        foreach ($candidaturaIds === [] ? [] : $this->banco->linhas(
            'SELECT DISTINCT a.candidatura_id, d.dia FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.dia IS NOT NULL AND (a.encerrada_em IS NULL OR a.trabalhou_de IS NOT NULL) AND a.candidatura_id IN (' . Banco::marcas($candidaturaIds) . ') ORDER BY d.dia',
            array_values($candidaturaIds)
        ) as $l) {
            $dias[(int) $l['candidatura_id']][] = $l['dia'];
        }
        return $dias;
    }

    /** @param list<string> $dias @return array{pessoas: int, dias: array<string, int>, sem_dia: int} */
    private static function conta(array $dias, array $gente): array
    {
        $quantas = static fn(string $dia): int => count(array_filter($gente, static fn(array $p) => in_array($dia, $p['dias'], true)));
        return ['pessoas' => count($gente), 'dias' => array_combine($dias, array_map($quantas, $dias)), 'sem_dia' => count(array_filter($gente, static fn(array $p) => $p['dias'] === []))];
    }

    /** @param array<string, string> $nomes @return list<string> the keys, by the name as people order words: Á after A */
    private static function porNome(array $nomes): array
    {
        uasort($nomes, static fn(string $a, string $b) => [Nome::fold($a), $a] <=> [Nome::fold($b), $b]);
        return array_map(strval(...), array_keys($nomes));
    }

    /** Only capitals and spaces make no difference. Anything more is for HR to decide. */
    private static function chave(#[\SensitiveParameter] string $texto): string
    {
        return ' ' . mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $texto))); // The space: PHP turns a key like "10" into a number.
    }

    /** @return array<string, mixed> the round, for whoever may read people's answers on its program or on its event */
    private function exigir(int $rodadaId, User $quem): array
    {
        $r = AcessoRodada::ler($this->banco, $rodadaId);
        return $r !== null && self::pode($r, $quem, Permission::VOLUNTARIO_READ_SENSITIVE) ? $r : throw AcessoRodada::recusar();
    }

    /** On the round's program, or on its event. */
    private static function pode(array $r, User $quem, Permission $permissao): bool
    {
        return AcessoRodada::pode($r, $quem, $permissao) || ($r['evento_id'] !== null && Authorization::can($quem, $permissao, ScopeNode::evento((string) $r['evento_id'])));
    }
}
