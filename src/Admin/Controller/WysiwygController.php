<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Editorial\BlockTypes;
use App\Admin\Wysiwyg\PageRenderer;
use App\Admin\Wysiwyg\SubjectResolver;
use App\Admin\Wysiwyg\SurfaceRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;

/**
 * `/admin/edit/<the public path>` - the page, with editing turned on.
 *
 * ===================== "THE ADMIN IS THE SITE" ===========================
 *
 * This is the only screen that matters in the new shape. You do not go to a
 * list of database rows and open a form: you look at the page and change what
 * is on it. The address is the public address with `/admin/edit` in front of
 * it, so there is nothing to learn - `/programmes/b006q2x0` is edited at
 * `/admin/edit/programmes/b006q2x0` - and the injected shell rewrites the
 * links inside the page to keep that prefix, so the whole site is browsable
 * in editing mode without a navigation tree of its own.
 *
 * What comes back IS the public page. See App\Admin\Wysiwyg\PageRenderer for
 * how, and for the structural-identity check that keeps it honest.
 *
 * ===================== REFUSALS ===========================================
 *
 * A path that matches no route, or matches one that has no editable regions
 * marked up, is refused with a sentence that says which and points at the
 * form screens. The alternative - render it anyway - gives a page with an
 * editing toolbar and nothing editable under it, which looks broken and is
 * indistinguishable from a bug in the marking-up.
 *
 * A path whose subject cannot be resolved (a programme whose pid is not in
 * the catalogue) is refused the same way. The editing shell is never served
 * pointing at nothing.
 */
class WysiwygController extends AdminController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            PageRenderer::class,
            SubjectResolver::class,
        ]);
    }

    public function edit(Request $request, string $path = ''): Response
    {
        $publicPath = '/' . ltrim($path, '/');

        try {
            $matched = $this->get('router')->match($publicPath);
        } catch (RoutingException $e) {
            return $this->refuse(
                $publicPath,
                'There is no page at that address on this site.'
            );
        }

        $route = (string) ($matched['_route'] ?? '');
        $surface = SurfaceRegistry::get($route);

        if ($surface === null) {
            return $this->refuse(
                $publicPath,
                'That page does not have editable regions marked up yet, so there would be '
                . 'nothing to change on it. The screens under Admin still edit everything it shows.'
            );
        }

        $subject = $this->get(SubjectResolver::class)->resolve($route, $matched);
        if ($subject === null) {
            return $this->refuse(
                $publicPath,
                'That page exists, but nothing in the catalogue answers to it, so there is '
                . 'nothing to edit on it.'
            );
        }

        $query = $request->query->all();
        // The editing surface always shows drafts. For an editorial page that
        // is the difference between editing the page and getting a 404 on it;
        // for everything else it is harmless and keeps one rule.
        $query['preview'] = 'true';

        /** @var PageRenderer $renderer */
        $renderer = $this->get(PageRenderer::class);

        try {
            $response = $renderer->render(
                $request,
                $publicPath,
                $query,
                $subject['kind'],
                $subject['id'],
                ['route' => $route, 'status' => $surface['status']]
            );
        } catch (HttpExceptionInterface $e) {
            return $this->refuse(
                $publicPath,
                'The site answered ' . $e->getStatusCode() . ' for that page, so there is '
                . 'nothing to edit on it yet.'
            );
        }

        // THE EDITING SURFACE FOLLOWS A REDIRECT, exactly as a reader does.
        //
        // A public page that redirects is not a page to edit, but the page it
        // redirects TO usually is - and the case that made this necessary is
        // the headline one: a podcastable brand's root sends the reader to its
        // episode list (App\Controller\FindByPid\TlecController), and
        // without this a podcaster opening /admin/edit/programmes/<pid> was
        // told "the site answered 302" and could not edit their show at all.
        //
        // Following it keeps one rule: the editing surface is whatever the
        // reader gets. Only an in-site redirect to an EDITABLE route is
        // followed - anything else is refused as before, because bouncing
        // somebody to an address with no editable regions on it is the
        // refusal with extra steps.
        if ($response->isRedirect()) {
            $target = (string) $response->headers->get('Location', '');
            $followed = $this->editablePathOf($target);
            if ($followed !== null) {
                return $this->redirect('/admin/edit' . $followed);
            }
        }

        if ($response->getStatusCode() !== 200) {
            return $this->refuse(
                $publicPath,
                'The site answered ' . $response->getStatusCode() . ' for that page, so there '
                . 'is nothing to edit on it yet.'
            );
        }

        $nav = $this->get(SubjectResolver::class)->navProgramme($route, $matched);

        $shellHtml = $this->renderView('admin/wysiwyg/shell.html.twig', [
            'configJson' => json_encode(
                $this->shellConfig($request, $publicPath, $route, $surface, $subject) + [
                    // Which programme's navigation strip this page sits
                    // under. Without it the navigation panel has nothing to
                    // scope to but "everywhere".
                    'programmePid' => $nav['pid'],
                    'programmeTitle' => $nav['title'],
                ],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ),
        ]);

        return $renderer->injectShell($response, $shellHtml);
    }

    /**
     * Everything the editing shell needs, generated HERE rather than built in
     * JavaScript, so the routes stay in config/routes/0-admin.yaml.
     *
     * @param array $surface from App\Admin\Wysiwyg\SurfaceRegistry::get()
     * @param array $subject from App\Admin\Wysiwyg\SubjectResolver::resolve()
     * @return array<string, mixed>
     */
    private function shellConfig(
        Request $request,
        string $publicPath,
        string $route,
        array $surface,
        array $subject
    ): array {
        $config = [
            // `/admin/edit` - the shell prefixes every in-site link with it,
            // which is what makes the site browsable with editing on.
            'editBase' => rtrim($this->generateUrl('admin_wysiwyg', ['path' => '']), '/'),
            'publicPath' => $publicPath,
            'subject' => $subject['kind'] . ':' . $subject['id'],
            'subjectKind' => $subject['kind'],
            'subjectId' => $subject['id'],
            'subjectTitle' => $subject['title'],
            'surfaceLabel' => $surface['label'],
            'surfaceStatus' => $surface['status'],
            'editableRoutes' => SurfaceRegistry::routes(),
            // What happens to a Text block's carried picture or quote when it
            // is made a block of its own. Declared server-side, next to the
            // templates that cause it; see BlockTypes::SPLIT_WARNING.
            'splitWarning' => BlockTypes::SPLIT_WARNING,
            'csrfToken' => $this->auth()->getCsrfToken(),
            'endpoints' => [
                'field' => $this->generateUrl('admin_api_edit_field'),
                'choices' => $this->generateUrl('admin_api_edit_choices'),
                'addPicture' => $this->generateUrl('admin_api_add_picture'),
                'renderBlock' => $this->generateUrl('admin_api_block_render'),
                'palette' => $this->generateUrl('admin_api_palette'),
                'nav' => $this->generateUrl('admin_api_nav'),
                // The catalogue: every picker, the tree browser, and the two
                // write endpoints that create something where the author is
                // standing. Generated here like every other address, so the
                // routes stay in config/routes/0-admin.yaml and no URL is
                // built by string concatenation in JavaScript.
                //
                // There is no `catalogueProgramme` here: it is per-programme
                // and is generated as a CONCRETE address below, for the one
                // programme this page is about. A placeholder would not
                // generate at all (the route requires `\d+`), and letting the
                // client assemble `base + '/' + id` would put the route's
                // shape in two places - which is the thing generating every
                // address server-side exists to prevent. A panel that wants
                // another programme has that programme's own editing address
                // already, from `editUrl` in the search and tree answers.
                'catalogueSearch' => $this->generateUrl('admin_api_catalogue_search'),
                'catalogueTree' => $this->generateUrl('admin_api_catalogue_tree'),
                'cataloguePromotion' => $this->generateUrl('admin_api_catalogue_promotion'),
                'catalogueChild' => $this->generateUrl('admin_api_catalogue_child'),
                'catalogueCredit' => $this->generateUrl('admin_api_catalogue_credit'),
                'catalogueMember' => $this->generateUrl('admin_api_catalogue_member'),
                'catalogueParent' => $this->generateUrl('admin_api_catalogue_parent'),
            ],
            'exitUrl' => $publicPath,
            'adminUrl' => $this->generateUrl('admin_dashboard'),
            'advancedUrl' => $subject['advanced'] === null
                ? null
                : $this->generateUrl($subject['advanced']['route'], $subject['advanced']['params']),
        ];

        // A programme page can create and arrange things that belong to the
        // programme - featured items, and its own children. The address of
        // its own facts is generated here, concretely, for this one
        // programme; see the note in `endpoints` above.
        if (($subject['kind'] === 'programme' || $subject['kind'] === 'gallery')
            && ctype_digit($subject['id'])
        ) {
            $config['programme'] = [
                'id' => (int) $subject['id'],
                'loadUrl' => $this->generateUrl(
                    'admin_api_catalogue_programme',
                    ['id' => (int) $subject['id']]
                ),
            ];
        }

        if ($subject['kind'] === 'document') {
            $id = (int) $subject['id'];
            $config['document'] = [
                'id' => $id,
                'loadUrl' => $this->generateUrl('admin_api_document', ['id' => $id]),
                'saveUrl' => $this->generateUrl('admin_api_document_save', ['id' => $id]),
                'stateUrl' => $this->generateUrl('admin_api_document_state', ['id' => $id]),
            ];
        }

        return $config;
    }

    /**
     * CAN THIS PAGE BE EDITED, asked by the page itself.
     *
     * The floating "Edit this page" button on a public page is injected by a
     * few lines of script in the base templates, and this is what it asks.
     * It answers `{"url": "/admin/edit/<path>"}` for a path that is an
     * editing surface and `{"url": null}` for one that is not - a search
     * results page, a styleguide page, anything with nothing marked up on it.
     *
     * WHY AN ENDPOINT RATHER THAN A FLAG IN THE PAGE: a public page is
     * cacheable and is cached, so anything the server writes into it is
     * written for every reader, including "you are an administrator". The
     * page is therefore the same for everybody and the question is asked
     * afterwards, by the browser, over a URL under /admin - which carries the
     * admin session cookie, which is scoped to /admin, and which is refused
     * to anybody else by the same deny-by-default rule as every other admin
     * path. The button cannot appear for a reader because the answer never
     * reaches one.
     */
    public function editable(Request $request): Response
    {
        $asked = (string) $request->query->get('path', '');

        // THE FRONT PAGE IS EDITED ON ITS SETTINGS PAGE. What is on it - the
        // featured article, the shelves - is chosen at /admin/homepage, not
        // marked up in place, so that is where its button goes.
        if (rtrim($asked, '/') === rtrim($this->generateUrl('home'), '/')) {
            return new JsonResponse(
                ['url' => $this->generateUrl('admin_homepage')],
                200,
                ['Cache-Control' => 'no-store, private']
            );
        }

        $path = $this->editablePathOf($asked);

        return new JsonResponse(
            ['url' => $path === null ? null : '/admin/edit' . $path],
            200,
            // Never store this: it is per-person by definition.
            ['Cache-Control' => 'no-store, private']
        );
    }

    /**
     * Is this redirect target a public path this editor can edit?
     *
     * Returns the path to follow, or null. Only an in-site, same-origin path
     * that matches a route in App\Admin\Wysiwyg\SurfaceRegistry qualifies:
     * a redirect off-site, or to a route with nothing marked up on it, is not
     * somewhere to send an author.
     */
    private function editablePathOf(string $location): ?string
    {
        if ($location === '' || $location[0] !== '/' || strpos($location, '//') === 0) {
            return null;
        }

        $path = (string) parse_url($location, PHP_URL_PATH);
        if ($path === '' || strpos($path, '/admin') === 0) {
            return null;
        }

        try {
            $matched = $this->get('router')->match($path);
        } catch (RoutingException $e) {
            return null;
        }

        $route = (string) ($matched['_route'] ?? '');

        return SurfaceRegistry::has($route) ? $path : null;
    }

    private function refuse(string $publicPath, string $because): Response
    {
        return $this->renderAdmin('admin/wysiwyg/refused.html.twig', [
            'admin_section' => '',
            'admin_title' => 'Not editable here',
            'publicPath' => $publicPath,
            'because' => $because,
        ], Response::HTTP_NOT_FOUND);
    }
}
