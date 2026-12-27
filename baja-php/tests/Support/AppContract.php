<?php
declare(strict_types=1);

namespace Baja\Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use Symfony\Component\Yaml\Yaml;

/**
 * Compares answers of /api/app/ with the written contract, docs/app-api.yaml.
 *
 * The front end's code is generated from that file. If PHP answered something
 * else, a screen would break in a way no PHP test sees; so the tests pass
 * every answer they get through here.
 */
final class AppContract
{
    private const ID = 'https://contract.example.test/app-api.json';

    /** @return array<string, mixed> the whole file */
    public static function document(): array
    {
        static $document = null;
        return $document ??= Yaml::parseFile(dirname(__DIR__, 3) . '/docs/app-api.yaml');
    }

    /** Whether the contract has this endpoint. */
    public static function has(string $method, string $path): bool
    {
        return isset(self::document()['paths'][$path][strtolower($method)]);
    }

    /** Fails unless $json is what the contract says $method $path answers with $status. */
    public static function assertAnswer(string $method, string $path, int $status, string $json): void
    {
        $method = strtolower($method);
        $responses = self::document()['paths'][$path][$method]['responses'] ?? null;
        Assert::assertNotNull($responses, "docs/app-api.yaml does not have $method $path");
        if (!isset($responses[(string) $status])) {
            Assert::assertGreaterThanOrEqual(400, $status, "$method $path answered $status, which the contract does not have");
            self::assertError($json);
            return;
        }
        // One that several addresses share is written once, in components.
        $response = substr($responses[(string) $status]['$ref'] ?? '#/paths/' . str_replace('/', '~1', $path) . "/$method/responses/$status", 1);
        self::assertMatches("$response/content/application~1json/schema", $json);
    }

    /** Fails unless the contract says that $method $path answers with a file of this type. */
    public static function assertFile(string $method, string $path, string $type): void
    {
        Assert::assertSame([$type], array_keys(self::document()['paths'][$path][strtolower($method)]['responses']['200']['content'] ?? []), "$method $path");
    }

    /** Fails unless $json is an error in the shape all endpoints share. */
    public static function assertError(string $json): void
    {
        self::assertMatches('/components/schemas/Error', $json);
    }

    private static function assertMatches(string $pointer, string $json): void
    {
        $answer = json_decode($json);
        Assert::assertSame(JSON_ERROR_NONE, json_last_error(), "not JSON: $json");
        $validator = new Validator();
        $validator->resolver()->registerRaw(json_decode((string) json_encode(self::document())), self::ID);
        $result = $validator->validate($answer, self::ID . '#' . $pointer);
        $problems = $result->isValid() ? '' : json_encode((new ErrorFormatter())->format($result->error()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        Assert::assertTrue($result->isValid(), "the answer is not what docs/app-api.yaml says:\n$problems\nanswer: $json");
    }
}
