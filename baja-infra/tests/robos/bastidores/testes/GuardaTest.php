<?php
declare(strict_types=1);

namespace Robos\Testes;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Robos\Guarda;

/**
 * Do the robots refuse to run where they must not?
 *
 * Each test starts from a server where everything is right and spoils ONE
 * thing. If the robots still agreed to run, that one thing would be a hole.
 * No server is needed: the "facts" are written by hand here.
 */
final class GuardaTest extends TestCase
{
    private const STAGING = [
        'marca' => 'staging', 'env' => 'staging', 'dominio' => 'bajasaebrasil.com.br', 'modo' => 'listen-proxied', 'emails_permitidos' => 'alguem@exemplo.invalid, @robos.invalid',
        'smtp' => 'mailpit', 'mailpit_responde' => true, 'mailpit_repassa' => false, 'forum_cookie' => '.bajasaebrasil.com.br', 'forum_email' => 'mailpit',
    ];
    private const TESTE = ['marca' => 'teste', 'dominio' => 'baja.local', 'modo' => 'listen-http', 'forum_cookie' => '.baja.local'] + self::STAGING;

    public function testRunsOnStagingAndOnTheTestStack(): void
    {
        self::assertSame([], Guarda::motivosParaRecusar(self::STAGING));
        self::assertSame([], Guarda::motivosParaRecusar(self::TESTE));
        self::assertSame([], Guarda::motivosParaRecusar(['modo' => 'listen-proxied'] + self::TESTE), 'the test stack may imitate staging');
    }

    public function testRefusesProductionEvenIfSomebodyCopiedTheMarkerThere(): void
    {
        $producao = ['env' => 'prod', 'dominio' => 'bajasaebrasil.net', 'modo' => 'listen-tls', 'forum_cookie' => '.bajasaebrasil.net', 'smtp' => 'smtp.exemplo.invalid'];
        self::assertNotSame([], Guarda::motivosParaRecusar(['marca' => null] + $producao + self::STAGING));
        foreach (['staging', 'teste'] as $marca) {
            self::assertGreaterThanOrEqual(4, count(Guarda::motivosParaRecusar(['marca' => $marca] + $producao + self::STAGING)), 'several reasons, so that one mistake is not enough');
        }
    }

    /** @return array<string, array{string, mixed}> what is wrong => [the fact, its wrong value] */
    public static function umaCoisaErrada(): array
    {
        return [
            'no marker' => ['marca', null],
            'an unknown marker' => ['marca', 'sim'],
            'the marker of the test stack on staging' => ['marca', 'teste'],
            'the domain of production' => ['dominio', 'bajasaebrasil.net'],
            'a domain that only looks like staging' => ['dominio', 'x.bajasaebrasil.com.br'],
            'a server that says it is production' => ['env', 'prod'],
            'nginx in the mode of production' => ['modo', 'listen-tls'],
            'the forum of another domain' => ['forum_cookie', '.bajasaebrasil.net'],
            'a real mail server' => ['smtp', 'smtp.exemplo.invalid'],
            'Mailpit is off' => ['mailpit_responde', false],
            'Mailpit passes messages on' => ['mailpit_repassa', true],
            'the forum sends through a real server' => ['forum_email', 'smtp.exemplo.invalid'],
            'the forum sends by itself' => ['forum_email', 'servidor'],
            'anybody may receive e-mail' => ['emails_permitidos', null],
            'the list of who may receive has only commas' => ['emails_permitidos', ' , '],
            'the robots are not on that list' => ['emails_permitidos', '@exemplo.invalid'],
        ];
    }

    #[DataProvider('umaCoisaErrada')]
    public function testRefusesWhenOneThingIsWrong(string $fato, mixed $valor): void
    {
        self::assertNotSame([], Guarda::motivosParaRecusar([$fato => $valor] + self::STAGING));
    }

    /** When in doubt, refuse: a question without an answer is not a "yes". */
    public function testRefusesWhenItCannotFindOutOneOfTheFacts(): void
    {
        foreach (array_keys(self::STAGING) as $fato) {
            self::assertNotSame([], Guarda::motivosParaRecusar([$fato => null] + self::STAGING), "$fato unknown");
            self::assertNotSame([], Guarda::motivosParaRecusar(array_diff_key(self::STAGING, [$fato => 0])), "$fato missing");
        }
        self::assertNotSame([], Guarda::motivosParaRecusar([]));
    }
}
