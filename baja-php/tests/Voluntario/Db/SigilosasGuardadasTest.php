<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\SigilosasGuardadas;
use PHPUnit\Framework\Attributes\Group;

/**
 * "Guardar para o próximo evento" (BAJAAPP-119): Ana may ask us to keep her
 * diet, so that she does not type it again next year. She has to tick it
 * each time. A year here is 365 days, the longest period made up for these
 * tests: SAE has not decided the real one.
 */
#[Group('voluntarios')]
final class SigilosasGuardadasTest extends InscricaoDbTestCase
{
    private int $ana;
    private int $candidatura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->candidatura = $this->selecionada('Ana Teste');
        $this->ana = (int) $this->banco->valor("SELECT pessoa_id FROM pessoa WHERE nome = 'Ana Teste'");
        $this->s->retencao->definir(SigilosasGuardadas::RETENCAO, 365, null);
    }

    private function comer(array $restricao, bool $guardar, ?string $outra = null): void
    {
        $item = $this->item('alimentacao');
        $entrada = ['restricao' => ['valor' => $restricao, 'consentimento' => true]] + ($outra === null ? [] : ['restricao-outra' => ['valor' => $outra, 'consentimento' => true]]);
        $this->s->itens->responder($item, $this->candidatura, $this->s->itens->formulario($item, $this->candidatura)['versao_id'], $entrada, $guardar);
    }

    /** What Ana's own page starts with. */
    private function tela(): array
    {
        return $this->s->itens->preenchimento($this->item('alimentacao'), $this->candidatura);
    }

    /** The next event: what she answered for the last one is not there, only what she kept. */
    private function proximoEvento(string $dia = '2099-12-01'): void
    {
        $this->clock->moveTo("$dia 10:00:00");
        $this->banco->executar('DELETE FROM voluntario_envio WHERE item_id IS NOT NULL');
    }

    /** She ticks it. Next year her page comes filled in, and it counts for nothing until she sends it. */
    public function testKeptAndConfirmed(): void
    {
        $this->assertSame([[], null, true, false], [$this->tela()['sigilosas'], $this->tela()['sigilosas_de'], $this->tela()['pode_guardar'], $this->s->guardadas->tem($this->ana)]);
        $this->comer(['gluten', 'outra'], true, 'Alergia inventada');
        $this->assertSame('este_evento', $this->tela()['sigilosas_de']);
        $this->proximoEvento();

        $tela = $this->tela();
        $this->assertSame([['restricao' => ['gluten', 'outra'], 'restricao-outra' => 'Alergia inventada'], 'guardadas'], [$tela['sigilosas'], $tela['sigilosas_de']]);
        $this->assertFalse(array_column($this->s->itens->da($this->candidatura), 'feito', 'codigo')['alimentacao'], 'not answered yet');
        $this->assertSame(['responderam' => 0, 'sem_resposta' => 1, 'perguntas' => []], $this->s->itens->totais($this->item('alimentacao')), 'and the kitchen does not see it');
        $this->comer($tela['sigilosas']['restricao'], false, $tela['sigilosas']['restricao-outra']);
        $this->assertTrue(array_column($this->s->itens->da($this->candidatura), 'feito', 'codigo')['alimentacao']);
    }

    /** Not ticked: nothing is kept, and what was kept before goes too. Ticked again: only the newest. */
    public function testOnlyTheNewestAndOnlyWhenTicked(): void
    {
        $this->comer(['gluten'], false);
        $this->assertFalse($this->s->guardadas->tem($this->ana));
        $this->comer(['gluten', 'outra'], true, 'Alergia inventada');
        $this->comer(['vegana'], true);
        $this->proximoEvento();
        $this->assertSame(['restricao' => ['vegana']], $this->tela()['sigilosas']);
        $this->comer(['vegana'], false);
        $this->assertFalse($this->s->guardadas->tem($this->ana));
    }

    /** She changes her mind. What she answered for this event stays: the kitchen still needs it. */
    public function testDeletingWhatWasKept(): void
    {
        $this->comer(['gluten'], true);
        $this->s->guardadas->apagar($this->ana);
        $this->assertFalse($this->s->guardadas->tem($this->ana));
        $this->assertSame(['restricao' => ['gluten']], $this->tela()['sigilosas']);
        $this->proximoEvento();
        $this->assertSame([], $this->tela()['sigilosas']);
    }

    /** She takes back the consent, given under a newer version of the text. What was kept under the old one goes as well. */
    public function testTakingConsentBackDeletesIt(): void
    {
        $this->comer(['gluten'], true);
        $novo = $this->s->textos->salvar('ZZEXEMPLO', 'consentimento-alimentar', '3', ['titulo' => 'Outro texto', 'corpo' => 'Outro.'], null);
        $this->s->envios->retirarConsentimento([$this->ana], $novo);
        $this->assertFalse($this->s->guardadas->tem($this->ana));
    }

    /**
     * Kept on 10 January for 365 days. On the last day it is still there; a
     * second later the page does not show it, even before the daily command
     * deletes it.
     */
    public function testTheLongestPeriod(): void
    {
        $this->comer(['gluten'], true);
        $this->proximoEvento('2100-01-10');
        $this->assertSame('guardadas', $this->tela()['sigilosas_de']);
        $this->assertSame(0, $this->s->retencao->aplicar(true)[SigilosasGuardadas::RETENCAO]['linhas']);
        $this->clock->moveTo('2100-01-10 10:00:01');
        $this->assertSame([[], true], [$this->tela()['sigilosas'], $this->s->guardadas->tem($this->ana)]);
        $this->assertSame(1, $this->s->retencao->aplicar(true)[SigilosasGuardadas::RETENCAO]['linhas']);
        $this->assertFalse($this->s->guardadas->tem($this->ana));
    }

    /** SAE has not set the period: the choice is not offered, and a page that sends it anyway keeps nothing. */
    public function testWithoutAPeriodNothingIsKept(): void
    {
        $this->banco->executar('DELETE FROM voluntario_retencao');
        $this->assertFalse($this->tela()['pode_guardar']);
        $this->comer(['gluten'], true);
        $this->assertSame(0, $this->quantas('voluntario_sigilosa_guardada'));
    }

    /**
     * "Sem glúten" was taken out of the form. Ana had kept that and "vegana".
     * Showing only "vegana" would look right, and she would confirm it
     * without noticing. So the question comes blank.
     */
    public function testAnOptionThatIsGone(): void
    {
        $this->comer(['vegana', 'gluten'], true);
        $dados = self::exemplo('inscricao.json');
        foreach ($dados['formularios'] as &$f) {
            if ($f['codigo'] === 'alimentacao') {
                $f['secoes'][0]['perguntas'][0]['opcoes'] = array_values(array_filter($f['secoes'][0]['perguntas'][0]['opcoes'], static fn(array $o) => $o['codigo'] !== 'gluten'));
            }
        }
        $this->carregar($dados);
        $this->proximoEvento();
        $this->assertSame([], $this->tela()['sigilosas']);
    }

    /** Encrypted, and tied to her: copied to Bia's record it does not open. */
    public function testNotReadableInTheDatabase(): void
    {
        $this->comer(['outra'], true, 'Alergia inventada');
        $this->assertStringNotContainsString('Alergia', json_encode($this->banco->linhas('SELECT * FROM voluntario_sigilosa_guardada')));
        $this->proximoEvento();
        $bia = $this->pessoa('Bia Teste');
        $this->banco->executar('UPDATE voluntario_sigilosa_guardada SET pessoa_id = ?', [$bia]);
        $perguntas = [['codigo' => 'restricao', 'sensivel' => true, 'tipo' => 'varias', 'opcoes' => []]];
        $this->recusa(Recusado::SEM_CHAVE, fn() => $this->s->guardadas->daPropriaPessoa($bia, 'ZZEXEMPLO', $perguntas));
    }

    /** The other questions come filled in as well, and the CPF only as a mask. Nothing is offered to keep where nothing is sensitive. */
    public function testAnOrdinaryItem(): void
    {
        $item = $this->item('camiseta');
        $this->assertSame([[], null], array_slice(array_values($this->s->itens->preenchimento($item, $this->candidatura)), 0, 2));
        $this->s->itens->responder($item, $this->candidatura, $this->s->itens->formulario($item, $this->candidatura)['versao_id'], ['tamanho' => 'G', 'noites' => ['2099-03-19'], 'cpf' => self::cpf('123123123')], true);
        $tela = $this->s->itens->preenchimento($item, $this->candidatura);
        $this->assertSame(['tamanho' => 'G', 'noites' => ['2099-03-19']], $tela['valores']);
        $this->assertStringNotContainsString('123123', preg_replace('/\D/', '', (string) $tela['cpf']));
        $this->assertNotNull($tela['cpf']);
        $this->assertFalse($tela['pode_guardar']);
        $this->assertFalse($this->s->guardadas->tem($this->ana));
    }
}
