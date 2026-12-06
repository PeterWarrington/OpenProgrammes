<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Security\AdminAuthenticator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing in and out.
 *
 * The only pages under /admin that AdminFirewallSubscriber lets through
 * unauthenticated, because otherwise there would be no way in. They do their
 * own credential check; nothing else is exempt.
 *
 * It extends AbstractController rather than AdminController because it must
 * work before there is an authenticated user, and AdminController's shell
 * assumes one.
 */
class SecurityController extends AbstractController
{
    /**
     * The name the public pages look for. Changing it means changing the
     * script in templates/base_ds2013.html.twig and base_ds_amen.html.twig.
     */
    public const HINT_COOKIE = 'op_admin_hint';

    /** @var AdminAuthenticator */
    private $authenticator;

    public function __construct(AdminAuthenticator $authenticator)
    {
        $this->authenticator = $authenticator;
    }

    public function login(Request $request): Response
    {
        if ($this->authenticator->isAuthenticated($request)) {
            return $this->redirectToRoute('admin_dashboard');
        }

        $error = null;
        $username = (string) $request->request->get('username', '');
        $next = $this->safeNext((string) $request->request->get('next', ''));

        if ($request->isMethod('POST')) {
            if (!$this->authenticator->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
                // Almost always a form left open until the session expired, or
                // a first POST with no session yet. Say that, rather than
                // accusing the person of forgery.
                $error = 'That sign-in form had expired. Try again.';
            } elseif ($this->authenticator->login($username, (string) $request->request->get('password', ''))) {
                $this->addFlash('admin_notice', 'Signed in.');

                $response = new RedirectResponse($next ?? $this->generateUrl('admin_dashboard'));
                $response->headers->setCookie($this->hintCookie($request, true));

                return $response;
            } else {
                // One message for both halves. Saying which was wrong tells an
                // attacker whether the name exists.
                $error = 'That name and password were not accepted.';
            }
        }

        return $this->render('admin/login.html.twig', [
            'csrf_token' => $this->authenticator->getCsrfToken(),
            'error' => $error,
            'username' => $username,
            'next' => $next,
            'denied' => false,
        ], new Response('', $error === null ? Response::HTTP_OK : Response::HTTP_UNAUTHORIZED));
    }

    public function logout(Request $request): Response
    {
        // POST plus a token, so a GET from an <img> or a crafted link cannot
        // sign an editor out in the middle of a save.
        if (!$this->authenticator->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            return $this->redirectToRoute('admin_dashboard');
        }

        $this->authenticator->logout();

        $response = $this->redirectToRoute('admin_login');
        $response->headers->setCookie($this->hintCookie($request, false));

        return $response;
    }

    /**
     * A HINT, NOT A CREDENTIAL.
     *
     * The session cookie is scoped to /admin, which is right: a public page
     * must not carry it. But that leaves a public page with no way to know
     * that the person reading it could edit it, and the floating "Edit this
     * page" button needs to know.
     *
     * So sign-in leaves this behind at `/`: a readable flag that says only
     * "a browser here signed in at some point". It carries no name, no token
     * and nothing secret, and forging it buys nothing - the script it enables
     * then asks /admin/api/editable, which is behind the same deny-by-default
     * rule as everything else under /admin and answers a stranger with the
     * login page.
     *
     * What it buys is QUIET: without it, every page this site serves would
     * make a request to /admin for every visitor, signed in or not. With it,
     * a reader's browser does nothing at all.
     */
    private function hintCookie(Request $request, bool $on): Cookie
    {
        return new Cookie(
            self::HINT_COOKIE,
            $on ? '1' : '',
            $on ? 0 : 1,
            '/',
            null,
            $request->isSecure(),
            // Readable by the script in the public page, which is the whole
            // point of it.
            false,
            false,
            Cookie::SAMESITE_LAX
        );
    }

    /**
     * Where to go after signing in.
     *
     * Only a path on this site, and only one inside /admin. An open redirect
     * on a login form is how a phishing page borrows a real domain.
     */
    private function safeNext(string $next): ?string
    {
        if ($next === '' || strpos($next, '/admin') !== 0) {
            return null;
        }
        // "//evil.example" is a protocol-relative absolute URL, not a path.
        if (strpos($next, '//') === 0 || strpos($next, "\\") !== false) {
            return null;
        }
        if ($next === '/admin/login' || strpos($next, '/admin/login?') === 0) {
            return null;
        }

        return $next;
    }
}
