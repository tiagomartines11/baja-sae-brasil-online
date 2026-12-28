<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR decides who does what, on which day (BAJAAPP-119).
 *
 * WHAT HR MAY DO
 *
 *     always refused      the line is full; the person has a line that day; HR
 *                         keeps them away from that activity because of a team
 *     refused until HR    outside the days they gave, hours that overlap, without
 *     says why            the rank or credential, answer about teams not read yet
 *     fine                everything else
 *
 * Nobody is told anything here. That is EnviosAlocacaoTest.
 */
#[Group('voluntarios')]
final class AlocacoesTest extends AlocacaoDbTestCase
{
    /** The selection may still change everything until its result is out, so there is no board before that. */
    public function testNothingBeforeTheResult(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar(1);
        $linha = $this->linha('projeto', self::QUA);
        foreach ([
            fn() => $this->s->alocacoes->quadro($this->rodada, $this->rh), fn() => $this->s->alocacoes->pessoas($this->rodada, [], $this->rh), fn() => $this->s->alocacoes->quemPode($linha, $this->rh),
            fn() => $this->s->alocacoes->colocar($ana, Lugar::linha($linha), new Mudanca($this->rh)), fn() => $this->s->alocacoes->sugerir($this->rodada, $this->rh), fn() => $this->s->alocacoes->aceitar($this->rodada, [], $this->rh),
        ] as $tentar) {
            $this->recusa(Recusado::ESTADO, $tentar);
        }
        // What the selection gave is where HR starts from.
        $this->selecionarEPublicar();
        $this->assertSame([$ana], array_column($this->s->alocacoes->quadro($this->rodada, $this->gerente)['linhas'][0]['pessoas'], 'candidatura_id'));
    }

    /**
     * The board, with Ana on Projeto on Wednesday:
     *
     *     Wed   Projeto              needs 2, has Ana    1 missing
     *     Thu   Final, then Projeto  needs 1, nobody     1 missing in each
     *     Thu   Suspensão            closed              not on the board
     */
    public function testTheBoard(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $quarta = $this->linha('projeto', self::QUA, 2);
        $quinta = $this->linha(['final', 'projeto'], self::QUI);
        $this->s->demandas->fechar($this->linha('projeto-suspensao', self::QUI), $this->rh);
        $this->por($ana, $quarta);

        $quadro = $this->s->alocacoes->quadro($this->rodada, $this->gerente);
        $this->assertSame([[$quarta, 1, ['Ana Teste']], [$quinta, 1, []]], array_map(static fn(array $l) => [$l['demanda_id'], $l['faltam'], array_column($l['pessoas'], 'nome')], $quadro['linhas']));
        $this->assertSame(['2099-03-18 08:00:00', ['Final', 'Projeto']], [$quadro['linhas'][0]['inicio'], array_column($quadro['linhas'][1]['atividades'], 'nome')]);
        $this->assertSame([[self::QUA, 'Projeto', 1], [self::QUI, 'Final', 1], [self::QUI, 'Projeto', 1]], array_map(static fn(array $f) => [$f['dia'], $f['atividade'], $f['faltam']], $quadro['faltam']));
        $this->assertSame([2, 1], [$quadro['pessoas'], $quadro['sem_lugar']]);
        $this->assertSame([[], false], [$quadro['linhas'][0]['pessoas'][0]['avisos'], $quadro['linhas'][0]['pessoas'][0]['impede']]);

        // A day that is over needs nobody any more.
        $this->clock->moveTo(self::QUA . ' 18:00:00');
        $this->assertSame([self::QUI, self::QUI], array_column($this->s->alocacoes->quadro($this->rodada, $this->rh)['faltam'], 'dia'));
        $this->assertSame([$bia], array_column($this->s->alocacoes->pessoas($this->rodada, ['sem_lugar' => true], $this->rh)->itens, 'candidatura_id'));
    }

    /** What no reason can get around. Every refusal leaves things as they were. */
    public function testWhatIsAlwaysRefused(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $naoFoi = $this->aprovada('Caio Teste');
        [$projeto, $final, $fechada] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUA), $this->linha('final', self::QUI)];
        $this->s->demandas->fechar($fechada, $this->rh);
        $this->por($ana, $projeto);
        $colocar = fn(int $quem, int $linha) => fn() => $this->s->alocacoes->colocar($quem, Lugar::linha($linha), new Mudanca($this->rh, 'porque sim', mesmoAssim: true));
        $this->recusa(Recusado::EM_USO, $colocar($bia, $projeto), 'full');
        $this->recusa(Recusado::EM_USO, $colocar($bia, $fechada), 'closed');
        $this->recusa(Recusado::ESTADO, $colocar($ana, $final), 'already somewhere that day');
        $this->recusa(Recusado::ESTADO, $colocar($naoFoi, $final), 'no place in the event');
        $this->recusa(Recusado::NAO_EXISTE, $colocar($bia, 999999999));
        $this->assertSame([[$projeto], [], []], array_map($this->lugares(...), [$ana, $bia, $naoFoi]));
    }

    /**
     * Ana can only come on Wednesday, and is no judge. HR is told what is not
     * right, says yes, and has to say why. Both are written down together.
     */
    public function testWhatNeedsAReason(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => [self::QUA]]);
        $linha = $this->linha('final', self::QUI, 1, ['cargo_id' => $this->cargo('juiz')]);
        $recusa = $this->recusa(Recusado::CONFIRMAR, fn() => $this->s->alocacoes->colocar($ana, Lugar::linha($linha), new Mudanca($this->rh, 'Ela pode ir')));
        $this->assertStringContainsString('Fora dos dias ou horários que a pessoa informou. Não tem o cargo que o lugar pede.', $recusa->getMessage());
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->colocar($ana, Lugar::linha($linha), new Mudanca($this->rh, ' ', mesmoAssim: true)));
        $this->assertSame([], $this->lugares($ana));

        $this->s->alocacoes->colocar($ana, Lugar::linha($linha), new Mudanca($this->rh, 'Ela pode ir', mesmoAssim: true));
        $this->assertSame('Ela pode ir [Confirmado: Fora dos dias ou horários que a pessoa informou. Não tem o cargo que o lugar pede.]', $this->s->alocacoes->mudancas($ana, $this->gerente)[0]['motivo']);
        // The board goes on saying so.
        $this->assertCount(2, $this->s->alocacoes->quadro($this->rodada, $this->rh)['linhas'][0]['pessoas'][0]['avisos']);
    }

    /** The other things HR is asked about, one at a time. Friday's work ends at 02:00 on Saturday. */
    public function testEachWarning(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $pergunta = fn(int $quem, int $linha) => $this->recusa(Recusado::CONFIRMAR, fn() => $this->s->alocacoes->colocar($quem, Lugar::linha($linha), new Mudanca($this->rh)))->getMessage();
        $this->por($ana, $this->linha('final', self::SEX, 1, ['inicio' => '20:00', 'fim' => '02:00']));
        $this->assertStringContainsString('O horário se sobrepõe ao do dia 20/03.', $pergunta($ana, $this->linha('projeto', self::SAB, 1, ['inicio' => '01:00', 'fim' => '05:00'])));
        $this->por($ana, $this->linha('projeto', self::SAB, 1, ['inicio' => '02:00', 'fim' => '05:00'])); // One begins as the other ends.

        $credencial = $this->s->cadastros->idDoCodigo('tipo_credencial', 'ZZEXEMPLO', 'local');
        $this->assertStringContainsString('Não tem a credencial que o lugar pede.', $pergunta($bia, $this->linha('final', self::QUA, 1, ['tipo_credencial_id' => $credencial])));
        $this->responderEquipes($bia, 'Meu primo é da Equipe Inventada');
        $this->assertStringContainsString('Falta avaliar o que a pessoa respondeu sobre vínculo com equipes.', $pergunta($bia, $this->linha('final', self::QUA)));
    }

    /**
     * Ana's team is judged in Projeto, so HR keeps her away from it, and from
     * Suspensão below it. No reason changes that. If the decision comes when
     * she is already there, the board shows that she has to be moved.
     */
    public function testAnActivityTheyAreKeptAwayFrom(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $ja = $this->linha('projeto', self::QUA));
        $this->s->relacoes->restringir($this->relacao($ana), 'Irmã na equipe', $this->rh, ['Equipe Inventada'], [$this->catalogo('projeto')]);

        $suspensao = $this->linha(['final', 'projeto-suspensao'], self::QUI, 5);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->colocar($ana, Lugar::linha($suspensao), new Mudanca($this->rh, 'porque sim', mesmoAssim: true)));
        $this->assertSame([], $this->s->alocacoes->quemPode($suspensao, $this->rh)->itens);
        $quadro = $this->s->alocacoes->quadro($this->rodada, $this->rh);
        $this->assertSame([true, 'O RH decidiu que a pessoa fica fora desta atividade.'], [$quadro['linhas'][0]['pessoas'][0]['impede'], $quadro['linhas'][0]['pessoas'][0]['avisos'][0]]);

        $this->s->alocacoes->mover($ana, $ja, Lugar::linha($final = $this->linha('final', self::QUA)), new Mudanca($this->rh));
        $this->assertSame([$final], $this->lugares($ana));
    }

    /** Off one line and on another, or neither. The history says who did what, and why. */
    public function testMovingAndTakingAway(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        [$projeto, $final, $cheia] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUI), $this->linha('seguranca', self::QUA)];
        $this->por($ana, $projeto);
        $this->por($bia, $cheia);
        $this->recusa(Recusado::EM_USO, fn() => $this->s->alocacoes->mover($ana, $projeto, Lugar::linha($cheia), new Mudanca($this->rh)));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->mover($ana, $projeto, Lugar::linha($projeto), new Mudanca($this->rh)));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacoes->mover($ana, $final, Lugar::linha($projeto), new Mudanca($this->rh)));
        $this->assertSame([$projeto], $this->lugares($ana));

        $this->clock->moveTo('2099-02-01 09:00:00');
        $this->s->alocacoes->mover($ana, $projeto, Lugar::linha($final), new Mudanca($this->rh, 'Falta gente na final'));
        $this->s->alocacoes->tirar($ana, $final, Lugar::nenhum(), new Mudanca($this->gerente));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacoes->tirar($ana, $final, Lugar::nenhum(), new Mudanca($this->gerente)));
        $this->assertSame([], $this->lugares($ana));
        $this->assertSame('selecionado', $this->estado($ana), 'she still has her place in the event');
        $this->assertSame([
            ['Projeto', 'zzrbac_gerente', null, 'zzrbac_rh', 'Falta gente na final'],
            ['Final', 'zzrbac_rh', 'Falta gente na final', 'zzrbac_gerente', null],
        ], array_map(static fn(array $m) => [$m['atividades'][0], $m['quem'], $m['motivo'], $m['tirada_por'], $m['tirada_motivo']], $this->s->alocacoes->mudancas($ana, $this->gerente)));
    }

    /** The list of people: by a part of the name, without accents, and by a day on which they can come and have nothing to do. */
    public function testThePeople(): void
    {
        ['Ângela' => $angela, 'Bia' => $bia] = $this->comLugar(['Ângela' => [self::QUA, self::QUI], 'Bia' => [self::QUI]]);
        $this->por($angela, $this->linha('projeto', self::QUI));
        $quem = fn(array $filtros) => array_column($this->s->alocacoes->pessoas($this->rodada, $filtros, $this->gerente)->itens, 'candidatura_id');
        $this->assertSame([$angela], $quem(['texto' => 'ANGELA']));
        $this->assertSame([[$angela], [$bia], []], [$quem(['livre_em' => self::QUA]), $quem(['livre_em' => self::QUI]), $quem(['livre_em' => self::SEX])]);
        $this->assertSame([$bia], $quem(['sem_lugar' => true]));
        [$linha] = $this->s->alocacoes->pessoas($this->rodada, ['texto' => 'angela'], $this->gerente)->itens;
        $this->assertSame(['Assessor Técnico', 'selecionado', [self::QUA], [['Projeto']]], [$linha['cargo'], $linha['estado'], array_column($linha['livre'], 'dia'), array_column($linha['lugares'], 'atividades')]);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $quem(['livre_em' => '2099-04-01']));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $quem(['cidade' => 'x']));
    }

    /**
     * Ana has the rank Assessor Técnico and a seat in the national committee.
     * At this event she is shown as "Comitê", with her rank next to it. A line
     * that asks for a Juiz still says that she does not have the rank: the
     * seat never stands for one. Bia has no seat, so she is what her rank says.
     */
    public function testComiteInTheAllocation(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $c = $this->s->cadastros;
        $this->s->ficha->darAssento($this->pessoaDe($ana), $c->idDoCodigo('comite', 'ZZEXEMPLO', 'nacional'), $c->idDoCodigo('comite_funcao', null, 'membro'), '2099-01-01', null, null);
        $esperado = [$ana => ['Comitê', 'Assessor Técnico'], $bia => ['Assessor Técnico', 'Assessor Técnico']];
        $linha = $this->linha('final', self::QUI, 1, ['cargo_id' => $this->cargo('juiz'), 'cargo_exato' => true]);
        foreach ([$this->s->alocacoes->pessoas($this->rodada, [], $this->gerente), $pode = $this->s->alocacoes->quemPode($linha, $this->gerente)] as $lista) {
            $lidos = array_map(static fn(array $p) => [$p['papel']['nome'], $p['cargo']], array_column($lista->itens, null, 'candidatura_id'));
            ksort($lidos);
            $this->assertSame($esperado, $lidos);
        }
        $this->assertSame(['Não tem o cargo que o lugar pede.'], array_column($pode->itens, 'avisos', 'candidatura_id')[$ana]);
        $this->assertArrayNotHasKey('papel', $this->s->enviosAlocacao->previa($this->rodada, null, $this->gerente)->itens[0]);

        // A line for Comitê is for Ana and not for Bia. One for exactly their rank is for Bia, and for "this rank or above" both are right.
        $avisos = function (array $pede) use ($ana, $bia): array {
            $por = array_column($this->s->alocacoes->quemPode($this->linha('final', self::SEX, 1, $pede), $this->gerente)->itens, 'avisos', 'candidatura_id');
            return [$por[$ana], $por[$bia]];
        };
        $this->assertSame([[], ['O lugar pede alguém do Comitê, e a pessoa não é Comitê neste evento.']], $avisos(['comite' => true]));
        $this->assertSame([['A pessoa é Comitê neste evento, e conta como Comitê, não como o cargo que o lugar pede.'], []], $avisos(['cargo_id' => $this->cargo('assessor')]));
        $this->assertSame([[], []], $avisos(['cargo_id' => $this->cargo('assessor'), 'cargo_exato' => false]));

        // HR may put her there all the same, saying why. The board goes on showing it.
        $exata = $this->linha('final', self::SAB, 1, ['cargo_id' => $this->cargo('assessor')]);
        $this->recusa(Recusado::CONFIRMAR, fn() => $this->s->alocacoes->colocar($ana, Lugar::linha($exata), new Mudanca($this->rh)));
        $this->s->alocacoes->colocar($ana, Lugar::linha($exata), new Mudanca($this->rh, 'Combinado com o comitê', mesmoAssim: true));
        $this->assertSame([$exata], $this->lugares($ana));
    }

    /** For a line on Thursday: Bia fits and did Projeto before, Ana fits, Caio cannot come that day, Davi is already busy. */
    public function testWhoCouldBePutHere(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio, 'Davi' => $davi] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => [self::QUA], 'Davi' => null]);
        $this->s->historico->registrar($this->pessoaDe($bia), ['atividade_catalogo_id' => $this->catalogo('projeto'), 'certeza' => 'confirmado', 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);
        $this->por($davi, $this->linha('final', self::QUI));
        $itens = $this->s->alocacoes->quemPode($this->linha('projeto', self::QUI), $this->gerente)->itens;
        $this->assertSame([[$bia, 1, 0], [$ana, 0, 0], [$caio, 0, 1]], array_map(static fn(array $p) => [$p['candidatura_id'], $p['experiencia'], count($p['avisos'])], $itens));
    }

    /**
     * Ana writes on her own page that she worked on Projeto. Nobody checked
     * it, so by the usual rules it puts her before nobody. When HR says that
     * this event accepts what people declare, it counts here too.
     */
    public function testWhatSheWroteOnHerOwnPage(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->s->historicoProprio->adicionar($this->pessoaDe($ana), 'ZZEXEMPLO', ['evento_texto' => 'Regional', 'ano' => '2098', 'atividade' => $this->catalogo('projeto')]);
        $linha = $this->linha('projeto', self::QUI);
        $experiencia = function () use ($linha, $ana, $bia): array {
            $por = array_column($this->s->alocacoes->quemPode($linha, $this->gerente)->itens, 'experiencia', 'candidatura_id');
            return [$por[$ana], $por[$bia]];
        };
        $this->assertSame([0, 0], $experiencia());
        $this->regras(['ajustes' => ['certeza' => ['declarado', 'alocado', 'confirmado']]]);
        $this->assertSame([1, 0], $experiencia());
    }

    /**
     * Three places on Wednesday, and who can do each (HR keeps some of them
     * away from some activities):
     *
     *     Projeto     Ana, Bia
     *     Final       Ana, Caio
     *     Segurança   Ana, Caio
     *
     * Ana did Projeto before, so she looks best for it. But Final and
     * Segurança need both her and Caio, and Bia can only do Projeto. The
     * suggestion fills all three. Davi cannot come that day, so he is not
     * suggested. Nothing is saved until HR accepts.
     */
    public function testSuggestions(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio, 'Davi' => $davi] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null, 'Davi' => [self::SEX]]);
        $this->s->relacoes->restringir($this->relacao($bia), 'Teste', $this->rh, [], [$this->catalogo('final'), $this->catalogo('seguranca')]);
        $this->s->relacoes->restringir($this->relacao($caio), 'Teste', $this->rh, [], [$this->catalogo('projeto')]);
        $this->s->historico->registrar($this->pessoaDe($ana), ['atividade_catalogo_id' => $this->catalogo('projeto'), 'certeza' => 'confirmado', 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);
        [$projeto, $final, $seguranca] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUA), $this->linha('seguranca', self::QUA)];
        $sugestoes = $this->s->alocacoes->sugerir($this->rodada, $this->gerente);
        $onde = array_column($sugestoes, 'candidatura_id', 'demanda_id');
        $this->assertSame($bia, $onde[$projeto]);
        $this->assertEqualsCanonicalizing([$ana, $caio], [$onde[$final], $onde[$seguranca]]);
        $this->assertSame([], $this->lugares($ana));

        // Meanwhile somebody else took Final's place: the other two go in, and who was meant for Final is named as left out.
        $this->s->alocacoes->colocar($davi, Lugar::linha($final), new Mudanca($this->rh, 'Vem na quarta também', mesmoAssim: true));
        $feito = $this->s->alocacoes->aceitar($this->rodada, array_map(static fn(array $s) => ['candidatura_id' => $s['candidatura_id'], 'demanda_id' => $s['demanda_id']], $sugestoes), $this->gerente);
        $this->assertSame([2, [$onde[$final]]], [$feito['colocadas'], array_column($feito['recusadas'], 'candidatura_id')]);
        $this->assertSame([[$projeto], []], [$this->lugares($bia), $this->lugares($onde[$final])]);
    }

    /** One person is suggested once a day, on as many days as they can come; and never more people than a line needs. */
    public function testSuggestionsOverSeveralDays(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => [self::QUI]]);
        [$quarta, $quinta] = [$this->linha('projeto', self::QUA, 3), $this->linha('projeto', self::QUI)];
        $sugestoes = $this->s->alocacoes->sugerir($this->rodada, $this->rh);
        // On Thursday either could go. Ana already has a day, so it is Bia's.
        $this->assertSame([[$ana, $quarta], [$bia, $quinta]], array_map(static fn(array $s) => [$s['candidatura_id'], $s['demanda_id']], $sugestoes));
        $this->clock->moveTo(self::QUA . ' 20:00:00');
        $this->assertSame([$quinta], array_column($this->s->alocacoes->sugerir($this->rodada, $this->rh), 'demanda_id'));
    }

    /** Leaving the event frees the places at once, and says so in the history. */
    public function testSomebodyWhoLeavesTheEvent(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->por($ana, $linha = $this->linha('projeto', self::QUA));
        $this->s->inscricoes->desistir($ana, $this->pessoaDe($ana), 'Não vou poder');
        $this->por($bia, $linha);
        $this->assertSame([null, 'Deixou de ter lugar nesta rodada.'], array_slice(array_values($this->s->alocacoes->mudancas($ana, $this->rh)[0]), -2));
        $this->assertSame(1, $this->s->alocacoes->quadro($this->rodada, $this->rh)['pessoas']);
        // HR's decision has a name on it.
        $this->s->candidatos->decidir($bia, EstadoCandidatura::LISTA_DE_ESPERA, 'Teste', $this->rh);
        $this->assertSame('zzrbac_rh', $this->s->alocacoes->mudancas($bia, $this->rh)[0]['tirada_por']);
    }

    /** Who leads an activity, or manages another program, does not allocate. The answer is the same as for a round that does not exist. */
    public function testWhoMayNot(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $linha = $this->linha('projeto', self::QUA));
        $outra = $this->linha('projeto', self::QUI);
        $lider = $this->usuarioCom('lider', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $a = fn() => $this->s->alocacoes;
        $naoExiste = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $a()->quadro(999999999, $this->rh))->getMessage();
        foreach ([$lider, $outro] as $u) {
            foreach ([
                fn() => $a()->quadro($this->rodada, $u), fn() => $a()->pessoas($this->rodada, [], $u), fn() => $a()->quemPode($linha, $u), fn() => $a()->colocar($ana, Lugar::linha($outra), new Mudanca($u)), fn() => $a()->mover($ana, $linha, Lugar::linha($outra), new Mudanca($u)),
                fn() => $a()->tirar($ana, $linha, Lugar::nenhum(), new Mudanca($u)), fn() => $a()->mudancas($ana, $u), fn() => $a()->sugerir($this->rodada, $u), fn() => $a()->aceitar($this->rodada, [], $u),
            ] as $tentar) {
                $this->assertSame($naoExiste, $this->recusa(Recusado::SEM_PERMISSAO, $tentar)->getMessage());
            }
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $a()->colocar(999999999, Lugar::linha($linha), new Mudanca($this->rh)));
        $this->assertSame([$linha], $this->lugares($ana));
    }
}
