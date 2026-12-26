<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * Publishing the result of a round, and what the person reads before and
 * after it (BAJAAPP-119).
 *
 * THE RULE: until HR publishes, everybody who signed up reads "Inscrito",
 * and nothing they can open or click tells them more. Here a person's page is
 * inscricoes->ler(), and the functions of itens that it calls.
 */
#[Group('voluntarios')]
final class PublicacaoTest extends InscricaoDbTestCase
{
    /** Puts the candidacy in a state directly, whatever the way there. */
    private function por(int $candidatura, EstadoCandidatura $estado): void
    {
        $this->banco->executar('UPDATE voluntario_candidatura SET estado = ? WHERE candidatura_id = ?', [$estado->value, $candidatura]);
    }

    /** @return array{0: int, 1: int} the person and the candidacy */
    private function inscrita(string $nome): array
    {
        $pessoa = $this->novata($nome);
        return [$pessoa, $this->inscrever($pessoa)];
    }

    /** What the person's page says about the competition. */
    private function pagina(int $pessoa): array
    {
        return $this->s->inscricoes->ler($this->campanha, $pessoa)['candidaturas'][0];
    }

    /** Selected on 10 February, published on the 12th. In between Ana reads "Inscrito". */
    public function testBeforeAndAfter(): void
    {
        [$ana, $candidatura] = $this->inscrita('Ana Teste');
        $this->clock->moveTo('2099-02-03 08:00:00'); // Seven days before the deadline to confirm: a day of reminders.
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'selecao');
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao');
        $this->assertSame(['inscrito', 'Inscrito', null, null], array_slice(array_values($this->pagina($ana)), 4));
        $this->assertNull($this->s->publicacao->quando($this->rodada));
        $this->assertSame([], $this->s->itens->comLugar($this->rodada));
        $this->assertSame(['pessoas' => 0, 'itens' => 0], $this->s->lembretes->agendar());

        $this->publicar();

        $this->assertSame(['selecionado', 'Selecionado'], [$this->pagina($ana)['estado'], $this->pagina($ana)['rotulo']]);
        $quando = $this->s->publicacao->quando($this->rodada);
        $this->assertSame('2099-02-03 08:00:00', $quando['em']);
        $this->assertStringContainsString('publicadora', $quando['por']);
        $this->assertCount(5, $this->s->itens->da($candidatura));
        $this->assertSame(1, $this->s->lembretes->agendar()['pessoas']);
    }

    /**
     * Ana signed up. HR's side tries every state on her, one after the other.
     * Before publishing, her page must be the same, letter by letter, in all
     * of them. Only leaving shows, because she did that herself, and results
     * of a round that is over.
     */
    public function testHerPageIsTheSameWhateverHappensInside(): void
    {
        [$ana, $candidatura] = $this->inscrita('Ana Teste');
        $antes = json_encode($this->s->inscricoes->ler($this->campanha, $ana));
        foreach (EstadoCandidatura::cases() as $estado) {
            $this->por($candidatura, $estado);
            if ($estado !== EstadoCandidatura::DESISTIU && $estado->conclusao() === null) {
                $this->assertSame($antes, json_encode($this->s->inscricoes->ler($this->campanha, $ana)), $estado->value);
            }
        }
    }

    /** After publishing, each internal state has one word for the person. Whoever is not selected waits. */
    public function testWhatEachStateBecomes(): void
    {
        [$ana, $candidatura] = $this->inscrita('Ana Teste');
        $this->selecionada('Bia Teste');
        $lidos = [];
        foreach (EstadoCandidatura::cases() as $estado) {
            $this->por($candidatura, $estado);
            $lidos[$estado->value] = $this->pagina($ana)['rotulo'];
        }
        $this->assertSame([
            'inscrito' => 'Lista de espera', 'elegivel' => 'Lista de espera', 'nao_elegivel' => 'Não elegível', 'selecionado' => 'Selecionado',
            'lista_de_espera' => 'Lista de espera', 'nao_selecionado' => 'Lista de espera', 'recusado' => 'Recusado', 'confirmado' => 'Confirmado', 'desistiu' => 'Desistiu',
            'presente' => 'Confirmado', 'ausente' => 'Confirmado', 'entregue' => 'Confirmado', 'entregue_atrasado' => 'Confirmado', 'nao_entregue' => 'Confirmado',
        ], $lidos);
    }

    /**
     * Before publishing, Ana is selected and Bia is not. Both try every
     * function of an item by typing its number. They get the same answer, so
     * Ana cannot find out that way either.
     */
    public function testTheItemsDoNotTellEither(): void
    {
        [, $ana] = $this->inscrita('Ana Teste');
        [, $bia] = $this->inscrita('Bia Teste');
        $this->por($ana, EstadoCandidatura::SELECIONADO);
        $s = $this->s->itens;
        foreach ([
            fn(int $c) => $s->confirmar($this->item('confirmar'), $c),
            fn(int $c) => $s->formulario($this->item('alimentacao'), $c),
            fn(int $c) => $s->responder($this->item('alimentacao'), $c, 1, []),
        ] as $tentar) {
            $this->assertSame($this->recusa(Recusado::ESTADO, fn() => $tentar($bia))->getMessage(), $this->recusa(Recusado::ESTADO, fn() => $tentar($ana))->getMessage());
        }
        $this->assertSame([[], []], [$s->da($ana), $s->da($bia)]);
    }

    /** Only HR of volunteers publishes, on its own program, once, and not before somebody is selected. */
    public function testWhoMayPublishAndWhen(): void
    {
        [, $ana] = $this->inscrita('Ana Teste');
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        foreach ([['gerente', 'volunteer_manager', 'ZZEXEMPLO'], ['programa', 'program_manager', 'ZZEXEMPLO'], ['outro', 'volunteer_hr', 'AERO']] as [$nome, $papel, $programa]) {
            $usuario = $this->usuarioCom($nome, $papel, ScopeNode::programa($programa));
            $sem = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->publicacao->publicar($this->rodada, $usuario));
        }
        $this->assertSame($sem->getMessage(), $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->publicacao->publicar(999999999, $rh))->getMessage());
        $this->recusa(Recusado::ESTADO, fn() => $this->s->publicacao->publicar($this->rodada, $rh), 'nobody is selected');
        $this->por($ana, EstadoCandidatura::SELECIONADO);
        $this->s->publicacao->publicar($this->rodada, $rh);
        $this->clock->moveTo('2099-02-01 10:00:00');
        $this->recusa(Recusado::ESTADO, fn() => $this->s->publicacao->publicar($this->rodada, $rh));
        $this->assertSame(self::ABERTA, $this->s->publicacao->quando($this->rodada)['em']);
    }

    /** Bia waited. On the eve of the event a place opens and HR picks her: she sees it at once, with her items, and nothing is published again. */
    public function testCalledFromTheWaitlist(): void
    {
        [$bia, $candidatura] = $this->inscrita('Bia Teste');
        $this->selecionada('Ana Teste');
        $this->assertSame('lista_de_espera', $this->pagina($bia)['estado']);
        $this->clock->moveTo('2099-03-17 20:00:00');
        $this->por($candidatura, EstadoCandidatura::LISTA_DE_ESPERA);
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao');
        $this->assertSame('selecionado', $this->pagina($bia)['estado']);
        $this->assertCount(5, $this->s->itens->da($candidatura));
    }

    /**
     * HR refuses Caio, with a reason. He reads "Recusado" only after the
     * publishing, with an address to write to, and never the reason. Leaving
     * and signing up again does not undo it, and does not tell him either.
     */
    public function testRefused(): void
    {
        [$caio, $candidatura] = $this->inscrita('Caio Teste');
        $rh = $this->user('rh');
        $recusar = fn(string $origem, ?int $autor) => $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::RECUSADO, $origem, 'Motivo interno', $autor);
        $this->recusa(Recusado::ESTADO, fn() => $recusar('selecao', $rh), 'never the selection');
        $this->recusa(Recusado::ESTADO, fn() => $recusar('rh', null), 'never without a person');
        $recusar('rh', $rh);

        $this->s->inscricoes->desistir($candidatura, $caio);
        $this->assertSame('desistiu', $this->pagina($caio)['estado']);
        $this->inscrever($caio);
        $this->assertSame(['inscrito', 'recusado'], [$this->pagina($caio)['estado'], $this->estado($candidatura)]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::INSCRITO, 'pessoa'));

        $this->selecionada('Ana Teste');
        $pagina = $this->s->inscricoes->ler($this->campanha, $caio);
        $this->assertSame(['recusado', 'Recusado', 'voluntarios@exemplo.invalid', null], array_slice(array_values($pagina['candidaturas'][0]), 4));
        $this->assertStringNotContainsString('Motivo interno', json_encode($pagina));

        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::INSCRITO, 'rh', 'Recusa por engano', $rh);
        $this->s->inscricoes->desistir($candidatura, $caio);
        $this->inscrever($caio);
        $this->assertSame('inscrito', $this->estado($candidatura), 'HR took it back, so it does not return');
    }

    /** Leaving after the round is over is refused, without saying what was written down about them. */
    public function testLeavingARoundThatIsOver(): void
    {
        [$ana, $candidatura] = $this->inscrita('Ana Teste');
        $this->por($candidatura, EstadoCandidatura::AUSENTE);
        $this->assertStringNotContainsString('ausente', $this->recusa(Recusado::ESTADO, fn() => $this->s->inscricoes->desistir($candidatura, $ana))->getMessage());
    }

    /** With 400 people, one query for each would take minutes. The number of queries is the same for two people and for six. */
    public function testTheNumberOfQueriesDoesNotGrow(): void
    {
        $this->clock->moveTo(self::ABERTA);
        $consultas = function (callable $acao): int {
            $ler = fn() => (int) $this->banco->linha("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
            $antes = $ler();
            $acao();
            return $ler() - $antes;
        };
        $medir = fn() => [
            $consultas(fn() => $this->s->itens->atrasados($this->rodada)),
            $consultas(fn() => $this->s->itens->totais($this->item('camiseta'))),
            $consultas(fn() => $this->s->lembretes->agendar()),
        ];
        array_map($this->selecionada(...), ['Ana Teste', 'Bia Teste']);
        $duas = $medir();
        array_map($this->selecionada(...), ['Caio Teste', 'Duda Teste', 'Eva Teste', 'Fabio Teste']);
        $this->assertSame($duas, $medir());
        $this->assertGreaterThan(0, min($duas));
    }
}
