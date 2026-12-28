<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Demand planned separately for each rank, and for Comitê (BAJAAPP-119).
 *
 * WHY
 *
 * HR plans like this: "Final, on Friday, needs 1 Comitê, 2 Juízes and 3
 * Comissários". Each number is one LINE of the demand. Comitê is not a rank,
 * it is a seat in a committee, and the same person also has a rank. If
 * somebody of the committee took a place for a Juiz, HR would be one Juiz
 * short without noticing. So whoever is Comitê at the event counts as Comitê.
 *
 *     the line asks for        who may be put on it
 *     Comitê                   whoever is Comitê at this event
 *     Juiz, exactly            who is a Juiz, and not Comitê
 *     Assessor or above        Assessor or Juiz, Comitê or not
 *     nothing                  anybody
 *
 * THE PEOPLE, all signed up for the competition of 18 to 21 March 2099:
 *
 *     Ana     Juiz, with a seat in the national committee
 *     Bia     Juiz
 *     Caio    Comissário, with a seat in the national committee
 *     Duda    Comissário
 */
#[Group('voluntarios')]
final class DemandaComiteTest extends SelecaoDbTestCase
{
    /** @return array<string, int> first name => their sign-up */
    private function quatro(): array
    {
        $ids = [];
        foreach (['ana' => 'juiz', 'bia' => 'juiz', 'caio' => 'comissario', 'duda' => 'comissario'] as $nome => $cargo) {
            $ids[$nome] = $this->aprovada(ucfirst($nome) . ' Teste', cargo: $cargo);
        }
        $c = $this->s->cadastros;
        foreach (['ana', 'caio'] as $nome) {
            $this->s->ficha->darAssento($this->pessoaDe($ids[$nome]), $c->idDoCodigo('comite', 'ZZEXEMPLO', 'nacional'), $c->idDoCodigo('comite_funcao', null, 'membro'), '2099-01-01', null, null);
        }
        return $ids;
    }

    /** One line of each kind, all on Projeto, each on a day of its own. @return array<string, int> demanda_id */
    private function umaDeCada(): array
    {
        return [
            'comite' => $this->linha('projeto', self::QUA, 4, ['comite' => true]),
            'juiz' => $this->linha('projeto', self::QUI, 4, ['cargo_id' => $this->cargo('juiz')]),
            'assessor ou acima' => $this->linha('projeto', self::SEX, 4, ['cargo_id' => $this->cargo('assessor'), 'cargo_exato' => false]),
            'qualquer' => $this->linha('projeto', self::SAB, 4),
        ];
    }

    /** What the page sends, and what it reads back. A line for a rank is for exactly that rank, unless the page says otherwise. */
    public function testWhatALineAsksFor(): void
    {
        $this->preparar();
        $l = $this->umaDeCada();
        $lidas = array_column($this->s->demandas->listar($this->rodada, $this->rh), null, 'demanda_id');
        $pede = static fn(array $linha) => [$linha['comite'], $linha['cargo']['codigo'] ?? null, $linha['cargo']['exato'] ?? null];
        $this->assertSame([true, null, null], $pede($lidas[$l['comite']]));
        $this->assertSame([false, 'juiz', true], $pede($lidas[$l['juiz']]), 'exactly, because nobody said "or above"');
        $this->assertSame([false, 'assessor', false], $pede($lidas[$l['assessor ou acima']]));
        $this->assertSame([false, null, null], $pede($lidas[$l['qualquer']]));

        $opcoes = $this->s->demandas->opcoes($this->rodada, $this->rh);
        $this->assertSame(['codigo' => 'comite', 'nome' => 'Comitê'], $opcoes['comite']);
        $this->assertNotContains('comite', array_column($opcoes['cargos'], 'codigo'), 'it is not a rank');
    }

    /** Comitê and a rank in one line would mean nothing. The service refuses it, and so does MySQL, whoever writes there. */
    public function testComiteAndARankAreNeverTogether(): void
    {
        $this->preparar();
        $juiz = $this->cargo('juiz');
        $recusa = $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->linha('projeto', self::QUA, 1, ['comite' => true, 'cargo_id' => $juiz]));
        $this->assertStringContainsString('Comitê ou um cargo', $recusa->getMessage());
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->linha('projeto', self::QUA, 1, ['comite' => 'sim']), 'only true or false');
        $this->assertSame(0, $this->quantas('voluntario_demanda'));

        $linha = $this->linha('projeto', self::QUA, 1, ['comite' => true]);
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('voluntario_demanda_check_2');
        $this->con->exec("UPDATE voluntario_demanda SET cargo_id = $juiz WHERE demanda_id = $linha");
    }

    /** The history of a line says "Comitê" too. A change written before a line could ask for it reads as "no". */
    public function testTheHistoryOfALine(): void
    {
        $this->preparar();
        $linha = $this->linha('projeto', self::QUA, 1, ['cargo_id' => $this->cargo('juiz')]);
        $this->banco->executar("UPDATE voluntario_demanda_mudanca SET depois = JSON_REMOVE(depois, '$.comite') WHERE demanda_id = ?", [$linha]);
        $this->s->demandas->salvar($this->rodada, $linha, ['atividades' => [$this->local('projeto')], 'dia' => self::QUA, 'quantidade' => 1, 'comite' => true], $this->rh);

        [$ultima, $primeira] = $this->s->demandas->mudancas($linha, $this->rh);
        $this->assertSame([false, 'Juiz', true], [$ultima['antes']['comite'], $ultima['antes']['cargo'], $ultima['antes']['cargo_exato']]);
        $this->assertSame([true, null], [$ultima['depois']['comite'], $ultima['depois']['cargo']]);
        $this->assertSame([null, false], [$primeira['antes'], $primeira['depois']['comite']]);
    }

    /**
     * Everybody is on the waitlist, and one line of each kind opens. The table
     * at the top of this file, one row at a time. Calling somebody to a place
     * that is not for them is refused.
     */
    public function testWhoFitsEachLine(): void
    {
        $quem = $this->quatro();
        $this->preparar();
        // The only line so far is for an Assessor Técnico. Eva is the only one, and gets it. The four others wait.
        $this->aprovada('Eva Teste');
        $this->linha('final', self::QUA, 1, ['cargo_id' => $this->cargo('assessor')]);
        $this->selecionarEPublicar();
        $l = $this->umaDeCada();
        $cabem = function (int $linha) use ($quem): array {
            $nomes = array_map(static fn(array $i) => array_search($i['candidatura_id'], $quem, true), $this->s->candidatos->quemCabe($linha, $this->rh)->itens);
            sort($nomes);
            return $nomes;
        };
        $this->assertSame(['ana', 'caio'], $cabem($l['comite']));
        $this->assertSame(['bia'], $cabem($l['juiz']));
        $this->assertSame(['ana', 'bia'], $cabem($l['assessor ou acima']));
        $this->assertSame(['ana', 'bia', 'caio', 'duda'], $cabem($l['qualquer']));

        $recusa = $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->candidatos->chamar($quem['ana'], [$l['juiz']], 'Faltou gente', $this->rh));
        $this->assertStringContainsString('Comitê, cargo ou credencial', $recusa->getMessage());
        $this->s->candidatos->chamar($quem['ana'], [$l['comite']], 'Faltou gente', $this->rh);
        $this->assertSame([$l['comite']], $this->lugares($quem['ana']));
    }

    /** The same at the event of a regional program. A seat in the national committee does not count there (Papel), so Ana is a Juiz like Bia. */
    public function testAtARegionalEventTheNationalCommitteeDoesNotCount(): void
    {
        $quem = $this->quatro();
        $this->con->exec("INSERT INTO programa (programa_id, nome, parent_id) VALUES ('ZZSUB', 'Regional de teste', 'ZZEXEMPLO')");
        $this->con->exec("UPDATE evento SET programa_id = 'ZZSUB' WHERE evento_id = '96ZX'");
        $this->preparar();
        $l = $this->umaDeCada();
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->aprovarSelecao($selecao, $this->rh);
        $this->assertSame([[$l['juiz'], $l['assessor ou acima'], $l['qualquer']], [$l['juiz'], $l['assessor ou acima'], $l['qualquer']]], [$this->lugares($quem['ana']), $this->lugares($quem['bia'])]);
    }

    /**
     * The selection itself. On Friday, Final needs one Comitê and one Juiz.
     * Ana, Bia and Caio get in on the right lines. Duda waits, and reads why.
     * So does Caio when the line for Comitê is closed: his rank has a line,
     * but not for somebody of the committee.
     */
    public function testTheSelectionAndItsReasons(): void
    {
        $quem = $this->quatro();
        $this->preparar();
        $comite = $this->linha('final', self::SEX, 2, ['comite' => true]);
        $juiz = $this->linha('final', self::SEX, 1, ['cargo_id' => $this->cargo('juiz')]);
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->aprovarSelecao($selecao, $this->rh);
        $this->assertSame([[$comite], [$juiz], [$comite], []], array_map(fn(int $id) => $this->lugares($id), array_values($quem)));
        $this->assertStringContainsString('As linhas da demanda pedem só Comitê ou Juiz, e a pessoa é Comissário.', $this->motivo($selecao, $quem['duda']));

        $this->s->demandas->fechar($comite, $this->rh);
        $this->linha('final', self::SEX, 1, ['cargo_id' => $this->cargo('comissario')]);
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->assertStringContainsString('e a pessoa é Comitê neste evento, o que conta à parte do cargo.', $this->motivo($selecao, $quem['caio']));
    }

    /** Bia, a Juiz, joins the committee after the first run. In the next one she counts as Comitê: the place for a Juiz is not for her, until HR asks for Comitê there. */
    public function testASeatGivenBetweenTwoRuns(): void
    {
        $bia = $this->aprovada('Bia Teste', cargo: 'juiz');
        $this->preparar();
        $juiz = $this->linha('final', self::SEX, 1, ['cargo_id' => $this->cargo('juiz')]);
        $antes = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->assertSame('selecionado', $this->resultados($antes)[$bia]);
        $c = $this->s->cadastros;
        $this->s->ficha->darAssento($this->pessoaDe($bia), $c->idDoCodigo('comite', 'ZZEXEMPLO', 'nacional'), $c->idDoCodigo('comite_funcao', null, 'membro'), '2099-01-01', null, null);
        $depois = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->assertSame('lista_de_espera', $this->resultados($depois)[$bia]);
        $this->assertSame('selecionado', $this->resultados($antes)[$bia], 'the older run stays as it was');
        $this->s->demandas->salvar($this->rodada, $juiz, ['atividades' => [$this->local('final')], 'dia' => self::SEX, 'quantidade' => 1, 'comite' => true], $this->rh);
        $this->assertSame('selecionado', $this->resultados($this->s->selecoes->rodar($this->rodada, $this->rh, 'semente'))[$bia]);
    }

    /** Ana was told that she has this place as Comitê. The line cannot become one for a Juiz, or for anybody, under her. */
    public function testALineWithPeopleOnItKeepsWhatItAsksFor(): void
    {
        $this->quatro();
        $this->preparar();
        $linha = $this->linha('projeto', self::QUA, 2, ['comite' => true]);
        $this->selecionarEPublicar();
        $agora = ['atividades' => [$this->local('projeto')], 'dia' => self::QUA, 'quantidade' => 2];
        $this->recusa(Recusado::EM_USO, fn() => $this->s->demandas->salvar($this->rodada, $linha, $agora, $this->rh), 'without "comite" it would be for anybody');
        $this->s->demandas->salvar($this->rodada, $linha, ['comite' => true, 'quantidade' => 3] + $agora, $this->rh);
        $this->assertSame(3, $this->s->demandas->listar($this->rodada, $this->rh)[0]['quantidade']);
    }

    /**
     * The demand of one EVENT, which has two rounds people go to: the
     * competition (18 to 21 March) and the comissários' (20 and 21 March).
     *
     *     competition    Projeto            18    1 Comitê
     *                    Projeto + Final    18    2 Juiz                  one job, two activities
     *                    Projeto            19    3 Assessor or above
     *                    Projeto            19    9 (closed: no longer needed)
     *     comissários    Final              20    4 Comissário
     *                    Final              20    5 of any kind
     *     reports        Projeto             -    7 (nobody goes anywhere)
     *
     * @return int the round of the comissários
     */
    private function eventoComDuasRodadas(): int
    {
        $this->preparar();
        $this->linha('projeto', self::QUA, 1, ['comite' => true]);
        $this->linha(['projeto', 'final'], self::QUA, 2, ['cargo_id' => $this->cargo('juiz')]);
        $this->linha('projeto', self::QUI, 3, ['cargo_id' => $this->cargo('assessor'), 'cargo_exato' => false]);
        $this->s->demandas->fechar($this->linha('projeto', self::QUI, 9), $this->rh);

        $r = $this->s->rodadas;
        $comissarios = $r->salvarRodada($this->campanha, 'comissarios', ['nome' => 'Comissários', 'conclusao' => 'presenca', 'inicio' => self::SEX, 'fim' => self::SAB], null);
        $relatorios = $r->salvarRodada($this->campanha, 'relatorios', ['nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => '2099-01-01', 'fim' => '2099-02-01'], null);
        $final = $r->salvarAtividade($comissarios, $this->catalogo('final'), [], null);
        $projeto = $r->salvarAtividade($relatorios, $this->catalogo('projeto'), [], null);
        $r->gravarEvento($comissarios, '96ZX');
        $r->gravarEvento($relatorios, '96ZX');
        $horas = ['inicio' => '08:00', 'fim' => '18:00'];
        $this->s->demandas->salvar($comissarios, null, ['atividades' => [$final], 'dia' => self::SEX, 'quantidade' => 4, 'cargo_id' => $this->cargo('comissario')] + $horas, $this->rh);
        $this->s->demandas->salvar($comissarios, null, ['atividades' => [$final], 'dia' => self::SEX, 'quantidade' => 5] + $horas, $this->rh);
        $this->s->demandas->salvar($relatorios, null, ['atividades' => [$projeto], 'quantidade' => 7], $this->rh);
        return $comissarios;
    }

    private static function n(int $precisa, int $ocupadas = 0, int $ouAcima = 0): array
    {
        return ['precisa' => $precisa, 'ocupadas' => $ocupadas, 'ou_acima' => $ouAcima];
    }

    /** What an event needs, from both rounds. The job of two activities is in both, and counts once in the event's own numbers. */
    public function testWhatOneEventNeeds(): void
    {
        $this->eventoComDuasRodadas();
        [$juiz, $assessor, $comissario] = array_map(fn(string $c) => "cargo-{$this->cargo($c)}", ['juiz', 'assessor', 'comissario']);
        $e = $this->s->demandas->doEvento('96ZX', $this->rh);

        $this->assertSame(['96ZX', 'Teste', true, ['Competição', 'Comissários'], [false, false]], [$e['evento_id'], $e['nome'], $e['tudo'], array_column($e['rodadas'], 'nome'), array_column($e['rodadas'], 'publicada')]);
        $this->assertSame([
            ['chave' => 'comite', 'codigo' => 'comite', 'nome' => 'Comitê'], ['chave' => $juiz, 'codigo' => 'juiz', 'nome' => 'Juiz'], ['chave' => $assessor, 'codigo' => 'assessor', 'nome' => 'Assessor Técnico'],
            ['chave' => $comissario, 'codigo' => 'comissario', 'nome' => 'Comissário'], ['chave' => 'qualquer', 'codigo' => null, 'nome' => null],
        ], $e['papeis']);

        [$projeto, $final] = $e['atividades']; // Only these two: Segurança has no line.
        $this->assertCount(2, $e['atividades']);
        $this->assertSame([[$this->catalogo('projeto'), 'Projeto'], [$this->catalogo('final'), 'Final']], array_map(static fn(array $a) => [$a['atividade_catalogo_id'], $a['nome']], $e['atividades']));
        $this->assertEquals([self::QUA => ['comite' => self::n(1), $juiz => self::n(2)], self::QUI => [$assessor => self::n(3, 0, 3)], self::SEX => [], self::SAB => []], $projeto['dias']);
        $this->assertEquals([self::QUA => [$juiz => self::n(2)], self::QUI => [], self::SEX => [$comissario => self::n(4), 'qualquer' => self::n(5)], self::SAB => []], $final['dias']);
        $this->assertEquals(['comite' => self::n(1), $juiz => self::n(2), $assessor => self::n(3, 0, 3)], $projeto['total']);

        $this->assertEquals([self::QUA => ['comite' => self::n(1), $juiz => self::n(2)], self::QUI => [$assessor => self::n(3, 0, 3)], self::SEX => [$comissario => self::n(4), 'qualquer' => self::n(5)], self::SAB => []], $e['dias']);
        $this->assertSame([self::QUA, self::QUI, self::SEX, self::SAB], array_keys($e['dias']), 'in order, each day once, also with no line');
        $this->assertEquals(['comite' => self::n(1), $juiz => self::n(2), $assessor => self::n(3, 0, 3), $comissario => self::n(4), 'qualquer' => self::n(5)], $e['total'], 'the 2 of Projeto + Final count once');
    }

    /** People take places. A place counts under what its line asks for, whoever is on it. The one for Comitê goes to Ana or Caio, by the draw, and is Comitê's either way, although Ana is a Juiz too. */
    public function testThePlacesThatAreFilled(): void
    {
        $this->quatro();
        $this->eventoComDuasRodadas();
        $this->selecionarEPublicar();
        $e = $this->s->demandas->doEvento('96ZX', $this->rh);
        $juiz = "cargo-{$this->cargo('juiz')}";
        $this->assertSame([true, false], array_column($e['rodadas'], 'publicada'));
        // On the 19th, "Assessor or above": Ana and Bia, who are Juiz.
        $this->assertSame([1, 1, 2], [$e['total']['comite']['ocupadas'], $e['total'][$juiz]['ocupadas'], $e['total']["cargo-{$this->cargo('assessor')}"]['ocupadas']]);
        $this->assertSame(1, $e['atividades'][1]['dias'][self::QUA][$juiz]['ocupadas']);
    }

    /** The columns come from the ranks on file. A new one appears by itself, and one that is no longer used only while a line asks for it. */
    public function testTheColumnsComeFromTheRanksOnFile(): void
    {
        $this->eventoComDuasRodadas();
        $colunas = fn() => array_column($this->s->demandas->doEvento('96ZX', $this->rh)['papeis'], 'codigo');
        $this->s->cadastros->salvar('cargo', 'ZZEXEMPLO', 'mestre', ['nome' => 'Mestre', 'ordem' => 99], null);
        $this->assertSame(['comite', 'mestre', 'juiz', 'assessor', 'comissario', null], $colunas());
        $this->con->exec("UPDATE cargo SET ativo = 0 WHERE programa_id = 'ZZEXEMPLO' AND codigo IN ('mestre', 'juiz')");
        $this->assertSame(['comite', 'juiz', 'assessor', 'comissario', null], $colunas());
    }

    /**
     * Leo leads Final in the competition. He sees the job shared with
     * Projeto, under Final only, because the numbers of Projeto would be
     * incomplete. The other round is not his. Others see nothing, and cannot
     * tell an event with no rounds from one that is not theirs.
     */
    public function testWhoSeesTheDemandOfAnEvent(): void
    {
        $comissarios = $this->eventoComDuasRodadas();
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('final')));
        $juiz = "cargo-{$this->cargo('juiz')}";
        $e = $this->s->demandas->doEvento('96ZX', $leo);
        $this->assertSame([false, [$this->rodada], ['Final']], [$e['tudo'], array_column($e['rodadas'], 'rodada_id'), array_column($e['atividades'], 'nome')]);
        $this->assertSame([[$juiz => self::n(2)], [$juiz => self::n(2)]], [$e['total'], $e['atividades'][0]['total']]);
        $this->assertNotSame($this->rodada, $comissarios);

        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $naoExiste = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->demandas->doEvento('96ZZ', $this->rh))->getMessage();
        $this->assertSame($naoExiste, $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->demandas->doEvento('96ZX', $outro))->getMessage());
    }
}
