<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Security\AdminAuthenticator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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

                return new RedirectResponse($next ?? $this->generateUrl('admin_dashboard'));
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

        return $this->redirectToRoute('admin_login');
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
