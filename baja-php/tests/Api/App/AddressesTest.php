<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Api\App\Endpoints;

/**
 * Which addresses answer, and that they always answer in JSON. Every call
 * made with api() is checked for that (AppHttpTestCase).
 */
final class AddressesTest extends AppHttpTestCase
{
    /**
     * Every address with every method, logged in or not: refused or not, it is
     * JSON. New endpoints are included by themselves. Each address only once,
     * though several endpoints may share it: juiz1 may only save 120 times a
     * minute (Limits), and the tests after this one need some of them.
     */
    public function testNoEndpointEverAnswersHtml(): void
    {
        $visitor = new \Baja\Tests\Auth\Http\Browser();
        $this->logInToTheApp($this->browser, 'juiz1');
        foreach (array_unique(array_column(Endpoints::all(), 'path')) as $address) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
                foreach ([$visitor, $this->browser] as $browser) {
                    $this->api($browser, $method, $address);
                    $this->api($browser, $method, $address . '?nada=1');
                }
            }
        }
    }

    /** Addresses that do not exist, those of the test-only endpoints among them. */
    public function testUnknownAddressesAnswerNotFound(): void
    {
        foreach (['/api/app/', '/api/app/nada', '/api/app/test/save', '/api/app/test/open', '/api/app/session/', '/api/app/session.php', '/api/app//session/x', '/api/app/%3Cb%3E'] as $address) {
            $answer = $this->api($this->browser, 'GET', $address);
            $this->assertSame([404, 'not_found'], [$answer['status'], $answer['json']['code']], $address);
        }
    }

    /** nginx refuses a body over 1 MB before PHP sees it. That page must be JSON too. */
    public function testAnEnormousBodyIsRefusedInJson(): void
    {
        $answer = $this->api($this->browser, 'POST', self::LOGOUT, str_repeat('x', 1_100_000), ['Content-Type: application/json', 'Expect:']);
        $this->assertSame([413, 'too_large'], [$answer['status'], $answer['json']['code']]);
    }

    /** The public API's host is for programs, with no login. The logged-in API must not be there. */
    public function testThePublicApiHostDoesNotServeIt(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        foreach (['/api/app/session', '/app/session', '/app-api/index.php', '/../app-api/index.php'] as $address) {
            $response = $this->browser->request('GET', 'http://api.baja.local' . $address);
            $this->assertNotSame(200, $response['status'], $address);
            $this->assertStringNotContainsString('juiz1', $response['body'], $address);
        }
    }
}
