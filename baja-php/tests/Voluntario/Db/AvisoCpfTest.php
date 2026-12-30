<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\CpfInformado;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The e-mail to somebody who is asked for their CPF again (AvisoCpf).
 *
 * In all of them, Ana and Bia typed the same number, and HR compares it with
 * Ana's document. The number is hers. Bia loses it, and has to be told.
 *
 * "The queue" is the table where a message waits until the service sends it.
 * enviarFila() plays that service, and $this->carteiro keeps what was sent.
 */
#[Group('voluntarios')]
final class AvisoCpfTest extends InscricaoDbTestCase
{
    private int $ana;
    private int $bia;
    private string $cpf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cpf = self::cpf('111222333');
        [$this->ana, $this->bia] = [$this->novata('Ana Teste'), $this->novata('Bia Teste')];
        foreach ([$this->ana, $this->bia] as $pessoa) {
            $this->pedirParaSer($pessoa, ['identificacao' => ['cpf' => $this->cpf]]);
        }
        $this->esvaziarFila();
    }

    /** Bia gets one e-mail, and Ana none. It has the link to the page, and says neither what it is about nor who else had the number. */
    public function testWhoIsAskedAgainGetsAnEmail(): void
    {
        $this->assertSame(1, $this->conferirAna());
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertSame(['bia'], $this->para());
        ['assunto' => $assunto, 'corpo' => $corpo] = $this->carteiro->enviados[0];
        $this->assertMatchesRegularExpression('#https?://\S+/voluntarios(\s|$)#', $corpo);
        $this->assertDoesNotMatchRegularExpression('/cpf|ana|' . substr($this->cpf, 0, 3) . '/i', "$assunto $corpo");
        $this->assertTrue($this->s->cpfInformado->pedidoDeNovo($this->bia), 'and the page says what to do');
    }

    /**
     * One message for each time she is asked. HR checks Ana once more: Bia
     * was not asked for anything new. Then Ana corrects her number to another
     * and back, which undoes the check, and Bia types it again. HR checks it
     * with Ana, and Bia is asked a second time.
     */
    public function testOneForEachTime(): void
    {
        $this->conferirAna();
        $this->assertSame(0, $this->conferirAna());
        $this->assertSame(1, $this->avisos());

        $this->salvarCartao($this->ana, 'identificacao', ['cpf' => self::cpf('444555666')]);
        $this->salvarCartao($this->ana, 'identificacao', ['cpf' => $this->cpf]);
        $this->salvarCartao($this->bia, 'identificacao', ['cpf' => $this->cpf]);
        $this->assertSame(1, $this->conferirAna());
        $this->assertSame(2, $this->avisos());
    }

    /** She wrote her own number before the message went. There is no news any more, and it is given up. */
    public function testNotWhenSheWroteItMeanwhile(): void
    {
        $this->conferirAna();
        $this->salvarCartao($this->bia, 'identificacao', ['cpf' => self::cpf('444555666')]);
        $this->assertSame(['cancelado' => 1], $this->enviarFila());
        $this->assertSame([], $this->para());
        $this->assertFalse($this->s->cpfInformado->pedidoDeNovo($this->bia));
    }

    /** Somebody who never sent a registration, and somebody with no address on file. Both lose the number, and there is nobody to write to. */
    #[TestWith(["UPDATE voluntario_cadastro SET enviado_em = NULL, estado = 'rascunho' WHERE pessoa_id = ?"])]
    #[TestWith(['DELETE FROM pessoa_email WHERE pessoa_id = ?'])]
    public function testNobodyToWriteTo(string $semCadastroOuSemEndereco): void
    {
        $this->banco->executar($semCadastroOuSemEndereco, [$this->bia]);
        $this->assertSame(1, $this->conferirAna());
        $this->assertSame([false, 0], [$this->s->cpf->tem($this->bia), $this->avisos()]);
    }

    /** This server does not have the text of the e-mail. HR's check is done all the same, without it. */
    public function testWithoutTheTextTheCheckGoesOn(): void
    {
        $this->banco->executar("DELETE FROM voluntario_email WHERE modelo_id IN (SELECT modelo_id FROM voluntario_email_modelo WHERE codigo = 'cadastro_novidade')");
        $this->banco->executar("DELETE FROM voluntario_email_modelo WHERE codigo = 'cadastro_novidade'");
        $this->assertSame(1, $this->conferirAna());
        $this->assertSame([true, false], [$this->s->cpf->identidadeConferida($this->ana), $this->s->cpf->tem($this->bia)]);
        $this->assertTrue($this->s->cpfInformado->pedidoDeNovo($this->bia));
        $this->assertSame(0, $this->avisos());
    }

    /**
     * On the day of the update, the migration marks whoever had a number that
     * was on another record. This runs that same sentence of it. They get no
     * e-mail: HR sees them in the list, and their page asks them.
     */
    public function testWhoTheMigrationMarksGetsNone(): void
    {
        $this->banco->executar('DELETE FROM pessoa_documento WHERE pessoa_id = ?', [$this->bia]);
        $this->banco->executar("UPDATE pessoa SET cpf_situacao = 'em_conflito', cpf_final = '909' WHERE pessoa_id = ?", [$this->bia]);

        require_once dirname(__DIR__, 3) . '/generated-migrations/PropelMigration_1798775200.php';
        $frases = preg_grep("/SET `cpf_situacao` = 'de_novo'/", explode(";\n", (new \PropelMigration_1798775200())->getUpSQL()['resultados'] . "\n"));
        $this->assertCount(1, $frases);
        $this->banco->executar(rtrim((string) current($frases), "; \n"));

        $this->assertSame(CpfInformado::DE_NOVO, $this->s->cpfInformado->situacao($this->bia));
        $this->assertTrue($this->s->cpfInformado->pedidoDeNovo($this->bia));
        $this->assertSame([[], []], [$this->enviarFila(), $this->para()]);
    }

    private function conferirAna(): int
    {
        return $this->s->cpf->conferirIdentidade($this->ana, 'gov.br', $this->user('rh'));
    }

    /** How many of these e-mails were put in the queue, sent or not. */
    private function avisos(): int
    {
        return $this->quantas('voluntario_email', "chave LIKE 'cpf:%'");
    }
}
