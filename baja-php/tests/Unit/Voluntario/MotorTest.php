<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\RelacoesEquipe;
use Baja\Voluntario\Selecao\DefinicaoRegras;
use Baja\Voluntario\Selecao\Fatos;
use Baja\Voluntario\Selecao\Motor;
use PHPUnit\Framework\TestCase;

/**
 * Who is selected, and why (BAJAAPP-119). No database: the class under test
 * gets everything ready, and gives back an answer for each person.
 *
 * THE MADE-UP WORLD, used by almost every test
 *
 *     An event of two days. The normal day is from 8:00 to 18:00.
 *
 *                      18 March        19 March
 *     line 1 Projeto   1 person        -
 *     line 2 Final     1 person        -
 *     line 3 Final     -               1 person
 *
 *     The round takes up to 10 people, more than there are places, unless
 *     the test says otherwise. There are no rules, unless the test adds one.
 *
 * Each person is made by pessoa(): approved, rank "assessor", can work on
 * both days, has worked before. A test changes only what it is about.
 *
 * People are numbered. The answer about person 7 is $r[7].
 */
final class MotorTest extends TestCase
{
    private const PROJETO = 101;
    private const FINAL = 102;

    /** @param array<string, mixed> $fatos what is different about this person */
    private static function pessoa(string $codigo, array $fatos = [], ?array $dias = ['18', '19'], array $mais = []): array
    {
        return $mais + [
            'codigo' => $codigo, 'cadastro' => 'aprovado', 'cpf_em_conflito' => false, 'relacao' => null, 'pedido' => 0, 'preferencia' => [], 'experiencia' => [],
            'periodos' => array_map(static fn(string $d) => ["2099-03-$d 00:00:00", '2099-03-' . ((int) $d + 1) . ' 00:00:00'], $dias ?? []),
            'fatos' => $fatos + [
                'formado' => 1, 'anos_formado' => 9, 'ano_formatura' => 2090, 'situacao' => 'regular', 'cargo' => 'assessor', 'cargo_ordem' => 2, 'comite_nacional' => 0, 'comite_regional' => 0,
                'eventos' => 1, 'novato' => 0, 'ficou_de_fora' => 0, 'relatorios_em_dia' => 0, 'credencial_local' => 0, 'dias_escassos' => 0,
            ],
        ];
    }

    private static function linha(int $id, ?string $dia, int $quantos, int $atividade, array $mais = []): array
    {
        return $mais + [
            'demanda_id' => $id, 'dia' => $dia === null ? null : "2099-03-$dia", 'inicio' => $dia === null ? null : "2099-03-$dia 08:00:00", 'fim' => $dia === null ? null : "2099-03-$dia 18:00:00",
            'quantidade' => $quantos, 'cargo' => null, 'credencial' => null, 'atividades' => [['atividade_id' => $atividade, 'nome' => $atividade === self::PROJETO ? 'Projeto' : 'Final']],
        ];
    }

    private static function mundo(array $regras = [], int $limite = 10, ?array $demanda = null, string $conclusao = 'presenca'): array
    {
        return [
            'rodada' => ['conclusao' => $conclusao, 'inicio' => '2099-03-18', 'fim' => '2099-03-19', 'limite' => $limite],
            'demanda' => $demanda ?? [self::linha(1, '18', 1, self::PROJETO), self::linha(2, '18', 1, self::FINAL), self::linha(3, '19', 1, self::FINAL)],
            'regras' => DefinicaoRegras::conferir($regras, Fatos::todos(['local' => 'Equipe local']), ['2099-03-18', '2099-03-19']),
        ];
    }

    /** @return array<string, int[]> the people of each result, in order */
    private static function grupos(array $r): array
    {
        $grupos = ['selecionado' => [], 'lista_de_espera' => [], 'nao_elegivel' => [], 'decidir' => []];
        uasort($r, static fn(array $a, array $b) => $a['ordem'] <=> $b['ordem']);
        foreach ($r as $id => $linha) {
            $grupos[$linha['resultado']][] = $id;
        }
        return array_filter($grupos);
    }

    /** One place on one day, and people who want it. Who gets it shows how they are compared. */
    private static function umLugar(array $regras, array $pessoas, string $semente = 'x'): array
    {
        return self::grupos(Motor::decidir(self::mundo($regras, demanda: [self::linha(1, '18', 1, self::PROJETO)]), $pessoas, $semente));
    }

    /** Ana can work on both days, Bia only on the 18th. Three places, so both get in, and Ana works on both days. */
    public function testEverybodyFits(): void
    {
        $r = Motor::decidir(self::mundo(), [7 => self::pessoa('ana'), 8 => self::pessoa('bia', dias: ['18'])], 'x');
        $this->assertSame(['selecionado', 'selecionado'], [$r[7]['resultado'], $r[8]['resultado']]);
        $this->assertCount(2, $r[7]['lugares']);
        $this->assertCount(1, $r[8]['lugares']);
        $this->assertNotSame($r[7]['lugares'][0], $r[8]['lugares'][0]);
        $this->assertStringContainsString('19/03: Final', $r[7]['motivo']);
    }

    /**
     * Four people, one place on each line of the 18th. The two that do not
     * fit are on the waitlist, numbered 1 and 2, and each one reads why.
     */
    public function testMorePeopleThanPlaces(): void
    {
        $soDia18 = ['dias' => ['18']];
        $r = Motor::decidir(self::mundo(), [1 => self::pessoa('a', ...$soDia18), 2 => self::pessoa('b', ...$soDia18), 3 => self::pessoa('c', ...$soDia18), 4 => self::pessoa('d', ...$soDia18)], 'x');
        $g = self::grupos($r);
        $this->assertCount(2, $g['selecionado']);
        $this->assertSame([1, 2], array_map(static fn(int $id) => $r[$id]['ordem'], $g['lista_de_espera']));
        $this->assertStringContainsString('já estavam ocupados (18/03: Projeto, Final). Lugar 1 na lista de espera', $r[$g['lista_de_espera'][0]]['motivo']);
    }

    /**
     * WHERE TO SOLVE EACH THING. The page links the person to the right
     * place, so it needs a code and not a sentence. Three rules: at least two
     * years since graduating, not suspended, and "delivered every report on
     * time" goes first.
     *
     * The last check is the important one: whoever takes part has no code,
     * and whoever does not has at least one.
     */
    public function testWhatIsInTheWayOfAPlace(): void
    {
        $regras = ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => 'Texto'], ['tipo' => 'formula', 'nome' => 'Situação', 'formula' => "\$situacao != 'suspenso'", 'texto_publico' => null]],
            'prioridades' => [['nome' => 'Relatórios', 'formula' => '$relatorios_em_dia'], ['nome' => 'Formados', 'formula' => '$ano_formatura > 2080']]];
        $relacao = static fn(string $r) => ['relacao' => ['resultado' => $r, 'equipes' => [], 'atividades' => []]];
        $casos = [
            'nothing' => [self::pessoa('a'), []],
            'nobody read the answer about teams' => [self::pessoa('b', mais: $relacao(RelacoesEquipe::AGUARDA)), ['relacao']],
            'not eligible because of a team' => [self::pessoa('c', mais: $relacao('nao_elegivel')), ['relacao']],
            'restricted, which stops nothing' => [self::pessoa('d', mais: $relacao('restrito')), []],
            'registration not approved' => [self::pessoa('e', mais: ['cadastro' => 'pendente']), ['cadastro']],
            'CPF on another record' => [self::pessoa('f', mais: ['cpf_em_conflito' => true]), ['cpf']],
            'graduated last year' => [self::pessoa('g', ['anos_formado' => 1, 'ano_formatura' => 2098]), ['formatura']],
            'graduated two years ago: the edge' => [self::pessoa('h', ['anos_formado' => 2, 'ano_formatura' => 2097]), ['formatura']],
            'we do not know the year' => [self::pessoa('i', ['anos_formado' => null, 'ano_formatura' => null]), ['formatura']],
            'suspended' => [self::pessoa('j', ['situacao' => 'suspenso']), ['regra']],
            'nobody recorded the reports' => [self::pessoa('k', ['relatorios_em_dia' => null]), ['dados']],
            'all at once' => [self::pessoa('l', ['formado' => null, 'situacao' => 'suspenso', 'relatorios_em_dia' => null], mais: ['cadastro' => 'pendente', 'cpf_em_conflito' => true] + $relacao(RelacoesEquipe::AGUARDA)), ['relacao', 'cadastro', 'cpf', 'formatura', 'regra', 'dados']],
        ];
        $pessoas = array_column(array_values($casos), 0);
        $mundo = self::mundo($regras);
        $r = Motor::decidir($mundo, $pessoas, 'x');
        $bloqueios = Motor::bloqueios($mundo, $pessoas, []);
        foreach (array_keys($casos) as $id => $caso) {
            $this->assertSame($casos[$caso][1], $bloqueios[$id], $caso);
            $this->assertSame(in_array($r[$id]['resultado'], ['selecionado', 'lista_de_espera'], true), $bloqueios[$id] === [], $caso);
        }
        $this->assertSame(['relacao', 'cadastro'], Motor::bloqueios($mundo, [7 => $pessoas[11]], [7 => true])[7], 'HR decided: only what no decision gets past');
    }

    /** Nobody signed up, or no places: nothing breaks. */
    public function testEmpty(): void
    {
        $this->assertSame([], Motor::decidir(self::mundo(), [], 'x'));
        $this->assertSame(['lista_de_espera' => [7]], self::grupos(Motor::decidir(self::mundo(demanda: []), [7 => self::pessoa('ana')], 'x')));
    }

    /**
     * Ana comes first and could do either line. Bia comes second, and a rank
     * lets her do only one of them. Ana is put on the line that asks for
     * more, so both fit, in whatever order the lines were typed.
     */
    public function testTheLineThatAsksForMoreGoesFirst(): void
    {
        foreach ([[1, 2], [2, 1]] as [$projeto, $final]) {
            $demanda = [self::linha($projeto, '18', 1, self::PROJETO), self::linha($final, '18', 1, self::FINAL, ['cargo' => ['codigo' => 'assessor', 'nome' => 'Assessor', 'ordem' => 2, 'exato' => false]])];
            $r = Motor::decidir(self::mundo(self::COMITE, demanda: $demanda), [
                1 => self::pessoa('ana', ['comite_nacional' => 1], mais: ['preferencia' => [self::PROJETO => 1], 'experiencia' => [self::PROJETO => 5]]),
                2 => self::pessoa('bia', ['cargo' => 'comissario', 'cargo_ordem' => 1]),
            ], 'x');
            $this->assertSame([[$final], [$projeto]], [$r[1]['lugares'], $r[2]['lugares']]);
        }
    }

    private const COMITE = ['prioridades' => [['nome' => 'Comitê', 'formula' => '$comite_nacional'], ['nome' => 'Quem já veio', 'formula' => '$eventos >= 1']]];

    /** What makes a person free only from one hour to another on the 18th. */
    private static function das(string $inicio, string $fim, int $gosta): array
    {
        return ['periodos' => [["2099-03-18 $inicio:00", "2099-03-18 $fim:00"]], 'preferencia' => [$gosta => 1], 'experiencia' => [$gosta => 5]];
    }

    /**
     * MOVING SOMEBODY SO THAT ANOTHER FITS
     *
     *     line 1  Projeto  08:00-18:00
     *     line 2  Final    08:00-12:00
     *
     * Ana comes first, is free all day, and has done Final before, so she is
     * put there. Bia comes second and is only free in the morning: Final is
     * all she can do. Ana moves to Projeto, and both have a place. The reason
     * Ana's page shows HR is about where she ended up.
     */
    public function testSomebodyMovesSoThatAnotherFits(): void
    {
        $demanda = [self::linha(1, '18', 1, self::PROJETO), self::linha(2, '18', 1, self::FINAL, ['fim' => '2099-03-18 12:00:00'])];
        $ana = self::pessoa('ana', ['comite_nacional' => 1], mais: self::das('06:00', '20:00', self::FINAL));
        $bia = self::pessoa('bia', mais: self::das('08:00', '12:00', self::FINAL));
        $this->assertSame([2], Motor::decidir(self::mundo(self::COMITE, demanda: $demanda), [1 => $ana], 'x')[1]['lugares'], 'alone, she does Final');
        $r = Motor::decidir(self::mundo(self::COMITE, demanda: $demanda), [1 => $ana, 2 => $bia], 'x');
        $this->assertSame([[1], [2]], [$r[1]['lugares'], $r[2]['lugares']]);
        $this->assertStringContainsString('18/03: Projeto', $r[1]['motivo']);
    }

    /**
     * The same with a chain.
     *
     *     line 1  06:00-18:00     only Ana is free from 06:00
     *     line 2  08:00-18:00     Ana has done it, and gets it first
     *     line 3  08:00-12:00     Bia has done it, and gets it second
     *
     * Then comes Caio, free only until 12:00. Bia moves to line 2, which
     * makes Ana move to line 1. Everybody ends with a place.
     */
    public function testAChainOfMoves(): void
    {
        $demanda = [self::linha(1, '18', 1, 103, ['inicio' => '2099-03-18 06:00:00']), self::linha(2, '18', 1, self::PROJETO), self::linha(3, '18', 1, self::FINAL, ['fim' => '2099-03-18 12:00:00'])];
        $r = Motor::decidir(self::mundo(self::COMITE, demanda: $demanda), [
            1 => self::pessoa('ana', ['comite_nacional' => 1], mais: self::das('06:00', '18:00', self::PROJETO)),
            2 => self::pessoa('bia', mais: self::das('08:00', '18:00', self::FINAL)),
            3 => self::pessoa('caio', ['eventos' => 0], mais: self::das('08:00', '12:00', self::FINAL)),
        ], 'x');
        $this->assertSame([[1], [2], [3]], array_column($r, 'lugares'));
    }

    // ---- what a line asks for ----

    /** A higher rank may take a lower place, never the other way round. With "exact", only that rank. */
    public function testRankAndCredential(): void
    {
        $assessor = ['codigo' => 'assessor', 'nome' => 'Assessor', 'ordem' => 2, 'exato' => false];
        $quem = static fn(array $exige, array $fatos) => Motor::decidir(self::mundo(demanda: [self::linha(1, '18', 1, self::PROJETO, $exige)]), [7 => self::pessoa('ana', $fatos)], 'x')[7];
        $this->assertSame('selecionado', $quem(['cargo' => $assessor], [])['resultado']);
        $this->assertSame('selecionado', $quem(['cargo' => $assessor], ['cargo' => 'juiz', 'cargo_ordem' => 3])['resultado']);
        $this->assertSame('lista_de_espera', $quem(['cargo' => $assessor], ['cargo' => 'comissario', 'cargo_ordem' => 1])['resultado']);
        $semCargo = $quem(['cargo' => $assessor], ['cargo' => null, 'cargo_ordem' => null]);
        $this->assertStringContainsString('As linhas da demanda pedem só Assessor ou acima, e a pessoa ainda não tem cargo.', $semCargo['motivo']);
        $this->assertSame('lista_de_espera', $quem(['cargo' => ['exato' => true] + $assessor], ['cargo' => 'juiz', 'cargo_ordem' => 3])['resultado']);
        $local = ['credencial' => ['codigo' => 'local', 'nome' => 'Equipe local']];
        $this->assertSame('lista_de_espera', $quem($local, [])['resultado']);
        $this->assertSame('selecionado', $quem($local, ['credencial_local' => 1])['resultado']);
    }

    /**
     * Four places, each asking for something else, and two people of the same
     * rank. Ana is Comitê at this event, Bia is not. A place for exactly that
     * rank is for Bia only: Ana would count as Comitê, and there would be one
     * assessor less than HR planned. "Or above" looks only at the rank.
     */
    public function testComiteAndARankAreDifferentPlaces(): void
    {
        $assessor = ['codigo' => 'assessor', 'nome' => 'Assessor', 'ordem' => 2];
        [$ana, $bia] = [['comite' => true] + self::pessoa('ana'), ['comite' => false] + self::pessoa('bia')];
        foreach ([
            'Comitê' => [['comite' => true], true, false],
            'exactly assessor' => [['cargo' => $assessor + ['exato' => true]], false, true],
            'assessor or above' => [['cargo' => $assessor + ['exato' => false]], true, true],
            'anybody' => [[], true, true],
        ] as $caso => [$pede, $servAna, $servBia]) {
            $linha = self::linha(1, '18', 1, self::PROJETO, $pede);
            $this->assertSame([$servAna, $servBia], [Motor::aceita($linha, $ana), Motor::aceita($linha, $bia)], $caso);
        }
        $local = ['credencial' => ['codigo' => 'local', 'nome' => 'Equipe local']];
        $this->assertFalse(Motor::aceita(self::linha(1, '18', 1, self::PROJETO, ['comite' => true] + $local), $ana), 'the credential is asked of Comitê too');
    }

    /**
     * Ana could take any of three places of the 18th. She goes to the one for
     * Comitê, which nobody else can take, and Bia still finds hers. The order
     * of the lines makes no difference.
     */
    public function testSomebodyOfTheCommitteeTakesTheCommitteesPlaceFirst(): void
    {
        $assessor = ['cargo' => ['codigo' => 'assessor', 'nome' => 'Assessor', 'ordem' => 2, 'exato' => false]];
        $linhas = [self::linha(1, '18', 1, self::PROJETO), self::linha(2, '18', 1, self::PROJETO, $assessor), self::linha(3, '18', 1, self::PROJETO, ['comite' => true])];
        foreach ([$linhas, array_reverse($linhas)] as $demanda) {
            $r = Motor::decidir(self::mundo(demanda: $demanda), [7 => ['comite' => true] + self::pessoa('ana', dias: ['18'])], 'x');
            $this->assertSame([3], $r[7]['lugares']);
        }
    }

    /** Whoever waits because of this reads the reason: no place takes Comitê, or theirs were taken. */
    public function testTheReasonsSayComite(): void
    {
        $exato = ['cargo' => ['codigo' => 'assessor', 'nome' => 'Assessor', 'ordem' => 2, 'exato' => true]];
        $ana = ['comite' => true] + self::pessoa('ana', dias: ['18']);
        $motivo = static fn(array $pede, array $pessoas) => Motor::decidir(self::mundo(demanda: [self::linha(1, '18', 1, self::PROJETO, $pede)]), $pessoas, 'x')[7]['motivo'];
        $this->assertStringContainsString('pedem só Assessor, e a pessoa é Comitê neste evento, o que conta à parte do cargo.', $motivo($exato, [7 => $ana]));
        $this->assertStringContainsString('pedem a credencial Equipe local, que ela não tem.', $motivo(['credencial' => ['codigo' => 'local', 'nome' => 'Equipe local']], [7 => $ana]));
        $this->assertStringContainsString('já estavam ocupados (18/03: Projeto)', Motor::decidir(self::mundo(self::COMITE, demanda: [self::linha(1, '18', 1, self::PROJETO, ['comite' => true])]), [
            7 => $ana, 8 => ['comite' => true] + self::pessoa('bia', ['comite_nacional' => 1], ['18']),
        ], 'x')[7]['motivo']);
    }

    /** A run of before this existed has lines and people without the word "comite". Done again, it gives the same: nobody was Comitê, and no line asked for it. */
    public function testOldRunsStillGiveTheSame(): void
    {
        $exato = ['cargo' => ['codigo' => 'assessor', 'nome' => 'Assessor', 'ordem' => 2, 'exato' => true]];
        $linha = self::linha(1, '18', 1, self::PROJETO, $exato);
        $this->assertArrayNotHasKey('comite', $linha);
        $this->assertSame([1], Motor::decidir(self::mundo(demanda: [$linha]), [7 => self::pessoa('ana', dias: ['18'])], 'x')[7]['lugares']);
    }

    /** The place is from 8:00 to 18:00. Whoever can only work in the afternoon does not fit, and whoever gave no days at all reads that. */
    public function testTheHoursCount(): void
    {
        $r = Motor::decidir(self::mundo(), [
            1 => self::pessoa('ana', mais: ['periodos' => [['2099-03-18 12:00:00', '2099-03-19 00:00:00']]]),
            2 => self::pessoa('bia', dias: null),
            3 => self::pessoa('caio', mais: ['periodos' => [['2099-03-18 08:00:00', '2099-03-18 12:00:00'], ['2099-03-18 12:00:00', '2099-03-18 18:00:00']]]),
        ], 'x');
        $this->assertStringContainsString('e ela pode em 18/03 das 12:00 às 24:00.', $r[1]['motivo']);
        $this->assertStringContainsString('não informou nenhum dia', $r[2]['motivo']);
        $this->assertSame('selecionado', $r[3]['resultado'], 'two periods that touch are one');
    }

    /** With at least two days, somebody who can only fill one waits. */
    public function testAtLeastSoManyDays(): void
    {
        $r = Motor::decidir(self::mundo(['ajustes' => ['dias_minimos' => 2]]), [1 => self::pessoa('ana'), 2 => self::pessoa('bia', dias: ['18'])], 'x');
        $this->assertSame(['selecionado' => [1], 'lista_de_espera' => [2]], self::grupos($r));
        $this->assertStringContainsString('Só daria para ocupar 1 dia(s), e o mínimo é 2', $r[2]['motivo']);
    }

    /** A round of reports has no days: people give none, and the lines have none. */
    public function testReports(): void
    {
        $r = Motor::decidir(self::mundo(demanda: [self::linha(1, null, 2, self::PROJETO)], conclusao: 'entrega'), [1 => self::pessoa('ana', dias: null), 2 => self::pessoa('bia', dias: null)], 'x');
        $this->assertSame([[1], [1]], array_column($r, 'lugares'));
        $this->assertStringContainsString('Lugares: Projeto.', $r[1]['motivo']);
    }

    // ---- the limit of people ----

    /** Three places, but the round takes one person. The other reads that the limit was reached, and not that there was no place. */
    public function testTheLimitOfPeople(): void
    {
        $r = Motor::decidir(self::mundo(limite: 1), [1 => self::pessoa('ana', dias: ['18']), 2 => self::pessoa('bia', dias: ['18'])], 'x');
        $g = self::grupos($r);
        $this->assertCount(1, $g['selecionado']);
        $this->assertStringContainsString('O limite de 1 pessoas foi atingido antes', $r[$g['lista_de_espera'][0]]['motivo']);
    }

    // ---- eligibility ----

    /**
     * "Graduated at least 2 years ago", for a round in 2099, knowing only the year:
     *
     *     2096   3 years: yes, surely
     *     2097   may be 14 months (December 2097 to March 2099): a person decides
     *     2098   no, surely
     *     never  no
     *     ?      we do not know: a person decides
     */
    public function testGraduatedSomeYearsAgo(): void
    {
        $regras = ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => 'Quem se formou há menos de 2 anos não avalia relatórios.']]];
        $r = Motor::decidir(self::mundo($regras), [
            1 => self::pessoa('a', ['anos_formado' => 3, 'ano_formatura' => 2096]), 2 => self::pessoa('b', ['anos_formado' => 2, 'ano_formatura' => 2097]), 3 => self::pessoa('c', ['anos_formado' => 1, 'ano_formatura' => 2098]),
            4 => self::pessoa('d', ['formado' => 0, 'anos_formado' => 0, 'ano_formatura' => 0]), 5 => self::pessoa('e', ['anos_formado' => null, 'ano_formatura' => null]), 6 => self::pessoa('f', ['formado' => null, 'anos_formado' => null]),
        ], 'x');
        $this->assertSame(['selecionado', 'decidir', 'nao_elegivel', 'nao_elegivel', 'decidir', 'decidir'], array_column($r, 'resultado'));
        $this->assertSame('Quem se formou há menos de 2 anos não avalia relatórios.', $r[3]['explicacao']);
        $this->assertStringContainsString('Caso de fronteira: formou-se em 2097', $r[2]['motivo']);
        $this->assertStringContainsString('Falta o ano da formatura', $r[5]['motivo']);
        $this->assertSame([null, null], [$r[2]['explicacao'], $r[2]['ordem']]);
    }

    /** Without a public text the person could never read why. So the rule keeps nobody out: a person of HR decides. */
    public function testARuleWithoutAPublicTextKeepsNobodyOut(): void
    {
        $regra = ['tipo' => 'formula', 'nome' => 'Situação', 'formula' => '$situacao != "suspenso"'];
        $suspensa = [7 => self::pessoa('ana', ['situacao' => 'suspenso'])];
        $r = Motor::decidir(self::mundo(['elegibilidade' => [$regra]]), $suspensa, 'x')[7];
        $this->assertSame(['decidir', null], [$r['resultado'], $r['explicacao']]);
        $this->assertStringContainsString('não tem texto público', $r['motivo']);
        $r = Motor::decidir(self::mundo(['elegibilidade' => [$regra + ['texto_publico' => 'Quem está suspenso não participa.']]]), $suspensa, 'x')[7];
        $this->assertSame(['nao_elegivel', 'Quem está suspenso não participa.'], [$r['resultado'], $r['explicacao']]);
    }

    /** Not approved yet, or a CPF that is also on another record: both wait for a person, even with places free. */
    public function testRegistrationAndCpf(): void
    {
        $r = Motor::decidir(self::mundo(), [1 => self::pessoa('ana', mais: ['cadastro' => 'em_analise']), 2 => self::pessoa('bia', mais: ['cpf_em_conflito' => true])], 'x');
        $this->assertSame(['decidir' => [1, 2]], self::grupos($r));
        $this->assertStringContainsString('ainda não foi aprovado', $r[1]['motivo']);
        $this->assertStringContainsString('CPF que a pessoa informou já foi conferido com outra', $r[2]['motivo']);
    }

    // ---- relations with teams ----

    /** What HR decided about somebody's answer on teams. $fora: the activities they stay out of. */
    private static function relacao(string $resultado, array $fora = [], array $equipes = []): array
    {
        return ['relacao' => ['resultado' => $resultado, 'equipes' => $equipes, 'atividades' => $fora]];
    }

    /** One person for each result, and places for all. Eva was never asked, so there is nothing to wait for. */
    public function testTheAnswerAboutTeams(): void
    {
        $r = Motor::decidir(self::mundo(demanda: [self::linha(1, '18', 9, self::PROJETO)]), [
            1 => self::pessoa('ana', mais: self::relacao('aguarda')), 2 => self::pessoa('bia', mais: self::relacao('nao_elegivel')), 3 => self::pessoa('caio', mais: self::relacao('sem_impedimento')),
            4 => self::pessoa('duda', mais: self::relacao('restrito', [self::FINAL], ['Equipe Inventada'])), 5 => self::pessoa('eva'),
        ], 'x');
        $this->assertSame(['decidir', 'nao_elegivel', 'selecionado', 'selecionado', 'selecionado'], array_column($r, 'resultado'));
        $this->assertStringContainsString('Falta avaliar', $r[1]['motivo']);
        $this->assertSame([null, RelacoesEquipe::TEXTO_PUBLICO], [$r[1]['explicacao'], $r[2]['explicacao']]);
    }

    /**
     * HR decided about somebody in the selection, and about their answer on
     * teams in the registration. "Not eligible" always wins. While the answer
     * waits, nobody can give a place, but the waitlist and a rule still work.
     */
    public function testTheEvaluationWinsOverADecisionOfTheSelection(): void
    {
        $regras = ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 1, 'texto_publico' => 'Um texto.']]];
        foreach (['selecionar' => 'decidir', 'concorrer' => 'decidir', 'espera' => 'lista_de_espera', 'nao_elegivel' => 'nao_elegivel'] as $decisao => $aguardando) {
            $r = Motor::decidir(self::mundo($regras), [1 => self::pessoa('ana', mais: self::relacao('nao_elegivel')), 2 => self::pessoa('bia', mais: self::relacao('aguarda'))], 'x', [
                1 => self::decisao($decisao, $decisao === 'nao_elegivel' ? 1 : null), 2 => self::decisao($decisao, $decisao === 'nao_elegivel' ? 1 : null),
            ]);
            $this->assertSame(['nao_elegivel', $aguardando], array_column($r, 'resultado'), $decisao);
            $this->assertSame(RelacoesEquipe::TEXTO_PUBLICO, $r[1]['explicacao'], $decisao);
        }
    }

    /** Two doubts are said together, so that HR solves both before running again. */
    public function testTwoDoubtsAtOnce(): void
    {
        $r = Motor::decidir(self::mundo(), [1 => self::pessoa('ana', mais: self::relacao('aguarda') + ['cpf_em_conflito' => true])], 'x');
        $this->assertSame('Falta avaliar o que a pessoa respondeu sobre vínculo com equipes. O CPF que a pessoa informou já foi conferido com outra.', $r[1]['motivo']);
    }

    /**
     * Ana stays out of Projeto. She has always done it and asked for it, and
     * still goes to Final. A line with both activities is closed to her too.
     * And when only Projeto is left, she waits, with the true reason, also
     * when HR says that she must have a place: selected, but with no line.
     */
    public function testRestrictedActivities(): void
    {
        $ana = [1 => self::pessoa('ana', mais: self::relacao('restrito', [self::PROJETO]) + ['preferencia' => [self::PROJETO => 1], 'experiencia' => [self::PROJETO => 5]])];
        $r = Motor::decidir(self::mundo(), $ana, 'x');
        $this->assertSame([2, 3], $r[1]['lugares']);

        $juntas = ['atividades' => [['atividade_id' => self::FINAL, 'nome' => 'Final'], ['atividade_id' => self::PROJETO, 'nome' => 'Projeto']]];
        $so = self::mundo(demanda: [self::linha(1, '18', 1, self::PROJETO), self::linha(2, '19', 1, self::FINAL, $juntas)]);
        $r = Motor::decidir($so, $ana, 'x');
        $this->assertSame('lista_de_espera', $r[1]['resultado']);
        $this->assertStringStartsWith('A pessoa só caberia em Projeto ou Final + Projeto, de que o RH a deixou fora', $r[1]['motivo']);
        $r = Motor::decidir($so, $ana, 'x', [1 => self::decisao('selecionar')]);
        $this->assertSame(['selecionado', []], [$r[1]['resultado'], $r[1]['lugares']]);
    }

    // ---- what did not fit, in words ----

    /**
     * WHY SOMEBODY WAITS. HR reads what exactly did not fit, and so knows what
     * to change. Ana is a Novato. Each demand below lets her down in another way.
     */
    public function testTheReasonSaysWhatDidNotFit(): void
    {
        $juiz = ['cargo' => ['codigo' => 'juiz', 'nome' => 'Juiz', 'ordem' => 3, 'exato' => true]];
        $local = ['credencial' => ['codigo' => 'local', 'nome' => 'Equipe local']];
        $motivo = static fn(array $linhas, ?array $dias = ['18']) => Motor::decidir(['cargos' => ['novato' => 'Novato', 'juiz' => 'Juiz']] + self::mundo(demanda: $linhas), [
            7 => self::pessoa('ana', ['cargo' => 'novato', 'cargo_ordem' => 1], $dias),
        ], 'x')[7]['motivo'];
        foreach ([
            'As linhas da demanda pedem só Juiz, e a pessoa é Novato.' => $motivo([self::linha(1, '18', 1, self::PROJETO, $juiz)]),
            'As linhas da demanda pedem só Juiz ou Comitê, e a pessoa é Novato.' => $motivo([self::linha(1, '18', 1, self::PROJETO, $juiz), self::linha(2, '18', 1, self::FINAL, $juiz), self::linha(3, '19', 1, self::FINAL, ['comite' => true])]),
            'As linhas que servem para o cargo da pessoa pedem a credencial Equipe local, que ela não tem.' => $motivo([self::linha(1, '18', 1, self::PROJETO, $local), self::linha(2, '18', 1, self::FINAL, $juiz)]),
            'As linhas que servem para a pessoa são em 19/03 das 08:00 às 18:00, e ela pode em 18/03.' => $motivo([self::linha(1, '19', 1, self::PROJETO)]),
            'A pessoa não informou nenhum dia em que pode trabalhar.' => $motivo([self::linha(1, '18', 1, self::PROJETO)], null),
        ] as $esperado => $lido) {
            $this->assertStringStartsWith($esperado . ' Lugar 1', $lido);
        }
    }

    /**
     * THE SAME REASONS AS CODES, for the page "Seleção", which counts how many
     * people each one left out (BAJAAPP-176). One case for each code. The last
     * check is the important one: a code that no case here gives is one that
     * nobody tried.
     *
     * Whoever gets in has no code. Whoever does not always has one.
     */
    public function testEveryReasonHasACode(): void
    {
        $juiz = ['cargo' => ['codigo' => 'juiz', 'nome' => 'Juiz', 'ordem' => 3, 'exato' => true]];
        $local = ['credencial' => ['codigo' => 'local', 'nome' => 'Equipe local']];
        $nove = ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 20, 'texto_publico' => 'Um texto.']]];
        $um = [self::linha(1, '18', 1, self::PROJETO)];
        // Ana is person 7. Bia, person 8, goes first when she is there, because HR gave her a place.
        $porque = static fn(array $mundo, array $ana, ?array $decisao = null, bool $comBia = false) => Motor::decidir(
            $mundo, [7 => $ana] + ($comBia ? [8 => self::pessoa('bia')] : []), 'x', array_filter([7 => $decisao, 8 => $comBia ? self::decisao('selecionar') : null])
        )[7]['motivo_codigo'];
        $ana = self::pessoa('ana');
        $lidos = [
            'vinculo' => $porque(self::mundo(), self::pessoa('ana', mais: self::relacao('nao_elegivel'))),
            'regra' => $porque(self::mundo($nove), $ana),
            'falta_decidir' => $porque(self::mundo(), self::pessoa('ana', mais: ['cadastro' => 'em_analise'])),
            'decisao_rh' => $porque(self::mundo(), $ana, self::decisao('espera')),
            'sem_dias' => $porque(self::mundo(), self::pessoa('ana', dias: null)),
            'cargo' => $porque(self::mundo(demanda: [self::linha(1, '18', 1, self::PROJETO, $juiz)]), $ana),
            'credencial' => $porque(self::mundo(demanda: [self::linha(1, '18', 1, self::PROJETO, $local)]), $ana),
            'equipe' => $porque(self::mundo(demanda: $um), self::pessoa('ana', mais: self::relacao('restrito', [self::PROJETO]))),
            'dias' => $porque(self::mundo(demanda: $um), self::pessoa('ana', dias: ['19'])),
            'ocupados' => $porque(self::mundo(demanda: $um), $ana, comBia: true),
            'limite' => $porque(self::mundo(limite: 1), $ana, comBia: true),
            'minimo' => $porque(self::mundo(['ajustes' => ['dias_minimos' => 2]], demanda: $um), $ana),
        ];
        $this->assertSame(array_combine(Motor::PORQUES, Motor::PORQUES), $lidos);

        $this->assertNull($porque(self::mundo(), $ana), 'she got in');
        $this->assertSame('decisao_rh', $porque(self::mundo($nove), $ana, self::decisao('nao_elegivel', 1)), 'out by a rule, but a person said so');
        $this->assertSame('falta_decidir', $porque(self::mundo(['prioridades' => [['nome' => 'Relatórios em dia', 'formula' => '$relatorios_em_dia']]]), self::pessoa('ana', ['relatorios_em_dia' => null])), 'a fact is missing');
    }

    // ---- the default activity of a day ----

    private const ENDURO = 103;

    /** Line 9: Enduro, the default activity of a day. $maximo null: as many as want to come. */
    private static function enduro(string $dia, ?int $maximo = null): array
    {
        return ['padrao' => true, 'quantidade' => $maximo, 'atividades' => [['atividade_id' => self::ENDURO, 'nome' => 'Enduro']]] + self::linha(9, $dia, 1, self::ENDURO);
    }

    /**
     * Enduro is the default of the 19th. Ana's rank fits no line, so she only
     * comes because of it, and only on that day. Bia could do both, and WHERE
     * is decided the other way round: the demand first. Caio comes after her,
     * the line is full by then, and he goes to Enduro.
     */
    public function testTheDefaultTakesWhoHasNothingSpecific(): void
    {
        $assessor = ['cargo' => ['codigo' => 'assessor', 'nome' => 'Assessor', 'ordem' => 2, 'exato' => false]];
        $mundo = self::mundo(['prioridades' => [['nome' => 'Mais eventos', 'formula' => '$eventos > 1']]], demanda: [self::enduro('19'), self::linha(3, '19', 1, self::FINAL, $assessor)]);
        $r = Motor::decidir($mundo, [1 => self::pessoa('ana', ['cargo' => null, 'cargo_ordem' => null]), 2 => self::pessoa('bia', ['eventos' => 5]), 3 => self::pessoa('caio')], 'x');
        $this->assertSame([[9], [3], [9]], array_column($r, 'lugares'));
        $this->assertStringContainsString('Lugares: 19/03: Enduro (atividade padrão do dia).', $r[1]['motivo']);
        $this->assertStringEndsWith('Lugares: 19/03: Final.', $r[2]['motivo']);
    }

    /**
     * THE PRIORITY DECIDES WHO COMES. The round has room for one. Ana goes
     * first and fits only the default. Bia fits the Final, which stays empty
     * if she does not come. Ana gets in all the same.
     */
    public function testAPriorityIsNotLostToAnEmptyPlace(): void
    {
        $juiz = ['cargo' => ['codigo' => 'juiz', 'nome' => 'Juiz', 'ordem' => 3, 'exato' => true]];
        $regras = ['prioridades' => [['nome' => 'Mais eventos', 'formula' => '$eventos > 1']]];
        $r = Motor::decidir(self::mundo($regras, 1, [self::linha(3, '19', 1, self::FINAL, $juiz), self::enduro('19')]), [
            1 => self::pessoa('ana', ['eventos' => 5]), 2 => self::pessoa('bia', ['cargo' => 'juiz', 'cargo_ordem' => 3]),
        ], 'x');
        $this->assertSame(['selecionado' => [1], 'lista_de_espera' => [2]], self::grupos($r));
        $this->assertStringStartsWith('O limite de 1 pessoas foi atingido antes.', $r[2]['motivo']);
    }

    /** Two people at most in Enduro, and three who fit nothing else. The third waits, and reads both reasons. */
    public function testTheMaximumOfTheDefault(): void
    {
        $juiz = ['cargo' => ['codigo' => 'juiz', 'nome' => 'Juiz', 'ordem' => 3, 'exato' => true]];
        $r = Motor::decidir(self::mundo(demanda: [self::linha(3, '19', 5, self::FINAL, $juiz), self::enduro('19', 2)]), array_map(self::pessoa(...), [1 => 'ana', 2 => 'bia', 3 => 'caio']), 'x');
        $g = self::grupos($r);
        $this->assertSame([2, 1], [count($g['selecionado']), count($g['lista_de_espera'])]);
        $this->assertStringStartsWith('As linhas da demanda pedem só Juiz, e a pessoa é assessor. A atividade padrão de 19/03 (Enduro) já estava cheia.', $r[$g['lista_de_espera'][0]]['motivo']);
    }

    /** Ana can come only in the afternoon, and HR keeps Bia away from Enduro. Neither goes to the default, and each reads why. Caio cannot come on that day, so it is not mentioned. */
    public function testWhomTheDefaultDoesNotTake(): void
    {
        $r = Motor::decidir(self::mundo(demanda: [self::linha(1, '18', 1, self::PROJETO, ['cargo' => ['codigo' => 'juiz', 'nome' => 'Juiz', 'ordem' => 3, 'exato' => true]]), self::enduro('19')]), [
            1 => ['periodos' => [['2099-03-19 13:00:00', '2099-03-20 00:00:00']]] + self::pessoa('ana'),
            2 => self::pessoa('bia', mais: self::relacao('restrito', [self::ENDURO])),
            3 => self::pessoa('caio', dias: ['18']),
        ], 'x');
        $this->assertSame([[], [], []], array_column($r, 'lugares'));
        $this->assertStringContainsString('A atividade padrão de 19/03 (Enduro) é para quem pode o dia todo.', $r[1]['motivo']);
        $this->assertStringContainsString('Da atividade padrão de 19/03 (Enduro) o RH a deixou fora.', $r[2]['motivo']);
        $this->assertStringNotContainsString('Enduro', $r[3]['motivo']);
    }

    /** Everybody must cover two days. Ana has the Projeto on the 18th and Enduro on the 19th: that is two. */
    public function testTheDefaultCountsAsADay(): void
    {
        $regras = ['ajustes' => ['dias_minimos' => 2]];
        $demanda = [self::linha(1, '18', 1, self::PROJETO)];
        $ana = [1 => self::pessoa('ana')];
        $this->assertSame('lista_de_espera', Motor::decidir(self::mundo($regras, demanda: $demanda), $ana, 'x')[1]['resultado']);
        $this->assertSame([1, 9], Motor::decidir(self::mundo($regras, demanda: [...$demanda, self::enduro('19')]), $ana, 'x')[1]['lugares']);
    }

    /**
     * The tie is decided by how many days each one could help. Davi goes first
     * and the round has room for one, so the others wait. Bia could do the
     * 18th and Enduro on the 19th, and Ana only the 18th: Bia is ahead of her,
     * whatever the draw says.
     */
    public function testTheDefaultCountsInTheTieBreak(): void
    {
        $regras = ['prioridades' => [['nome' => 'Mais eventos', 'formula' => '$eventos > 1']], 'desempates' => [['tipo' => 'encaixe']]];
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $semente) {
            $r = Motor::decidir(self::mundo($regras, 1, [self::linha(1, '18', 5, self::PROJETO), self::enduro('19')]), [1 => self::pessoa('ana', dias: ['18']), 2 => self::pessoa('bia'), 3 => self::pessoa('davi', ['eventos' => 5])], $semente);
            $this->assertSame(['selecionado' => [3], 'lista_de_espera' => [2, 1]], self::grupos($r), $semente);
            $this->assertStringContainsString('dias em que poderia ajudar 2', $r[2]['motivo']);
        }
    }

    /** Ana fits only Enduro, which has room, and the round has none left. So the reason is the limit of the round, and not her rank. */
    public function testTheLimitAndTheDefault(): void
    {
        $juiz = ['cargo' => ['codigo' => 'juiz', 'nome' => 'Juiz', 'ordem' => 3, 'exato' => true]];
        $regras = ['prioridades' => [['nome' => 'Mais eventos', 'formula' => '$eventos > 1']]];
        $r = Motor::decidir(self::mundo($regras, 1, [self::linha(1, '18', 5, self::PROJETO, $juiz), self::enduro('19')]), [1 => self::pessoa('ana'), 2 => self::pessoa('bia', ['cargo' => 'juiz', 'cargo_ordem' => 3, 'eventos' => 5])], 'x');
        $this->assertStringStartsWith('O limite de 1 pessoas foi atingido antes.', $r[1]['motivo']);
    }

    /** One of two places is kept for a newcomer. Ana is one, and the lines only take a Juiz: she gets it through the default. */
    public function testANewcomerInThePlaceKeptForThem(): void
    {
        $juiz = ['cargo' => ['codigo' => 'juiz', 'nome' => 'Juiz', 'ordem' => 3, 'exato' => true]];
        $juizes = array_map(static fn(string $c) => self::pessoa($c, ['cargo' => 'juiz', 'cargo_ordem' => 3]), [1 => 'bia', 2 => 'caio', 3 => 'davi']);
        $r = Motor::decidir(self::mundo(['reserva_novatos' => 50], 2, [self::linha(3, '19', 5, self::FINAL, $juiz), self::enduro('19')]), $juizes + [7 => self::pessoa('ana', ['novato' => 1, 'eventos' => 0])], 'x');
        $this->assertSame([true, [9], 2], [$r[7]['reservado'], $r[7]['lugares'], count(self::grupos($r)['selecionado'])]);
    }

    // ---- missing facts ----

    /**
     * A priority asks about the reports, and nobody typed Ana's result yet.
     * Treating it as "no" would put her behind others without anybody
     * noticing. She goes to "needs a decision", which says what is missing.
     * Bia is in the first priority, so nobody needs to know about her reports.
     */
    public function testAMissingFactNeedsADecision(): void
    {
        $regras = ['prioridades' => [['nome' => 'Comitê', 'formula' => '$comite_nacional'], ['nome' => 'Relatórios em dia', 'formula' => '$relatorios_em_dia']]];
        $r = Motor::decidir(self::mundo($regras), [1 => self::pessoa('ana', ['relatorios_em_dia' => null]), 2 => self::pessoa('bia', ['comite_nacional' => 1, 'relatorios_em_dia' => null])], 'x');
        $this->assertSame(['decidir', 'selecionado'], array_column($r, 'resultado'));
        $this->assertSame('Para a prioridade "Relatórios em dia", falta saber: entregou todos os relatórios no prazo.', $r[1]['motivo']);
    }

    /** A formula that fails for somebody (here, a division by zero) is not a "no" either. */
    public function testAFormulaThatFails(): void
    {
        foreach (['elegibilidade' => ['tipo' => 'formula', 'texto_publico' => 'Um texto.'], 'prioridades' => [], 'desempates' => ['tipo' => 'formula']] as $bloco => $mais) {
            $regras = [$bloco => [$mais + ['nome' => 'Conta', 'formula' => '6 / $eventos > 1']]];
            $r = Motor::decidir(self::mundo($regras), [1 => self::pessoa('ana', ['eventos' => 0]), 2 => self::pessoa('bia')], 'x');
            $this->assertSame(['decidir', 'selecionado'], array_column($r, 'resultado'), $bloco);
            $this->assertStringContainsString('Não deu para calcular', $r[1]['motivo']);
        }
    }

    // ---- the order: priorities, tie-breakers, draw ----

    /** One place. The first priority that fits each person counts: the national committee before the regional one, and both before nobody's. */
    public function testPriorities(): void
    {
        $regras = ['prioridades' => [['nome' => 'Comitê nacional', 'formula' => '$comite_nacional'], ['nome' => 'Comitê regional', 'formula' => '$comite_regional'], ['nome' => 'Quem já veio', 'formula' => '$eventos >= 3']]];
        $r = self::umLugar($regras, [
            1 => self::pessoa('a'), 2 => self::pessoa('b', ['eventos' => 3]), 3 => self::pessoa('c', ['comite_regional' => 1, 'eventos' => 9]), 4 => self::pessoa('d', ['comite_nacional' => 1]),
        ]);
        $this->assertSame(['selecionado' => [4], 'lista_de_espera' => [3, 2, 1]], $r);
    }

    /** A request of a head judge breaks a tie. The rules count one request, so the second, made later, is worth nothing. */
    public function testRequestsOfHeadJudgesAreLimited(): void
    {
        $regras = ['desempates' => [['tipo' => 'pedido_do_chefe', 'limite' => 1], ['tipo' => 'formula', 'nome' => 'Eventos', 'formula' => '$eventos']]];
        $r = self::umLugar($regras, [1 => self::pessoa('a', mais: ['pedido' => 2]), 2 => self::pessoa('b', ['eventos' => 5]), 3 => self::pessoa('c', mais: ['pedido' => 1])]);
        $this->assertSame(['selecionado' => [3], 'lista_de_espera' => [2, 1]], $r);
    }

    /** ...and it never passes in front of a priority. */
    public function testATieBreakerDoesNotBeatAPriority(): void
    {
        $regras = ['prioridades' => [['nome' => 'Comitê', 'formula' => '$comite_nacional']], 'desempates' => [['tipo' => 'pedido_do_chefe', 'limite' => 5]]];
        $this->assertSame(['selecionado' => [2], 'lista_de_espera' => [1]], self::umLugar($regras, [1 => self::pessoa('a', mais: ['pedido' => 1]), 2 => self::pessoa('b', ['comite_nacional' => 1])]));
    }

    public function testLeftOutLastTime(): void
    {
        $r = self::umLugar(['desempates' => [['tipo' => 'ficou_de_fora']]], [1 => self::pessoa('a'), 2 => self::pessoa('b', ['ficou_de_fora' => 1]), 3 => self::pessoa('c')]);
        $this->assertSame([2], $r['selecionado']);
    }

    /**
     * "Fit to the open places": places on the 18th and the 19th, up to 2 people.
     *
     *     Ana   the 18th
     *     Bia   the 18th and the 19th
     *     Caio  the 19th
     *
     * Bia fills two days, so she goes first. Then nothing is left on either
     * day, whoever is next.
     */
    public function testFitToTheOpenPlaces(): void
    {
        $regras = ['desempates' => [['tipo' => 'encaixe']]];
        $demanda = [self::linha(1, '18', 1, self::PROJETO), self::linha(3, '19', 1, self::FINAL)];
        foreach (range(1, 6) as $semente) {
            $r = Motor::decidir(self::mundo($regras, 2, $demanda), [1 => self::pessoa('ana', dias: ['18']), 2 => self::pessoa('bia'), 3 => self::pessoa('caio', dias: ['19'])], "s$semente");
            $this->assertSame([2], self::grupos($r)['selecionado']);
        }
    }

    /**
     * What is open changes with each person. Two places on the 19th, one on the 18th, two people at most:
     *
     *     Ana   the 18th and the 19th   goes first: 2 days
     *     Bia   the 18th, and has the most events
     *     Caio  the 19th
     *
     * Before Ana, Bia and Caio were equal: 1 day each. After her, the 18th is
     * full, and only Caio still helps. Asked once at the start, the answer
     * would leave the 19th with nobody.
     */
    public function testFitIsAskedAgainAfterEachPerson(): void
    {
        $regras = ['desempates' => [['tipo' => 'encaixe'], ['tipo' => 'formula', 'nome' => 'Eventos', 'formula' => '$eventos']]];
        $demanda = [self::linha(1, '18', 1, self::PROJETO), self::linha(3, '19', 2, self::FINAL)];
        $r = Motor::decidir(self::mundo($regras, 2, $demanda), [1 => self::pessoa('ana'), 2 => self::pessoa('bia', ['eventos' => 9], ['18']), 3 => self::pessoa('caio', dias: ['19'])], 'x');
        $this->assertSame(['selecionado' => [1, 3], 'lista_de_espera' => [2]], self::grupos($r));
    }

    /**
     * Everybody is the same, so only the draw decides. The same seed always
     * draws the same person, whatever the order they came in. Other seeds
     * draw others: over 60 of them, each of the four must win at least once.
     */
    public function testEverybodyTied(): void
    {
        $pessoas = [1 => self::pessoa('a'), 2 => self::pessoa('b'), 3 => self::pessoa('c'), 4 => self::pessoa('d')];
        $this->assertSame(self::umLugar([], $pessoas, 'abc'), self::umLugar([], array_reverse($pessoas, true), 'abc'));
        $ganharam = [];
        foreach (range(1, 60) as $semente) {
            $ganharam[] = self::umLugar([], $pessoas, "semente $semente")['selecionado'][0];
        }
        $this->assertEqualsCanonicalizing([1, 2, 3, 4], array_values(array_unique($ganharam)));
    }

    /** Somebody is erased (LGPD) and the run is done again with the others: the order among them does not change. */
    public function testWithoutOnePersonTheOthersKeepTheirOrder(): void
    {
        $pessoas = array_map(static fn(int $i) => self::pessoa("p$i"), array_combine(range(1, 9), range(1, 9)));
        $ordem = static fn(array $g) => [...$g['selecionado'], ...$g['lista_de_espera']];
        $antes = $ordem(self::umLugar([], $pessoas));
        unset($pessoas[$antes[4]]);
        $this->assertSame(array_values(array_diff($antes, [$antes[4]])), $ordem(self::umLugar([], $pessoas)));
    }

    // ---- places for newcomers ----

    /** 4 places on the 18th, limit of 4, 25% for newcomers: one place. */
    private static function comNovatos(array $pessoas): array
    {
        $regras = ['reserva_novatos' => 25, 'prioridades' => [['nome' => 'Quem já veio', 'formula' => '$eventos >= 1']]];
        return Motor::decidir(self::mundo($regras, 4, [self::linha(1, '18', 4, self::PROJETO)]), $pessoas, 'x');
    }

    private static function pessoas(int $antigas, int $novatas): array
    {
        $pessoas = [];
        for ($i = 1; $i <= $antigas + $novatas; $i++) {
            $pessoas[$i] = self::pessoa("p$i", $i <= $antigas ? [] : ['eventos' => 0, 'novato' => 1]);
        }
        return $pessoas;
    }

    /** Six people who came before, and two newcomers. By priority the newcomers would never get in. One does, because of the reserve. */
    public function testOnePlaceIsForANewcomer(): void
    {
        $r = self::comNovatos(self::pessoas(6, 2));
        $entraram = self::grupos($r)['selecionado'];
        $this->assertCount(4, $entraram);
        $novata = array_values(array_filter($entraram, static fn(int $id) => $id > 6));
        $this->assertCount(1, $novata);
        $this->assertTrue($r[$novata[0]]['reservado']);
        $this->assertStringContainsString('vagas reservadas a novatos', $r[$novata[0]]['motivo']);
        $this->assertCount(1, array_filter(array_column($r, 'reservado')));
    }

    /** Nobody is new: the kept place goes to somebody else, and does not stay empty. */
    public function testNoNewcomers(): void
    {
        $this->assertCount(4, self::grupos(self::comNovatos(self::pessoas(6, 0)))['selecionado']);
    }

    /** The only newcomer cannot work on the 18th. The place kept for them is not lost. */
    public function testTheReserveIsNotAllFilled(): void
    {
        $pessoas = self::pessoas(6, 0) + [9 => self::pessoa('nova', ['eventos' => 0, 'novato' => 1], ['19'])];
        $g = self::grupos(self::comNovatos($pessoas));
        $this->assertCount(4, $g['selecionado']);
        $this->assertContains(9, $g['lista_de_espera']);
    }

    /** The reserve is a minimum: with room left, more newcomers get in. 10% of 11 people is 2, not 1. */
    public function testMoreNewcomersThanTheReserve(): void
    {
        $this->assertCount(4, self::grupos(self::comNovatos(self::pessoas(1, 5)))['selecionado']);
        $this->assertSame([2, 1, 0], [Motor::reserva(self::mundo(['reserva_novatos' => 10], 11)), Motor::reserva(self::mundo(['reserva_novatos' => 10], 1)), Motor::reserva(self::mundo([], 11))]);
    }

    /** HR already gave a place to a newcomer. That is the kept place: a second newcomer does not get in through the reserve too. */
    public function testANewcomerChosenByHrIsPartOfTheReserve(): void
    {
        $regras = ['reserva_novatos' => 25, 'prioridades' => [['nome' => 'Quem já veio', 'formula' => '$eventos >= 1']]];
        $r = Motor::decidir(self::mundo($regras, 4, [self::linha(1, '18', 4, self::PROJETO)]), self::pessoas(6, 2), 'x', [7 => self::decisao('selecionar')]);
        $this->assertSame(['selecionado', true, 'lista_de_espera'], [$r[7]['resultado'], $r[7]['reservado'], $r[8]['resultado']]);
    }

    // ---- what people of HR decided ----

    private static function decisao(string $decisao, ?int $regra = null): array
    {
        return ['decisao' => $decisao, 'regra' => $regra, 'motivo' => 'Combinado com a chefia'];
    }

    /**
     * One place. Ana would get it, by priority. HR says that Bia must have a
     * place: she goes first, and Ana now waits, with a reason that is true.
     */
    public function testHrGivesAPlace(): void
    {
        $mundo = self::mundo(['prioridades' => [['nome' => 'Comitê', 'formula' => '$comite_nacional']]], demanda: [self::linha(1, '18', 1, self::PROJETO)]);
        $r = Motor::decidir($mundo, [1 => self::pessoa('ana', ['comite_nacional' => 1]), 2 => self::pessoa('bia')], 'x', [2 => self::decisao('selecionar')]);
        $this->assertSame(['selecionado' => [2], 'lista_de_espera' => [1]], self::grupos($r));
        $this->assertStringStartsWith('Decisão de uma pessoa do RH: Combinado com a chefia. Sem prioridade.', $r[2]['motivo']);
    }

    /** HR may give a place to somebody no line fits: they are selected, and the reason says that they still have nothing to do. */
    public function testHrSelectsSomebodyWithoutALine(): void
    {
        $r = Motor::decidir(self::mundo(), [2 => self::pessoa('bia', dias: null)], 'x', [2 => self::decisao('selecionar')]);
        $this->assertSame(['selecionado', []], [$r[2]['resultado'], $r[2]['lugares']]);
        $this->assertStringContainsString('Sem lugar na demanda ainda', $r[2]['motivo']);
    }

    /**
     * Ana needed a decision: her graduation is a borderline case, and her
     * reports have no result. HR lets her take part. She goes through the
     * same order as the others, without the priority nobody could confirm.
     */
    public function testHrLetsSomebodyTakePart(): void
    {
        $regras = ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 9, 'texto_publico' => 'Um texto.']], 'prioridades' => [['nome' => 'Relatórios em dia', 'formula' => '$relatorios_em_dia']]];
        $pessoas = [1 => self::pessoa('ana', ['relatorios_em_dia' => null]), 2 => self::pessoa('bia', ['anos_formado' => 20, 'relatorios_em_dia' => 1])];
        $this->assertSame('decidir', Motor::decidir(self::mundo($regras), $pessoas, 'x')[1]['resultado']);
        $r = Motor::decidir(self::mundo($regras), $pessoas, 'x', [1 => self::decisao('concorrer')]);
        $this->assertSame([['selecionado', null, 2], ['selecionado', 1, 1]], array_map(static fn(array $p) => [$p['resultado'], $p['faixa'], $p['ordem']], array_values($r)));
    }

    /** HR sends Ana to the waitlist: she goes to its end, and her place is another's. It also works for somebody not approved yet; the other decisions do not. */
    public function testHrSendsToTheWaitlist(): void
    {
        $um = self::mundo(demanda: [self::linha(1, '18', 1, self::PROJETO)]);
        $r = Motor::decidir($um, [1 => self::pessoa('ana'), 2 => self::pessoa('bia'), 3 => self::pessoa('caio')], 'x', [1 => self::decisao('espera')]);
        $this->assertSame(['lista_de_espera', 2], [$r[1]['resultado'], $r[1]['ordem']]);
        foreach (['espera' => 'lista_de_espera', 'selecionar' => 'decidir', 'concorrer' => 'decidir'] as $decisao => $resultado) {
            $r = Motor::decidir($um, [1 => self::pessoa('ana', mais: ['cadastro' => 'em_analise'])], 'x', [1 => self::decisao($decisao)]);
            $this->assertSame($resultado, $r[1]['resultado'], $decisao);
        }
    }

    /** "Not eligible" by hand points at one of the rules, and the person reads that rule's text. */
    public function testHrSaysNotEligible(): void
    {
        $regras = ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 9, 'texto_publico' => 'Precisa de 9 anos de formatura.']]];
        $r = Motor::decidir(self::mundo($regras), [1 => self::pessoa('ana')], 'x', [1 => self::decisao('nao_elegivel', 1)]);
        $this->assertSame(['nao_elegivel', 'Precisa de 9 anos de formatura.'], [$r[1]['resultado'], $r[1]['explicacao']]);
    }

    // ---- everything together ----

    /**
     * An event of the real size, all invented: 300 people for a limit of 160,
     * four days, 24 lines a day... with every kind of rule at once. The numbers
     * are drawn with a fixed seed, so the test is always about the same event.
     *
     * We do not check who got in one by one. We check what must hold whoever
     * got in:
     *   - the same again gives exactly the same;
     *   - no line has more people than it needs, and nobody has two on one day;
     *   - everybody on a line can do it, on that day, and no team keeps them out of it;
     *   - at least 16 newcomers (10% of 160);
     *   - nobody with a better priority waits while they could still fill an open place;
     *   - everybody has a reason in words.
     */
    public function testAnEventOfRealSize(): void
    {
        [$mundo, $pessoas] = self::eventoGrande();
        $antes = microtime(true);
        $r = Motor::decidir($mundo, $pessoas, 'semente');
        $this->assertLessThan(10, microtime(true) - $antes, 'seconds: somebody is waiting for the page');
        $this->assertSame($r, Motor::decidir($mundo, $pessoas, 'semente'));

        $grupos = self::grupos($r);
        $this->assertSame(300, array_sum(array_map('count', $grupos)));
        $this->assertLessThanOrEqual(160, count($grupos['selecionado']));
        $this->assertGreaterThan(140, count($grupos['selecionado']));
        $this->assertGreaterThan(0, count($grupos['decidir']));
        $this->assertGreaterThanOrEqual(16, count(array_filter($grupos['selecionado'], static fn(int $id) => $pessoas[$id]['fatos']['novato'] === 1)));
        $this->assertSame(range(1, count($grupos['lista_de_espera'])), array_map(static fn(int $id) => $r[$id]['ordem'], $grupos['lista_de_espera']));

        $linhas = array_column($mundo['demanda'], null, 'demanda_id');
        $ocupadas = array_fill_keys(array_keys($linhas), 0);
        foreach ($r as $id => $p) {
            $this->assertNotSame('', $p['motivo']);
            $this->assertSame($p['resultado'] === 'selecionado', $p['motivo_codigo'] === null);
            $dias = array_map(static fn(int $l) => $linhas[$l]['dia'], $p['lugares']);
            $this->assertSame(array_unique($dias), $dias);
            foreach ($p['lugares'] as $l) {
                $ocupadas[$l]++;
                $this->assertTrue(Motor::aceita($linhas[$l], $pessoas[$id]));
                $this->assertFalse(Motor::vedada($linhas[$l], $pessoas[$id]), 'also when they were moved');
                $this->assertFalse($pessoas[$id]['comite'] && ($linhas[$l]['cargo']['exato'] ?? false), 'Comitê on a place for exactly one rank');
                $this->assertFalse(!$pessoas[$id]['comite'] && $linhas[$l]['comite'], 'somebody else on a place for Comitê');
                $this->assertContains("{$linhas[$l]['dia']} 00:00:00", array_column($pessoas[$id]['periodos'], 0));
            }
        }
        foreach ($linhas as $l => $linha) {
            $this->assertLessThanOrEqual($linha['quantidade'], $ocupadas[$l]);
        }
        if (count($grupos['selecionado']) < 160) {
            foreach ($grupos['lista_de_espera'] as $id) { // There was room for more people, so nobody waiting fits any place that is still open.
                foreach ($linhas as $l => $linha) {
                    $podia = Motor::aceita($linha, $pessoas[$id]) && !Motor::vedada($linha, $pessoas[$id]) && in_array("{$linha['dia']} 00:00:00", array_column($pessoas[$id]['periodos'], 0), true);
                    $this->assertFalse($podia && $ocupadas[$l] < $linha['quantidade'], "person $id, line $l");
                }
            }
        }
        $piorQueEntrou = max(array_map(static fn(int $id) => $r[$id]['reservado'] ? 0 : $r[$id]['faixa'] ?? 9, $grupos['selecionado']));
        $this->assertGreaterThan(1, $piorQueEntrou);
    }

    /** @return array{0: array, 1: array} the world and its 300 people */
    private static function eventoGrande(): array
    {
        $dado = new \Random\Randomizer(new \Random\Engine\Mt19937(2099));
        $sorte = static fn(int $porCento) => (int) ($dado->getInt(1, 100) <= $porCento);
        $cargos = [['comissario', 1], ['assessor', 2], ['juiz', 3]];
        $demanda = [];
        foreach (['18', '19', '20', '21'] as $dia) {
            for ($i = 0; $i < 24; $i++) {
                [$codigo, $ordem] = $cargos[$dado->getInt(0, 2)];
                $demanda[] = self::linha(count($demanda) + 1, $dia, $dado->getInt(3, 7), 101 + $i, [
                    'cargo' => $sorte(60) ? ['codigo' => $codigo, 'nome' => $codigo, 'ordem' => $ordem, 'exato' => (bool) $sorte(15)] : null,
                    'credencial' => $sorte(5) ? ['codigo' => 'local', 'nome' => 'Equipe local'] : null, 'comite' => false,
                ]);
                if ($i % 12 === 11) { // Two lines a day are for Comitê.
                    $demanda[array_key_last($demanda)] = ['comite' => true, 'cargo' => null] + end($demanda);
                }
            }
        }
        $pessoas = [];
        for ($i = 1; $i <= 300; $i++) {
            [$codigo, $ordem] = $cargos[$dado->getInt(0, 2)];
            $novato = $sorte(25);
            $dias = array_values(array_filter(['18', '19', '20', '21'], static fn(string $d) => $sorte(in_array($d, ['18', '19'], true) ? 50 : 85) === 1));
            $pessoas[$i] = self::pessoa("pessoa-$i", [
                'cargo' => $codigo, 'cargo_ordem' => $ordem, 'novato' => $novato, 'eventos' => $novato ? 0 : $dado->getInt(1, 8), 'comite_nacional' => $sorte(5), 'comite_regional' => $sorte(8), 'credencial_local' => $sorte(10),
                'relatorios_em_dia' => $sorte(3) ? null : $sorte(40), 'dias_escassos' => count(array_intersect($dias, ['18', '19'])), 'ficou_de_fora' => $sorte(20), 'situacao' => $sorte(2) ? 'suspenso' : 'regular',
            ], $dias, [
                'comite' => $i % 12 === 0, 'cadastro' => $sorte(4) ? 'em_analise' : 'aprovado', 'cpf_em_conflito' => (bool) $sorte(1), 'pedido' => $i <= 8 ? $i : 0,
                'preferencia' => [$dado->getInt(101, 124) => 1, $dado->getInt(101, 124) => 2], 'experiencia' => $novato ? [] : [$dado->getInt(101, 124) => $dado->getInt(1, 5)],
                ...($i % 10 === 0 ? self::relacao('restrito', range(101, 112)) : []),
            ]);
        }
        $mundo = self::mundo([
            'elegibilidade' => [['tipo' => 'formula', 'nome' => 'Situação', 'formula' => '$situacao != "suspenso"', 'texto_publico' => 'Quem está suspenso não participa.']],
            'reserva_novatos' => 10,
            'prioridades' => [
                ['nome' => 'Comitê nacional', 'formula' => '$comite_nacional'], ['nome' => 'Comitê regional', 'formula' => '$comite_regional'], ['nome' => 'Equipe local', 'formula' => '$credencial_local'],
                ['nome' => 'Relatórios em dia', 'formula' => '$relatorios_em_dia'], ['nome' => 'Quem já veio', 'formula' => '$eventos >= 2'], ['nome' => 'Dias escassos', 'formula' => '$dias_escassos >= 1'],
            ],
            'desempates' => [['tipo' => 'encaixe'], ['tipo' => 'pedido_do_chefe', 'limite' => 5], ['tipo' => 'ficou_de_fora'], ['tipo' => 'formula', 'nome' => 'Mais eventos', 'formula' => '$eventos']],
        ], 160, $demanda);
        $mundo['rodada']['fim'] = '2099-03-21';
        return [$mundo, $pessoas];
    }
}
