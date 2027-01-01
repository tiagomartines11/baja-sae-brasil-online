<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Voluntario\Disponibilidade;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\RelacoesEquipe;
use Baja\Voluntario\ResultadoRelacao;

/**
 * Decides who is selected (BAJAAPP-119). It reads nothing from the database:
 * everything comes from the frozen copies Entrada made, so the same copies
 * and the same seed always give the same answer.
 *
 * THE STEPS
 *
 *  1. Who cannot take part. A rule with a public text that keeps somebody
 *     out: "not eligible". Anything we do not know, a rule without a public
 *     text, a registration not approved, a CPF on two records, an answer
 *     about teams that HR did not evaluate: "needs a decision". Nobody is
 *     ever left out in silence. Somebody HR called "not eligible" because of
 *     a team is out, whatever else was decided about them here.
 *  2. The order of the others: their priority, then each tie-breaker, then a
 *     draw.
 *  3. The people HR said must have a place.
 *  4. The places kept for newcomers, in that same order.
 *  5. Everybody else in that order, newcomers too: a place kept for a
 *     newcomer that nobody took is anybody's. Each person who can still fill
 *     an open place on a day they can work gets one on every such day.
 *  6. Whoever is left is on the waitlist, in the same order.
 *
 * FILLING THE PLACES. Ana can do Projeto or Final, Bia only Projeto. If Ana
 * was put on the last place of Projeto, and Bia comes next, Ana moves to
 * Final and Bia gets Projeto. Somebody who has a place on a day may change
 * activity this way, and never loses the day. So the order of the demand
 * lines does not cost anybody a place.
 *
 * THE DEFAULT ACTIVITY of a day ("padrao") takes whoever can come all day,
 * whatever their rank, up to its maximum. It counts as any other day a person
 * can help, so it changes WHO comes: the priorities go first, also when the
 * next in the order only fits there. WHERE somebody goes is another matter:
 * to a place of the demand if there is one, and only then to the default.
 */
final class Motor
{
    /** Change it when the same input may give another result: old runs then say that they cannot be done again. */
    public const VERSAO = 1;

    /**
     * Why somebody got no place, as a code, so that a page can count them
     * (BAJAAPP-176). "motivo" says the same in words, with the details.
     *
     *     vinculo         HR evaluated a relation with a team: not eligible
     *     regra           does not meet a published rule
     *     falta_decidir   somebody of HR still has to decide about them
     *     decisao_rh      HR put them on the waitlist, or out by a rule
     *     sem_dias        said no day on which they can work
     *     cargo           every place asks for another rank, or for Comitê
     *     credencial      the places for their rank ask for a credential they do not have
     *     equipe          the only places they fit are ones HR keeps them away from, because of a team
     *     dias            the places they could do are on days or hours they cannot
     *     ocupados        the places they fit went to people before them
     *     limite          the round reached its limit of people before them
     *     minimo          they could work on fewer days than the rules ask for
     */
    public const PORQUES = ['vinculo', 'regra', 'falta_decidir', 'decisao_rh', 'sem_dias', 'cargo', 'credencial', 'equipe', 'dias', 'ocupados', 'limite', 'minimo'];

    private const CPF_EM_CONFLITO = 'O CPF que a pessoa informou já foi conferido com outra.';

    private Condicoes $condicoes;
    /** @var array<int, array<string, mixed>> the demand lines, by id */
    private array $linhas = [];
    /** @var array<int|string, array<string, array<string, mixed>>> the result, by candidate */
    private array $resultado = [];
    /** @var array<int, array<string, int[]>> candidate => day => the lines they could do, the best for them first */
    private array $cabe = [];
    /** @var array<int, array{faixa: ?int, antes: list<int|float>, depois: list<int|float>, sorteio: string}> what they are compared by */
    private array $chave = [];
    /** @var array<int, array<string, int>> candidate => day => the line they are on */
    private array $lugar = [];
    /** @var array<int, array<int, true>> line => who is on it */
    private array $ocupantes = [];
    /** @var array<string, array<int, true|array{0: int, 1: int}>|null> day => lines somebody new can still get on: directly (true), or if this person moves to that line. Null: work it out again */
    private array $alcance = [];
    /** @var array<string, int> day => the line of its default activity */
    private array $padroes = [];
    /** @var array<int, array<string, int>> candidate => day => the default line, for whoever can come all of that day and is not kept away from it */
    private array $cabePadrao = [];
    private bool $comEncaixe = false;

    /**
     * @param array<string, mixed> $configuracao see Entrada::configuracao()
     * @param array<int, array<string, mixed>> $pessoas by candidatura_id, see Entrada::pessoas()
     * @param array<int, array{decisao: string, regra: ?int, motivo: string}> $alteracoes what people of HR decided, by candidatura_id
     */
    private function __construct(private array $configuracao, private array $pessoas, private string $semente, private array $alteracoes)
    {
        $this->condicoes = new Condicoes((int) strtotime($configuracao['rodada']['inicio'] . ' 12:00:00 UTC'));
        $this->linhas = array_column($configuracao['demanda'], null, 'demanda_id');
        foreach ($this->linhas as $id => $l) {
            $this->ocupantes[$id] = [];
            $this->alcance[(string) $l['dia']] = null;
            if (self::padrao($l)) {
                $this->padroes[(string) $l['dia']] = $id;
            }
        }
        $this->comEncaixe = in_array('encaixe', array_column($configuracao['regras']['desempates'], 'tipo'), true);
    }

    /**
     * @return array<int, array{resultado: string, ordem: ?int, faixa: ?int, reservado: bool, motivo: string, motivo_codigo: ?string, explicacao: ?string, lugares: int[]}> by candidatura_id.
     *         faixa: 1 is the first priority, null: none of them. motivo_codigo: one of PORQUES, null for who was selected. lugares: demanda_id, by day
     */
    public static function decidir(array $configuracao, array $pessoas, string $semente, array $alteracoes = []): array
    {
        ksort($pessoas);
        return (new self($configuracao, $pessoas, $semente, $alteracoes))->rodar();
    }

    /** How many places are kept for newcomers. */
    public static function reserva(array $configuracao): int
    {
        return (int) ceil($configuracao['rodada']['limite'] * $configuracao['regras']['reserva_novatos'] / 100);
    }

    /** Is it the default activity of its day, and not a place somebody asked for? Copies from before this existed do not say. */
    private static function padrao(array $linha): bool
    {
        return $linha['padrao'] ?? false;
    }

    private function rodar(): array
    {
        $disputam = $forcados = $espera = [];
        foreach ($this->pessoas as $id => $p) {
            $decisao = $this->alteracoes[$id]['decisao'] ?? null;
            $this->resultado[$id] = ['resultado' => '', 'ordem' => null, 'faixa' => null, 'reservado' => false, 'motivo' => '', 'motivo_codigo' => null, 'explicacao' => null, 'lugares' => []];
            $fora = $this->fora($id, $p, $decisao);
            $faltas = $this->preparar($id, $p);
            if ($fora === null && $faltas !== [] && $decisao === null) {
                $fora = ['decidir', implode(' ', array_keys($faltas)), null, 'falta_decidir'];
            }
            if ($fora !== null) {
                $this->resultado[$id] = ['resultado' => $fora[0], 'motivo' => self::cortar($fora[1]), 'explicacao' => $fora[2], 'motivo_codigo' => $fora[3]] + $this->resultado[$id];
                continue;
            }
            $this->resultado[$id]['faixa'] = $this->chave[$id]['faixa'];
            match ($decisao) {
                'selecionar' => $forcados[] = $id,
                'espera' => $espera[] = $id,
                default => $disputam[] = $id,
            };
        }
        $ordem = 0;
        $reserva = self::reserva($this->configuracao);
        foreach ($this->ordenar($forcados) as $id) {
            $this->colocar($id, 1);
            $dela = $reserva > 0 && $this->novato($id);
            $reserva -= (int) $dela;
            $this->selecionar($id, ++$ordem, $dela);
        }
        $limite = (int) $this->configuracao['rodada']['limite'];
        foreach ($this->escolher(array_filter($disputam, $this->novato(...)), min($limite - $ordem, $reserva)) as $id) {
            $this->selecionar($id, ++$ordem, true);
        }
        $disputam = array_values(array_filter($disputam, fn(int $id) => $this->resultado[$id]['resultado'] === ''));
        foreach ($this->escolher($disputam, $limite - $ordem) as $id) {
            $this->selecionar($id, ++$ordem, false);
        }
        $lugar = 0;
        foreach ([...$this->ordenar(array_filter($disputam, fn(int $id) => $this->resultado[$id]['resultado'] === '')), ...$this->ordenar($espera)] as $id) {
            [$codigo, $porque] = $this->porqueEspera($id, $ordem >= $limite);
            $lugar++;
            $this->resultado[$id] = ['resultado' => 'lista_de_espera', 'ordem' => $lugar, 'motivo' => self::cortar("$porque Lugar $lugar na lista de espera. " . $this->criterios($id)), 'motivo_codigo' => $codigo] + $this->resultado[$id];
        }
        // Only now, because later people may have moved earlier ones to another activity.
        foreach ($this->lugar as $id => $dias) {
            ksort($dias);
            $this->resultado[$id]['lugares'] = array_values($dias);
            $this->resultado[$id]['motivo'] = self::cortar($this->porqueEntrou($id, $dias));
        }
        return $this->resultado;
    }

    /**
     * Step 1. @return array{0: string, 1: string, 2: ?string, 3: string}|null the result, why, what the person may read, and why as one of PORQUES; null: takes part
     */
    private function fora(int $id, array $p, ?string $decisao): ?array
    {
        // Decisions come along from one run to the next, so one made before HR read the answer must not beat it.
        if (self::vinculoExclui($p)) {
            return ['nao_elegivel', (string) self::impede($p), RelacoesEquipe::TEXTO_PUBLICO, 'vinculo'];
        }
        if ($decisao === 'espera') {
            return null;
        }
        if ($p['cadastro'] !== EstadoCadastro::APROVADO->value) {
            return ['decidir', (string) self::impede($p), null, 'falta_decidir'];
        }
        $regras = $this->configuracao['regras']['elegibilidade'];
        if ($decisao === 'nao_elegivel') {
            $regra = $regras[$this->alteracoes[$id]['regra'] - 1];
            return ['nao_elegivel', 'Decisão de uma pessoa do RH, pela regra "' . DefinicaoRegras::nome($regra) . '": ' . $this->alteracoes[$id]['motivo'], $regra['texto_publico'], 'decisao_rh'];
        }
        $duvidas = array_values(array_filter([self::impede($p)])); // By now, only an answer about teams that nobody evaluated.
        if ($decisao !== null) {
            return $duvidas === [] ? null : ['decidir', $duvidas[0], null, 'falta_decidir']; // Somebody of HR said that they take part.
        }
        if ($p['cpf_em_conflito']) {
            $duvidas[] = self::CPF_EM_CONFLITO;
        }
        foreach ($this->naoAtendidas($p['fatos']) as [$regra, $duvida]) { // A new kind of doubt here also needs a code in bloqueios().
            if ($duvida === null && $regra['texto_publico'] !== null) {
                return ['nao_elegivel', 'Não atende à regra "' . DefinicaoRegras::nome($regra) . '".', $regra['texto_publico'], 'regra'];
            }
            $duvidas[] = $duvida ?? 'Não atende à regra "' . DefinicaoRegras::nome($regra) . '", que não tem texto público: ela não exclui ninguém sozinha.';
        }
        return $duvidas === [] ? null : ['decidir', implode(' ', $duvidas), null, 'falta_decidir'];
    }

    /**
     * Why nobody can give this person a place yet, whatever they decide here:
     * it is solved in the person's registration.
     */
    public static function impede(array $p): ?string
    {
        return match (true) {
            self::vinculoExclui($p) => 'O RH avaliou o vínculo com uma equipe: não elegível enquanto ele durar. O motivo está no cadastro da pessoa.',
            $p['cadastro'] !== EstadoCadastro::APROVADO->value => 'O cadastro de voluntário ainda não foi aprovado.',
            ($p['relacao']['resultado'] ?? null) === RelacoesEquipe::AGUARDA => 'Falta avaliar o que a pessoa respondeu sobre vínculo com equipes.',
            default => null,
        };
    }

    /** Did HR say that a relation with a team keeps this person out? */
    public static function vinculoExclui(array $p): bool
    {
        return ($p['relacao']['resultado'] ?? null) === ResultadoRelacao::NAO_ELEGIVEL->value;
    }

    /** Is any activity of the line one that HR keeps this person out of, because of a team? */
    public static function vedada(array $linha, array $p): bool
    {
        return array_intersect(array_column($linha['atividades'], 'atividade_id'), $p['relacao']['atividades'] ?? []) !== [];
    }

    /**
     * What a selection would have stopped each of these people at, for whoever gets a place without one: somebody of HR has to say that they know.
     *
     * @param array<int, array<string, mixed>> $pessoas by candidatura_id, see Entrada::pessoas()
     * @return array<int, list<array{resumo: string, aviso: string}>> by candidatura_id. aviso may hold a fact about the person (a year); resumo, for messages and records, never does
     */
    public static function aConfirmar(array $configuracao, array $pessoas): array
    {
        $motor = new self($configuracao, [], '', []);
        return array_map(static function (array $p) use ($motor): array {
            $lista = $p['cpf_em_conflito'] ? [['resumo' => 'CPF já conferido com outra pessoa', 'aviso' => self::CPF_EM_CONFLITO]] : [];
            foreach ($motor->naoAtendidas($p['fatos']) as [$regra, $duvida]) {
                $nome = '"' . DefinicaoRegras::nome($regra) . '"';
                $lista[] = $duvida === null ? ['resumo' => "não atende à regra $nome", 'aviso' => "Não atende à regra $nome."] : ['resumo' => "sem dados para a regra $nome", 'aviso' => $duvida];
            }
            return $lista;
        }, $pessoas);
    }

    /**
     * What is in the way of each person's place, as codes: a page links each
     * one to where it is solved. All of them, while the reason in the result
     * may name only the first.
     *
     *     relacao    their answer about teams: nobody read it, or it keeps them out
     *     cadastro   the registration was not approved
     *     cpf        the CPF they typed is on another record
     *     formatura  the rule about years since graduating is not met or not certain, or their education does not say enough
     *     regra      they do not meet another rule of eligibility
     *     dados      another fact is missing, for a rule, a priority or a tie-break
     *
     * Once somebody of HR decided about a person, only the first two are left: no decision there gets past those.
     *
     * @param array<int, array<string, mixed>> $pessoas by candidatura_id, see Entrada::pessoas()
     * @param array<int, mixed> $decididos whom HR decided about, by candidatura_id
     * @return array<int, string[]> by candidatura_id, in the order above
     */
    public static function bloqueios(array $configuracao, array $pessoas, array $decididos): array
    {
        $motor = new self($configuracao, [], '', []);
        $lista = [];
        foreach ($pessoas as $id => $p) {
            $tem = [
                'relacao' => self::vinculoExclui($p) || ($p['relacao']['resultado'] ?? null) === RelacoesEquipe::AGUARDA,
                'cadastro' => $p['cadastro'] !== EstadoCadastro::APROVADO->value,
            ];
            if (!isset($decididos[$id])) {
                $tem['cpf'] = $p['cpf_em_conflito'];
                foreach ($motor->naoAtendidas($p['fatos']) as [$regra, $duvida]) {
                    $tem[$regra['tipo'] !== 'formula' ? 'formatura' : ($duvida === null ? 'regra' : self::ondeFalta($regra['formula'], $p['fatos']))] = true;
                }
                foreach ($motor->preparar($id, $p) as $formula) {
                    $tem[self::ondeFalta($formula, $p['fatos'])] = true;
                }
            }
            $lista[$id] = array_values(array_filter(['relacao', 'cadastro', 'cpf', 'formatura', 'regra', 'dados'], static fn(string $c) => $tem[$c] ?? false));
        }
        return $lista;
    }

    private static function ondeFalta(string $formula, array $fatos): string
    {
        return array_intersect(Condicoes::faltam($formula, $fatos), ['formado', 'anos_formado', 'ano_formatura']) === [] ? 'dados' : 'formatura';
    }

    /** @return list<array{0: array<string, mixed>, 1: ?string}> the rules of eligibility this person does not meet (null), and those we cannot tell about (why) */
    private function naoAtendidas(array $fatos): array
    {
        $lista = [];
        foreach ($this->configuracao['regras']['elegibilidade'] as $regra) {
            $atende = $this->atende($regra, $fatos);
            if ($atende !== true) {
                $lista[] = [$regra, $atende === false ? null : $atende];
            }
        }
        return $lista;
    }

    /** @return bool|string yes, no, or why we cannot tell */
    private function atende(array $regra, array $fatos): bool|string
    {
        if ($regra['tipo'] === 'formula') {
            return $this->condicoes->sim($regra['formula'], $fatos) ?? $this->semResposta('a regra "' . $regra['nome'] . '"', $regra['formula'], $fatos);
        }
        return match (true) {
            $fatos['formado'] === null => 'Não sabemos se a pessoa já se formou.',
            !$fatos['formado'] => false,
            $fatos['anos_formado'] === null => 'Falta o ano da formatura.',
            // Only the year is known. Two calendar years can be 13 months.
            $fatos['anos_formado'] === $regra['anos'] => "Caso de fronteira: formou-se em {$fatos['ano_formatura']}, e só com o ano não dá para saber se já faz {$regra['anos']} ano(s).",
            default => $fatos['anos_formado'] > $regra['anos'],
        };
    }

    private function semResposta(string $oque, string $formula, array $fatos): string
    {
        $faltam = array_map(static fn(string $f) => mb_strtolower(Fatos::LISTA[$f][0] ?? $f), Condicoes::faltam($formula, $fatos));
        return $faltam === [] ? "Não deu para calcular $oque." : "Para $oque, falta saber: " . implode(', ', $faltam) . '.';
    }

    /** Step 2: what this person is compared by, and the lines they can do. @return array<string, string> what is missing to compare them, in words => the formula that needs it */
    private function preparar(int $id, array $p): array
    {
        $faltas = [];
        $faixa = null;
        foreach ($this->configuracao['regras']['prioridades'] as $i => $b) {
            $sim = $this->condicoes->sim($b['formula'], $p['fatos']);
            if ($sim === null) {
                $faltas[$this->semResposta("a prioridade \"{$b['nome']}\"", $b['formula'], $p['fatos'])] = $b['formula'];
            } elseif ($sim) {
                $faixa = $i + 1;
                break;
            }
        }
        $partes = ['antes' => [], 'depois' => []];
        $qual = 'antes';
        foreach ($this->configuracao['regras']['desempates'] as $b) {
            if ($b['tipo'] === 'encaixe') {
                $qual = 'depois';
                continue;
            }
            $valor = $this->valor($b, $p);
            if ($valor === null) {
                $faltas[$this->semResposta("o desempate \"{$b['nome']}\"", $b['formula'], $p['fatos'])] = $b['formula'];
            }
            $partes[$qual][] = -($valor ?? 0); // The smallest goes first, so the biggest value does.
        }
        // Each person's draw depends only on the seed and on them, so erasing somebody changes nobody else's.
        $this->chave[$id] = ['faixa' => $faixa, 'sorteio' => hash('sha256', $this->semente . "\0" . $p['codigo'])] + $partes;
        $this->cabe[$id] = $this->linhasPara($p);
        $this->cabePadrao[$id] = array_filter($this->padroes, fn(int $l) => self::podeFazer($this->linhas[$l], $p));
        return $faltas;
    }

    private function valor(array $desempate, array $p): int|float|null
    {
        return match ($desempate['tipo']) {
            'pedido_do_chefe' => (int) ($p['pedido'] > 0 && $p['pedido'] <= $desempate['limite']),
            'ficou_de_fora' => (int) $p['fatos']['ficou_de_fora'],
            default => $this->condicoes->numero($desempate['formula'], $p['fatos']),
        };
    }

    /** @return array<string, int[]> day => the lines the person can do, the best for them first */
    private function linhasPara(array $p): array
    {
        $dias = [];
        foreach ($this->linhas as $id => $l) {
            if (!self::padrao($l) && self::podeFazer($l, $p)) {
                $dias[(string) $l['dia']][$id] = [
                    $l['credencial'] === null ? 1 : 0, // A line few people can do goes to one of them.
                    self::distancia($l, $p),
                    -self::experiencia($l, $p), self::preferencia($l, $p), $id,
                ];
            }
        }
        ksort($dias);
        return array_map(static function (array $notas): array {
            asort($notas);
            return array_keys($notas);
        }, $dias);
    }

    /** How far the person is above what the line asks for: the nearest goes first. A place for Comitê comes before any rank, because nobody else can take it. */
    private static function distancia(array $linha, array $p): int
    {
        return match (true) {
            $linha['comite'] ?? false => -1,
            $linha['cargo'] === null => PHP_INT_MAX,
            default => $p['fatos']['cargo_ordem'] - $linha['cargo']['ordem'],
        };
    }

    /** Does the person have what the line asks for, does no team keep them out of it, and can they come during all of its hours? */
    public static function podeFazer(array $linha, array $p): bool
    {
        return self::aceita($linha, $p) && !self::vinculoExclui($p) && !self::vedada($linha, $p)
            && ($linha['dia'] === null || Disponibilidade::de(array_map(static fn(array $q) => ['inicio' => $q[0], 'fim' => $q[1]], $p['periodos']))->cobre($linha['inicio'], $linha['fim']));
    }

    /**
     * Is the person what the line asks for, and do they have its credential?
     *
     * Somebody who is Comitê at the event counts as Comitê, so a line for exactly one rank does not take them. A line for "this rank or above" only looks at the rank.
     * Copies frozen before a line could ask for Comitê have no "comite": nobody was, and no line asked.
     */
    public static function aceita(array $linha, array $p): bool
    {
        [$cargo, $fatos, $comite] = [$linha['cargo'], $p['fatos'], $p['comite'] ?? false];
        $serve = match (true) {
            $linha['comite'] ?? false => $comite,
            $cargo === null => true,
            $cargo['exato'] => !$comite && $fatos['cargo'] === $cargo['codigo'],
            default => $fatos['cargo_ordem'] !== null && $fatos['cargo_ordem'] >= $cargo['ordem'],
        };
        return $serve && ($linha['credencial'] === null || ($fatos[Fatos::daCredencial($linha['credencial']['codigo'])] ?? 0) === 1);
    }

    /** In how many events they did any of the activities of the line. */
    public static function experiencia(array $linha, array $p): int
    {
        return max(0, ...array_map(static fn(array $a) => $p['experiencia'][$a['atividade_id']] ?? 0, $linha['atividades']));
    }

    /** The best place of the line's activities in the person's order; PHP_INT_MAX when they asked for none of them. */
    public static function preferencia(array $linha, array $p): int
    {
        return min(PHP_INT_MAX, ...array_map(static fn(array $a) => $p['preferencia'][$a['atividade_id']] ?? PHP_INT_MAX, $linha['atividades']));
    }

    /** @param int[] $ids @return int[] in the order of step 2, "encaixe" being the days they could work if every place were open */
    private function ordenar(array $ids): array
    {
        $nota = fn(int $id) => [
            $this->chave[$id]['faixa'] ?? PHP_INT_MAX, ...$this->chave[$id]['antes'], ...($this->comEncaixe ? [-count($this->dias($id))] : []), ...$this->chave[$id]['depois'], $this->chave[$id]['sorteio'],
        ];
        $ids = array_values($ids);
        usort($ids, static fn(int $a, int $b) => $nota($a) <=> $nota($b));
        return $ids;
    }

    /**
     * Steps 4 and 5: gives a place to up to $quantos of them.
     *
     * "encaixe" depends on what is still open, so it is asked again after
     * each person, among those who are equal in everything before it.
     *
     * @param int[] $ids
     * @return iterable<int> the ones who got a place, in order, as they get it
     */
    private function escolher(array $ids, int $quantos): iterable
    {
        $minimo = $this->configuracao['rodada']['conclusao'] === 'entrega' ? 1 : $this->configuracao['regras']['ajustes']['dias_minimos'];
        $grupos = [];
        foreach ($this->ordenar($ids) as $id) {
            $grupos[json_encode([$this->chave[$id]['faixa'], $this->comEncaixe ? $this->chave[$id]['antes'] : null])][] = $id;
        }
        foreach ($grupos as $grupo) {
            while ($quantos > 0 && $grupo !== []) {
                $melhor = null;
                foreach ($grupo as $i => $id) {
                    $encaixe = $this->encaixe($id);
                    if ($encaixe[0] < $minimo) {
                        unset($grupo[$i]); // Places only fill up, so they will not fit later either.
                        continue;
                    }
                    if (!$this->comEncaixe) {
                        $melhor = [$i, []];
                        break; // Already in order.
                    }
                    $nota = [-$encaixe[0], -$encaixe[1], -$encaixe[2], ...$this->chave[$id]['depois'], $this->chave[$id]['sorteio']];
                    if ($melhor === null || $nota < $melhor[1]) {
                        $melhor = [$i, $nota];
                    }
                }
                if ($melhor !== null) {
                    $id = $grupo[$melhor[0]];
                    unset($grupo[$melhor[0]]);
                    $this->colocar($id, $minimo);
                    $quantos--;
                    yield $id;
                }
            }
        }
    }

    /** @return array{0: int, 1: int, 2: int} days they could fill now; of these, in an activity they have done before, and in one they asked for */
    private function encaixe(int $id): array
    {
        $conta = [0, 0, 0];
        foreach ($this->dias($id) as $dia) {
            $abertas = $this->abertas($id, $dia);
            if ($abertas !== []) {
                $conta[0]++;
                $conta[1] += (int) (array_filter($abertas, fn(int $l) => self::experiencia($this->linhas[$l], $this->pessoas[$id]) > 0) !== []);
                $conta[2] += (int) (array_filter($abertas, fn(int $l) => self::preferencia($this->linhas[$l], $this->pessoas[$id]) < PHP_INT_MAX) !== []);
            }
        }
        return $conta;
    }

    /** @return string[] the days the person could work if every place were open */
    private function dias(int $id): array
    {
        $dias = array_map(strval(...), array_keys($this->cabe[$id] + $this->cabePadrao[$id]));
        sort($dias);
        return $dias;
    }

    /** @return int[] the lines they could still get on that day, the best for them first. The default activity only when there is no other */
    private function abertas(int $id, string $dia): array
    {
        $abertas = array_filter($this->cabe[$id][$dia] ?? [], fn(int $l) => isset($this->alcance($dia)[$l]));
        $padrao = $this->cabePadrao[$id][$dia] ?? null;
        return $abertas === [] && $padrao !== null && !$this->cheia($padrao) ? [$padrao] : $abertas;
    }

    private function cheia(int $linha): bool
    {
        return $this->linhas[$linha]['quantidade'] !== null && count($this->ocupantes[$linha]) >= $this->linhas[$linha]['quantidade'];
    }

    /** Puts the person on a line on every day they can fill one, unless these are fewer than $minimo. */
    private function colocar(int $id, int $minimo): void
    {
        $lugares = [];
        foreach ($this->dias($id) as $dia) {
            $alcance = $this->alcance($dia);
            $abertas = $this->abertas($id, $dia);
            if ($abertas !== []) {
                // One with a place of its own, before one that makes somebody move.
                $lugares[$dia] = current(array_filter($abertas, static fn(int $l) => ($alcance[$l] ?? true) === true)) ?: current($abertas);
            }
        }
        if (count($lugares) < $minimo) {
            return;
        }
        foreach ($lugares as $dia => $linha) {
            $alcance = $this->alcance((string) $dia);
            for ($quem = $id, $para = $linha; ($alcance[$para] ?? true) !== true; [$quem, $para] = [$sai, $aonde]) {
                [$sai, $aonde] = $alcance[$para];
                unset($this->ocupantes[$para][$sai]);
                $this->por($quem, (string) $dia, $para);
            }
            $this->por($quem, (string) $dia, $para);
            $this->alcance[(string) $dia] = null;
        }
    }

    private function por(int $id, string $dia, int $linha): void
    {
        $this->ocupantes[$linha][$id] = true;
        $this->lugar[$id][$dia] = $linha;
    }

    /** @return array<int, true|array{0: int, 1: int}> see $alcance */
    private function alcance(string $dia): array
    {
        if ($this->alcance[$dia] !== null) {
            return $this->alcance[$dia];
        }
        $doDia = array_keys(array_filter($this->linhas, static fn(array $l) => (string) $l['dia'] === $dia && !self::padrao($l)));
        $alcance = [];
        foreach ($doDia as $l) {
            if (!$this->cheia($l)) {
                $alcance[$l] = true;
            }
        }
        // From each line that can take one more: who could come here, and so leave a place where they are?
        for ($fila = array_keys($alcance); $fila !== [];) {
            $aqui = array_shift($fila);
            foreach ($doDia as $l) {
                foreach (isset($alcance[$l]) ? [] : array_keys($this->ocupantes[$l]) as $quem) {
                    if (in_array($aqui, $this->cabe[$quem][$dia], true)) {
                        $alcance[$l] = [$quem, $aqui];
                        $fila[] = $l;
                        break;
                    }
                }
            }
        }
        return $this->alcance[$dia] = $alcance;
    }

    private function novato(int $id): bool
    {
        return $this->pessoas[$id]['fatos']['novato'] === 1;
    }

    private function selecionar(int $id, int $ordem, bool $reservado): void
    {
        $this->resultado[$id] = ['resultado' => 'selecionado', 'ordem' => $ordem, 'reservado' => $reservado, 'motivo' => $this->porqueEntrou($id, [])] + $this->resultado[$id];
    }

    private function porqueEntrou(int $id, array $dias): string
    {
        $a = $this->alteracoes[$id] ?? null;
        $lugares = [];
        foreach ($dias as $dia => $linha) {
            $lugares[] = ($dia === '' ? '' : self::data($dia) . ': ') . $this->nome($linha) . (self::padrao($this->linhas[$linha]) ? ' (atividade padrão do dia)' : '');
        }
        return ($a !== null ? self::decisao($a) . ' ' : '')
            . ($this->resultado[$id]['reservado'] ? 'Numa das vagas reservadas a novatos. ' : '') . $this->criterios($id)
            . ($lugares === [] ? ' Sem lugar na demanda ainda.' : ' Lugares: ' . implode('; ', $lugares) . '.');
    }

    /** @return array{0: string, 1: string} one of PORQUES, and the same in words */
    private function porqueEspera(int $id, bool $lotada): array
    {
        $a = $this->alteracoes[$id] ?? null;
        if (($a['decisao'] ?? null) === 'espera') {
            return ['decisao_rh', self::decisao($a)];
        }
        $dias = $this->encaixe($id)[0];
        if ($dias === 0) {
            [$codigo, $porque] = $this->cabe[$id] === [] ? $this->semLinha($id) : ['ocupados', $this->ocupados($id)];
            return [$codigo, $porque . $this->semPadrao($id)];
        }
        return $lotada
            ? ['limite', "O limite de {$this->configuracao['rodada']['limite']} pessoas foi atingido antes."]
            : ['minimo', "Só daria para ocupar $dias dia(s), e o mínimo é {$this->configuracao['regras']['ajustes']['dias_minimos']}."];
    }

    /**
     * Why no place of the demand fits, and WHAT does not: what the lines ask for, a credential, a team, or the days.
     *
     * @return array{0: string, 1: string} one of PORQUES, and the same in words
     */
    private function semLinha(int $id): array
    {
        $p = $this->pessoas[$id];
        $pedidas = array_filter($this->linhas, static fn(array $l) => !self::padrao($l));
        if ($p['periodos'] === [] && $this->configuracao['rodada']['conclusao'] === 'presenca') {
            return ['sem_dias', 'A pessoa não informou nenhum dia em que pode trabalhar.'];
        }
        $doCargo = array_filter($pedidas, static fn(array $l) => self::aceita(['credencial' => null] + $l, $p));
        if ($doCargo === []) {
            $cargo = $p['fatos']['cargo'];
            return ['cargo', 'As linhas da demanda pedem só ' . self::ou(array_map(self::pede(...), $pedidas)) . ', e a pessoa ' . match (true) {
                $p['comite'] ?? false => 'é Comitê neste evento, o que conta à parte do cargo.',
                $cargo === null => 'ainda não tem cargo.',
                default => 'é ' . ($this->configuracao['cargos'][$cargo] ?? $cargo) . '.',
            }];
        }
        $servem = array_filter($doCargo, static fn(array $l) => self::aceita($l, $p));
        if ($servem === []) {
            return ['credencial', 'As linhas que servem para o cargo da pessoa pedem a credencial ' . self::ou(array_map(static fn(array $l) => $l['credencial']['nome'], $doCargo)) . ', que ela não tem.'];
        }
        $semEquipes = array_filter($servem, static fn(array $l) => self::podeFazer($l, ['relacao' => null] + $p));
        if ($semEquipes !== []) {
            return ['equipe', 'A pessoa só caberia em ' . self::ou(array_map($this->nome(...), array_keys($semEquipes))) . ', de que o RH a deixou fora pelo vínculo com uma equipe.'];
        }
        return ['dias', 'As linhas que servem para a pessoa são em ' . self::lista(array_map(static fn(array $l) => self::periodo($l['inicio'], $l['fim']), $servem))
            . ', e ela pode em ' . self::lista(array_map(static fn(array $q) => self::periodo($q[0], $q[1]), $p['periodos'])) . '.'];
    }

    /** All the places they fit in went to people before them. */
    private function ocupados(int $id): string
    {
        $dias = [];
        foreach ($this->cabe[$id] as $dia => $linhas) {
            $dias[] = ($dia === '' ? '' : self::data((string) $dia) . ': ') . implode(', ', array_unique(array_map($this->nome(...), $linhas)));
        }
        return 'Os lugares em que a pessoa cabia já estavam ocupados (' . implode('; ', $dias) . ').';
    }

    /** Why not the default activity either, on the days they said they can come. */
    private function semPadrao(int $id): string
    {
        $porque = '';
        foreach ($this->padroes as $dia => $l) {
            $linha = $this->linhas[$l];
            $vem = array_filter($this->pessoas[$id]['periodos'], static fn(array $q) => $q[0] < $linha['fim'] && $q[1] > $linha['inicio']) !== [];
            $porque .= match (true) {
                !$vem => '',
                isset($this->cabePadrao[$id][$dia]) => " A atividade padrão de " . self::data($dia) . ' (' . $this->nome($l) . ') já estava cheia.',
                self::vedada($linha, $this->pessoas[$id]) => " Da atividade padrão de " . self::data($dia) . ' (' . $this->nome($l) . ') o RH a deixou fora.',
                default => " A atividade padrão de " . self::data($dia) . ' (' . $this->nome($l) . ') é para quem pode o dia todo.',
            };
        }
        return $porque;
    }

    private function nome(int $linha): string
    {
        return implode(' + ', array_column($this->linhas[$linha]['atividades'], 'nome'));
    }

    /** What the line asks for, in words. */
    private static function pede(array $linha): string
    {
        return ($linha['comite'] ?? false) ? 'Comitê' : ($linha['cargo']['nome'] ?? $linha['cargo']['codigo'] ?? 'qualquer pessoa') . (($linha['cargo']['exato'] ?? true) ? '' : ' ou acima');
    }

    /** "18/03 das 08:00 às 18:00", or only "18/03" for the whole day. */
    private static function periodo(string $inicio, string $fim): string
    {
        [$de, $ate] = [self::data($inicio), self::data($fim)];
        $inteiros = substr($inicio, 11, 5) === '00:00' && substr($fim, 11, 5) === '00:00';
        $vespera = self::data(date('Y-m-d', (int) strtotime("$fim -1 day")));
        return match (true) {
            $inteiros => $de === $vespera ? $de : "$de a $vespera",
            $de === $ate => "$de das " . substr($inicio, 11, 5) . ' às ' . substr($fim, 11, 5),
            $de === $vespera && substr($fim, 11, 5) === '00:00' => "$de das " . substr($inicio, 11, 5) . ' às 24:00',
            default => "$de às " . substr($inicio, 11, 5) . " até $ate às " . substr($fim, 11, 5),
        };
    }

    private static function data(string $dia): string
    {
        return date('d/m', (int) strtotime($dia));
    }

    /** "Juiz, Assessor ou Comitê": each one once. */
    private static function ou(array $nomes): string
    {
        $nomes = array_values(array_unique($nomes));
        $ultimo = array_pop($nomes);
        return $nomes === [] ? (string) $ultimo : implode(', ', $nomes) . " ou $ultimo";
    }

    /** The first ones, each once: a big demand would fill the page. */
    private static function lista(array $partes): string
    {
        $partes = array_values(array_unique($partes));
        return implode(', ', array_slice($partes, 0, 6)) . (count($partes) > 6 ? ' e outros' : '');
    }

    /** "Prioridade 2, Comitê regional. Desempate: pedido do chefe 1, mais eventos 4." */
    private function criterios(int $id): string
    {
        $faixa = $this->chave[$id]['faixa'];
        $valores = [];
        foreach ($this->configuracao['regras']['desempates'] as $b) {
            $valores[] = match ($b['tipo']) {
                'encaixe' => 'dias em que poderia ajudar ' . count($this->dias($id)),
                'pedido_do_chefe' => 'pedido do chefe ' . ($this->valor($b, $this->pessoas[$id]) ? 'sim' : 'não'),
                'ficou_de_fora' => 'ficou de fora da última vez ' . ($this->valor($b, $this->pessoas[$id]) ? 'sim' : 'não'),
                default => mb_strtolower($b['nome']) . ' ' . ($this->valor($b, $this->pessoas[$id]) ?? '?'),
            };
        }
        return ($faixa === null ? 'Sem prioridade.' : "Prioridade $faixa, {$this->configuracao['regras']['prioridades'][$faixa - 1]['nome']}.")
            . ($valores === [] ? '' : ' Desempate: ' . implode(', ', $valores) . ', sorteio.');
    }

    private static function decisao(array $alteracao): string
    {
        return "Decisão de uma pessoa do RH: {$alteracao['motivo']}" . (preg_match('/[.!?]$/', $alteracao['motivo']) === 1 ? '' : '.');
    }

    private static function cortar(string $motivo): string
    {
        return mb_strlen($motivo) > 1000 ? mb_substr($motivo, 0, 999) . '…' : $motivo;
    }
}
