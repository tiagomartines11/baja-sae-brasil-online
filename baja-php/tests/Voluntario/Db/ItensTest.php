<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a selected person still has to do (BAJAAPP-119).
 *
 * The example has five items: "confirmar" (their place), "alimentacao" and
 * "camiseta" (questions), "termo" (a document to sign), "camiseta-entregue"
 * (staff tick it). InscricaoDbTestCase has the deadlines.
 */
#[Group('voluntarios')]
final class ItensTest extends InscricaoDbTestCase
{
    private function camiseta(int $candidatura, array $mudar = []): array
    {
        $item = $this->item('camiseta');
        return $this->s->itens->responder($item, $candidatura, $this->s->itens->formulario($item, $candidatura)['versao_id'], array_filter($mudar + ['tamanho' => 'M', 'noites' => ['2099-03-19'], 'cpf' => self::cpf('123123123')], static fn($v) => $v !== null));
    }

    /** @return array<string, bool> item => done */
    private function feitos(int $candidatura): array
    {
        return array_column($this->s->itens->da($candidatura), 'feito', 'codigo');
    }

    /** Nobody sees the list before having a place, and it goes away with the place. */
    public function testOnlyForWhoHasAPlace(): void
    {
        $ana = $this->inscrever($this->novata('Ana Teste'));
        $this->assertSame([], $this->s->itens->da($ana));
        $this->recusa(Recusado::ESTADO, fn() => $this->camiseta($ana));
        $bia = $this->selecionada('Bia Teste');
        $this->assertSame(['confirmar', 'alimentacao', 'camiseta', 'termo', 'camiseta-entregue'], array_keys($this->feitos($bia)));
        $this->s->candidaturas->mudar($bia, EstadoCandidatura::DESISTIU, 'pessoa');
        $this->assertSame([], $this->s->itens->da($bia));
    }

    /** From nothing done to everything done, one item at a time, each by whoever does it. */
    public function testDoingEverything(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $rh = $this->user('rh');
        $this->assertSame([], array_filter($this->feitos($ana)));
        $this->s->itens->confirmar($this->item('confirmar'), $ana);
        $this->assertSame('confirmado', $this->estado($ana));
        $this->assertSame([], $this->camiseta($ana));
        $this->s->itens->responder($this->item('alimentacao'), $ana, $this->s->itens->formulario($this->item('alimentacao'), $ana)['versao_id'], []);
        $this->s->itens->documento($this->item('termo'), $ana, 'enviado', 'https://assinaturas.invalid/abc', null, $rh);
        $this->assertFalse($this->feitos($ana)['termo'], 'sent is not signed');
        $this->s->itens->documento($this->item('termo'), $ana, 'assinado', 'https://assinaturas.invalid/abc', '2099-02-25', $rh);
        $this->s->itens->marcar($this->item('camiseta-entregue'), $ana, true, $rh);
        $this->assertNotContains(false, $this->feitos($ana));
        $this->assertSame([$rh, $rh], $this->banco->coluna('SELECT autor_id FROM voluntario_item_pessoa WHERE candidatura_id = ?', [$ana]));

        $this->s->itens->marcar($this->item('camiseta-entregue'), $ana, false, $rh);
        $this->assertFalse($this->feitos($ana)['camiseta-entregue'], 'ticked by mistake');
    }

    /**
     * The CPF goes to its own encrypted store, and not into the answers. The
     * next time, it may stay blank: we have it. One that belongs to somebody
     * else is not a message to the person: HR gets the possible duplicate.
     */
    public function testTheCpf(): void
    {
        [$ana, $bia] = [$this->selecionada('Ana Teste'), $this->selecionada('Bia Teste')];
        $this->camiseta($ana);
        $pessoa = fn(string $nome) => (int) $this->banco->valor('SELECT pessoa_id FROM pessoa WHERE nome = ?', [$nome]);
        $this->assertSame($pessoa('Ana Teste'), $this->s->cpf->buscar(self::cpf('123123123')));
        $this->assertSame([null], $this->banco->coluna("SELECT r.texto FROM voluntario_resposta r JOIN voluntario_pergunta p USING (pergunta_id) WHERE p.codigo = 'cpf'"));
        $this->camiseta($ana, ['cpf' => null, 'tamanho' => 'G']);

        $this->assertSame([], $this->camiseta($bia, ['cpf' => self::cpf('123123123')]));
        $this->assertFalse($this->s->cpf->tem($pessoa('Bia Teste')));
        $this->assertSame(1, $this->quantas('pessoa_duplicata', "sinais = 'cpf'"));
        $this->assertSame(['G' => 1, 'M' => 1], $this->s->itens->totais($this->item('camiseta'))['perguntas']['tamanho']['respostas']);
    }

    /**
     * 11 February: the deadline to confirm was yesterday. Ana did, Bia did
     * not. Bia is on HR's list, keeps her place, and may still confirm. Caio
     * has a later deadline of his own.
     */
    public function testLate(): void
    {
        [$ana, $bia, $caio] = [$this->selecionada('Ana Teste'), $this->selecionada('Bia Teste'), $this->selecionada('Caio Teste')];
        $confirmar = $this->item('confirmar');
        $this->s->itens->confirmar($confirmar, $ana);
        $this->s->itens->mudarPrazo($confirmar, $caio, '2099-02-15 12:00:00', null);
        $atrasados = fn() => array_map(static fn(array $l) => [$l['nome'], array_column($l['itens'], 'codigo')], $this->s->itens->atrasados($this->rodada));

        $this->clock->moveTo('2099-02-10 23:59:59');
        $this->assertSame([], $atrasados());
        $this->clock->moveTo('2099-02-11 00:00:00');
        $this->assertSame([['Bia Teste', ['confirmar']]], $atrasados());
        $this->assertSame('selecionado', $this->estado($bia));
        $this->s->itens->confirmar($confirmar, $bia);
        $this->assertSame([], $atrasados());
        $this->clock->moveTo('2099-02-15 12:00:01');
        $this->assertSame([['Caio Teste', ['confirmar']]], $atrasados());
    }

    /** What staff write about a document has to make sense: a real link, and a day only when it came back signed. */
    public function testDocumentMistakes(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $termo = $this->item('termo');
        foreach ([['perdido', null, null], ['enviado', 'http://x.invalid/a', null], ['enviado', 'javascript:alert(1)', null], ['assinado', null, null], ['enviado', null, '2099-02-01'], ['assinado', null, '2099-02-30']] as [$estado, $endereco, $dia]) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->itens->documento($termo, $ana, $estado, $endereco, $dia, null));
        }
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->itens->marcar($termo, $ana, true, null), 'a document is not a tick');
    }

    /** An item somebody already answered cannot become something else. Its deadline can still move. */
    public function testChangingAnItemInUse(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $this->s->itens->documento($this->item('termo'), $ana, 'assinado', null, '2099-02-01', null);
        $this->recusa(Recusado::EM_USO, fn() => $this->s->itens->salvar($this->rodada, 'termo', ['nome' => 'Termo', 'tipo' => 'equipe']));
        $this->s->itens->salvar($this->rodada, 'termo', ['nome' => 'Termo novo', 'tipo' => 'documento', 'texto' => 'termo', 'prazo' => '2099-03-05 12:00:00']);
        $this->assertSame('Termo novo', array_column($this->s->itens->da($ana), 'nome', 'codigo')['termo']);
        foreach ([['tipo' => 'foto'], ['tipo' => 'equipe', 'formulario' => 'camiseta'], ['tipo' => 'equipe', 'prazo' => 'amanhã'], ['tipo' => 'equipe', 'lembretes' => '7'], ['tipo' => 'equipe', 'prazo' => '2099-03-05 12:00:00', 'lembretes' => '7;3']] as $ruim) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->itens->salvar($this->rodada, 'novo', $ruim + ['nome' => 'Novo']));
        }
    }
}
