<?php
declare(strict_types = 1);

namespace App\Admin\Wysiwyg;

/**
 * Which public pages can be edited where they are, and what each one is
 * about.
 *
 * ===================== WHY A LIST AND NOT A PREFIX ========================
 *
 * `/admin/edit/{anything}` re-runs a public route through a sub-request. The
 * admin firewall has already said who is asking, so this is not a security
 * boundary - it is an honesty boundary. A route that is not listed here has
 * had no `edit_field()` or `edit_region()` added to its templates, so
 * rendering it in editing mode would produce a page with an editing toolbar
 * and nothing editable on it, which is worse than saying so. Being in this
 * list is the claim "this page has editable regions marked up", and the
 * refusal page for a route that is not names the form screen that does the
 * job instead.
 *
 * It is also the whole of the work of adding a surface: mark the regions in
 * the template, add the route name here, done. There is no new controller, no
 * new screen and no new renderer, which is the point of rendering the real
 * page.
 *
 * ===================== SUBJECTS ===========================================
 *
 * `kind` is what the page is ABOUT, in the audience's words rather than the
 * schema's: a programme, a page, a gallery, a schedule, the site. `param` is
 * the route parameter that identifies it, resolved to a subject id by
 * App\Admin\Wysiwyg\SubjectResolver - which is where `pid` becomes a row id
 * and an article `key` becomes a document id, so that no template and no
 * JavaScript ever has to know that a pid is not an id.
 */
class SurfaceRegistry
{
    /**
     * route name => [kind, param, label, status]
     *
     * `status` is what the editing toolbar tells the person they can do here:
     *
     *   full     the page's own content is editable in place
     *   fields   its headline text is editable; the listings on it are not
     *   browse   nothing on it is editable yet, but it is a way THROUGH to
     *            pages that are, and refusing to render it would make the
     *            site unbrowsable in editing mode
     *
     * @var array<string, array{kind: string, param: string, label: string, status: string}>
     */
    private const SURFACES = [
        // --- editorial pages: the full document editor -------------------
        'programme_article' => [
            'kind' => 'document', 'param' => 'key', 'label' => 'Feature', 'status' => 'full',
        ],
        'programme_profile' => [
            'kind' => 'document', 'param' => 'key', 'label' => 'Profile', 'status' => 'full',
        ],

        // --- programme pages: plain-text fields and a picture ------------
        'find_by_pid' => [
            'kind' => 'programme', 'param' => 'pid', 'label' => 'Programme', 'status' => 'full',
        ],
        // `programme_episodes`, `programme_credits` and `programme_player` are
        // NOT here, and that is not an oversight: all three are redirects
        // (App\Controller\RedirectAndCacheController) rather than pages. A
        // redirect has no markup to mark up, and listing one would give a
        // refusal saying "the site answered 301", which reads like a fault.
        // The episode guide, which is where `programme_episodes` sends you,
        // is here.
        'programme_episodes_guide' => [
            'kind' => 'programme', 'param' => 'pid', 'label' => 'Episodes', 'status' => 'fields',
        ],
        'programme_clips' => [
            'kind' => 'programme', 'param' => 'pid', 'label' => 'Clips', 'status' => 'fields',
        ],
        'programme_galleries' => [
            'kind' => 'programme', 'param' => 'pid', 'label' => 'Pictures', 'status' => 'fields',
        ],
        // THE PODCAST'S OWN PAGE. `status` is 'full' and not 'fields'
        // because for a podcastable brand this IS the programme's root page:
        // App\Controller\FindByPid\TlecController redirects the brand page
        // here, so the title and the description are edited here and nowhere
        // else. See the note in templates/podcast/podcast.html.twig.
        'programme_podcast_episodes_download' => [
            'kind' => 'programme', 'param' => 'pid', 'label' => 'Podcast', 'status' => 'full',
        ],
        'programme_article_listings' => [
            'kind' => 'programme', 'param' => 'pid', 'label' => 'Features', 'status' => 'fields',
        ],
        'programme_profile_listings' => [
            'kind' => 'programme', 'param' => 'pid', 'label' => 'Profiles', 'status' => 'fields',
        ],
        'programme_gallery' => [
            'kind' => 'gallery', 'param' => 'pid', 'label' => 'Picture gallery', 'status' => 'fields',
        ],

        // --- the schedule ------------------------------------------------
        'schedules_by_day' => [
            'kind' => 'schedule', 'param' => 'pid', 'label' => 'Schedule', 'status' => 'browse',
        ],
        'schedules_by_week' => [
            'kind' => 'schedule', 'param' => 'pid', 'label' => 'Schedule', 'status' => 'browse',
        ],
        'schedules_by_month' => [
            'kind' => 'schedule', 'param' => 'pid', 'label' => 'Schedule', 'status' => 'browse',
        ],
        'schedules_by_year' => [
            'kind' => 'schedule', 'param' => 'pid', 'label' => 'Schedule', 'status' => 'browse',
        ],
        'schedules_home' => [
            'kind' => 'site', 'param' => '', 'label' => 'Schedules', 'status' => 'browse',
        ],

        // --- the front of the site ---------------------------------------
        'home' => [
            'kind' => 'site', 'param' => '', 'label' => 'Front page', 'status' => 'fields',
        ],
    ];

    /**
     * WHICH KINDS OF PROGRAMME HAVE A PAGE WORTH OPENING THE EDITOR ON.
     *
     * `find_by_pid` is ONE route that dispatches on the row's type (see
     * config/routes.yaml's `!find_by_pid` and App\Controller\FindByPid\*),
     * so being in SURFACES above says "a programme page is editable" without
     * saying which SHAPES of programme page have had their regions marked up.
     * Six controllers answer that route and they do not all render a template
     * that has been through this work:
     *
     *   brand       find_by_pid/tlec.html.twig       marked up
     *               (and a podcastable brand redirects to
     *               templates/podcast/podcast.html.twig, also marked up -
     *               App\Admin\Controller\WysiwygController follows it)
     *   series      find_by_pid/series.html.twig     marked up
     *   episode     find_by_pid/episode.html.twig    marked up
     *   gallery     find_by_pid/gallery.html.twig    marked up
     *   collection  find_by_pid/group.html.twig      marked up
     *   season      find_by_pid/group.html.twig      marked up
     *   clip        find_by_pid/clip.html.twig       NOT marked up
     *   franchise   find_by_pid/example_entity.html.twig  NOT marked up
     *
     * A collection and a season share ONE template, because they are the
     * same page: a group, where it sits, and what is in it. See the note at
     * the top of templates/find_by_pid/group.html.twig. `franchise` is the
     * last thing on the placeholder, and nothing routes a franchise at all -
     * App\EventSubscriber\FindByPidRouterSubscriber 404s one - so it is not
     * work waiting to be done, it is a type with no page.
     *
     * This list is what lets /admin/programmes/{id} send somebody to the
     * editor for the kinds that have one and to the settings form for the
     * kinds that do not, instead of handing them an editing toolbar with
     * nothing under it. Marking a template up means adding its type here, and
     * adding it to the list in local/bin/wysiwyg-structural-identity.sh.
     *
     * @var array<string, bool>
     */
    private const PROGRAMME_SURFACES = [
        'brand' => true,
        'series' => true,
        'episode' => true,
        'gallery' => true,
        'collection' => true,
        'season' => true,
        'clip' => false,
        'franchise' => false,
    ];

    /**
     * Has a `core_entity.type` got an editing surface of its own?
     *
     * An unknown type answers false, which is the safe answer: it sends the
     * author to the form, which edits every type there is.
     */
    public static function hasProgrammeSurface(string $type): bool
    {
        return self::PROGRAMME_SURFACES[$type] ?? false;
    }

    public static function has(string $route): bool
    {
        return isset(self::SURFACES[$route]);
    }

    /** @return array{kind: string, param: string, label: string, status: string}|null */
    public static function get(string $route): ?array
    {
        return self::SURFACES[$route] ?? null;
    }

    /** @return string[] */
    public static function routes(): array
    {
        return array_keys(self::SURFACES);
    }
}
