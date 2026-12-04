<?php
declare(strict_types = 1);

namespace Tests\App\Admin\Security;

use App\Admin\Security\AdminAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The credential check, in isolation.
 *
 * AdminFirewallTest covers the boundary through real requests; this covers the
 * cases that cannot be reached that way - chiefly the one that matters most:
 * that an UNCONFIGURED admin is closed to everybody rather than open to
 * everybody. An empty password hash in an open-source repository has to fail
 * shut, because the alternative is shipping a back door.
 */
class AdminAuthenticatorTest extends TestCase
{
    private const PASSWORD = 'a-test-password';

    public function testWithNoPasswordHashAdminIsClosedRatherThanOpen(): void
    {
        $authenticator = $this->authenticator('');

        $this->assertFalse($authenticator->isConfigured());
        $this->assertFalse($authenticator->isAuthenticated($this->basicAuth('admin', '')));
        $this->assertFalse($authenticator->isAuthenticated($this->basicAuth('admin', self::PASSWORD)));
        $this->assertFalse($authenticator->login('admin', ''));
        $this->assertFalse($authenticator->login('admin', self::PASSWORD));
    }

    public function testWithNoUsernameAdminIsAlsoClosed(): void
    {
        $authenticator = new AdminAuthenticator(
            $this->session(),
            '',
            password_hash(self::PASSWORD, PASSWORD_DEFAULT)
        );

        $this->assertFalse($authenticator->isConfigured());
        $this->assertFalse($authenticator->login('', self::PASSWORD));
    }

    public function testTheRightCredentialsAreAccepted(): void
    {
        $authenticator = $this->authenticator();

        $this->assertTrue($authenticator->login('admin', self::PASSWORD));
    }

    public function testTheWrongPasswordIsRejected(): void
    {
        $this->assertFalse($this->authenticator()->login('admin', 'nearly-the-password'));
    }

    public function testTheWrongUsernameIsRejectedEvenWithTheRightPassword(): void
    {
        $this->assertFalse($this->authenticator()->login('root', self::PASSWORD));
    }

    public function testAnEmptyPasswordIsRejected(): void
    {
        $this->assertFalse($this->authenticator()->login('admin', ''));
    }

    public function testASuccessfulLoginIsRememberedInTheSession(): void
    {
        $session = $this->session();
        $authenticator = $this->authenticator(null, $session);

        $authenticator->login('admin', self::PASSWORD);

        // A plain request with no credentials at all is now authenticated,
        // because the session says so. The cookie check is what makes an
        // anonymous public request not start a session, so it has to be
        // present for this to be seen.
        $this->assertTrue($authenticator->isAuthenticated($this->withSessionCookie($session)));
    }

    public function testLoggingOutEndsIt(): void
    {
        $session = $this->session();
        $authenticator = $this->authenticator(null, $session);
        $authenticator->login('admin', self::PASSWORD);

        $authenticator->logout();

        $this->assertFalse($authenticator->isAuthenticated($this->withSessionCookie($session)));
    }

    /**
     * HTTP Basic against the same credential, for scripting. Both the
     * PHP_AUTH_* server variables and a raw Authorization header have to work,
     * because whether php-fpm gets the former depends on the web server
     * forwarding it.
     */
    public function testHttpBasicWorksThroughTheServerVariables(): void
    {
        $this->assertTrue($this->authenticator()->isAuthenticated(
            $this->basicAuth('admin', self::PASSWORD)
        ));
    }

    public function testHttpBasicWorksThroughARawAuthorizationHeader(): void
    {
        $request = Request::create('/admin');
        $request->headers->set(
            'Authorization',
            'Basic ' . base64_encode('admin:' . self::PASSWORD)
        );

        $this->assertTrue($this->authenticator()->isAuthenticated($request));
    }

    public function testAMalformedAuthorizationHeaderIsNotAuthenticated(): void
    {
        $request = Request::create('/admin');
        $request->headers->set('Authorization', 'Basic not-base64-at-all');

        $this->assertFalse($this->authenticator()->isAuthenticated($request));
    }

    /**
     * The firewall answers 401 to a request that tried and failed, and shows
     * the login form to one that never tried. This is how it tells them apart.
     */
    public function testAttemptedHttpAuthIsDetected(): void
    {
        $authenticator = $this->authenticator();

        $this->assertFalse($authenticator->attemptedHttpAuth(Request::create('/admin')));
        $this->assertTrue($authenticator->attemptedHttpAuth($this->basicAuth('admin', 'wrong')));

        $request = Request::create('/admin');
        $request->headers->set('Authorization', 'Basic ' . base64_encode('a:b'));
        $this->assertTrue($authenticator->attemptedHttpAuth($request));

        // A Bearer token is not an attempt at Basic.
        $other = Request::create('/admin');
        $other->headers->set('Authorization', 'Bearer something');
        $this->assertFalse($authenticator->attemptedHttpAuth($other));
    }

    public function testACsrfTokenIsStableWithinASessionAndValidatesItself(): void
    {
        $authenticator = $this->authenticator();

        $token = $authenticator->getCsrfToken();

        $this->assertNotSame('', $token);
        $this->assertSame($token, $authenticator->getCsrfToken(), 'One token per session');
        $this->assertTrue($authenticator->isCsrfTokenValid($token));
    }

    public function testTheWrongCsrfTokenIsRefused(): void
    {
        $authenticator = $this->authenticator();
        $authenticator->getCsrfToken();

        $this->assertFalse($authenticator->isCsrfTokenValid('not-the-token'));
        $this->assertFalse($authenticator->isCsrfTokenValid(''));
        $this->assertFalse($authenticator->isCsrfTokenValid(null));
    }

    /**
     * A fresh session has no token, so nothing can be accepted against it -
     * in particular, an empty expected token must not match an empty
     * submitted one.
     */
    public function testNoTokenInTheSessionMeansNothingValidates(): void
    {
        $this->assertFalse($this->authenticator()->isCsrfTokenValid(''));
    }

    /**
     * The token is regenerated after signing in, so one fixed before the
     * login cannot be used after it.
     */
    public function testTheCsrfTokenChangesOnLogin(): void
    {
        $authenticator = $this->authenticator();
        $before = $authenticator->getCsrfToken();

        $authenticator->login('admin', self::PASSWORD);

        $this->assertNotSame($before, $authenticator->getCsrfToken());
    }

    // =======================================================================

    private function authenticator(?string $hash = null, Session $session = null): AdminAuthenticator
    {
        return new AdminAuthenticator(
            $session ?? $this->session(),
            'admin',
            $hash ?? password_hash(self::PASSWORD, PASSWORD_DEFAULT)
        );
    }

    private function session(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        return $session;
    }

    private function basicAuth(string $user, string $password): Request
    {
        return Request::create('/admin', 'GET', [], [], [], [
            'PHP_AUTH_USER' => $user,
            'PHP_AUTH_PW' => $password,
        ]);
    }

    private function withSessionCookie(Session $session): Request
    {
        return Request::create('/admin', 'GET', [], [$session->getName() => $session->getId()]);
    }
}
