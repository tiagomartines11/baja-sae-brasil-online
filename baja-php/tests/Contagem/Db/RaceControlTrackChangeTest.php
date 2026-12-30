<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Review\RaceControl;
use Baja\Contagem\Review\StateSnapshot;
use Baja\Contagem\Review\TrackChange;
use Baja\Contagem\Service\Clock;
use Baja\Contagem\Service\PublicFeed;

/**
 * "Mudança de pista" on the race control page, and the question "a pista
 * mudou?" that the pages ask when nearly all the cars become late together.
 *
 * THE RACE IN THESE TESTS. Cars 11, 22 and 33 lap in 100 s, from 0:10 to
 * 16:50 (1010 s). At 1100 s the track gets three times slower: they pass at
 * 1200, 1500, 1800, 2100 and 2400 s, 10 s apart, and car 44 joins them,
 * crossing the line for the first time at 1230 s. The pace looks back an
 * hour here, so that it stays at 100 s unless somebody says the track
 * changed.
 *
 * Car 44 never did a lap on the fast track. Against a pace of 100 s its laps
 * of 300 s look like laps with a stop in them, so it has no best lap. With
 * the change recorded, the new pace is known at 1830 s, the lap it began
 * then is a normal one, and its best lap is 5:00.
 *
 * Needs the dev database: run with BAJA_TEST_DB=1 (see DbTestCase).
 */
final class RaceControlTrackChangeTest extends ReviewDbTestCase
{
    use RaceControlForms;

    private const CAR_D = 44;
    private const PREVIEW = 'Muda a melhor volta (BEST) de 1 carro: carro 44, de nenhuma para 5:00.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->executeSql(
            "INSERT INTO equipe (evento_id, equipe_id, escola, escola_curto, cidade, equipe, equipe_curto, estado, presente)
             VALUES (?, ?, 'Escola 44', 'Esc 44', 'Cidade', 'Equipe 44', 'Eq 44', 'SP', 1)",
            [self::EVENTO_ID, self::CAR_D]
        );
        $this->changeSettings(['janela_ritmo_s' => 3600]);
        $this->startRace($this->at(0));
    }

    /** The race above as far as it had gone at $now, with "now" set to that moment and every phone in contact. */
    private function raceUntil(int $now): void
    {
        foreach ([self::CAR_A, self::CAR_B, self::CAR_C, self::CAR_D] as $position => $car) {
            $passes = $car === self::CAR_D ? [] : range(10, 1010, 100);
            foreach ([...$passes, 1200, 1500, 1800, 2100, 2400] as $seconds) {
                $seconds += $seconds >= 1200 ? 10 * $position : $position;
                if ($seconds < $now) {
                    $this->allCountersSee($car, $seconds);
                }
            }
        }
        $this->syncAll($this->at($now));
        Clock::freezeAt($this->at($now));
        $this->recompute();
    }

    /** @return array<string, mixed> what the page posts for a track change at that second of the race */
    private function changeAt(int $seconds): array
    {
        return ['acao' => 'registrar', 'tipo' => Ocorrencia::MUDANCA_PISTA, 'horario' => $this->formTime($seconds)];
    }

    /** Presses the button and answers "yes" to the question, as the page's own form does. */
    private function pressAndConfirm(array $form): string
    {
        $question = $this->questionOf($form);
        $this->press([$question->campo => '1'] + $question->campos + $form);
        return $question->getMessage();
    }

    private function bestOf(int $car): int
    {
        return (int) ($this->publishedData($car)['BEST'] ?? 0);
    }

    /**
     * SITUATION: the controller records the change, corrects its time,
     * cancels it and restores it.
     *
     * EXPECTED: each of the four asks first and says which best laps change,
     * from what to what, and stores nothing until the "yes". What it said is
     * then what was published. The number of laps of every car is the same
     * all along.
     */
    public function testEachActionShowsTheBestLapsItChangesBeforeStoringAnything(): void
    {
        $this->raceUntil(2500);
        $lapsBefore = array_map(fn(int $car): int => (int) $this->publishedData($car)['VOLTAS'], [self::CAR_A, self::CAR_B, self::CAR_C, self::CAR_D]);
        $this->assertSame(0, $this->bestOf(self::CAR_D));

        $question = $this->questionOf($this->changeAt(1100));
        $this->assertStringContainsString(self::PREVIEW, $question->getMessage());
        $this->assertStringContainsString('O número de voltas não muda para nenhum carro.', $question->getMessage());
        $this->assertCount(1, $this->raceControlRows(), 'Only the start: the question stored nothing.');

        $this->pressAndConfirm($this->changeAt(1100));
        $this->assertSame(300, $this->bestOf(self::CAR_D));
        $change = $this->eventInForce(Ocorrencia::MUDANCA_PISTA);
        $this->assertSame($this->at(1100), $change->tsMs);

        // Fifty seconds later the same laps are still whole laps on the new track.
        $said = $this->pressAndConfirm(['acao' => 'corrigir', 'ocorrencia_id' => $change->id, 'horario' => $this->formTime(1150)]);
        $this->assertStringContainsString('Nenhuma melhor volta muda.', $said);
        $corrected = $this->eventInForce(Ocorrencia::MUDANCA_PISTA);
        $this->assertSame($this->at(1150), $corrected->tsMs);

        // Cancelling the correction brings the first time back; cancelling that, no change at all.
        $this->pressAndConfirm(['acao' => 'cancelar', 'ocorrencia_id' => $corrected->id]);
        $this->assertSame($this->at(1100), $this->eventInForce(Ocorrencia::MUDANCA_PISTA)->tsMs);
        $said = $this->pressAndConfirm(['acao' => 'cancelar', 'ocorrencia_id' => $change->id]);
        $this->assertStringContainsString('carro 44, de 5:00 para nenhuma', $said);
        $this->assertSame(0, $this->bestOf(self::CAR_D));

        $said = $this->pressAndConfirm(['acao' => 'restaurar', 'ocorrencia_id' => $change->id]);
        $this->assertStringContainsString(self::PREVIEW, $said);
        $this->assertSame(300, $this->bestOf(self::CAR_D));

        $lapsAfter = array_map(fn(int $car): int => (int) $this->publishedData($car)['VOLTAS'], [self::CAR_A, self::CAR_B, self::CAR_C, self::CAR_D]);
        $this->assertSame($lapsBefore, $lapsAfter);
    }

    /**
     * SITUATION: the controller reads the question; before they confirm,
     * passes arrive that change which best laps would move. Or the form
     * comes with a "yes" and no list at all.
     *
     * EXPECTED: that "yes" was to another list, so it is asked again, with
     * the new one. Nothing is stored.
     */
    public function testAYesToAnOldListAsksAgain(): void
    {
        $this->raceUntil(2110);
        $question = $this->questionOf($this->changeAt(1100));
        $this->assertStringContainsString('Nenhuma melhor volta muda.', $question->getMessage());

        $this->allCountersSee(self::CAR_D, 2130);
        $this->syncAll($this->at(2140));
        Clock::freezeAt($this->at(2140));
        $second = $this->questionOf([$question->campo => '1'] + $question->campos + $this->changeAt(1100));
        $this->assertStringContainsString(self::PREVIEW, $second->getMessage());

        $this->questionOf([TrackChange::CAMPO_CONFIRMAR => '1'] + $this->changeAt(1100));
        $this->assertCount(1, $this->raceControlRows());
    }

    /**
     * SITUATION: the button is pressed with the time left empty, and the
     * person takes 40 seconds to read the question.
     *
     * EXPECTED: the change is stored at the moment of the click.
     */
    public function testTheMomentOfTheClickSurvivesTheQuestion(): void
    {
        $this->raceUntil(1300);
        $form = ['acao' => 'registrar', 'tipo' => Ocorrencia::MUDANCA_PISTA, 'horario' => ''];
        $question = $this->questionOf($form);
        Clock::freezeAt($this->at(1340));
        $this->press([$question->campo => '1'] + $question->campos + $form);
        $this->assertSame($this->at(1300), $this->eventInForce(Ocorrencia::MUDANCA_PISTA)->tsMs);
    }

    /**
     * SITUATION: changes that make no sense: before the start, in the
     * future, after the finish, and the same one twice (two people answered
     * the same question).
     *
     * EXPECTED: each is refused with a sentence that says why. A second
     * change some minutes later is accepted.
     */
    public function testChangesThatMakeNoSenseAreRefused(): void
    {
        $this->raceUntil(1300);
        $this->assertStringContainsString('anterior à largada', $this->refusalOf($this->changeAt(-60)));
        $this->assertStringContainsString('está no futuro', $this->refusalOf($this->changeAt(1400)));

        $this->pressAndConfirm($this->changeAt(1000));
        $this->assertStringContainsString('Já há uma mudança de pista registrada', $this->refusalOf($this->changeAt(1030)));
        $this->pressAndConfirm($this->changeAt(1200));
        $this->assertCount(2, $this->engineTimeline()->trackChanges);

        $this->press(['acao' => 'registrar', 'tipo' => 'encerramento', 'horario' => $this->formTime(1250), 'confirmar' => '1']);
        $this->assertStringContainsString('não cabe mudança de pista depois disso', $this->refusalOf($this->changeAt(1290)));
    }

    /**
     * SITUATION: at 1400 s everybody has become late and nobody told the
     * system why.
     *
     * EXPECTED: both pages ask, with the moment the slowdown began (1161 s,
     * when car 11 became late) as the time proposed. The review page's
     * state carries it in the full answer and in the small "inalterado" one.
     * The cars are "correndo".
     */
    public function testThePagesAskWhenNearlyAllTheCarsAreLateTogether(): void
    {
        $this->raceUntil(1400);
        $state = $this->freshScreen();
        $this->assertSame(['atraso_em_massa_desde_ms' => $this->at(1161), 'aprendendo_desde_ms' => null], $state['corrida']['pista']);
        $this->assertSame($state['corrida'], StateSnapshot::unchanged($this->service, $this->service->snapshot(), null)['corrida']);
        foreach ($state['carros'] as $car) {
            $this->assertSame('correndo', $car['status'], 'Car ' . $car['carro']);
        }

        // Race control asks in its own HTML, with the two answers as forms.
        // (The page runs in another process, by the real clock: long after
        // the ten minutes, so the forms are asked of the function it calls.)
        $forms = TrackChange::answerForms('contagem_controle.php?p=ZZL', '', TrackChange::PAGINA_CONTROLE, $this->at(1161));
        $this->assertStringContainsString('name="tipo" value="mudanca_pista"', $forms);
        $this->assertStringContainsString('name="tipo" value="pista_nao_mudou"', $forms);
        $this->assertStringContainsString('value="' . $this->at(1161) . '"', $forms);
    }

    /**
     * SITUATION: somebody answers "Não mudou" on the review page.
     *
     * EXPECTED: it is stored at once, with no question: it cannot change a
     * best lap, and none changes. The page stops asking and the late cars
     * show as late. Cancelling the answer in race control brings the
     * question back. The answer never stands in the way of another event.
     */
    public function testTheAnswerThatNothingChanged(): void
    {
        $this->raceUntil(1400);
        $cars = [self::CAR_A, self::CAR_B, self::CAR_C, self::CAR_D];
        $bestBefore = array_map(fn(int $car): int => $this->bestOf($car), $cars);

        $form = ['acao' => 'registrar', 'tipo' => Ocorrencia::PISTA_NAO_MUDOU, TrackChange::CAMPO_PAGINA => TrackChange::PAGINA_REVISAO];
        $this->press($form);
        $this->assertSame('contagem_revisao.php', TrackChange::pageToReturnTo($form));
        Clock::freezeAt($this->at(1401));
        $state = $this->freshScreen();
        $this->assertNull($state['corrida']['pista']['atraso_em_massa_desde_ms']);
        $this->assertSame('atrasado', $this->carRow($state, self::CAR_A)['status']);
        $this->assertSame($bestBefore, array_map(fn(int $car): int => $this->bestOf($car), $cars));

        $answer = $this->eventInForce(Ocorrencia::PISTA_NAO_MUDOU);
        $this->press(['acao' => 'registrar', 'tipo' => 'encerramento', 'horario' => $this->formTime(1390), 'confirmar' => '1']);
        $this->press(['acao' => 'cancelar', 'ocorrencia_id' => $this->eventInForce(Ocorrencia::ENCERRAMENTO)->id]);
        $this->press(['acao' => 'cancelar', 'ocorrencia_id' => $answer->id]);
        $this->assertNotNull($this->freshScreen()['corrida']['pista']['atraso_em_massa_desde_ms']);
    }

    /**
     * SITUATION: the answer is "Mudança de pista", from the review page's
     * form: no time typed, the proposed moment in a hidden field.
     *
     * EXPECTED: stored at the proposed moment. The review page then says the
     * new pace is being learned, and the public feed gives no expected lap
     * meanwhile. Once the pace is known, both are back to normal.
     */
    public function testTheAnswerThatTheTrackChanged(): void
    {
        $this->raceUntil(1400);
        $form = ['acao' => 'registrar', 'tipo' => Ocorrencia::MUDANCA_PISTA, TrackChange::CAMPO_INSTANTE => (string) $this->at(1160)];
        $this->pressAndConfirm($form);
        $state = $this->freshScreen();
        $this->assertSame(['atraso_em_massa_desde_ms' => null, 'aprendendo_desde_ms' => $this->at(1160)], $state['corrida']['pista']);
        $this->assertSame([null], $this->expectedLapsInTheFeed());
    }

    /** @return array<int, ?int> the different values of `volta_esperada_ms` in the public feed */
    private function expectedLapsInTheFeed(): array
    {
        $redis = \Baja\Contagem\Service\RedisClient::get();
        $redis?->del('contagem:' . self::EVENTO_ID . ':' . self::PROVA_ID . ':feed');
        $feed = json_decode((string) PublicFeed::jsonFor(self::EVENTO_ID, self::PROVA_ID), true);
        return array_values(array_unique(array_column($feed['carros'], 'volta_esperada_ms')));
    }

    /**
     * SITUATION: a form with an address of its own where the page to go back
     * to belongs.
     *
     * EXPECTED: only the two known pages are ever used.
     */
    public function testOnlyKnownPagesAreReturnedTo(): void
    {
        foreach (['https://example.org/', '//example.org', '', ['x']] as $value) {
            $this->assertSame('contagem_controle.php', TrackChange::pageToReturnTo([TrackChange::CAMPO_PAGINA => $value]));
        }
    }

    /**
     * SITUATION: both pages are opened, in a race with a change recorded.
     *
     * EXPECTED: they are drawn without an error. Race control has the new
     * button and the event in its list; the review page has the hidden
     * notice with both answers, ready for its script.
     */
    public function testBothPagesAreDrawn(): void
    {
        $this->raceUntil(2500);
        $this->pressAndConfirm($this->changeAt(1100));
        $user = self::USER_PREFIX . 'controle';
        $this->createUser($user, ['index', self::EVENTO_ID . '_' . self::PROVA_ID]);
        $control = html_entity_decode($this->renderJuizPage('contagem_controle.php', $user, ['p' => self::PROVA_ID]), ENT_QUOTES);
        $this->assertStringContainsString('<button type="submit" class="botao-grande ">Mudança de pista</button>', $control);
        $this->assertStringContainsString('<td>Mudança de pista</td>', $control);
        $this->assertStringContainsString('class="ritmo-mudanca"', $control);

        $review = $this->renderJuizPage('contagem_revisao.php', $user, ['p' => self::PROVA_ID]);
        $this->assertStringContainsString('<div class="revisao-aviso aviso-pista oculto" id="aviso-pista" role="alert">', $review);
        $this->assertSame(2, substr_count($review, 'name="voltar_para" value="revisao"'));
    }

    /** Every type of race event has a label for the list and a sentence for "it was recorded". */
    public function testTheNewTypesHaveTheirTexts(): void
    {
        foreach ([Ocorrencia::MUDANCA_PISTA, Ocorrencia::PISTA_NAO_MUDOU] as $tipo) {
            $this->assertArrayHasKey($tipo, RaceControl::EVENT_LABELS);
            $this->assertArrayHasKey($tipo, RaceControl::MESSAGES);
        }
    }
}
