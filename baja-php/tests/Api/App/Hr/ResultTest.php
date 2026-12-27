<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a volunteer reads and does about the result of the selection, on their
 * own page. HR runs, approves and publishes a real selection here.
 *
 * Which result each person gets is tested in ResultadoTest and MotorTest.
 */
#[Group('voluntarios')]
final class ResultTest extends HrApiTestCase
{
    private const RULE = ['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => 'Quem se formou há menos de 2 anos não participa.'];
    private const SIGNUP = 'signup?event=' . self::EVENT;
    private const CONFIRM = 'signup/confirm?event=' . self::EVENT;

    private Caller $ana;
    private Caller $caio;
    private Caller $duda;

    /**
     * Three people signed up, and HR approved a selection. Nobody knows it yet:
     *
     *     Ana    selected
     *     Caio   graduated last year: the rule keeps him out
     *     Duda   signed up after it was approved, so she is on the waitlist
     */
    protected function setUp(): void
    {
        parent::setUp();
        [$this->ana, $this->caio] = [$this->signedUp('Ana Teste'), $this->signedUp('Caio Teste')];
        $graduated = $this->saveCard($this->caio, 'education', ['items' => [['level' => 'graduacao', 'course' => null, 'school' => null, 'finished' => true, 'year' => 2098]]]);
        $this->assertSame(200, $graduated->status, (string) json_encode($graduated->body));
        $hr = $this->hr()->user;
        foreach ([$this->ana, $this->caio] as $caller) {
            $registration = $this->registrationOf($caller);
            $this->clearRelation($registration);
            $this->s->analiseCadastros->aprovar($registration, $this->rank('assessor'), $hr, semCpf: true);
        }
        $this->s->ajustes->mudarHoras($this->rodada, '14:00', '17:00', $hr);
        $this->s->ajustes->mudarLimite($this->rodada, 10, $hr);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, ['elegibilidade' => [self::RULE]], $hr), $hr);
        $activity = (int) $this->banco->valor("SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = 'projeto'", [$this->rodada]);
        $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$activity], 'dia' => '2099-03-20', 'quantidade' => 1], $hr);
        $selection = $this->s->selecoes->rodar($this->rodada, $hr);
        $this->s->selecoes->aprovar($selection, $hr, $this->s->selecoes->ler($selection, $hr)['impressao']);
        $this->duda = $this->signedUp('Duda Teste');
    }

    /** What they read about the competition. @return array<string, mixed> */
    private function part(Caller $caller): array
    {
        return array_column($this->get($caller, self::SIGNUP)->body['signup']['parts'], null, 'code')['presencial'];
    }

    private function confirm(Caller $caller, mixed $part = 'presencial'): Answer
    {
        return $this->post($caller, self::CONFIRM, ['part' => $part]);
    }

    /** All three read the same, letter by letter, and trying to confirm tells none of them anything. */
    public function testBeforeItIsPublishedNothingGivesItAway(): void
    {
        $this->assertSame(['inscrito', null, null], [$this->part($this->ana)['state'], $this->part($this->ana)['explanation'], $this->part($this->ana)['confirm']]);
        $this->assertSame($this->part($this->ana), $this->part($this->caio));
        $this->assertSame($this->part($this->ana), $this->part($this->duda));
        $refused = $this->confirm($this->ana);
        $this->assertRefused(409, 'not_possible_now', $refused);
        $this->assertEquals($refused, $this->confirm($this->caio));
        $this->assertEquals($refused, $this->confirm($this->duda));
        $this->assertSame('inscrito', $this->part($this->ana)['state']);
    }

    /** Caio reads the sentence HR wrote for that rule. The reason HR sees is another text, and is not in the answer. */
    public function testWhoARuleKeepsOutReadsWhy(): void
    {
        $this->publicar();
        $this->assertSame(['nao_elegivel', 'Não elegível', self::RULE['texto_publico'], null], array_map(fn(string $key): ?string => $this->part($this->caio)[$key], ['state', 'label', 'explanation', 'confirm']));
        $inside = (string) $this->banco->valor("SELECT motivo FROM voluntario_selecao_candidato WHERE resultado = 'nao_elegivel'");
        $this->assertNotSame('', $inside);
        $this->assertNotSame(self::RULE['texto_publico'], $inside);
        $this->assertStringNotContainsString($inside, (string) json_encode([$this->get($this->caio)->body, $this->get($this->caio, self::SIGNUP)->body], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['lista_de_espera', null, null], [$this->part($this->duda)['state'], $this->part($this->duda)['explanation'], $this->part($this->duda)['confirm']]);
        $this->assertRefused(409, 'not_possible_now', $this->confirm($this->caio));
        $this->assertRefused(409, 'not_possible_now', $this->confirm($this->duda));
    }

    /** Ana confirms, on the phone and again on the computer. Then she cannot go after all, and there is nothing left to confirm. */
    public function testConfirmingAndThenNotBeingAbleToGo(): void
    {
        $this->publicar();
        $this->assertFalse($this->part($this->ana)['confirm']['is_late']);
        $this->assertNotNull($this->part($this->ana)['confirm']['deadline']);
        $this->assertRefused(422, 'invalid_fields', $this->confirm($this->ana, null));
        $this->assertRefused(404, 'not_found', $this->confirm($this->ana, 'nao-existe'));
        for ($i = 0; $i < 2; $i++) {
            $answer = $this->confirm($this->ana);
            $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
            $this->assertSame(['confirmado', null], [$answer->body['signup']['parts'][0]['state'], $answer->body['signup']['parts'][0]['confirm']]);
        }
        $left = $this->post($this->ana, 'signup/withdraw?event=' . self::EVENT, ['part' => 'presencial']);
        $this->assertSame(['desistiu', null], [$left->body['signup']['parts'][0]['state'], $left->body['signup']['parts'][0]['confirm']]);
        $this->assertRefused(409, 'not_possible_now', $this->confirm($this->ana));
    }

    /** A deadline cancels nothing by itself: a day late, she still confirms. */
    public function testConfirmingLate(): void
    {
        $this->publicar();
        $this->banco->executar("UPDATE voluntario_item SET prazo = '2099-02-10 23:59:59' WHERE rodada_id = ? AND tipo = 'confirmacao'", [$this->rodada]);
        $this->clock->moveTo('2099-02-12 10:00:00');
        $this->assertTrue($this->part($this->ana)['confirm']['is_late']);
        $this->assertSame(200, $this->confirm($this->ana)->status);
        $this->assertSame('confirmado', $this->part($this->ana)['state']);
    }

    /** Somebody who is not in this event names a part of it: the same answer as for one that does not exist. */
    public function testNobodyConfirmsForSomebodyElse(): void
    {
        $this->publicar();
        $other = $this->registered('Eva Teste');
        $this->assertRefused(404, 'not_found', $this->confirm($other));
        $this->assertSame('selecionado', $this->part($this->ana)['state']);
    }
}
