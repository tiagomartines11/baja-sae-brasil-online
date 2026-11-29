<?php
/**
 * Run before a staff page (juiz/...) by render_juiz_page() in lib.php. Not a
 * test.
 *
 * Does what pagina_prelude.php does — builds the request from what the test
 * put in the environment and runs src/bootstrap.php — and then logs a user
 * in, the one thing the staff pages need that the public ones do not.
 *
 * On the real site the forum session does that: phpBB says who is logged in
 * and Baja\Session looks the user up. In a test there is no forum, so the
 * user is put straight where Baja\Session keeps it. The session id the CSRF
 * tokens are keyed on comes from a made-up forum cookie, the same one on
 * every page a test renders, so a token taken from one rendered page is
 * accepted when the test posts it back — exactly as in a browser.
 */

require __DIR__ . '/pagina_prelude.php';

$usuarioDoTeste = \Baja\Model\UserQuery::create()->findPk((int) getenv('BAJA_TEST_USUARIO'));

if ($usuarioDoTeste === null) {
    fwrite(STDERR, "pagina_juiz_prelude: no user with id " . getenv('BAJA_TEST_USUARIO') . "\n");
    exit(1);
}

$campo = new ReflectionProperty(\Baja\Session::class, '_currentUser');
$campo->setAccessible(true);
$campo->setValue(null, $usuarioDoTeste);

$_COOKIE[getenv('PHPBB_COOKIE_PREFIX') . '_sid'] = (string) getenv('BAJA_TEST_SID');
