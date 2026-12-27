<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\ContaForum;
use Baja\Pessoa\Recusado;
use Baja\Util\Entrega;
use PHPUnit\Framework\Attributes\Group;

/**
 * Adding another e-mail address to the profile (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * An address on file is a key: somebody whose forum account has the same
 * address may be connected to that record. So an address counts only after
 * its owner opened a link we sent to it. And because anybody can type
 * anybody's address, the e-mail must not say who asked, and nobody may use us
 * to send many e-mails to strangers.
 *
 * "The secret" is the random part of the link, after the "#".
 */
#[Group('voluntarios')]
final class EmailsPessoaTest extends InscricaoDbTestCase
{
    private const NOVO = 'outro@exemplo.invalid';
    private ContaForum $conta;
    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conta = self::conta(910001, 'ana');
        $this->ana = $this->s->contas->criar($this->conta, 'Ana Teste', 'ZZEXEMPLO');
    }

    private function pedir(string $email = self::NOVO): void
    {
        $this->s->emailsPessoa->pedir($this->ana, 'ZZEXEMPLO', $email);
    }

    /** @return array<string, string> address => how it is on her profile */
    private function emails(): array
    {
        $lista = $this->s->perfil->cartao($this->ana, 'ZZEXEMPLO', 'contato')['dados']['emails'];
        return array_map(static fn(array $e) => $e['esperando'] ? 'esperando' : ($e['principal'] ? 'principal' : ($e['confirmado'] ? 'confirmado' : 'sem prova')), array_column($lista, null, 'email'));
    }

    private function segredo(): string
    {
        return $this->carteiro->segredo('/perfil/email');
    }

    /** She types it, opens the link, and it is hers. The link opened twice says yes twice. */
    public function testAnAddressCountsAfterItsLinkIsOpened(): void
    {
        $this->pedir(' Outro@ Exemplo.INVALID ');
        $this->assertSame(['ana@exemplo.invalid' => 'principal', self::NOVO => 'esperando'], $this->emails());
        $this->assertSame([], $this->s->pessoas->porEmail(self::NOVO), 'Until then it finds nobody.');

        $this->enviarFila();
        [$carta] = $this->carteiro->enviados;
        $this->assertSame(self::NOVO, $carta['para']);
        $this->assertStringNotContainsString('Ana', $carta['assunto'] . $carta['corpo'], 'It may be a stranger who reads it.');
        $segredo = $this->segredo();
        $this->assertSame(0, $this->quantas('pessoa_email_pendente', "token_hash = '$segredo'"), 'The secret itself is only in the e-mail.');

        $this->assertSame($this->ana, $this->s->emailsPessoa->confirmar($segredo, $this->conta));
        $this->assertSame($this->ana, $this->s->emailsPessoa->confirmar($segredo, $this->conta));
        $this->assertSame(['ana@exemplo.invalid' => 'principal', self::NOVO => 'confirmado'], $this->emails());
        $this->assertSame(['email'], array_keys($this->errosDe(fn() => $this->pedir())), 'It is there already.');
    }

    /** The link works for the account that asked, for two days, until it is cancelled, and never for something invented. The words are the same. */
    public function testALinkThatDoesNotWork(): void
    {
        $this->pedir();
        $this->enviarFila();
        $segredo = $this->segredo();
        $deBruno = self::conta(910002, 'bruno');
        $usar = fn(string $s, ContaForum $c) => $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->emailsPessoa->confirmar($s, $c))->getMessage();

        $mensagens = [$usar($segredo, $deBruno), $usar(str_repeat('a', 43), $this->conta), $usar('', $this->conta)];
        $this->s->contas->criar($deBruno, 'Bruno Teste', 'ZZEXEMPLO');
        $mensagens[] = $usar($segredo, $deBruno);
        $this->clock->moveTo('2099-01-12 10:00:01');
        $mensagens[] = $usar($segredo, $this->conta);
        $this->assertCount(1, array_unique($mensagens));

        $this->clock->moveTo('2099-01-11 10:00:00');
        $this->s->emailsPessoa->cancelar($this->ana, self::NOVO);
        $usar($segredo, $this->conta);
        $this->assertSame(['ana@exemplo.invalid' => 'principal'], $this->emails());
    }

    /**
     * Bruno types an address that is on Ana's record. He sees what he would
     * see with any other. If he opens the link, he does read that mailbox: so
     * the two records may be one person, and HR gets the pair.
     */
    public function testAnAddressOfAnotherRecord(): void
    {
        $contaDeBruno = self::conta(910002, 'bruno');
        $bruno = $this->s->contas->criar($contaDeBruno, 'Bruno Teste', 'ZZEXEMPLO');
        $this->s->pessoas->adicionarEmail($this->ana, self::NOVO);

        $this->s->emailsPessoa->pedir($bruno, 'ZZEXEMPLO', self::NOVO);
        $this->assertSame(0, $this->quantas('pessoa_duplicata', "$bruno IN (pessoa_a_id, pessoa_b_id)"), 'Typing proves nothing.');
        $this->enviarFila();
        $this->s->emailsPessoa->confirmar($this->segredo(), $contaDeBruno);

        $this->assertSame(1, $this->quantas('pessoa_duplicata', "$bruno IN (pessoa_a_id, pessoa_b_id) AND sinais = 'email'"));
        $this->assertSame($this->ana, $this->s->pessoas->porConta($this->conta->id), 'Nobody was connected to anybody.');
    }

    /** Five addresses a day, and cancelling does not give one back. The same address gets one e-mail in fifteen minutes. */
    public function testNobodyCanSendManyEmailsThroughUs(): void
    {
        foreach (range(1, 5) as $n) {
            $this->pedir("n$n@exemplo.invalid");
            $this->s->emailsPessoa->cancelar($this->ana, "n$n@exemplo.invalid");
        }
        $this->recusa(Recusado::ESTADO, fn() => $this->pedir('n6@exemplo.invalid'));
        $this->assertSame(['cancelado' => 5], $this->enviarFila(), 'Cancelled before they went: nobody gets anything.');

        $this->clock->moveTo('2099-01-11 10:00:01');
        $this->pedir();
        $this->pedir();
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->clock->moveTo('2099-01-11 10:20:00');
        $this->pedir();
        $this->assertSame(['enviado' => 1], $this->enviarFila());

        $this->clock->moveTo('2099-01-25 10:00:00');
        $this->pedir('mais-um@exemplo.invalid');
        $this->assertSame(['mais-um@exemplo.invalid'], $this->banco->coluna('SELECT email FROM pessoa_email_pendente'), 'What nobody proved is deleted: it may be a stranger\'s.');
    }

    /** The mail server refused it for now. It is tried again, with another secret, and only that one works. */
    public function testARefusedDelivery(): void
    {
        $this->carteiro->respostas = [Entrega::RECUSADA];
        $this->pedir();
        $this->enviarFila();
        $primeiro = $this->segredo();
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->emailsPessoa->confirmar($primeiro, $this->conta));
        $this->assertSame('esperando', $this->emails()[self::NOVO]);

        $this->clock->moveTo('2099-01-10 10:10:00');
        $this->enviarFila();
        $this->s->emailsPessoa->confirmar($this->segredo(), $this->conta);
        $this->assertSame('confirmado', $this->emails()[self::NOVO]);
    }

    /** She removes an address, and its old link does not bring it back. The main one is the forum's, and changes there. */
    public function testRemoving(): void
    {
        $this->pedir();
        $this->enviarFila();
        $this->s->emailsPessoa->confirmar($this->segredo(), $this->conta);

        $this->s->emailsPessoa->remover($this->ana, self::NOVO);

        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->emailsPessoa->confirmar($this->segredo(), $this->conta));
        $this->assertSame(['ana@exemplo.invalid' => 'principal'], $this->emails());
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->emailsPessoa->remover($this->ana, self::NOVO));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->emailsPessoa->remover($this->ana, 'ana@exemplo.invalid'));
    }

    /** HR did not write this e-mail yet: the page says that it is not possible, a wrong address is refused, and campaigns open all the same. */
    public function testWithoutTheText(): void
    {
        $this->banco->executar("DELETE FROM voluntario_email_modelo WHERE codigo = 'confirmar_email' AND programa_id = 'ZZEXEMPLO'");
        $this->recusa(Recusado::ESTADO, fn() => $this->pedir());
        $this->assertSame(0, $this->quantas('pessoa_email_pendente'));
        $this->assertSame(['email'], array_keys($this->errosDe(fn() => $this->pedir('sem-arroba'))));
        $this->assertSame([], $this->s->campanhas->oQueFalta($this->campanha));
    }
}
