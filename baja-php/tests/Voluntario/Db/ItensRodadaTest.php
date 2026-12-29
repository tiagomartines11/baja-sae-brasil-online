<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use PHPUnit\Framework\Attributes\Group;

/**
 * What HR asks people after the selection, set up on screen (BAJAAPP-134).
 *
 * THE COMPETITION of the example event has six items already: Confirmar
 * presença, Restrições alimentares, Camiseta e hotel, Termo de voluntariado,
 * Camiseta entregue, and Confirmar atividades e dias.
 */
#[Group('voluntarios')]
final class ItensRodadaTest extends SelecaoDbTestCase
{
    /** The item with this name, as the page gets it. */
    private function lido(string $nome): array
    {
        $daqui = array_column($this->s->itensRodada->ler($this->rodada, $this->rh), null, 'nome');
        return $daqui[$nome] ?? $this->fail("There is no item \"$nome\".");
    }

    /** What the page sends to change an item: what it shows, with $mudar instead. */
    private function dados(string $nome, array $mudar): array
    {
        return $mudar + array_intersect_key($this->lido($nome), array_flip(['nome', 'ajuda', 'prazo', 'lembretes', 'dias_para_chamados', 'ativo']));
    }

    /**
     * After the result is out, HR needs to know who sleeps at the hotel. The
     * item goes to the end of the list, and Ana, who has a place, has it on
     * hers. Its code comes from its name, and a second one gets another code.
     */
    public function testOneMoreItemAfterTheResult(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $this->s->itensRodada->adicionar($this->rodada, ['nome' => 'Hotel São João', 'tipo' => 'equipe', 'prazo' => '2099-02-01 18:00:00', 'lembretes' => '3,1'], $this->rh);
        $dela = $this->s->itens->da($ana);
        $hotel = end($dela);
        $this->assertSame(['Hotel São João', 'hotel-sao-joao', '2099-02-01 18:00:00', false], [$hotel['nome'], $hotel['codigo'], $hotel['prazo'], $hotel['feito']]);
        $this->assertSame([0, 1], [$this->lido('Hotel São João')['feitos'], $this->lido('Hotel São João')['faltam']]);
        $this->s->itensRodada->adicionar($this->rodada, ['nome' => 'Hotel: São João', 'tipo' => 'equipe'], $this->rh);
        $this->assertSame('hotel-sao-joao-2', $this->lido('Hotel: São João')['codigo']);
    }

    /**
     * Questions are chosen among the forms some event already uses. The event
     * gets a copy, so that changing its questions never changes another
     * event's. Choosing the same one again does not copy it again.
     */
    public function testQuestionsComeFromAnotherEventAsACopy(): void
    {
        $opcoes = $this->s->itensRodada->opcoes($this->rodada, $this->rh);
        $this->assertSame(['Termo de voluntariado'], array_column($opcoes['textos'], 'titulo'));
        $camiseta = (int) $this->banco->valor("SELECT formulario_id FROM voluntario_formulario WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'camiseta'");
        $this->assertContains($camiseta, array_column($opcoes['formularios'], 'formulario_id'));
        foreach (['Camiseta extra', 'Camiseta da família'] as $nome) {
            $this->s->itensRodada->adicionar($this->rodada, ['nome' => $nome, 'tipo' => 'perguntas', 'formulario_id' => $camiseta], $this->rh);
        }
        $codigos = $this->banco->coluna("SELECT f.codigo FROM voluntario_item i JOIN voluntario_formulario f USING (formulario_id) WHERE i.rodada_id = ? AND i.nome LIKE 'Camiseta %a' ORDER BY i.item_id", [$this->rodada]);
        $this->assertSame(['camiseta-exemplo-2099', 'camiseta-exemplo-2099'], $codigos);
        // A form that no item uses, such as the sign-up itself, is not a choice.
        $inscricao = (int) $this->s->campanhas->ler($this->campanha)['formulario_id'];
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->itensRodada->adicionar($this->rodada, ['nome' => 'Outra', 'tipo' => 'perguntas', 'formulario_id' => $inscricao], $this->rh));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->itensRodada->adicionar($this->rodada, ['nome' => 'Outro', 'tipo' => 'documento'], $this->rh));
    }

    /** The selection needs one item of the kind "confirmacao". Two would ask people the same thing twice. */
    public function testOnlyOneConfirmation(): void
    {
        $novo = ['nome' => 'Confirmar presença', 'tipo' => 'confirmacao'];
        $this->recusa(Recusado::EM_USO, fn() => $this->s->itensRodada->adicionar($this->rodada, $novo, $this->rh));
        $antiga = $this->lido('Confirmar presença');
        $this->s->itensRodada->mudar($antiga['item_id'], $this->dados('Confirmar presença', ['nome' => 'Antiga', 'ativo' => false]), $this->rh);
        $this->s->itensRodada->adicionar($this->rodada, $novo, $this->rh);
        $this->assertTrue($this->lido('Confirmar presença')['ativo']);
    }

    /**
     * HR gives everybody until the 25th to answer about the shirt. Ana, who did
     * not answer, will read the new date. Bia has a deadline only of her own,
     * which stays. Caio answered already, and nothing changes for him.
     */
    public function testANewDeadlineSaysWhoItReaches(): void
    {
        [$ana, $bia, $caio] = array_map($this->selecionada(...), ['Ana Teste', 'Bia Teste', 'Caio Teste']);
        $item = $this->item('camiseta');
        $this->s->itensRh->mudarPrazo($item, $bia, '2099-03-01 23:59:59', $this->rh);
        $this->s->itens->responder($item, $caio, $this->s->itens->formulario($item, $caio)['versao_id'], ['tamanho' => 'M', 'noites' => ['2099-03-19']]);
        $dados = $this->dados('Camiseta e hotel', ['prazo' => '2099-02-25 23:59:59']);
        $this->assertSame([
            '“Camiseta e hotel”: 1 pessoa ainda não fez, e passa a ler 25/02 às 23:59.',
            '“Camiseta e hotel”: 1 pessoa tem um prazo só dela, que não muda.',
        ], $this->s->itensRodada->previa($item, $dados, $this->rh));
        $this->s->itensRodada->mudar($item, $dados, $this->rh);
        $prazo = fn(int $quem) => array_column($this->s->itens->da($quem), 'prazo', 'item_id')[$item];
        $this->assertSame(['2099-02-25 23:59:59', '2099-03-01 23:59:59'], [$prazo($ana), $prazo($bia)]);
        $this->assertSame([1, 2, 1], [$this->lido('Camiseta e hotel')['feitos'], $this->lido('Camiseta e hotel')['faltam'], $this->lido('Camiseta e hotel')['com_prazo_proprio']]);
    }

    /**
     * Nothing is deleted: an item is switched off, and leaves people's lists.
     * Its answers stay, and are there when it is switched on again. Without a
     * deadline there is nothing to count reminders from, so they go too.
     */
    public function testAnItemIsSwitchedOffAndNotDeleted(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $item = $this->item('camiseta');
        $this->s->itens->responder($item, $ana, $this->s->itens->formulario($item, $ana)['versao_id'], ['tamanho' => 'M', 'noites' => ['2099-03-19']]);
        $desligar = $this->dados('Camiseta e hotel', ['ativo' => false]);
        $this->assertSame(['Deixa de ser pedido. O que já foi respondido fica guardado (1).'], $this->s->itensRodada->previa($item, $desligar, $this->rh));
        $this->s->itensRodada->mudar($item, $desligar, $this->rh);
        $this->assertNotContains($item, array_column($this->s->itens->da($ana), 'item_id'));
        $this->s->itensRodada->mudar($item, $this->dados('Camiseta e hotel', ['ativo' => true, 'prazo' => null]), $this->rh);
        $this->assertSame([true, null, null], [array_column($this->s->itens->da($ana), 'feito', 'item_id')[$item], $this->lido('Camiseta e hotel')['prazo'], $this->lido('Camiseta e hotel')['lembretes']]);
    }

    /** Sign-up is open: "gerente", who only prepares, reads the items and does not change them. */
    public function testWhoMayChangeThem(): void
    {
        $this->assertCount(6, $this->s->itensRodada->ler($this->rodada, $this->gerente));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->itensRodada->adicionar($this->rodada, ['nome' => 'Hotel', 'tipo' => 'equipe'], $this->gerente));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->itensRodada->mudar($this->item('camiseta'), $this->dados('Camiseta e hotel', ['nome' => 'Outra']), $this->gerente));
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho', null);
        $this->s->itensRodada->adicionar($this->rodada, ['nome' => 'Hotel', 'tipo' => 'equipe'], $this->gerente);
        $this->assertSame('equipe', $this->lido('Hotel')['tipo']);
    }
}
