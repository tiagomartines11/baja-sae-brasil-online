<?php
namespace Baja;
use Baja\Auth\ForumResume;
use Baja\Auth\LoginCsrf;
use Baja\Auth\NaoProvisionado;
use Baja\Auth\PhpbbSessionShim;
use Baja\Auth\StaffCookie;
use Baja\Model\User;
use Baja\Model\UserQuery;

class Session
{
    /** @var User */
    private static $_currentUser = null;

    /** Set by useForApi(): no redirect and no page may come out of here. */
    private static bool $forApi = false;

    /**
     * For the app's API (Baja\Api\App\Dispatcher), which finds out who the
     * user is by itself. From here on getCurrentUser() is that user. When
     * there is none (nobody logged in, or a forum account without a row
     * here), code that insists on having one gets an exception, which the
     * API answers as an error, instead of sending a login page.
     */
    public static function useForApi(?User $user): void
    {
        self::$_currentUser = $user;
        self::$forApi = true;
    }

    /**
     * The row of whoever is logged in to the forum, or null.
     *
     * By the account's number, never by its name: a forum name can be changed
     * and then taken by somebody else, who must not receive the roles of the
     * person before them. No session is the number 0, and is nobody.
     */
    private static function userOfForumSession(): ?User
    {
        global $user;
        return UserQuery::create()->findOneByForumAccount((int) ($user->data["user_id"] ?? 0));
    }

    static function initSession() {
        if (self::$forApi) {
            throw new \LogicException('No user in this API request: check $request->caller->user first');
        }
        global $user;
        $username = (string) ($user->data["username"] ?? '');

        Session::$_currentUser = self::userOfForumSession();

        if (Session::$_currentUser) {
            return;
        }

        // No session here, but the forum may still have one to give back: the
        // "remember me" key resumes it on the forum's side. Sends the browser
        // there and back to this same page, once, and returns when that
        // cannot work, to the login form as before. The login page itself
        // included, which is where a judge whose session expired often lands.
        // See Baja\Auth\ForumResume.
        if ($username === '') {
            ForumResume::bounceIfPossible();
        }

        if ($_SERVER["SCRIPT_NAME"] == "/login.php") {
            return;
        }

        // Two different things end up here and they need different answers.
        //
        // No username means no forum session: the login page is the right
        // place to send them, and it is where they were already going.
        //
        // A forum account with no row here (or whose row is not tied to it yet:
        // docs/rbac.md, "Whose row is it") means the forum knows them and this
        // system does not — every new forum member is in that state. Sending
        // them to login made the loop that reads as a broken site: the login
        // succeeds, redirects back, and bounces again, with nothing said at
        // any point. Say it instead.
        if ($username !== '') {
            NaoProvisionado::render($username);
        }

        // Anonymous, so carry any login error code across this bounce. The
        // baja/auth controller appends ?error=<code> to the post-login redirect
        // target — which is index.php, not login.php — so without this the code
        // died here and every failed login landed on a blank form with no
        // explanation at all.
        //
        // Whitelisted to the controller's own code shape so nothing
        // attacker-influenced reaches the Location header. is_string first:
        // ?error[]=x makes this an array, and casting one to string emits an
        // "Array to string conversion" warning before the regex rejects it.
        $error  = $_GET['error'] ?? '';
        $suffix = (is_string($error) && preg_match('/^[a-z_]{1,32}$/', $error) === 1)
            ? '?error=' . urlencode($error)
            : '';
        header("Location: login.php" . $suffix);
        exit();
    }

    /**
     * @param string $username
     * @param string $password
     * @return bool
     */
    static function setSession($username, $password) {
        global $auth, $user;
        /** @noinspection PhpUndefinedMethodInspection */
        $result = $auth->login($username, $password, true, 1, 0);
        if ($result['status'] == LOGIN_SUCCESS) {
            Session::$_currentUser = self::userOfForumSession();
            if (Session::$_currentUser) return true;
        }
        return false;
    }

    /** Tests only: as if whoever has the row with this name were logged in. */
    static function setForcedSession($username) {
        Session::$_currentUser = UserQuery::create()->findOneByUsername($username);
    }

    static function endSession() {
        // Cookie clearing has to happen on the domain that set the cookies —
        // forum.baja.local — so we bounce through the forum's logout
        // endpoint. After phpBB clears its session row + cookies, it
        // redirects the browser back to our login page, which lands
        // anonymous on the next request.
        Session::$_currentUser = null;
        // Drop the judge area's cached copy of this session now. phpBB deletes
        // the row below, but the cache would keep answering "logged in" for
        // that _sid for up to SESSION_CACHE_TTL_SECONDS, to any browser still
        // holding the old cookies.
        global $user;
        if ($user instanceof PhpbbSessionShim) {
            $user->session_kill();
        }
        // Without a session the cookie would only make the judge's browser
        // skip the results cache for nothing. Cleared here, on our own host,
        // because it is ours and not phpBB's; the parent domain covers it.
        StaffCookie::clear();
        // Url::scheme(), not REQUEST_SCHEME: that is nginx's own scheme, which
        // is http behind staging's Caddy even though the visitor is on https.
        $scheme = Url::scheme();
        $host   = $_SERVER['HTTP_HOST'] ?? Url::domain();
        $loginUrl = $scheme . '://' . $host . '/login.php';
        // The csrf token is what distinguishes this from a forged logout —
        // /baja/logout answers to GET, so without it any <img src> on a page
        // the judge visits would log them out mid-event. Separate top-level
        // parameters, so the '&' here is not inside a value phpBB would
        // html-escape.
        $logoutUrl = Url::forum(
            '/app.php/baja/logout?redirect=' . urlencode($loginUrl)
            . '&csrf=' . urlencode(LoginCsrf::token())
        );
        header("Location: $logoutUrl");
        exit();
    }

    /**
     * Gets the User object for the user that's is currently logged in.
     * @return User
     */
    public static function getCurrentUser()
    {
        if (!Session::$_currentUser) Session::initSession();
        return Session::$_currentUser;
    }

    /**
     * Like getCurrentUser(), but an anonymous visitor gets null instead of a
     * redirect to login. For pages that also work without a session.
     * @return User|null
     */
    public static function getCurrentUserOrNull()
    {
        if (!Session::$_currentUser && !self::$forApi) {
            Session::$_currentUser = self::userOfForumSession();
        }
        return Session::$_currentUser;
    }

    /**
     * Is this one of the site's developers? They see past the spoilers on the
     * old results pages ($_DEV_MODE, src/bootstrap.php). By the name of the
     * row, not the forum's: whoever takes one of these names on the forum has
     * no row with it.
     */
    public static function isDeveloper(): bool
    {
        return in_array(strtolower((string) self::getCurrentUserOrNull()?->getUsername()), ['tiago', 'jbresolin'], true);
    }

    // Access checks are not here any more. permissionCheck() and
    // hasPermission() read the legacy codes in user.permissions; since
    // BAJAAPP-76 every page asks Baja\Rbac\Authorization instead
    // (docs/rbac.md).
}