<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use Baja\Contagem\Sync\DeviceTokens;
use Baja\Evento\EventLocked;

/**
 * The lap counting pages of an event that has ended (BAJAAPP-160), through
 * the real web server: they open and can be read, and no button does anything.
 *
 * See HttpAccessTest for why some tests go through HTTP and how the login works.
 */
final class EndedEventPagesTest extends ReviewDbTestCase
{
    use HttpBrowser;

    private const NOTICE = 'Este evento terminou. A contagem pode ser consultada e exportada';

    /** @var array<string, string> */
    private array $cookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startRace($this->at(0));
        $this->grant(self::CONTROLLER, '00NE_ZZL');
        $this->cookies = $this->loginAndGetCookies(self::CONTROLLER);
    }

    private function endTheEvent(): void
    {
        $this->executeSql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?', [self::EVENTO_ID]);
    }

    private function csrfIn(string $html): string
    {
        $this->assertSame(1, preg_match('/(?:name="_csrf" value|data-csrf)="([^"]+)"/', $html, $found), 'The page has a CSRF token.');
        return $found[1];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> page => an action of it that works while the event is on */
    public static function actions(): array
    {
        return [
            'race control' => ['contagem_controle.php', ['acao' => 'registrar', 'tipo' => 'bandeira_vermelha', 'confirmar' => '1']],
            'sources' => ['contagem_fontes.php', ['acao' => 'criar_fonte', 'nome' => 'Contagem 4', 'tipo' => 'manual', 'qualidade_tempo' => 'humana']],
            'users' => ['contagem_contadores.php', ['acao' => 'box_adicionar', 'usuario' => self::COUNTER]],
            'hub' => ['contagem.php', ['acao' => 'marcar_aptos']],
        ];
    }

    /**
     * SITUATION: the controller had the page open when the event ended, and
     * presses a button.
     *
     * EXPECTED: the page says that the event has ended, stores nothing, and
     * from then on is shown with the notice and its buttons switched off.
     *
     * @param array<string, string> $fields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('actions')]
    public function testAnActionIsRefusedInThePagesOwnWords(string $page, array $fields): void
    {
        $path = '/00NE/' . $page . '?p=ZZL';
        // The hub has its form only with a classification field; the token is the same on every page.
        $open = $this->get('/00NE/contagem_controle.php?p=ZZL', $this->cookies);
        $this->assertSame(200, $open['status']);
        $this->assertStringNotContainsString(self::NOTICE, $open['body']);
        $this->endTheEvent();
        $rows = fn(): array => [
            $this->countRows('contagem_ocorrencia', 'evento_id = ?', [self::EVENTO_ID]),
            $this->countRows('contagem_fonte', 'evento_id = ?', [self::EVENTO_ID]),
            $this->countRows('input', 'evento_id = ?', [self::EVENTO_ID]),
        ];
        $before = $rows();

        $answer = $this->request('POST', $path, $this->cookies, http_build_query($fields + ['_csrf' => $this->csrfIn($open['body'])]),
            self::JUIZ_SITE, ['Content-Type: application/x-www-form-urlencoded']);

        $this->assertSame(200, $answer['status']);
        $this->assertStringContainsString(EventLocked::MESSAGE, $answer['body']);
        $this->assertStringContainsString(self::NOTICE, $answer['body']);
        $this->assertStringContainsString('control.disabled = true', $answer['body']);
        $this->assertSame($before, $rows());
    }

    /**
     * SITUATION: a reviewer presses a decision a moment after the end.
     *
     * EXPECTED: 409 with the reason, as JSON and without a state; and the
     * state the screen polls says the event has ended, so it switches its
     * buttons off.
     */
    public function testTheReviewScreenIsToldAsJson(): void
    {
        $entry = $this->addEntry($this->fontes[0], self::CAR_A, $this->at(60));
        $review = $this->get('/00NE/contagem_revisao.php?p=ZZL', $this->cookies);
        $this->assertStringContainsString('class="contagem-aviso oculto" id="faixa-evento-terminado"', $review['body']);
        $this->endTheEvent();

        $answer = $this->request('POST', '/00NE/contagem_decidir.php?p=ZZL', $this->cookies,
            (string) json_encode(['decisao' => ['tipo' => 'anular', 'passagem_id' => $entry]]), self::JUIZ_SITE,
            ['Content-Type: application/json', 'X-Contagem-Csrf: ' . $this->csrfIn($review['body'])]);

        $this->assertSame(409, $answer['status']);
        $this->assertSame(['erro' => 'evento_finalizado', 'mensagem' => EventLocked::MESSAGE], json_decode($answer['body'], true));
        $this->assertSame(0, $this->countRows('contagem_decisao', 'evento_id = ?', [self::EVENTO_ID]));
        $state = json_decode($this->get('/00NE/contagem_estado.php?p=ZZL', $this->cookies)['body'], true);
        $this->assertTrue($state['evento_finalizado']);
        $after = $this->get('/00NE/contagem_revisao.php?p=ZZL', $this->cookies);
        $this->assertStringContainsString('class="contagem-aviso" id="faixa-evento-terminado"', $after['body']);
    }

    /**
     * SITUATION: a phone closed at the end of the event is opened later, on
     * the count page and on the pit log.
     *
     * EXPECTED: both pages open (what the phone holds is offered from them),
     * no new token is issued, and nothing is created.
     */
    public function testThePhonePagesOpenAndIssueNoToken(): void
    {
        $fonteId = (int) $this->fontes[0]->getFonteId();
        DeviceTokens::boxSourceFor($this->prova);
        $this->endTheEvent();
        $devices = fn(): int => $this->countRows('contagem_dispositivo', 'fonte_id IN (SELECT fonte_id FROM contagem_fonte WHERE evento_id = ?)', [self::EVENTO_ID]);
        $before = $devices();

        foreach (['contagem_contar.php?p=ZZL&f=' . $fonteId, 'contagem_box.php?p=ZZL'] as $page) {
            $answer = $this->get('/00NE/' . $page, $this->cookies);
            $this->assertSame(200, $answer['status'], $page);
            $this->assertStringContainsString('id="contagem-config"', $answer['body'], $page);
        }
        foreach (['f=' . $fonteId, 'box=1'] as $target) {
            $answer = $this->request('POST', '/00NE/contagem_dispositivo.php?p=ZZL&' . $target, $this->cookies, '');
            $this->assertSame([409, ['erro' => 'evento_finalizado']], [$answer['status'], json_decode($answer['body'], true)], $target);
        }
        $this->assertSame($before, $devices());
    }

    /** The pit log was never opened in this event: opening it now does not create its source. */
    public function testOpeningThePitLogCreatesNoSource(): void
    {
        $this->endTheEvent();

        $answer = $this->get('/00NE/contagem_box.php?p=ZZL', $this->cookies);

        $this->assertStringContainsString('Este evento terminou', $answer['body']);
        $this->assertSame(3, $this->countRows('contagem_fonte', 'evento_id = ?', [self::EVENTO_ID]));
    }
}
