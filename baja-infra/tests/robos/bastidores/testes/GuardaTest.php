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
    /** What staging really has. ENV=prod is not a mistake: see Guarda. */
    private const STAGING = [
        'marca' => 'staging', 'env' => 'prod', 'dominio' => 'bajasaebrasil.com.br', 'modo' => 'listen-proxied', 'emails_permitidos' => 'alguem@exemplo.invalid, @robos.invalid',
        'smtp' => 'mailpit', 'mailpit_responde' => true, 'mailpit_repassa' => false, 'forum_cookie' => '.bajasaebrasil.com.br', 'forum_email' => 'mailpit',
    ];
    private const TESTE = ['marca' => 'teste', 'env' => 'dev', 'dominio' => 'baja.local', 'modo' => 'listen-http', 'forum_cookie' => '.baja.local'] + self::STAGING;
    /** Production has no marker, writes to everybody and has no Mailpit. */
    private const PRODUCAO = [
        'marca' => null, 'env' => 'prod', 'dominio' => 'bajasaebrasil.net', 'modo' => 'listen-tls', 'emails_permitidos' => '*',
        'smtp' => 'smtp.exemplo.invalid', 'mailpit_responde' => false, 'mailpit_repassa' => null, 'forum_cookie' => '.bajasaebrasil.net', 'forum_email' => 'smtp.exemplo.invalid',
    ];

    public function testRunsOnStagingAndOnTheTestStack(): void
    {
        self::assertSame([], Guarda::motivosParaRecusar(self::STAGING));
        self::assertSame([], Guarda::motivosParaRecusar(self::TESTE));
        self::assertSame([], Guarda::motivosParaRecusar(['modo' => 'listen-proxied'] + self::TESTE), 'the test stack may imitate staging');
    }

    public function testRefusesProductionEvenIfSomebodyCopiedTheMarkerThere(): void
    {
        self::assertNotSame([], Guarda::motivosParaRecusar(self::PRODUCAO));
        foreach (['staging', 'teste'] as $marca) {
            self::assertGreaterThanOrEqual(4, count(Guarda::motivosParaRecusar(['marca' => $marca] + self::PRODUCAO)), 'several reasons, so that one mistake is not enough');
        }
    }

    /**
     * The worst case: production with staging's marker AND staging's e-mail
     * settings. The domain, the forum and nginx are left, and each of them
     * alone is enough to refuse.
     */
    public function testEachThingThatTellsProductionApartIsEnoughToRefuse(): void
    {
        $so_o_email_de_staging = array_diff_key(self::PRODUCAO, array_flip(['marca', 'emails_permitidos', 'smtp', 'mailpit_responde', 'mailpit_repassa', 'forum_email'])) + self::STAGING;
        self::assertCount(3, Guarda::motivosParaRecusar($so_o_email_de_staging));
        foreach (['dominio', 'forum_cookie', 'modo', 'smtp', 'forum_email', 'emails_permitidos'] as $fato) {
            self::assertCount(1, Guarda::motivosParaRecusar([$fato => self::PRODUCAO[$fato]] + self::STAGING), $fato);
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
            'a server that does not say what it is' => ['env', ''],
            'staging showing PHP errors to people' => ['env', 'dev'],
            'nginx in the mode of production' => ['modo', 'listen-tls'],
            'the forum of another domain' => ['forum_cookie', '.bajasaebrasil.net'],
            'a real mail server' => ['smtp', 'smtp.exemplo.invalid'],
            'Mailpit is off' => ['mailpit_responde', false],
            'Mailpit passes messages on' => ['mailpit_repassa', true],
            'the forum sends through a real server' => ['forum_email', 'smtp.exemplo.invalid'],
            'the forum sends by itself' => ['forum_email', 'servidor'],
            'anybody may receive e-mail, the robots too' => ['emails_permitidos', '@robos.invalid,*'],
            'nobody may receive e-mail' => ['emails_permitidos', null],
            'the list of who may receive has only commas' => ['emails_permitidos', ' , '],
            'the robots are not on that list' => ['emails_permitidos', '@exemplo.invalid'],
        ];
    }

    #[DataProvider('umaCoisaErrada')]
    public function testRefusesWhenOneThingIsWrong(string $fato, mixed $valor): void
    {
        self::assertNotSame([], Guarda::motivosParaRecusar([$fato => $valor] + self::STAGING));
    }

    /** On the test stack ENV=prod is still a refusal: there it is not normal. */
    public function testRefusesTheMarkerOfTheTestStackWithEnvProd(): void
    {
        self::assertCount(1, Guarda::motivosParaRecusar(['env' => 'prod'] + self::TESTE));
        self::assertCount(1, Guarda::motivosParaRecusar(['env' => null] + self::TESTE));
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
