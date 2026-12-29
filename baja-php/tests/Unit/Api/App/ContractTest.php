<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Endpoints;
use Baja\Api\Resultados\ApiError as ResultadosApiError;
use Baja\Tests\Support\AppContract;
use PHPUnit\Framework\TestCase;

/**
 * The code and the written contract (docs/app-api.yaml) list the same
 * endpoints, open to the same people.
 *
 * The app's code is generated from the contract, and whoever reviews a new
 * endpoint reads there who may call it. A contract that is almost right is
 * worse than none, so any difference fails here. If this test fails after
 * you added an endpoint, the contract is probably missing its entry.
 */
final class ContractTest extends TestCase
{
    private const METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    public function testTheContractHasExactlyTheRealEndpointsAndWhoMayCallEach(): void
    {
        $code = [];
        foreach (Endpoints::all() as $endpoint) {
            $address = $endpoint->method . ' ' . $endpoint->path;
            $this->assertArrayNotHasKey($address, $code, "$address is listed twice");
            $code[$address] = $endpoint->access->name;
        }
        $contract = [];
        foreach (AppContract::document()['paths'] as $path => $operations) {
            foreach (array_intersect_key($operations, array_flip(self::METHODS)) as $method => $operation) {
                $contract[strtoupper($method) . ' ' . $path] = $operation['x-access'] ?? 'x-access is missing';
            }
        }
        ksort($code);
        ksort($contract);
        $this->assertSame($code, $contract);
    }

    /** Same names, patterns and "required" for what goes in the address. */
    public function testTheContractHasTheParametersOfEachAddress(): void
    {
        foreach (Endpoints::all() as $endpoint) {
            $expected = [];
            foreach ($endpoint->parameters() as $name => [$pattern, $required]) {
                $expected[$name] = [trim($pattern, '/'), $required];
            }
            $written = [];
            foreach ($this->operation($endpoint)['parameters'] ?? [] as $parameter) {
                // One used by many addresses is written once, under components.
                if (isset($parameter['$ref'])) {
                    $parameter = AppContract::document()['components']['parameters'][basename($parameter['$ref'])];
                }
                if (($parameter['in'] ?? '') === 'query') {
                    $written[$parameter['name']] = [$parameter['schema']['pattern'] ?? '', $parameter['required'] ?? false];
                }
            }
            $this->assertEquals($expected, $written, "$endpoint->method $endpoint->path");
        }
    }

    /** What saves needs the token, and the contract must say so, or the generated code lets you forget it. */
    public function testTheContractAsksForTheTokenWhereSomethingIsSaved(): void
    {
        foreach (Endpoints::all() as $endpoint) {
            $asks = in_array(['$ref' => '#/components/parameters/CsrfToken'], $this->operation($endpoint)['parameters'] ?? [], true);
            // An endpoint without login has no login's token to ask for.
            $this->assertSame($endpoint->saves() && !$endpoint->withoutLogin, $asks, "$endpoint->method $endpoint->path");
        }
    }

    /**
     * An endpoint that never looks at the login is the exception. Adding one
     * must be noticed: this list, and the contract, have to be changed by hand.
     */
    public function testOnlyTheseEndpointsWorkWithoutLogin(): void
    {
        $code = $contract = [];
        foreach (Endpoints::all() as $endpoint) {
            $endpoint->withoutLogin && $code[] = "$endpoint->method $endpoint->path";
            ($this->operation($endpoint)['x-without-login'] ?? false) && $contract[] = "$endpoint->method $endpoint->path";
        }
        $this->assertEqualsCanonicalizing([
            // The link "stop inviting me" of an e-mail.
            'POST /api/app/volunteer/stop',
            // A visitor's phone and its notifications.
            'GET /api/app/notifications',
            'POST /api/app/notifications/device/save',
            'POST /api/app/notifications/device/read',
            'POST /api/app/notifications/device/follow',
            'POST /api/app/notifications/device/remove',
            'POST /api/app/notifications/device/send-test',
        ], $code);
        $this->assertSame($code, $contract);
    }

    /** Every error code PHP can send is in the contract; "too_large" is nginx's own. */
    public function testTheContractHasEveryErrorCode(): void
    {
        $codes = array_values((new \ReflectionClass(ApiError::class))->getConstants());
        array_push($codes, ResultadosApiError::UNKNOWN_PARAMETER, ResultadosApiError::INVALID_PARAMETER, ResultadosApiError::MISSING_PARAMETER, 'too_large');
        $this->assertEqualsCanonicalizing($codes, AppContract::document()['components']['schemas']['ErrorCode']['enum']);
    }

    /** The test-only endpoints, some of which misbehave on purpose, are not in the real list. */
    public function testTheTestEndpointsAreNotInTheRealList(): void
    {
        foreach (Endpoints::all() as $endpoint) {
            $this->assertStringNotContainsString('/test', $endpoint->path);
        }
    }

    /** @return array<string, mixed> */
    private function operation(Endpoint $endpoint): array
    {
        return AppContract::document()['paths'][$endpoint->path][strtolower($endpoint->method)] ?? [];
    }
}
