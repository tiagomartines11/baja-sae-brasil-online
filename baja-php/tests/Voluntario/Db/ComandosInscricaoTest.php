<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Cli\CadastroBaseComando;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\ConvidarComando;
use Baja\Voluntario\Cli\EmailsComando;
use Baja\Voluntario\Cli\LembretesComando;
use Baja\Voluntario\Cli\RetencaoComando;
use PHPUnit\Framework\Attributes\Group;

/**
 * The commands an operator, or cron, runs (BAJAAPP-119): what they print,
 * and their exit code (0 done, 1 refused or failed, 2 bad options).
 *
 * Cron mails what they print, and logs keep it. So: numbers only, never a
 * name or an address.
 */
#[Group('voluntarios')]
final class ComandosInscricaoTest extends InscricaoDbTestCase
{
    /** @return array{0: int, 1: string} the exit code, and what was printed */
    private function rodar(string $classe, string ...$argumentos): array
    {
        $saida = '';
        $mais = $classe === EmailsComando::class ? [$this->carteiro, static fn() => null] : [];
        $codigo = (new $classe($this->s, static function (string $t) use (&$saida): void {
            $saida .= $t;
        }, ...$mais))->rodar($argumentos);
        $this->assertStringNotContainsString('Ana', $saida);
        $this->assertStringNotContainsString('ana@', $saida);
        return [$codigo, $saida];
    }

    /** The whole day of an operator: invite, send, and look. Without --gravar nothing happens. */
    public function testInvitingAndSending(): void
    {
        $this->usuarioCom('rh', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
        $ana = $this->pessoa('Ana Teste');
        $this->s->pessoas->adicionarEmail($ana, 'ana@exemplo.invalid');
        $this->s->historico->registrar($ana, ['atividade_catalogo_id' => (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'final'"), 'certeza' => 'alocado', 'evento_texto' => 'X', 'ano' => 2098], null);

        [$codigo, $saida] = $this->rodar(ConvidarComando::class, '--campanha=exemplo-2099', '--autor=zzrbac_rh');
        $this->assertSame(Comando::OK, $codigo, $saida);
        $this->assertStringContainsString('SIMULAÇÃO', $saida);
        $this->assertSame([Comando::OK, "Nada para enviar.\n"], $this->rodar(EmailsComando::class, '--enviar'));
        $this->rodar(ConvidarComando::class, '--campanha=exemplo-2099', '--autor=zzrbac_rh', '--gravar');
        [$codigo, $saida] = $this->rodar(EmailsComando::class, '--enviar', '--maximo=5', '--por-minuto=600');
        $this->assertSame(Comando::OK, $codigo);
        $this->assertMatchesRegularExpression('/enviado +1 /', $saida);
        $this->assertCount(1, $this->carteiro->enviados);
        $this->assertMatchesRegularExpression('/enviado +1 /', $this->rodar(EmailsComando::class, '--situacao')[1]);
    }

    /** Somebody of another program, and a user who does not exist, may not invite. */
    public function testInvitingNeedsPermission(): void
    {
        $this->usuarioCom('aero', 'volunteer_manager', ScopeNode::programa('AERO'));
        foreach (['zzrbac_aero', 'ninguem'] as $autor) {
            $this->assertSame(Comando::FALHOU, $this->rodar(ConvidarComando::class, '--campanha=exemplo-2099', "--autor=$autor", '--gravar')[0]);
        }
        $this->assertSame(0, $this->quantas('voluntario_email'));
    }

    /** Trying the reminders out must not use them up: the real run still has them. */
    public function testReminders(): void
    {
        $this->selecionada('Ana Teste');
        $this->esvaziarFila();
        $this->clock->moveTo('2099-02-03 08:00:00');
        $this->assertMatchesRegularExpression('/SIMULAÇÃO.*fila +1\n.*lembrar +1\n/s', $this->rodar(LembretesComando::class)[1]);
        $this->assertMatchesRegularExpression('/GRAVADO.*fila +1\n.*lembrar +1\n/s', $this->rodar(LembretesComando::class, '--gravar')[1]);
        $this->assertMatchesRegularExpression('/GRAVADO.*fila +0\n.*lembrar +0\n/s', $this->rodar(LembretesComando::class, '--gravar')[1]);
        $this->assertSame(['enviado' => 1], $this->enviarFila());
    }

    /** It says which kinds have no period yet, so that nobody thinks they are being deleted. */
    public function testRetention(): void
    {
        $this->s->retencao->definir('mensagens', 90, null);
        [$codigo, $saida] = $this->rodar(RetencaoComando::class);
        $this->assertSame(Comando::OK, $codigo);
        $this->assertStringContainsString('SIMULAÇÃO', $saida);
        $this->assertSame(4, substr_count($saida, 'sem prazo definido: tudo fica'));
        $this->assertStringContainsString('prazo de 90 dias', $saida);
    }

    /** Retention is one setting for every program, so managing one program is not enough to change it. */
    public function testRetentionIsForWhoManagesEverything(): void
    {
        $this->usuarioCom('rh', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
        $arquivo = tempnam(sys_get_temp_dir(), 'cadastro');
        file_put_contents($arquivo, '{"programa": "ZZEXEMPLO", "retencao": {"mensagens": 90}}');
        try {
            [$codigo, $saida] = $this->rodar(CadastroBaseComando::class, "--arquivo=$arquivo", '--autor=zzrbac_rh', '--gravar');
        } finally {
            unlink($arquivo);
        }
        $this->assertSame(Comando::FALHOU, $codigo);
        $this->assertStringContainsString('retenção', $saida);
        $this->assertSame(0, $this->quantas('voluntario_retencao'));
    }

    /** Seeing an e-mail as it arrives, with invented values; and options that make no sense. */
    public function testPreviewAndBadOptions(): void
    {
        [$codigo, $saida] = $this->rodar(EmailsComando::class, '--previa=convite', '--programa=ZZEXEMPLO');
        $this->assertSame(Comando::OK, $codigo);
        $this->assertStringContainsString("Assunto: Seja voluntário: Nacional 2099\n\nOlá, Maria Exemplo!", $saida);
        foreach ([[], ['--enviar', '--maximo=muitos'], ['--mandar']] as $argumentos) {
            $this->assertSame(Comando::USO, $this->rodar(EmailsComando::class, ...$argumentos)[0]);
        }
        $this->assertSame(Comando::FALHOU, $this->rodar(EmailsComando::class, '--previa=nada', '--programa=ZZEXEMPLO')[0]);
    }

    /** When the relay refuses everything, cron must notice: the exit code is not 0. */
    public function testFailingIsNoticed(): void
    {
        $this->inscrever($this->novata('Ana Teste'));
        $this->carteiro->respostas = [\Baja\Util\Entrega::RECUSADA];
        $this->assertSame(Comando::FALHOU, $this->rodar(EmailsComando::class, '--enviar')[0]);
    }
}
