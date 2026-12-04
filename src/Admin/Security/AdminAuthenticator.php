<?php
declare(strict_types = 1);

namespace App\Admin\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Who is allowed into /admin, and the CSRF tokens that guard its forms.
 *
 * ========================= WHY THIS IS HAND-WRITTEN ========================
 *
 * There is no Symfony security stack in this application. It is a
 * component-based Symfony 3.4 install (framework-bundle, twig-bundle,
 * doctrine-bundle - not the monolith), and `symfony/security-bundle`,
 * `symfony/security-core`, `symfony/form` and `symfony/validator` are all
 * absent from composer.json and from vendor/.
 *
 * Installing the bundle was tried first and is not possible from here:
 *
 *     composer require symfony/security-bundle:^3.4 symfony/form:^3.4 \
 *         symfony/validator:^3.4 --no-plugins --no-scripts --no-interaction
 *     [Composer\Downloader\TransportException]
 *       Could not authenticate against github.com
 *
 * `require` re-resolves the whole dependency set, and two of the packages are
 * pinned to git commit refs on github.com (bbc/programmes-pages-service,
 * bbc/doctrine-extensions) which composer cannot reach without credentials it
 * does not have. It reverted composer.json and composer.lock itself, and
 * hand-editing the lock file - whose content-hash is currently correct - is
 * not an option.
 *
 * So this is the documented fallback: one admin account, the password hash in
 * a parameter, deny-by-default on the /admin prefix, enforced by
 * AdminFirewallSubscriber on kernel.request. It is deliberately small enough
 * to read in one sitting and to delete when the bundle can be installed - at
 * which point this class becomes a UserProvider and a
 * password_hasher/encoder config block, and the subscriber becomes a firewall.
 *
 * ============================== THE CREDENTIAL =============================
 *
 * `admin_password_hash` is a `password_hash()` digest in
 * config/parameters.yaml, and there is NO DEFAULT: an empty hash means admin
 * is not configured and every /admin request is refused with an explanation.
 * Shipping a default password in an open-source repository would mean
 * shipping a back door. `bin/console admin:password` generates the hash.
 *
 * `hash_equals` and `password_verify` are both constant-time, so neither the
 * username nor the password leaks through response timing.
 */
class AdminAuthenticator
{
    /** Session keys. Prefixed so nothing else in the app can collide. */
    private const SESSION_USER = '_admin.user';
    private const SESSION_CSRF = '_admin.csrf';

    /** @var SessionInterface */
    private $session;

    /** @var string */
    private $username;

    /** @var string */
    private $passwordHash;

    public function __construct(SessionInterface $session, string $adminUsername, string $passwordHash)
    {
        $this->session = $session;
        $this->username = $adminUsername;
        $this->passwordHash = $passwordHash;
    }

    /**
     * Whether an administrator has been configured at all. False means
     * /admin is closed, not open.
     */
    public function isConfigured(): bool
    {
        return $this->passwordHash !== '' && $this->username !== '';
    }

    public function isAuthenticated(Request $request): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        if ($this->session->isStarted() || $request->cookies->has($this->session->getName())) {
            if ((string) $this->session->get(self::SESSION_USER, '') !== '') {
                return true;
            }
        }

        // HTTP Basic, for scripting and for anything that would rather not
        // carry a cookie jar. Same credential, same check.
        $user = $request->headers->get('PHP_AUTH_USER') ?? $request->server->get('PHP_AUTH_USER');
        $password = $request->headers->get('PHP_AUTH_PW') ?? $request->server->get('PHP_AUTH_PW');

        if ($user === null || $password === null) {
            [$user, $password] = $this->decodeAuthorizationHeader($request);
        }

        return $user !== null && $password !== null && $this->verify((string) $user, (string) $password);
    }

    /**
     * Whether the request tried to authenticate and failed, as opposed to not
     * having tried at all. The difference decides between answering 401 (your
     * credentials are wrong) and showing the login form.
     */
    public function attemptedHttpAuth(Request $request): bool
    {
        if ($request->headers->has('PHP_AUTH_USER') || $request->server->has('PHP_AUTH_USER')) {
            return true;
        }

        $header = (string) $request->headers->get('Authorization', '');

        return stripos($header, 'basic ') === 0;
    }

    /**
     * Verify and, on success, remember in the session.
     */
    public function login(string $username, string $password): bool
    {
        if (!$this->verify($username, $password)) {
            return false;
        }

        // A new session id for the authenticated session, so a token fixed
        // before login cannot be used after it.
        $this->session->migrate(true);
        $this->session->set(self::SESSION_USER, $this->username);
        $this->session->remove(self::SESSION_CSRF);

        return true;
    }

    public function logout(): void
    {
        $this->session->remove(self::SESSION_USER);
        $this->session->invalidate();
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    /**
     * The CSRF token for this session's forms.
     *
     * Hand-rolled for the same reason as the rest of this class:
     * `framework.csrf_protection` needs symfony/security-csrf, which is not
     * installed. One token per session, compared in constant time.
     */
    public function getCsrfToken(): string
    {
        $token = (string) $this->session->get(self::SESSION_CSRF, '');
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            $this->session->set(self::SESSION_CSRF, $token);
        }

        return $token;
    }

    public function isCsrfTokenValid(?string $candidate): bool
    {
        $expected = (string) $this->session->get(self::SESSION_CSRF, '');

        return $expected !== '' && is_string($candidate) && hash_equals($expected, $candidate);
    }

    private function verify(string $username, string $password): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        // Both checks always run, and the username comparison is
        // constant-time, so a wrong username costs exactly what a wrong
        // password does.
        $usernameOk = hash_equals($this->username, $username);
        $passwordOk = password_verify($password, $this->passwordHash);

        return $usernameOk && $passwordOk;
    }

    /**
     * php-fpm does not always populate PHP_AUTH_* (it depends on whether the
     * web server forwards the header), so fall back to decoding it.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function decodeAuthorizationHeader(Request $request): array
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (stripos($header, 'basic ') !== 0) {
            return [null, null];
        }

        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded === false || strpos($decoded, ':') === false) {
            return [null, null];
        }

        [$user, $password] = explode(':', $decoded, 2);

        return [$user, $password];
    }
}
