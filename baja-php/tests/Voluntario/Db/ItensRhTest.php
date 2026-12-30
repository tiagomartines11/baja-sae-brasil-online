<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * What is still to do, on HR's pages (BAJAAPP-131). ItensTest has the rules
 * of the items; here is what HR sees and may write down.
 *
 * The items of the example: "confirmar" (deadline 10 February),
 * "alimentacao" and "camiseta" (questions), "termo" (a document to sign) and
 * "camiseta-entregue" (staff tick it, no deadline). There is also "atividades",
 * which only appears once HR sends somebody their activities. Ana and Bia have a place.
 * Caio signed up and has none, so he is never in these lists.
 */
#[Group('voluntarios')]
final class ItensRhTest extends SelecaoDbTestCase
{
    private int $ana;
    private int $bia;
    private int $caio;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ana, $this->bia] = [$this->selecionada('Ana Teste'), $this->selecionada('Bia Teste')];
        $this->caio = $this->inscrever($this->novata('Caio Teste'));
    }

    /** @return array<string, array{0: int, 1: int, 2: int}> item => done, missing, late */
    private function contagem(): array
    {
        return array_map(static fn(array $i) => [$i['feitos'], $i['faltam'], $i['atrasados']], array_column($this->s->itensRh->daRodada($this->rodada, $this->gerente)['itens'], null, 'codigo'));
    }

    /** @return array<string, string[]> person => the items shown */
    private function pendentes(array $filtros): array
    {
        return array_map(static fn(array $p) => array_column($p['itens'], 'codigo'), array_column($this->s->itensRh->pendentes($this->rodada, $filtros, $this->gerente)->itens, null, 'nome'));
    }

    /** 11 February: the deadline to confirm was yesterday. Ana did, Bia did not. */
    public function testHowItIsGoing(): void
    {
        $this->s->itens->confirmar($this->item('confirmar'), $this->ana);
        $this->assertSame([1, 1, 0], $this->contagem()['confirmar']);
        $this->clock->moveTo('2099-02-11 09:00:00');
        $this->assertSame(['confirmar' => [1, 1, 1], 'alimentacao' => [0, 2, 0], 'camiseta' => [0, 2, 0], 'termo' => [0, 2, 0], 'camiseta-entregue' => [0, 2, 0], 'atividades' => [0, 0, 0]], $this->contagem());
        $this->assertSame(2, $this->s->itensRh->daRodada($this->rodada, $this->gerente)['pessoas']);

        $this->assertSame(['Bia Teste' => ['confirmar']], $this->pendentes(['atrasado' => 'sim']));
        $this->assertSame(['Bia Teste' => ['confirmar']], $this->pendentes(['item' => (string) $this->item('confirmar')]));
        $this->assertSame(['Ana Teste', 'Bia Teste'], array_keys($this->pendentes(['item' => (string) $this->item('termo')])));
        $this->assertSame([], $this->pendentes(['item' => (string) $this->item('termo'), 'atrasado' => 'sim']));
        $this->assertSame([4, 5], array_values(array_map(count(...), $this->pendentes(['item' => '', 'atrasado' => '']))), 'empty filters ask for nothing');
        [$linha] = $this->s->itensRh->pendentes($this->rodada, ['atrasado' => 'sim'], $this->gerente)->itens;
        $this->assertSame([$this->bia, $this->pessoaDe($this->bia), '+5511911111111'], [$linha['candidatura_id'], $linha['pessoa_id'], $linha['telefone']]);
        foreach ([['item' => 'x'], ['item' => ['1']], ['atrasado' => 'nao'], ['cor' => 'azul']] as $errado) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->pendentes($errado));
        }
    }

    /** HR hands Ana a shirt, ticks the wrong person first, and takes that back. Who did it is written down. */
    public function testTheShirt(): void
    {
        $item = $this->item('camiseta-entregue');
        $this->s->itensRh->marcar($item, $this->bia, true, $this->gerente);
        $this->assertTrue(array_column($this->s->itensRh->dePessoa($this->bia, $this->gerente), 'feito', 'codigo')['camiseta-entregue']);
        $this->s->itensRh->marcar($item, $this->bia, false, $this->gerente);
        $this->s->itensRh->marcar($item, $this->ana, true, $this->gerente);
        $this->assertSame([1, 1, 0], $this->contagem()['camiseta-entregue']);
        $this->assertSame((int) $this->gerente->getUserId(), (int) $this->banco->valor('SELECT autor_id FROM voluntario_item_pessoa WHERE candidatura_id = ?', [$this->ana]));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->itensRh->marcar($item, $this->caio, true, $this->gerente), 'he has no place');
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->itensRh->marcar($this->item('confirmar'), $this->ana, true, $this->gerente), 'only Ana confirms');
    }

    /**
     * The document goes out with a link, and comes back on 1 March. Writing
     * only the day keeps the link. A day that has not come yet is a typing
     * mistake.
     */
    public function testTheSignedDocument(): void
    {
        $termo = $this->item('termo');
        $this->s->itensRh->documento($termo, $this->ana, 'enviado', null, $this->gerente, 'https://assinaturas.invalid/abc');
        $this->clock->moveTo('2099-03-01 15:00:00');
        foreach (['2099-03-02', '2099-02-30', 'ontem', null] as $dia) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->itensRh->documento($termo, $this->ana, 'assinado', $dia, $this->gerente));
        }
        $this->s->itensRh->documento($termo, $this->ana, 'assinado', '2099-03-01', $this->gerente);
        $lido = array_column($this->s->itensRh->dePessoa($this->ana, $this->gerente), null, 'codigo')['termo'];
        $this->assertSame([true, '2099-03-01', 'https://assinaturas.invalid/abc'], [$lido['feito'], $lido['recebido_em'], $lido['endereco']]);
    }

    /** Bia gets until the 15th to confirm. On the 11th she is not late, and on the 16th she is. Without a deadline of her own, she has everybody's. */
    public function testADeadlineForOnePerson(): void
    {
        $confirmar = $this->item('confirmar');
        $this->s->itensRh->mudarPrazo($confirmar, $this->bia, '2099-02-15 23:59:59', $this->gerente);
        $this->clock->moveTo('2099-02-11 09:00:00');
        $this->assertSame(['Ana Teste' => ['confirmar']], $this->pendentes(['atrasado' => 'sim']));
        foreach (['2099-02-10 23:59:59', '2099-02-11 09:00:00', '2099-02-31 10:00:00', 'amanhã'] as $prazo) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->itensRh->mudarPrazo($confirmar, $this->bia, $prazo, $this->gerente));
        }
        $this->clock->moveTo('2099-02-16 09:00:00');
        $this->assertCount(2, $this->pendentes(['atrasado' => 'sim']));
        $this->s->itensRh->mudarPrazo($confirmar, $this->bia, null, $this->gerente);
        $this->assertSame('2099-02-10 23:59:59', array_column($this->s->itensRh->dePessoa($this->bia, $this->gerente), 'prazo', 'codigo')['confirmar']);
    }

    /** Whoever leaves is not missing anything any more. */
    public function testWhoLeaves(): void
    {
        $this->s->candidaturas->mudar($this->bia, EstadoCandidatura::DESISTIU, 'pessoa');
        $this->assertSame(['Ana Teste'], array_keys($this->pendentes([])));
        $this->assertSame([], $this->s->itensRh->dePessoa($this->bia, $this->gerente));
    }

    /** Not who leads an activity, not HR of another program, and the same words for what does not exist. */
    public function testWhoMayDoIt(): void
    {
        $lider = $this->usuarioCom('lider', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $s = $this->s->itensRh;
        foreach ([$lider, $outro] as $quem) {
            foreach ([
                fn() => $s->daRodada($this->rodada, $quem), fn() => $s->pendentes($this->rodada, [], $quem), fn() => $s->dePessoa($this->ana, $quem),
                fn() => $s->marcar($this->item('camiseta-entregue'), $this->ana, true, $quem), fn() => $s->documento($this->item('termo'), $this->ana, 'recusado', null, $quem),
                fn() => $s->mudarPrazo($this->item('confirmar'), $this->ana, null, $quem),
            ] as $tentar) {
                $this->recusa(Recusado::SEM_PERMISSAO, $tentar);
            }
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->dePessoa(999999999, $this->gerente));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->marcar(999999999, $this->ana, true, $this->gerente));
        $this->assertSame(0, $this->quantas('voluntario_item_pessoa'));
    }
}
