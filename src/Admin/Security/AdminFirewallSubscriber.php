<?php
declare(strict_types = 1);

namespace App\Admin\Security;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\FilterResponseEvent;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * The firewall. Everything under /admin is denied unless it is authenticated.
 *
 * This takes the place of a `config/packages/security.yaml` access_control
 * entry, because there is no SecurityBundle to read one - see
 * AdminAuthenticator for why, and for what replaces this when there is.
 *
 * DENY BY DEFAULT is the property worth stating precisely. The subscriber does
 * not ask "is this one of the pages that needs protecting?", which is the
 * check that rots the moment someone adds a route. It asks "is this request
 * under /admin?", and if it is, it is refused unless it is either the login
 * endpoint or already authenticated. A new admin route is protected by
 * existing, with nothing to remember.
 *
 * What a refusal looks like:
 *
 *   - 403 with the login form, for a browser. A redirect would also be a
 *     denial, but a 3xx reads like a navigation hint; 403 says no.
 *   - 401 with `WWW-Authenticate: Basic`, if the request DID try to
 *     authenticate (an Authorization header) and the credentials were wrong.
 *     Answering 403-with-a-form to a script that sent credentials would be
 *     useless to it.
 *   - 503, if no administrator has been configured at all. Open to nobody
 *     rather than open to everybody, and the body says which parameter to set.
 *
 * It also marks every /admin response private and no-store. nginx and any
 * cache in front of it would otherwise be free to keep a copy of a logged-in
 * page, and the public pages of this app are deliberately cacheable, so the
 * default is the wrong one here.
 */
class AdminFirewallSubscriber implements EventSubscriberInterface
{
    public const PREFIX = '/admin';

    /** The one path reachable unauthenticated, because it is how you stop being. */
    private const LOGIN_PATH = '/admin/login';

    /** @var AdminAuthenticator */
    private $authenticator;

    /** @var Environment */
    private $twig;

    /** @var string */
    private $brandName;

    public function __construct(AdminAuthenticator $authenticator, Environment $twig, string $brandName)
    {
        $this->authenticator = $authenticator;
        $this->twig = $twig;
        $this->brandName = $brandName;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // BEFORE RouterListener, which runs at 32 and throws
            // NotFoundHttpException for a path that matches no route. Running
            // after it meant `/admin/anything-made-up` answered 404 while
            // `/admin/programmes` answered 403 - which tells an
            // unauthenticated caller exactly which admin pages exist. At 64
            // the whole prefix is refused the same way whether or not there is
            // a route behind it, which is what "deny by default on /admin"
            // has to mean. Nothing here needs the resolved route; the check is
            // on the path.
            KernelEvents::REQUEST => [['enforce', 64]],
            KernelEvents::RESPONSE => [['preventCaching', -16]],
        ];
    }

    public function enforce(GetResponseEvent $event): void
    {
        if (!$event->isMasterRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$this->isAdminRequest($request)) {
            return;
        }

        if (!$this->authenticator->isConfigured()) {
            $event->setResponse($this->unconfiguredResponse());

            return;
        }

        // The login endpoint has to be reachable, or there is no way in. It
        // does its own credential check; nothing else is exempt.
        if ($request->getPathInfo() === self::LOGIN_PATH) {
            return;
        }

        if ($this->authenticator->isAuthenticated($request)) {
            return;
        }

        $event->setResponse($this->denyResponse($request));
    }

    public function preventCaching(FilterResponseEvent $event): void
    {
        if (!$event->isMasterRequest() || !$this->isAdminRequest($event->getRequest())) {
            return;
        }

        $response = $event->getResponse();
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-cache, no-store, must-revalidate');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
    }

    private function isAdminRequest(Request $request): bool
    {
        $path = $request->getPathInfo();

        return $path === self::PREFIX || strpos($path, self::PREFIX . '/') === 0;
    }

    private function denyResponse(Request $request): Response
    {
        if ($this->authenticator->attemptedHttpAuth($request)) {
            return new Response(
                "Those credentials were not accepted.\n",
                Response::HTTP_UNAUTHORIZED,
                [
                    'WWW-Authenticate' => 'Basic realm="Admin", charset="UTF-8"',
                    'Content-Type' => 'text/plain; charset=UTF-8',
                ]
            );
        }

        return new Response(
            $this->twig->render('admin/login.html.twig', [
                'csrf_token' => $this->authenticator->getCsrfToken(),
                'error' => null,
                'next' => $request->getRequestUri(),
                'denied' => true,
            ]),
            Response::HTTP_FORBIDDEN
        );
    }

    private function unconfiguredResponse(): Response
    {
        return new Response(
            $this->twig->render('admin/unconfigured.html.twig', [
                'brand_name_value' => $this->brandName,
            ]),
            Response::HTTP_SERVICE_UNAVAILABLE
        );
    }
}
