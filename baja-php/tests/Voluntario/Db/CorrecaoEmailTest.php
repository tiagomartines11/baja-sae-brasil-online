<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR corrects an old address (BAJAAPP-162).
 *
 * BACKGROUND
 *
 * Bia came from an old spreadsheet, with bia.velha@, which she does not use
 * any more. She has a forum account, but it is not connected to her record:
 * the link that connects it goes to bia.velha@. She phones HR, who writes
 * bia@ on her record. The link then goes to bia@.
 *
 * HR never says which account is hers. She proves it, by opening the link.
 */
#[Group('voluntarios')]
final class CorrecaoEmailTest extends InscricaoDbTestCase
{
    private User $rh;
    private int $bia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->bia = $this->antiga('Bia Teste', 'bia.velha@exemplo.invalid');
    }

    /** Somebody from the old spreadsheets, whom the program knows. */
    private function antiga(string $nome, ?string $email): int
    {
        $id = $this->pessoa($nome);
        $this->s->ficha->declararParticipacoes($id, 'ZZEXEMPLO', 1, '2099-01-01');
        if ($email !== null) {
            $this->s->pessoas->adicionarEmail($id, $email);
        }
        return $id;
    }

    private function corrigir(string $email, string $motivo = 'Pediu por telefone', ?User $quem = null, ?int $pessoa = null): void
    {
        $this->s->correcaoEmail->corrigir($pessoa ?? $this->bia, $email, $motivo, $quem ?? $this->rh, 'ZZEXEMPLO');
    }

    /** @return string[] */
    private function emails(int $pessoa): array
    {
        return $this->banco->coluna('SELECT email FROM pessoa_email WHERE pessoa_id = ? ORDER BY principal DESC, email_id', [$pessoa]);
    }

    /** @return string[] what was sent to this address, one text for each e-mail */
    private function recebeu(string $email): array
    {
        return array_column(array_filter($this->carteiro->enviados, static fn(array $e) => $e['para'] === $email), 'corpo');
    }

    /**
     * The new address takes the place of the old one. The link goes to the new
     * one, and Bia's account opens it. The old one, which may be somebody
     * else's by now, reads that it was changed and whom to write to: not the
     * new address, not her name, and no link.
     */
    public function testTheLinkGoesToTheNewAddress(): void
    {
        $this->corrigir(' Bia@exemplo.invalid ');
        $this->assertSame(['bia@exemplo.invalid'], $this->emails($this->bia));
        $this->assertNull($this->s->pessoas->contaForum($this->bia), 'HR connects nobody');

        $this->assertSame(['enviado' => 2], $this->enviarFila());
        [$antigo] = $this->recebeu('bia.velha@exemplo.invalid');
        $this->assertStringContainsString('voluntarios@exemplo.invalid', $antigo);
        foreach (['bia@', 'Bia', 'http'] as $nao) {
            $this->assertStringNotContainsString($nao, $antigo);
        }
        [$novo] = $this->recebeu('bia@exemplo.invalid');
        $this->assertSame(1, preg_match('~#([\w-]{43})~', $novo, $m));
        $this->assertSame($this->bia, $this->s->contas->usarLink($m[1], self::conta(31, 'bia', email: 'outro@exemplo.invalid'), 'ZZEXEMPLO'));
    }

    /** Who did it, when, and why is written down. The history of the person says that the e-mail changed, and never which it was. */
    public function testItIsWrittenDown(): void
    {
        $this->corrigir('bia@exemplo.invalid');
        $this->assertEquals([['bia.velha@exemplo.invalid', 'Pediu por telefone', $this->rh->getUserId()]], array_map('array_values', $this->banco->linhas('SELECT email_antigo, motivo, autor_id FROM pessoa_email_correcao WHERE pessoa_id = ?', [$this->bia])));
        $registro = $this->banco->linhas("SELECT * FROM voluntario_registro WHERE pessoa_id = ? AND acao = 'pessoa.mudar'", [$this->bia]);
        $this->assertCount(1, $registro);
        $this->assertSame((int) $this->rh->getUserId(), (int) $registro[0]['autor_id']);
        $this->assertStringNotContainsString('bia', (string) json_encode($registro[0]));
    }

    /** A link sent to the old address before stops working: it is not hers any more. */
    public function testTheLinkSentBeforeStopsWorking(): void
    {
        $this->s->contas->pedirLink('bia.velha@exemplo.invalid', 'ZZEXEMPLO');
        $this->enviarFila();
        $velho = $this->carteiro->segredo();
        $this->corrigir('bia@exemplo.invalid');
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($velho, self::conta(31, 'bia'), 'ZZEXEMPLO'));
    }

    /** With an account, the address is the one of the forum. Only she changes it, there. */
    public function testNotWithAnAccount(): void
    {
        $this->s->contas->entrar(self::conta(31, 'bia', email: 'bia.velha@exemplo.invalid'), 'ZZEXEMPLO');
        $this->recusa(Recusado::ESTADO, fn() => $this->corrigir('bia@exemplo.invalid'));
        $this->assertSame(['bia.velha@exemplo.invalid'], $this->emails($this->bia));
    }

    /** Three times in 24 hours, for one person. The next day it works again, and Caio's three are his own. */
    public function testThreeTimesADay(): void
    {
        foreach (['b1', 'b2', 'b3'] as $qual) {
            $this->corrigir("$qual@exemplo.invalid");
        }
        $this->recusa(Recusado::ESTADO, fn() => $this->corrigir('b4@exemplo.invalid'));
        $this->assertSame(['b3@exemplo.invalid'], $this->emails($this->bia));
        $this->corrigir('caio@exemplo.invalid', pessoa: $this->antiga('Caio Teste', 'c@exemplo.invalid'));

        $this->clock->moveTo('2099-01-11 10:00:01');
        $this->corrigir('b4@exemplo.invalid');
        $this->assertSame(['b4@exemplo.invalid'], $this->emails($this->bia));
    }

    /** Who only manages the volunteers cannot, nor HR of a program that does not know her. No reason, a wrong address or the same one: refused, and nothing changes. */
    public function testWhoMayAndWhatIsAsked(): void
    {
        foreach ([$this->usuarioCom('gil', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO')), $this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('AERO'))] as $quem) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->corrigir('bia@exemplo.invalid', quem: $quem));
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->corrigir('bia@exemplo.invalid', '  '));
        foreach (['bia@', '', 'BIA.velha@exemplo.invalid'] as $ruim) {
            $this->assertSame(['email'], array_keys($this->errosDe(fn() => $this->corrigir($ruim))));
        }
        $this->assertSame([['bia.velha@exemplo.invalid'], 0, []], [$this->emails($this->bia), $this->quantas('pessoa_email_correcao'), $this->enviarFila()]);
    }

    /** An old spreadsheet had no address for Duda. HR writes one. There is nobody to tell that it changed, and the link goes there. */
    public function testARecordWithoutAnAddress(): void
    {
        $duda = $this->antiga('Duda Teste', null);
        $this->corrigir('duda@exemplo.invalid', pessoa: $duda);
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertSame(['duda'], $this->para());
    }

    /** HR has not written the message to the old address yet. Nothing is changed in silence: they read which text is missing. */
    public function testWithoutTheText(): void
    {
        $this->banco->executar("DELETE FROM voluntario_email_modelo WHERE codigo = 'email_corrigido' AND programa_id = 'ZZEXEMPLO'");
        $this->assertStringContainsString('E-mail do cadastro mudado', $this->recusa(Recusado::ESTADO, fn() => $this->corrigir('bia@exemplo.invalid'))->getMessage());
        $this->assertSame([['bia.velha@exemplo.invalid'], 0], [$this->emails($this->bia), $this->quantas('pessoa_email_correcao')]);
    }

    /** The new address is already on Caio's record. It may be one person twice, so HR gets the pair. */
    public function testAnAddressThatSomebodyElseHas(): void
    {
        $caio = $this->antiga('Caio Teste', 'casal@exemplo.invalid');
        $this->corrigir('casal@exemplo.invalid');
        $this->assertSame(1, $this->quantas('pessoa_duplicata', "pessoa_a_id = $this->bia AND pessoa_b_id = $caio"));
    }
}
