<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\LinhasDemanda;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR changes the names, the dates and the deadlines of an event (BAJAAPP-134).
 *
 * THE EVENT is the example one. Today is 10 January 2099. Sign-up is open from
 * 8 to 20 January, and the competition goes from Wednesday 18 to Saturday 21
 * March.
 *
 * TWO STEPS, as on the page. ver() asks what a change does, and gives the
 * lines HR reads. mudar() does it, with the "marca" of what was read.
 */
#[Group('voluntarios')]
final class DatasEventoTest extends SelecaoDbTestCase
{
    /** @return array{campanhas: array<int, array<string, ?string>>} the dates of the sign-up; what is not said stays */
    private function inscricoes(array $mudar): array
    {
        $c = $this->s->campanhas->ler($this->campanha);
        return ['campanhas' => [$this->campanha => $mudar + ['nome' => $c['nome'], 'abre_em' => $c['abre_em'], 'fecha_em' => $c['fecha_em']]]];
    }

    private function dias(string $inicio, string $fim): array
    {
        return ['rodadas' => [$this->rodada => ['nome' => 'Competição', 'inicio' => $inicio, 'fim' => $fim]]];
    }

    /** What HR reads. A line that refuses the change starts with "NÃO: ". @return string[] */
    private function ver(array $pedido): array
    {
        return array_map(static fn(array $e) => ($e['impede'] ? 'NÃO: ' : '') . $e['texto'], $this->s->datasEvento->previa($this->campanha, $pedido, $this->rh)['efeitos']);
    }

    private function mudar(array $pedido): void
    {
        $this->s->datasEvento->gravar($this->campanha, $pedido, $this->s->datasEvento->previa($this->campanha, $pedido, $this->rh)['marca'], $this->rh);
    }

    private function rodadaAgora(): string
    {
        $r = $this->s->rodadas->rodada($this->rodada);
        return "{$r['inicio']} {$r['fim']}";
    }

    /** "2099-03-19 projeto aberta", for every line of this kind. @return string[] */
    private function linhas(string $tipo = LinhasDemanda::PEDIDA): array
    {
        return array_values(array_map(static fn(array $l) => "{$l['dia']} {$l['atividades'][0]['codigo']} {$l['estado']}", (new LinhasDemanda($this->banco))->daRodada($this->s->rodadas->rodada($this->rodada), tipos: [$tipo])));
    }

    /** Names, the closing date and a deadline, all in one go. The rest of each thing stays as it was. */
    public function testEverythingAtOnce(): void
    {
        $antes = $this->banco->linha('SELECT * FROM voluntario_item WHERE item_id = ?', [$this->item('confirmar')]);
        $this->mudar(['nome' => 'Nacional 99', 'prazos' => [$this->item('confirmar') => '2099-02-12 18:00:00']] + $this->inscricoes(['nome' => 'Nacional 99, todos', 'fecha_em' => '2099-01-22 23:59:59']));
        $c = $this->s->campanhas->ler($this->campanha);
        $this->assertSame(['exemplo-2099', 'Nacional 99, todos', 'Nacional 99', '2099-01-08 09:00:00', '2099-01-22 23:59:59', 'aberta'], [$c['codigo'], $c['nome'], $c['evento_nome'], $c['abre_em'], $c['fecha_em'], $c['estado']]);
        $this->assertSame(['prazo' => '2099-02-12 18:00:00'] + $antes, ['prazo' => '2099-02-12 18:00:00'] + $this->banco->linha('SELECT * FROM voluntario_item WHERE item_id = ?', [$this->item('confirmar')]));
    }

    /** Dates that cannot be are refused with what to correct, and not in the middle of saving. */
    public function testDatesThatCannotBe(): void
    {
        foreach ([
            'closes before it opens' => $this->inscricoes(['fecha_em' => '2099-01-01 00:00:00']),
            'no name' => $this->inscricoes(['nome' => ' ']),
            'the end before the start' => $this->dias('2099-03-18', '2099-03-10'),
            'a day that does not exist' => $this->dias('2099-02-30', '2099-03-21'),
            'a mistyped year' => $this->dias('2099-03-18', '2199-03-21'),
        ] as $pedido) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->ver($pedido));
        }
        // An item of another event answers like one that does not exist.
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->ver(['prazos' => [999999999 => null]]));
    }

    /** Ana signed up. The opening cannot go to the future: she would have signed up before it opened. With nobody, it can. */
    public function testTheOpeningDoesNotMoveOnceSomebodySignedUp(): void
    {
        $pedido = $this->inscricoes(['abre_em' => '2099-01-12 09:00:00']);
        $this->assertSame(['As inscrições saem do ar, e abrem sozinhas em 12/01 às 09:00.'], $this->ver($pedido));
        $this->inscrita('Ana Teste');
        $this->assertStringStartsWith('NÃO: As inscrições já começaram, e 1 pessoa já entrou.', $this->ver($pedido)[0]);
        $this->recusa(Recusado::ESTADO, fn() => $this->mudar($pedido));
    }

    /**
     * The closing date moves to yesterday: sign-up closes now. Bia had begun
     * and did not send, so HR reads that. Then it moves to the 25th, and opens
     * again. After the result is published it cannot.
     */
    public function testTheClosingDate(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $bia = $this->pronta('Bia Teste');
        $this->s->inscricoes->salvarRascunho($this->campanha, $bia, ['observacoes' => 'Depois eu termino.'], null);
        $ontem = $this->inscricoes(['fecha_em' => '2099-01-09 23:59:59']);
        $this->assertSame(['As inscrições fecham assim que você salvar. 1 pessoa começou e não enviou, e não vai mais poder enviar.'], $this->ver($ontem));
        $this->mudar($ontem);
        $depois = $this->inscricoes(['fecha_em' => '2099-01-25 23:59:59']);
        $this->assertSame(['As inscrições voltam a abrir até 25/01 às 23:59.'], $this->ver($depois));

        $this->preparar();
        $this->linha('projeto', self::QUI);
        $this->selecionarEPublicar();
        $this->assertStringStartsWith('NÃO: O resultado já foi publicado', $this->ver($depois)[0]);
        $this->assertNotSame([], $this->lugares($ana));
    }

    /**
     * Next year's event is a week later than somebody typed. Nobody signed up
     * yet, so the whole plan moves: what was on Thursday stays on Thursday.
     * The default activity, the hours of a line and the day that is hard to
     * fill move too.
     */
    public function testWithNobodySignedUpTheDemandMovesWithTheEvent(): void
    {
        $this->preparar(regras: ['ajustes' => ['dias_escassos' => [self::QUA]]], publicar: false);
        $this->linha('projeto', self::QUI, 3, ['inicio' => '20:00', 'fim' => '02:00']);
        $this->s->demandas->fechar($this->linha('final', self::SAB), $this->rh);
        $this->s->lugaresPadrao->definir($this->rodada, self::SAB, $this->local('final'), null, $this->rh);
        $pedido = $this->dias('2099-03-25', '2099-03-28');
        $this->assertSame(['A demanda e as atividades padrão andam junto: o que era de qua., 18/03 passa para qua., 25/03.'], $this->ver($pedido));
        $this->mudar($pedido);
        $this->assertSame(['2099-03-26 projeto aberta', '2099-03-28 final fechada'], $this->linhas());
        $this->assertSame(['2099-03-28 final aberta'], $this->linhas(LinhasDemanda::PADRAO));
        $this->assertSame(['2099-03-26 20:00:00', '2099-03-27 02:00:00'], array_values($this->banco->linha("SELECT inicio, fim FROM voluntario_demanda WHERE rodada_id = ? AND inicio IS NOT NULL", [$this->rodada])));
        $this->assertSame(['2099-03-25'], $this->s->regras->maisNova($this->rodada)['definicao']['ajustes']['dias_escassos']);
    }

    /**
     * Saturday leaves. The demand asks for people on it: refused, and HR reads
     * why. HR closes that line, and now it can go, with its default activity.
     * Ana had said she could come on Friday and Saturday: she stays, for
     * Friday. Bia only could on Saturday: HR reads that she is left with no day.
     */
    public function testADayWithDemandDoesNotLeave(): void
    {
        $this->preparar();
        $this->inscrita('Ana Teste', [self::SEX, self::SAB]);
        $this->inscrita('Bia Teste', [self::SAB]);
        $linha = $this->linha('final', self::SAB, 5);
        $this->s->lugaresPadrao->definir($this->rodada, self::SAB, $this->local('projeto'), null, $this->rh);
        $semSabado = $this->dias(self::QUA, self::SEX);
        $this->assertSame('NÃO: sáb., 21/03 não pode sair: 1 linha aberta na demanda. Resolva isso antes.', $this->ver($semSabado)[0]);
        $this->recusa(Recusado::ESTADO, fn() => $this->mudar($semSabado));

        $this->s->demandas->fechar($linha, $this->rh);
        $this->assertSame([
            'sáb., 21/03 sai. A atividade padrão desse dia também. 2 pessoas disseram que podiam nesse dia.',
            '1 pessoa só podia nos dias que saem, e fica sem nenhum dia.',
        ], $this->ver($semSabado));
        $this->mudar($semSabado);
        $this->assertSame('2099-03-18 2099-03-20', $this->rodadaAgora());
        $this->assertSame(['2099-03-21 projeto fechada'], $this->linhas(LinhasDemanda::PADRAO));
        // The closed line cannot open again on a day that is not there.
        $this->recusa(Recusado::ESTADO, fn() => $this->s->demandas->reabrir($linha, $this->rh));
    }

    /**
     * The result is out, and Ana works on Thursday. The event still changes: HR
     * adds a day before it, and gives a shirt more time. Only Thursday cannot
     * leave, because Ana is on it.
     */
    public function testAfterTheResultOnlyADayWithPeopleIsHeld(): void
    {
        $this->preparar();
        $this->linha('projeto', self::QUI);
        $this->aprovada('Ana Teste', [self::QUI]);
        $this->selecionarEPublicar();

        $maisUm = $this->dias('2099-03-17', self::SAB);
        $this->assertSame(['ter., 17/03 entra. 1 pessoa já se inscreveu e não disse se pode nesse dia.'], $this->ver($maisUm));
        $this->mudar($maisUm);
        $this->assertSame('2099-03-17 2099-03-21', $this->rodadaAgora());

        $prazo = ['prazos' => [$this->item('camiseta') => '2099-02-25 23:59:59']];
        $this->assertSame(['“Camiseta e hotel”: 1 pessoa ainda não fez, e passa a ler 25/02 às 23:59.'], $this->ver($prazo));
        $this->mudar($prazo);

        $this->assertSame(['ter., 17/03 sai.'], $this->ver($this->dias(self::QUA, self::SAB)));
        $semQuinta = $this->ver($this->dias(self::SEX, self::SAB));
        $this->assertContains('NÃO: qui., 19/03 não pode sair: 1 pessoa tem lugar e 1 linha aberta na demanda. Resolva isso antes.', $semQuinta);
    }

    /** HR read what the change does. Meanwhile somebody else changed the closing date. Nothing is saved, and HR reads it again. */
    public function testSomebodyChangedItMeanwhile(): void
    {
        $pedido = $this->dias(self::QUA, self::SEX);
        $marca = $this->s->datasEvento->previa($this->campanha, $pedido, $this->rh)['marca'];
        $this->mudar($this->inscricoes(['fecha_em' => '2099-01-21 23:59:59']));
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->s->datasEvento->gravar($this->campanha, $pedido, $marca, $this->rh));
        $this->assertSame('2099-03-18 2099-03-21', $this->rodadaAgora());
    }

    /** "gerente" prepares. As long as it is a draft, they change the dates; once sign-up is open, only HR of volunteers does. */
    public function testWhoOnlyPreparesStopsWhenItOpens(): void
    {
        $pedido = $this->dias(self::QUA, self::SEX);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->datasEvento->previa($this->campanha, $pedido, $this->gerente));
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho', null);
        $this->s->datasEvento->gravar($this->campanha, $pedido, $this->s->datasEvento->previa($this->campanha, $pedido, $this->gerente)['marca'], $this->gerente);
        $this->assertSame('2099-03-18 2099-03-20', $this->rodadaAgora());
    }
}
