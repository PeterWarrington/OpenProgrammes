<?php
declare(strict_types = 1);

namespace App\Admin\Wysiwyg;

use BBC\ProgrammesCachingLibrary\CacheInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Renders a public page, for editing, BY RUNNING THE PUBLIC PAGE.
 *
 * ===================== THE WHOLE IDEA ====================================
 *
 * A sub-request through the real HTTP kernel, to the real public route, which
 * runs the real controller and the real Twig templates. Nothing here knows
 * what an article looks like, what a promotion looks like or what a schedule
 * looks like, and nothing here can fall behind a change to those templates,
 * because it does not render anything: it asks the application for the page a
 * reader would get.
 *
 * What it then does to that page is deliberately tiny and deliberately
 * mechanical:
 *
 *   1. nothing, to the markup. The `data-edit-*` attributes are already in
 *      it, because App\Admin\Wysiwyg\EditingContext was switched on before
 *      the sub-request and the `edit_field()`/`edit_region()` calls in the
 *      templates emitted them. When it is switched off those same calls
 *      return '' and the page is unchanged to the byte.
 *   2. ONE block of HTML inserted immediately before `</body>`, between
 *      `<!--ADMIN-EDIT-SHELL-->` and `<!--/ADMIN-EDIT-SHELL-->`: a
 *      stylesheet, a JSON configuration block, a mount point and the editor
 *      bundle.
 *
 * Two edits, both removable by a text filter, which is what makes the
 * structural-identity proof possible:
 *
 *     local/bin/wysiwyg-structural-identity.sh
 *
 * fetches the editing render and the public render of the same page, deletes
 * the delimited block and every `data-edit-*` attribute from the first, and
 * diffs. An empty diff is a mechanical demonstration that the editing surface
 * and the published page CANNOT disagree, because there is only one of them.
 *
 * ===================== WHY A SUB-REQUEST AND NOT A FORWARD ================
 *
 * `forward()` would work for the controller but would give the response
 * straight back; a sub-request gives a Response object to post-process, and
 * it also re-runs the kernel listeners the page needs - the branding and
 * orbit chrome in particular, which App\Controller\BaseController builds and
 * which an editing surface must show, because the masthead is one of the
 * things being edited.
 *
 * The admin firewall skips sub-requests (`!$event->isMasterRequest()`), which
 * is correct and not a hole: the MASTER request is the `/admin/edit/...` one
 * and it has already been authenticated. The sub-request is an internal
 * dispatch, not a second HTTP request, and it cannot be aimed anywhere the
 * caller has not been let in to - App\Admin\Controller\WysiwygController
 * resolves the path against the router and refuses anything that is not in
 * App\Admin\Wysiwyg\SurfaceRegistry.
 */
class PageRenderer
{
    public const SHELL_OPEN = '<!--ADMIN-EDIT-SHELL-->';
    public const SHELL_CLOSE = '<!--/ADMIN-EDIT-SHELL-->';

    /** @var HttpKernelInterface */
    private $kernel;

    /** @var EditingContext */
    private $context;

    /** @var CacheInterface */
    private $cache;

    public function __construct(
        HttpKernelInterface $kernel,
        EditingContext $context,
        CacheInterface $cache
    ) {
        $this->kernel = $kernel;
        $this->context = $context;
        $this->cache = $cache;
    }

    /**
     * Run `$path` as a public page with editing switched on.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $shell  extra facts for the editing toolbar
     */
    public function render(
        Request $master,
        string $path,
        array $query,
        string $subjectKind,
        string $subjectId,
        array $shell = []
    ): Response {
        $subRequest = Request::create(
            $path,
            'GET',
            $query,
            $master->cookies->all(),
            [],
            $master->server->all()
        );
        // Request::create() rebuilds these from $path, but the server bag was
        // copied from the master request, which was /admin/edit/... - and
        // anything reading REQUEST_URI directly (analytics labels, canonical
        // links) would otherwise describe the wrong page.
        $subRequest->server->set('REQUEST_URI', $subRequest->getRequestUri());
        $subRequest->headers->set('Accept', 'text/html');

        $this->context->begin($subjectKind, $subjectId, $shell);

        // READ ROUND THE CACHE for an editing render.
        //
        // `cache.programmes` holds mapped domain objects for 120 seconds
        // (config/packages/framework.yaml), which is right for a public page
        // and wrong for this one: an editor who has just changed a title and
        // is looking at the page needs to see the title they typed, not the
        // one that was there two minutes ago. This is the same switch
        // App\EventSubscriber\CacheFlushSubscriber throws for
        // `?__flush_cache`, which only runs on a master request and so cannot
        // reach the sub-request this renders.
        $this->cache->setFlushCacheItems(true);

        try {
            // false: let a 404 or a 500 from the public controller propagate.
            // An editing surface that answered 200 with a stack trace in it
            // would be worse than an error page.
            $response = $this->kernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST, false);
        } finally {
            $this->context->end();
            $this->cache->setFlushCacheItems(false);
        }

        return $response;
    }

    /**
     * Put the editing shell into a rendered page.
     *
     * Before `</body>`, not after, because a script after the body close tag
     * is parsed back into the body by every browser anyway and the markup
     * then no longer says what it means. The LAST `</body>` is the one used:
     * a page that contains the string in a code sample has it earlier.
     */
    public function injectShell(Response $response, string $shellHtml): Response
    {
        $html = (string) $response->getContent();
        $block = self::SHELL_OPEN . "\n" . $shellHtml . "\n" . self::SHELL_CLOSE . "\n";

        $at = strripos($html, '</body>');
        if ($at === false) {
            $response->setContent($html . $block);

            return $response;
        }

        // Insert before the INDENTATION of the `</body>` line, not before the
        // tag. Splitting at the tag would leave that indentation stuck on the
        // end of the inserted block and `</body>` starting at column zero -
        // a one-character difference from the published page, which is enough
        // to fail the structural-identity check. The check caught exactly
        // this, which is a fair demonstration that it is worth having.
        $lineStart = $at;
        while ($lineStart > 0 && ($html[$lineStart - 1] === ' ' || $html[$lineStart - 1] === "\t")) {
            $lineStart--;
        }

        $response->setContent(substr($html, 0, $lineStart) . $block . substr($html, $lineStart));

        return $response;
    }
}
