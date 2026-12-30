<?php

use Baja\Certificado\Insercao\Acesso;
use Baja\Certificado\Insercao\Csrf;
use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\RbacServices;
use Baja\Rbac\SystemClock;
use Baja\Session;
use Baja\Tests\Support\LegacyGrants;

T::group('acesso');

// --- CSRF ---------------------------------------------------------------------
//
// No PHP session exists here, so the token is derived from the phpBB session
// id. These run without a database.

$cookieAntes = $_COOKIE;
putenv('PHPBB_COOKIE_PREFIX=zztest');

$_COOKIE = [];
T::same('', Csrf::token('formulario'), 'no session means no token');
T::ok('and nothing validates against it', !Csrf::valido('formulario', ''));
T::ok('not even a plausible-looking value', !Csrf::valido('formulario', str_repeat('a', 64)));

$_COOKIE = ['zztest_sid' => md5('sessao-de-teste-1')];
$token = Csrf::token('formulario');
T::same(64, strlen($token), 'a token is a sha256 hex digest');
T::ok('a token validates against itself', Csrf::valido('formulario', $token));
T::ok('and not against a different form', !Csrf::valido('outro-formulario', $token));
T::notSame($token, Csrf::token('outro-formulario'), 'each form gets its own token');

$_COOKIE = ['zztest_sid' => md5('sessao-de-teste-2')];
T::ok('a token from another session does not validate', !Csrf::valido('formulario', $token));
T::notSame($token, Csrf::token('formulario'), 'and the other session gets its own');

$_COOKIE = ['zztest_sid' => md5('sessao-de-teste-1')];
T::ok('the original session still validates', Csrf::valido('formulario', $token));
T::ok('a truncated token is refused', !Csrf::valido('formulario', substr($token, 0, 32)));
T::ok('an empty token is refused', !Csrf::valido('formulario', ''));
T::ok('a null token is refused', !Csrf::valido('formulario', null));

$campo = Csrf::campo('formulario');
T::ok('the hidden field carries the token', str_contains($campo, $token));
T::ok('under the expected name', str_contains($campo, 'name="' . Csrf::CAMPO . '"'));

$_COOKIE = $cookieAntes;

// --- the permission -------------------------------------------------------------

if (!test_db_available()) {
    T::skip('permission tests', 'BAJA_TEST_DB is not 1');
    return;
}

$eventoAmbiente = $_SERVER['REDIRECT_EVENT'] ?? null;
$_SERVER['REDIRECT_EVENT'] = '26BR';

// Since the RBAC switch-over (BAJAAPP-76) the pages read grants, not the
// codes in user.permissions. Each case below still names the old codes, and
// the user gets exactly the grants the migration makes of them
// (Tests\Support\LegacyGrants): "certificados" becomes certificate_manager
// on every top-level program, "admin" platform_admin, and codes the
// migration drops (index, 26BR_certificados) give nothing.
$conexao = \Propel\Runtime\Propel::getWriteConnection('resultados');
$comPermissoes = static function (array $permissoes) use ($conexao) {
    $username = 'ZZFixtureAcesso';
    $user = UserQuery::create()->findOneByUsername($username) ?? new User();
    $user->setUsername($username);
    $user->setPermissions($permissoes);
    $user->save();
    // A row of no forum account may do nothing (docs/rbac.md): this one gets a made-up number.
    $user->setForumUserId(800000 + (int) $user->getUserId())->save();
    // Start from no grants, then give what the migration gives for these codes.
    LegacyGrants::removeForUsers($conexao, $username);
    LegacyGrants::give($conexao, (int) $user->getUserId(), $permissoes);
    // A fresh set of RBAC objects: the grants are read once per "request",
    // and every case here is a new request.
    Authorization::useServices(RbacServices::create($conexao, new SystemClock()));
    Session::setForcedSession($username);
};

$comPermissoes(['index']);
T::ok('a plain juiz user may not use the certificate pages', !Acesso::permitido());

$comPermissoes(['index', 'certificados']);
T::ok('a user granted certificados may', Acesso::permitido());

// The permission is global. An event-scoped code is not it, and must not be
// mistaken for it — the pages are cross-event, and the event a request lands
// on is inferred rather than chosen.
$comPermissoes(['index', '26BR_certificados']);
T::ok('an event-scoped code does not open the pages', !Acesso::permitido());

// Nor does it change when the ambient event does, which is the failure the
// global list exists to prevent.
$comPermissoes(['index', 'certificados']);
$_SERVER['REDIRECT_EVENT'] = '23SE';
T::ok('the grant survives a change of ambient event', Acesso::permitido());
$_SERVER['REDIRECT_EVENT'] = '26BR';

// Being a judge is not being a certificate issuer.
$comPermissoes(['index', '26BR_PREMIACAO', '26BR_ve1']);
T::ok('holding other permissions at an event grants nothing here', !Acesso::permitido());

// A platform admin may, as everywhere else.
$comPermissoes(['admin']);
T::ok('admin may', Acesso::permitido());

// And it does not leak the other way: certificate_manager is not admin of
// an event.
$comPermissoes(['index', 'certificados']);
T::ok('certificados does not manage an event', !Authorization::can(
    Session::getCurrentUser(), \Baja\Rbac\Permission\Permission::EVENTO_MANAGE, \Baja\Rbac\Scope\ScopeNode::evento('26BR')
));

// THE LINK ON THE JUIZ START PAGE (Acesso::mostrarLink, BAJAAPP-116).
// It is shown to anyone with certificate access ANYWHERE, even on one
// program, while the pages themselves still need every program. The page
// then tells them which programs they lack, instead of the link silently
// not being there (which is what puzzled us on staging: a certificate
// manager of every program but the inactive Fórmula Drone saw no link).
$comPermissoes(['index']);
T::ok('no certificate access at all: no link', !Acesso::mostrarLink());

$comPermissoes(['index', 'certificados']);
T::ok('every program: the link', Acesso::mostrarLink());
T::same([], Acesso::programasQueFaltam(Session::getCurrentUser()), 'every program: nothing missing');

// One program only, written straight to user_role (no legacy code means
// this): the link shows, the pages stay closed, and what is missing is
// every other top-level program.
$comPermissoes(['index']);
$conexao->prepare(
    "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until)
     SELECT user_id, (SELECT role_id FROM role WHERE code = 'certificate_manager'), 'programa', 'BAJA', NULL, NOW(), NULL
     FROM user WHERE username = 'ZZFixtureAcesso'"
)->execute();
Authorization::useServices(RbacServices::create($conexao, new SystemClock()));
T::ok('one program only: the link is shown', Acesso::mostrarLink());
T::ok('one program only: the pages are still closed', !Acesso::permitido());
$faltam = Acesso::programasQueFaltam(Session::getCurrentUser());
T::ok('one program only: Baja is not among the missing', !in_array('Baja SAE BRASIL', $faltam, true));
T::ok('one program only: AeroDesign is', in_array('AeroDesign', $faltam, true));

LegacyGrants::removeForUsers($conexao, 'ZZFixtureAcesso');
Authorization::useServices(null);
UserQuery::create()->filterByUsername('ZZFixtureAcesso')->delete();
Session::setForcedSession('');

if ($eventoAmbiente === null) {
    unset($_SERVER['REDIRECT_EVENT']);
} else {
    $_SERVER['REDIRECT_EVENT'] = $eventoAmbiente;
}
