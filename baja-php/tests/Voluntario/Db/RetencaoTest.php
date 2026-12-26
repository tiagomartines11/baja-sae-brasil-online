<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * Deleting what is no longer needed (BAJAAPP-119).
 *
 * The competition ends on 21 March 2099. The periods here are made up for
 * the tests: SAE has not decided the real ones.
 *
 * WHAT MUST STAY. That Ana signed up, how it ended, and what she accepted.
 */
#[Group('voluntarios')]
final class RetencaoTest extends InscricaoDbTestCase
{
    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->selecionada('Ana Teste');
        $this->clock->moveTo('2099-02-01 10:00:00');
        foreach (['alimentacao' => ['restricao' => ['valor' => ['gluten'], 'consentimento' => true]], 'camiseta' => ['tamanho' => 'M', 'cpf' => self::cpf('123123123')]] as $item => $respostas) {
            $this->s->itens->responder($this->item($item), $this->ana, $this->s->itens->formulario($this->item($item), $this->ana)['versao_id'], $respostas);
        }
        $this->enviarFila();
        $this->s->candidaturas->mudar($this->ana, EstadoCandidatura::CONFIRMADO, 'pessoa');
    }

    /** @return array<string, int> kind => rows deleted, only where there were any */
    private function aplicar(string $quando, bool $gravar = true): array
    {
        $this->clock->moveTo($quando);
        return array_filter(array_column(array_map(static fn(string $t, array $r) => [$t, $r['linhas']], array_keys($r = $this->s->retencao->aplicar($gravar)), $r), 1, 0));
    }

    /** SAE set no period: years later everything is still there. */
    public function testWithoutAPeriodNothingIsDeleted(): void
    {
        $this->assertSame([], $this->aplicar('2120-01-01 10:00:00'));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->retencao->definir('sigilosas', 0, null));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->retencao->definir('tudo', 10, null));
    }

    /**
     * Food answers for 30 days after the event. On 20 April nothing goes; on
     * 21 April they do. Trying it out first deletes nothing. Ana's item is
     * still "done": deleted on purpose is not the same as lost.
     */
    public function testSensitiveAnswers(): void
    {
        $this->s->retencao->definir('sigilosas', 30, null);
        $this->assertSame([], $this->aplicar('2099-04-20 10:00:00'));
        $this->assertSame(['sigilosas' => 2], $this->aplicar('2099-04-21 10:00:00', gravar: false));
        $this->assertSame(2, $this->quantas('voluntario_resposta_sigilosa'));
        $this->assertSame(['sigilosas' => 2], $this->aplicar('2099-04-21 10:00:00'));
        $this->assertSame(0, $this->quantas('voluntario_resposta_sigilosa'));
        $this->assertTrue(array_column($this->s->itens->da($this->ana), 'feito', 'codigo')['alimentacao']);
        $this->assertSame([], $this->aplicar('2099-04-22 10:00:00'));
    }

    /** The other kinds, one after the other, each only its own. */
    public function testTheOtherKinds(): void
    {
        $this->s->retencao->definir('logistica', 60, null);
        $this->s->retencao->definir('inscricao', 200, null);
        $this->assertSame(['logistica' => 2], $this->aplicar('2099-06-01 10:00:00'));
        $this->assertSame([1, 1], [$this->quantas('voluntario_envio', 'inscricao_id IS NOT NULL'), $this->quantas('voluntario_envio', 'cadastro_id IS NOT NULL')]);
        // The sign-up form, one period of availability and two preferences.
        $this->assertSame(['inscricao' => 4], $this->aplicar('2099-11-01 10:00:00'));
        $this->assertSame([0, 1], [$this->quantas('voluntario_envio', 'inscricao_id IS NOT NULL'), $this->quantas('voluntario_envio', 'cadastro_id IS NOT NULL')], 'her registration is not about the event: it stays');

        $this->assertSame('confirmado', $this->estado($this->ana));
        $this->assertSame(4, $this->quantas('voluntario_candidatura_mudanca', "candidatura_id = {$this->ana}"));
        $this->assertSame(4, $this->quantas('voluntario_aceite'));
        $this->assertSame('Ana Teste', $this->s->pessoas->nome((int) $this->banco->valor('SELECT pessoa_id FROM pessoa_documento')));
    }

    /** Sent e-mails go; one that is still waiting stays, however old. */
    public function testMessages(): void
    {
        $this->s->retencao->definir('mensagens', 90, null);
        $this->s->fila->colocar('zz:1', 'conta_ligada', 'ZZEXEMPLO', $this->pessoa('Bia Teste'));
        $this->assertSame([], $this->aplicar('2099-04-01 10:00:00'));
        $this->assertSame(['mensagens' => 1], $this->aplicar('2099-06-01 10:00:00'));
        $this->assertSame(['pendente'], $this->banco->coluna('SELECT estado FROM voluntario_email'));
    }
}
