<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use App\Branding\SiteChrome;
use App\Catalogue\SiteCatalogue;
use App\Site\LinkValidator;
use App\Site\SiteNavigation;
use App\Site\SiteSettings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two site-wide settings pages, both in the admin's top navigation:
 *
 *   /admin/homepage  what the front page features: the featured article and
 *                    which collections are shelves, in what order.
 *   /admin/site      what every page carries: the site navigation, the
 *                    site's name and tagline, and the footer links.
 *
 * Everything is stored through App\Site\SiteSettings, whose defaults are the
 * site as it was before these pages existed - so saving an untouched form
 * changes nothing anybody can see.
 *
 * ORDERED LISTS are App\Admin\Form\Field::orderedList(): one hidden JSON
 * input per list, edited in the browser by a draggable list
 * (assets/js-admin/forms/ListField.jsx). Everything it posts is checked
 * here, so the widget is a convenience, never the rule.
 */
class SettingsController extends AdminController
{
    // =======================================================================
    // /admin/homepage

    public function homepage(Request $request, SiteSettings $settings, SiteCatalogue $site): Response
    {
        $collections = $this->em()->getConnection()->fetchAll(
            'SELECT g.pid, g.title, p.title AS parent_title,'
            . ' (SELECT COUNT(*) FROM membership m WHERE m.group_id = g.id) AS member_count'
            . ' FROM core_entity g LEFT JOIN core_entity p ON p.id = g.parent_id'
            . " WHERE g.type = 'collection' AND g.is_embargoed = 0"
            . ' ORDER BY g.parent_id IS NOT NULL, CASE WHEN g.position IS NULL THEN 1 ELSE 0 END,'
            . ' g.position, g.title, g.id'
        );
        $offered = [];
        foreach ($collections as $collection) {
            $count = (int) $collection['member_count'];
            $offered[] = [
                'pid' => (string) $collection['pid'],
                'title' => (string) $collection['title'],
                'detail' => trim(($collection['parent_title'] !== null ? 'in ' . $collection['parent_title'] . ', ' : '')
                    . $count . ' item' . ($count === 1 ? '' : 's')
                    . ($count === 0 ? ': an empty collection is never shown' : '')),
            ];
        }
        $known = array_flip(array_column($offered, 'pid'));

        $featured = $settings->homepageFeatured();

        $fields = [];
        $banner = $settings->homepageBanner();
        $fields[] = Field::checkbox('banner_visible', 'Show the welcome banner')
            ->section('Banner')
            ->withValue($banner['visible'])
            ->help('The heading, tagline and welcome text at the very top of the front page.');
        $fields[] = Field::text('banner_heading', 'Heading')
            ->section('Banner')
            ->maxLength(255)
            ->withValue($banner['heading'])
            ->placeholder($settings->brandName())
            ->help('Blank uses the site name. The tagline under it is set in Site config.');
        $fields[] = Field::textarea('banner_text', 'Welcome text')
            ->section('Banner')
            ->rows(3)
            ->withValue($banner['text'])
            ->placeholder($settings->brandName() . ' is a catalogue of programmes, episodes, clips and galleries, published from this site.')
            ->help('Plain text; a blank line starts a new paragraph. Blank uses the sentence shown.');
        $fields[] = Field::checkbox('banner_count', 'Show how many programmes there are')
            ->section('Banner')
            ->withValue($banner['count']);

        $fields[] = Field::select('featured_mode', 'What is featured', [
            SiteSettings::MODE_NONE => 'Nothing',
            SiteSettings::MODE_AUTOMATIC => 'The newest published article, automatically',
            SiteSettings::MODE_CHOSEN => 'An article',
            SiteSettings::MODE_PROGRAMME => 'A programme',
            SiteSettings::MODE_URL => 'A link to any address',
        ])
            // Required, so the form adds no "- none -" option of its own:
            // "Nothing" is the choice that means none.
            ->required()
            ->section('Featured')
            ->withValue($featured['mode'])
            ->help('The large item at the top of the front page. Anything chosen that is later '
                . 'unpublished or deleted stops being featured, rather than leaving a gap.');

        $fields[] = Field::select('featured', 'The article', $this->articleChoices())
            ->searchable('article')
            ->section('Featured')
            ->withValue((string) $featured['content_id']);

        $programmeId = $featured['pid'] !== null
            ? $this->em()->getConnection()->fetchColumn('SELECT id FROM core_entity WHERE pid = :pid', ['pid' => $featured['pid']])
            : null;
        $fields[] = Field::select(
            'featured_programme',
            'The programme',
            ['' => '- none chosen -'] + $this->catalogue()->containerChoices(array_keys(CatalogueQueries::ENTITY_TYPES))
        )
            ->searchable('promotion-target')
            ->section('Featured')
            ->withValue($programmeId === false || $programmeId === null ? '' : (string) $programmeId)
            ->help('Its own picture and short synopsis are used.');

        $fields[] = Field::text('featured_url', 'Address')
            ->section('Featured')
            ->maxLength(LinkValidator::MAX_LENGTH)
            ->withValue($featured['url'])
            ->placeholder('/programmes/... or https://...');
        $fields[] = Field::text('featured_title', 'Title')
            ->section('Featured')
            ->maxLength(255)
            ->withValue($featured['title']);
        $fields[] = Field::textarea('featured_synopsis', 'Synopsis (optional)')
            ->section('Featured')
            ->rows(2)
            ->withValue($featured['synopsis']);
        $imageId = $featured['image_pid'] !== null
            ? $this->em()->getConnection()->fetchColumn('SELECT id FROM image WHERE pid = :pid', ['pid' => $featured['image_pid']])
            : null;
        $fields[] = Field::select('featured_image', 'Picture (optional)', ['' => '- none -'] + $this->catalogue()->imageChoices())
            ->searchable('picture')
            ->section('Featured')
            ->withValue($imageId === false || $imageId === null ? '' : (string) $imageId);

        $fields[] = Field::orderedList('sections', 'What the front page shows below the featured item, in what order', $settings->homepageSectionList(), [
            'kind' => 'sections',
            'names' => SiteSettings::SECTION_NAMES,
        ])->section('Sections')
            ->help('Drag to reorder. A section with nothing in it is left out whether or not it is shown here.');

        $fields[] = Field::orderedList('shelves', 'Which collections are shelves, in what order', $settings->homepageShelves(), [
            'kind' => 'shelves',
            'collections' => $offered,
            // What Automatic shows now, for its preview.
            'automaticPids' => array_column($site->shelves(1), 'pid'),
        ])->section('Collection shelves');

        $form = $this->form('homepage_settings', $fields);

        if ($form->handle($request)) {
            $featuredValue = $this->featuredFrom($form);
            if ($form->hasErrors()) {
                return $this->renderAdmin('admin/settings/homepage.html.twig', [
                    'admin_section' => 'homepage',
                    'admin_title' => 'Homepage',
                    'form' => $form,
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $settings->set(SiteSettings::HOMEPAGE_FEATURED, $featuredValue);

            $bannerValue = [
                'visible' => $form->getBool('banner_visible'),
                'heading' => mb_substr(trim($form->getString('banner_heading')), 0, 255),
                // Browsers post line breaks as CRLF; paragraphs are split on
                // a blank line, so store plain LF.
                'text' => trim(str_replace(["\r\n", "\r"], "\n", $form->getString('banner_text'))),
                'count' => $form->getBool('banner_count'),
            ];
            // The defaults are not stored, so a later change to them applies.
            $settings->set(SiteSettings::HOMEPAGE_BANNER, $bannerValue === [
                'visible' => true, 'heading' => '', 'text' => '', 'count' => true,
            ] ? null : $bannerValue);

            // Known keys only, each once; SiteSettings appends any left out.
            $sections = [];
            $posted = json_decode($form->getString('sections'), true);
            foreach (is_array($posted) ? $posted : [] as $item) {
                $key = is_array($item) && is_string($item['key'] ?? null) ? $item['key'] : '';
                if (isset(SiteSettings::SECTION_NAMES[$key]) && !isset($sections[$key])) {
                    $sections[$key] = ['key' => $key, 'visible' => (bool) ($item['visible'] ?? true)];
                }
            }
            $sections = array_values($sections);
            $default = array_map(function (string $key): array {
                return ['key' => $key, 'visible' => true];
            }, array_keys(SiteSettings::SECTION_NAMES));
            $settings->set(SiteSettings::HOMEPAGE_SECTIONS, $sections === [] || $sections === $default ? null : $sections);

            $shelves = json_decode($form->getString('shelves'), true);
            if (is_array($shelves) && ($shelves['mode'] ?? '') === SiteSettings::MODE_CHOSEN) {
                $pids = array_values(array_unique(array_filter(
                    array_map('strval', (array) ($shelves['pids'] ?? [])),
                    function (string $pid) use ($known): bool {
                        return isset($known[$pid]);
                    }
                )));
                $settings->set(SiteSettings::HOMEPAGE_SHELVES, ['mode' => SiteSettings::MODE_CHOSEN, 'pids' => $pids]);
                $this->notice($pids === []
                    ? 'Saved. No collections are chosen, so the front page has no shelves now.'
                    : sprintf('Saved. %d shelves on the front page.', count($pids)));
            } else {
                $settings->set(SiteSettings::HOMEPAGE_SHELVES, null);
                $this->notice('Saved. Every top-level collection is a shelf.');
            }

            $this->resetReadCache();

            return $this->redirectToRoute('admin_homepage');
        }

        return $this->renderAdmin('admin/settings/homepage.html.twig', [
            'admin_section' => 'homepage',
            'admin_title' => 'Homepage',
            'form' => $form,
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * The submitted featured choice in SiteSettings' stored shape, or null
     * for nothing. What a mode needs and is missing is a form error.
     *
     * @return array<string, string>|null
     */
    private function featuredFrom(Form $form): ?array
    {
        $db = $this->em()->getConnection();

        switch ($form->getString('featured_mode')) {
            case SiteSettings::MODE_AUTOMATIC:
                return ['mode' => SiteSettings::MODE_AUTOMATIC];

            case SiteSettings::MODE_CHOSEN:
                $contentId = $form->getString('featured');
                if ($contentId === '') {
                    $form->addError('featured', 'Choose the article to feature.');

                    return null;
                }

                return ['mode' => SiteSettings::MODE_CHOSEN, 'content_id' => $contentId];

            case SiteSettings::MODE_PROGRAMME:
                $id = $form->getInt('featured_programme');
                $pid = $id === null ? false : $db->fetchColumn('SELECT pid FROM core_entity WHERE id = :id', ['id' => $id]);
                if ($pid === false || $pid === null) {
                    $form->addError('featured_programme', 'Choose the programme to feature.');

                    return null;
                }

                return ['mode' => SiteSettings::MODE_PROGRAMME, 'pid' => (string) $pid];

            case SiteSettings::MODE_URL:
                $url = trim($form->getString('featured_url'));
                $title = trim($form->getString('featured_title'));
                if (!LinkValidator::isValid($url)) {
                    $form->addError('featured_url', 'That ' . self::NOT_AN_ADDRESS);
                }
                if ($title === '') {
                    $form->addError('featured_title', 'A featured link needs a title.');
                }
                $imageId = $form->getInt('featured_image');
                $imagePid = $imageId === null ? false : $db->fetchColumn('SELECT pid FROM image WHERE id = :id', ['id' => $imageId]);

                return [
                    'mode' => SiteSettings::MODE_URL,
                    'url' => $url,
                    'title' => mb_substr($title, 0, 255),
                    'synopsis' => trim($form->getString('featured_synopsis')),
                    'image_pid' => $imagePid === false || $imagePid === null ? '' : (string) $imagePid,
                ];

            default:
                return null;
        }
    }

    /**
     * Every published article, newest first: the featured field's options,
     * which are both what the searchable picker is allowed to set and what
     * the field falls back to without it.
     *
     * @return array<string, string> content id => title
     */
    private function articleChoices(): array
    {
        $rows = $this->em()->getConnection()->fetchAll(
            "SELECT content_id, title FROM admin_document WHERE type = 'article' AND state = 'published'"
            . ' ORDER BY COALESCE(published_at, updated_at) DESC, id DESC'
        );

        $choices = ['' => '- none chosen -'];
        foreach ($rows as $row) {
            $choices[(string) $row['content_id']] = (string) $row['title'];
        }

        return $choices;
    }

    // =======================================================================
    // /admin/site

    public function site(Request $request, SiteSettings $settings, SiteChrome $chrome): Response
    {
        $builtins = $chrome->builtinNavItems(true);
        $builtinLabels = array_map(function (array $builtin): string {
            return $builtin['label'];
        }, $builtins);

        $navigation = array_map(function (array $entry): array {
            return $entry['builtin'] !== null
                ? ['builtin' => $entry['builtin'], 'label' => $entry['label'], 'visible' => $entry['visible']]
                : ['label' => $entry['label'], 'url' => $entry['url'], 'visible' => $entry['visible']];
        }, SiteNavigation::entries($settings->navigation(), $builtins));

        $stored = $settings->storedBrand();
        $defaults = $settings->brandDefaults();

        $fields = [];

        // -- Navigation -----------------------------------------------------
        $fields[] = Field::orderedList('navigation', 'Links along the top of every page', $navigation, [
            'kind' => 'navigation',
            'builtins' => $builtinLabels,
        ])
            ->section('Site navigation')
            ->help('Built-in pages can be renamed (blank keeps the usual name) and hidden, not removed; '
                . 'Schedules only appears when a channel has a schedule. Your own links go to a page '
                . 'on this site (starting with /) or a full http(s) address.');

        // -- Footer links ---------------------------------------------------
        $fields[] = Field::orderedList('footer_links', 'Links in the footer', $settings->footerLinks(), ['kind' => 'links'])
            ->section('Footer')
            ->help('Shown in the footer of every page, in this order.');

        // -- Branding -------------------------------------------------------
        $brandFields = [
            'name' => ['Site name', 'Used in page titles and the footer.'],
            'shortName' => ['Short name', 'Shown in the top bar.'],
            'tagline' => ['Tagline', 'A line under the name in the footer. Optional.'],
            'url' => ['Link for the name', 'Where the name in the footer links to. Optional.'],
        ];
        foreach ($brandFields as $key => [$label, $help]) {
            $fields[] = Field::text('brand_' . $key, $label)
                ->section('Branding')
                ->narrow()
                ->maxLength(255)
                ->withValue($stored[$key])
                ->placeholder($defaults[$key])
                ->help($help . ($defaults[$key] !== ''
                    ? ' Blank uses the default, "' . $defaults[$key] . '".'
                    : ''));
        }

        $form = $this->form('site_settings', $fields);

        if ($form->handle($request)) {
            $navigation = $this->navigationFrom($form, $builtins);
            $footerLinks = $this->linksFrom($form);

            $brand = [];
            foreach (array_keys($brandFields) as $key) {
                $brand[$key] = trim($form->getString('brand_' . $key));
            }
            if ($brand['url'] !== '' && !LinkValidator::isValid($brand['url'])) {
                $form->addError('brand_url', self::NOT_AN_ADDRESS);
            }

            if (!$form->hasErrors()) {
                $settings->set(SiteSettings::SITE_BRANDING, array_filter($brand, 'strlen') ? $brand : null);
                $settings->set(SiteSettings::SITE_NAVIGATION, $navigation);
                $settings->set(SiteSettings::SITE_FOOTER_LINKS, $footerLinks === [] ? null : $footerLinks);
                $this->resetReadCache();
                $this->notice('Saved. Every page shows the change from its next load.');

                return $this->redirectToRoute('admin_site');
            }
        }

        return $this->renderAdmin('admin/settings/site.html.twig', [
            'admin_section' => 'site',
            'admin_title' => 'Site config',
            'form' => $form,
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    private const NOT_AN_ADDRESS = 'is not an address: use a page on this site starting with /, or a full http(s) address.';

    /**
     * The posted navigation, checked: every built-in present once and only
     * known ones, every custom link labelled and with a safe address.
     *
     * @param array<string, mixed> $builtins
     * @return array[]
     */
    private function navigationFrom(Form $form, array $builtins): array
    {
        $posted = json_decode($form->getString('navigation'), true);
        if (!is_array($posted)) {
            $form->addError('navigation', 'The navigation could not be read. Reload the page and try again.');

            return [];
        }

        $out = [];
        $seen = [];
        foreach ($posted as $item) {
            if (!is_array($item)) {
                continue;
            }
            $label = trim((string) ($item['label'] ?? ''));
            $visible = !array_key_exists('visible', $item) || (bool) $item['visible'];
            $builtin = isset($item['builtin']) ? (string) $item['builtin'] : '';

            if ($builtin !== '') {
                if (isset($builtins[$builtin]) && !isset($seen[$builtin])) {
                    $seen[$builtin] = true;
                    $out[] = ['builtin' => $builtin, 'label' => mb_substr($label, 0, 64), 'visible' => $visible];
                }
                continue;
            }

            $url = trim((string) ($item['url'] ?? ''));
            if ($label === '' && $url === '') {
                continue;
            }
            if ($label === '') {
                $form->addError('navigation', 'A link to "' . $url . '" needs a label.');
                continue;
            }
            if (!LinkValidator::isValid($url)) {
                $form->addError('navigation', '"' . $label . '": "' . $url . '" ' . self::NOT_AN_ADDRESS);
                continue;
            }
            $out[] = ['label' => mb_substr($label, 0, 64), 'url' => $url, 'visible' => $visible];
        }

        return $out;
    }

    /** @return array<int, array{label: string, url: string}> */
    private function linksFrom(Form $form): array
    {
        $posted = json_decode($form->getString('footer_links'), true);
        if (!is_array($posted)) {
            $form->addError('footer_links', 'The footer links could not be read. Reload the page and try again.');

            return [];
        }

        $out = [];
        foreach ($posted as $item) {
            $label = is_array($item) ? trim((string) ($item['label'] ?? '')) : '';
            $url = is_array($item) ? trim((string) ($item['url'] ?? '')) : '';
            if ($label === '' && $url === '') {
                continue;
            }
            if ($label === '') {
                $form->addError('footer_links', 'A link to "' . $url . '" needs a label.');
                continue;
            }
            if (!LinkValidator::isValid($url)) {
                $form->addError('footer_links', '"' . $label . '": "' . $url . '" ' . self::NOT_AN_ADDRESS);
                continue;
            }
            $out[] = ['label' => mb_substr($label, 0, 64), 'url' => $url];
        }

        return $out;
    }
}
