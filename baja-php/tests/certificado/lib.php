<?php
/**
 * A very small test harness.
 *
 * Deliberately dependency-free rather than PHPUnit. The container's entrypoint
 * runs a plain `composer install`, which installs require-dev too, so adding
 * PHPUnit would ship a test framework to production to get assertions in
 * development. This file is the part of PHPUnit these tests actually use.
 */

final class T
{
    /** @var array<int, array{name: string, ok: bool, detail: string}> */
    public static array $results = [];
    public static ?string $group = null;
    public static int $skipped = 0;

    public static function group(string $name): void
    {
        self::$group = $name;
    }

    public static function ok(string $name, bool $condition, string $detail = ''): void
    {
        self::$results[] = [
            'name'   => (self::$group ? self::$group . ' — ' : '') . $name,
            'ok'     => $condition,
            'detail' => $detail,
        ];
    }

    public static function same($expected, $actual, string $name): void
    {
        $ok = $expected === $actual;
        self::ok($name, $ok, $ok ? '' : sprintf(
            "expected %s\n       got      %s",
            self::render($expected),
            self::render($actual)
        ));
    }

    public static function notSame($unexpected, $actual, string $name): void
    {
        self::ok($name, $unexpected !== $actual, sprintf('both were %s', self::render($actual)));
    }

    public static function skip(string $name, string $why): void
    {
        self::$skipped++;
        printf("  SKIP  %s (%s)\n", (self::$group ? self::$group . ' — ' : '') . $name, $why);
    }

    private static function render($v): string
    {
        return is_string($v) ? var_export($v, true) : json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    public static function report(): int
    {
        $failed = 0;
        foreach (self::$results as $r) {
            if ($r['ok']) {
                printf("  ok    %s\n", $r['name']);
                continue;
            }
            $failed++;
            printf("  FAIL  %s\n", $r['name']);
            if ($r['detail'] !== '') {
                printf("        %s\n", str_replace("\n", "\n        ", $r['detail']));
            }
        }
        printf(
            "\n%d passed, %d failed, %d skipped\n",
            count(self::$results) - $failed,
            $failed,
            self::$skipped
        );

        return $failed === 0 ? 0 : 1;
    }
}

/**
 * Build a syntactically valid CPF from any 9 leading digits.
 *
 * Fixtures must never contain a real CPF — this repository is public. Deriving
 * the check digits means the fixtures still exercise the real validation path
 * without any of them belonging to a person.
 */
function synthetic_cpf(string $nineDigits): string
{
    if (strlen($nineDigits) !== 9 || !ctype_digit($nineDigits)) {
        throw new InvalidArgumentException('need exactly 9 digits');
    }

    $digits = array_map('intval', str_split($nineDigits));

    for ($round = 0; $round < 2; $round++) {
        $weight = count($digits) + 1;
        $sum    = 0;
        foreach ($digits as $d) {
            $sum += $d * $weight--;
        }
        $rest      = $sum % 11;
        $digits[]  = $rest < 2 ? 0 : 11 - $rest;
    }

    return implode('', $digits);
}

/** True when the tests are allowed to write to the configured database. */
function test_db_available(): bool
{
    return getenv('BAJA_TEST_DB') === '1';
}

/**
 * The user id that fixtures record as the author of the rows they create.
 *
 * Every insert now needs one — Participante::preInsert() refuses a row with
 * no criado_por, because a certificate's author is the one thing that cannot
 * be reconstructed later. Fixtures are no exception, so they get a user of
 * their own rather than borrowing a real person's id.
 *
 * Found or created, and deliberately left behind afterwards: the fixture
 * participants are deleted by name prefix at the end of each file, and the FK
 * is ON DELETE SET NULL, so deleting this row would quietly blank criado_por
 * on anything that outlived a crashed run. One row in `user` is cheaper than
 * that. The username is prefixed like every other fixture so it is obvious
 * what it is.
 */
function test_user_id(): int
{
    static $id = null;

    if ($id !== null) {
        return $id;
    }

    $username = 'ZZFixtureUser';

    $user = \Baja\Model\UserQuery::create()->findOneByUsername($username);
    if ($user === null) {
        $user = new \Baja\Model\User();
        $user->setUsername($username);
        $user->setPermissions(['index']);
        $user->save();
    }

    return $id = (int) $user->getUserId();
}

/**
 * Render one public certificate page the way the web server would, and give
 * back what a browser would receive: the HTTP status and the HTML.
 *
 * The page runs in a fresh `php` process, as it would under php-fpm, with
 * the request built by pagina_prelude.php from $get, $post and $server.
 * SKIP_AUTH is set because the certificate vhost sets it: these pages have
 * no forum session. Needs the database, like the pages do.
 *
 * @param string               $script  path under baja-php/, e.g. 'certificado/acompanhar.php'
 * @param array<string, mixed> $get     the query string, as $_GET
 * @param array<string, mixed> $post    the form, as $_POST; non-empty means a POST
 * @param array<string, mixed> $server  extra $_SERVER values, e.g. REMOTE_ADDR
 *
 * @return array{status: int, html: string}
 */
function render_page(string $script, array $get = [], array $post = [], array $server = []): array
{
    $raiz = dirname(__DIR__, 2);

    $ambiente = getenv();
    $ambiente['SKIP_AUTH'] = '1';
    $ambiente['BAJA_TEST_PEDIDO'] = json_encode([
        'get'    => $get,
        'post'   => $post,
        'server' => ['REQUEST_METHOD' => $post === [] ? 'GET' : 'POST'] + $server,
    ]);

    $processo = proc_open(
        [PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/pagina_prelude.php', $raiz . '/' . $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $raiz,
        $ambiente
    );

    if (!is_resource($processo)) {
        throw new RuntimeException("could not start a php process for {$script}");
    }

    $html  = (string) stream_get_contents($pipes[1]);
    $erros = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $saida = proc_close($processo);

    if ($saida !== 0 || preg_match('/^BAJA_TEST_STATUS=(\d+)$/m', $erros, $m) !== 1) {
        throw new RuntimeException("{$script} exited with status {$saida}: {$erros}");
    }

    return ['status' => (int) $m[1], 'html' => $html];
}

/**
 * Render one staff page (juiz/...) as a logged-in user, and give back what
 * a browser would receive: the HTTP status and the HTML.
 *
 * Like render_page(), in a fresh `php` process. pagina_juiz_prelude.php logs
 * the user in, with a made-up forum session id that is the same for every
 * call, so a CSRF token read from one rendered page is valid when posted
 * back with the next — the way a browser keeps one session across pages.
 *
 * @param string               $script   path under baja-php/, e.g. 'juiz/lote.php'
 * @param int                  $usuario  user id of the person "logged in"
 * @param array<string, mixed> $get      the query string, as $_GET
 * @param array<string, mixed> $post     the form, as $_POST; non-empty means a POST
 *
 * @return array{status: int, html: string}
 */
function render_juiz_page(string $script, int $usuario, array $get = [], array $post = []): array
{
    $raiz = dirname(__DIR__, 2);

    $ambiente = getenv();
    $ambiente['SKIP_AUTH'] = '1';
    $ambiente['PHPBB_COOKIE_PREFIX'] = 'testebaja';
    $ambiente['BAJA_TEST_SID'] = 'sessao-de-teste-0123456789abcdef';
    $ambiente['BAJA_TEST_USUARIO'] = (string) $usuario;
    $ambiente['BAJA_TEST_PEDIDO'] = json_encode([
        'get'    => $get,
        'post'   => $post,
        'server' => ['REQUEST_METHOD' => $post === [] ? 'GET' : 'POST'],
    ]);

    $processo = proc_open(
        [PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/pagina_juiz_prelude.php', $raiz . '/' . $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $raiz,
        $ambiente
    );

    if (!is_resource($processo)) {
        throw new RuntimeException("could not start a php process for {$script}");
    }

    $html  = (string) stream_get_contents($pipes[1]);
    $erros = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $saida = proc_close($processo);

    if ($saida !== 0 || preg_match('/^BAJA_TEST_STATUS=(\d+)$/m', $erros, $m) !== 1) {
        throw new RuntimeException("{$script} exited with status {$saida}: {$erros}");
    }

    return ['status' => (int) $m[1], 'html' => $html];
}

/**
 * The CSRF token a staff page put in its form, read out of the HTML the way
 * a browser would send it back.
 */
function csrf_da_pagina(string $html): string
{
    return preg_match('/name="_csrf" value="([^"]*)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '';
}

/**
 * A user who may use the certificate pages, for tests that render them.
 * Found or created, and left behind like test_user_id()'s.
 */
function test_certificados_user_id(): int
{
    static $id = null;

    if ($id !== null) {
        return $id;
    }

    $username = 'ZZFixtureCertificados';

    $user = \Baja\Model\UserQuery::create()->findOneByUsername($username);
    if ($user === null) {
        $user = new \Baja\Model\User();
        $user->setUsername($username);
    }
    $user->setPermissions(['index', 'certificados']);
    $user->save();
    $user->setForumUserId(800000 + (int) $user->getUserId())->save(); // a made-up forum account

    // The pages read grants since the RBAC switch-over (BAJAAPP-76): give
    // the user what the migration makes of `certificados`
    // (certificate_manager on every top-level program), once.
    $conexao = \Propel\Runtime\Propel::getWriteConnection('resultados');
    \Baja\Tests\Support\LegacyGrants::removeForUsers($conexao, $username);
    \Baja\Tests\Support\LegacyGrants::give($conexao, (int) $user->getUserId(), ['index', 'certificados']);

    return $id = (int) $user->getUserId();
}
