<?php
declare(strict_types = 1);

namespace App\Site;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use PDOException;

/**
 * EVERY SETTING AN EDITOR CHANGES FOR THE WHOLE SITE, in one place.
 *
 * Stored in `admin_setting` (migrations/Version20261220120000.php), one JSON
 * value per name, and edited on two admin pages: /admin/homepage (featured,
 * shelves) and /admin/site (navigation, branding, footer links). Everything
 * that renders one of these reads it HERE - SiteChrome, the Twig globals,
 * the page-title prefix, the front page - so there is no second idea of what
 * the site is called or what its nav says.
 *
 * ===================== THE DEFAULT IS "AS BEFORE" =========================
 *
 * No row means the site behaves exactly as it did before settings existed:
 * the branding parameters from config/parameters.yaml, the built-in nav,
 * no footer links, nothing featured, every collection a shelf.
 * A BLANK stored branding value falls back to its parameter too, so clearing
 * a field in the admin is how an override is removed.
 *
 * A missing TABLE is the same as no rows (a deployment that has not migrated,
 * the test database): this is read while building the chrome of every page,
 * and a settings table is not worth a 500 on all of them.
 *
 * ===================== ADDING A SETTING ===================================
 *
 * A constant here, an accessor with its default, and a section on one of the
 * two admin pages (App\Admin\Controller\SettingsController). No migration.
 *
 * Read once per request and memoised; saving clears the memo. It is not put
 * in the read cache - it is one primary-key scan of a handful of rows.
 */
class SiteSettings
{
    public const HOMEPAGE_FEATURED = 'homepage.featured';
    public const HOMEPAGE_SHELVES = 'homepage.shelves';
    public const HOMEPAGE_BANNER = 'homepage.banner';
    public const HOMEPAGE_SECTIONS = 'homepage.sections';

    /**
     * The front page's sections below the banner and the featured item, in
     * their default order. Each is a `home_section_*` block in
     * templates/home/show.html.twig.
     */
    public const SECTION_NAMES = [
        'clips' => 'Latest clips',
        'shelves' => 'Collection shelves',
        'programmes' => 'More programmes (those on no shelf)',
        'features' => 'Latest features',
        'channels' => 'Browse by channel',
    ];
    public const SITE_NAVIGATION = 'site.navigation';
    public const SITE_BRANDING = 'site.branding';
    public const SITE_FOOTER_LINKS = 'site.footer_links';

    public const MODE_NONE = 'none';
    public const MODE_AUTOMATIC = 'automatic';
    public const MODE_CHOSEN = 'chosen';
    public const MODE_PROGRAMME = 'programme';
    public const MODE_URL = 'url';

    /** @var Connection */
    private $connection;

    /** @var array<string, string> the parameters, which a stored value overrides */
    private $brandDefaults;

    /** @var array<string, mixed>|null */
    private $values;

    public function __construct(
        Connection $connection,
        string $brandName,
        string $brandShortName,
        string $brandTagline,
        string $brandUrl
    ) {
        $this->connection = $connection;
        $this->brandDefaults = [
            'name' => $brandName,
            'shortName' => $brandShortName,
            'tagline' => $brandTagline,
            'url' => $brandUrl,
        ];
    }

    // ===================================================================
    // Storage

    /** @return mixed the decoded value, or $default when there is no row */
    public function get(string $name, $default = null)
    {
        $values = $this->load();

        return array_key_exists($name, $values) ? $values[$name] : $default;
    }

    /**
     * Store one value. NULL deletes the row, which restores the default.
     *
     * @param mixed $value anything json_encode() accepts
     */
    public function set(string $name, $value): void
    {
        // Delete-then-insert rather than an upsert: portable between MariaDB
        // and SQLite, and there is never a second writer of one setting.
        $this->connection->transactional(function (Connection $db) use ($name, $value) {
            $db->delete('admin_setting', ['name' => $name]);
            if ($value !== null) {
                $db->insert('admin_setting', [
                    'name' => $name,
                    'value' => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'updated_at' => (new DateTime())->format('Y-m-d H:i:s'),
                ]);
            }
        });

        $this->values = null;
    }

    // ===================================================================
    // Branding

    /**
     * @return array{name: string, shortName: string, tagline: string, url: string}
     *         stored values where set and not blank, the parameters otherwise
     */
    public function brand(): array
    {
        $stored = $this->get(self::SITE_BRANDING, []);
        $brand = $this->brandDefaults;
        foreach ($brand as $key => $default) {
            $value = is_array($stored) && isset($stored[$key]) && is_string($stored[$key]) ? trim($stored[$key]) : '';
            if ($value !== '') {
                $brand[$key] = $value;
            }
        }

        return $brand;
    }

    /** @return array<string, string> the parameters, for "leave blank for ..." hints */
    public function brandDefaults(): array
    {
        return $this->brandDefaults;
    }

    /** @return array<string, string> exactly what is stored, blanks included */
    public function storedBrand(): array
    {
        $stored = $this->get(self::SITE_BRANDING, []);
        $out = [];
        foreach (array_keys($this->brandDefaults) as $key) {
            $out[$key] = is_array($stored) && isset($stored[$key]) && is_string($stored[$key]) ? $stored[$key] : '';
        }

        return $out;
    }

    public function brandName(): string
    {
        return $this->brand()['name'];
    }

    public function brandShortName(): string
    {
        return $this->brand()['shortName'];
    }

    public function brandTagline(): string
    {
        return $this->brand()['tagline'];
    }

    public function brandUrl(): string
    {
        return $this->brand()['url'];
    }

    // ===================================================================
    // Navigation and footer

    /**
     * The stored navigation, or null for the built-in default. Its shape is
     * SiteNavigation's; see there.
     *
     * @return array[]|null
     */
    public function navigation(): ?array
    {
        $stored = $this->get(self::SITE_NAVIGATION);

        return is_array($stored) ? array_values(array_filter($stored, 'is_array')) : null;
    }

    /**
     * Footer links, in order. Anything that would not pass LinkValidator now
     * is dropped on the way out as well as refused on the way in, so a row
     * written some other way cannot put a script link in every footer.
     *
     * @return array<int, array{label: string, url: string}>
     */
    public function footerLinks(): array
    {
        $links = [];
        foreach ((array) $this->get(self::SITE_FOOTER_LINKS, []) as $link) {
            $label = is_array($link) ? trim((string) ($link['label'] ?? '')) : '';
            $url = is_array($link) ? trim((string) ($link['url'] ?? '')) : '';
            if ($label !== '' && LinkValidator::isValid($url)) {
                $links[] = ['label' => $label, 'url' => $url];
            }
        }

        return $links;
    }

    // ===================================================================
    // Homepage

    /**
     * What the front page features at the top:
     *
     *   none       nothing - the DEFAULT, and what any mode missing what it
     *              needs falls back to
     *   automatic  the newest published article
     *   chosen     one article, by content id
     *   programme  one programme (or collection, or anything with a page), by pid
     *   url        any address, with its own title, synopsis and picture
     *
     * @return array{mode: string, content_id: ?string, pid: ?string, title: string,
     *               url: string, synopsis: string, image_pid: ?string}
     */
    public function homepageFeatured(): array
    {
        $stored = $this->get(self::HOMEPAGE_FEATURED, []);
        $stored = is_array($stored) ? $stored : [];
        $string = function (string $key) use ($stored): string {
            return is_string($stored[$key] ?? null) ? trim($stored[$key]) : '';
        };

        $out = ['mode' => self::MODE_NONE, 'content_id' => null, 'pid' => null, 'title' => '',
            'url' => '', 'synopsis' => '', 'image_pid' => null];

        switch ($stored['mode'] ?? null) {
            case self::MODE_AUTOMATIC:
                $out['mode'] = self::MODE_AUTOMATIC;
                break;
            case self::MODE_CHOSEN:
                if ($string('content_id') !== '') {
                    $out['mode'] = self::MODE_CHOSEN;
                    $out['content_id'] = $string('content_id');
                }
                break;
            case self::MODE_PROGRAMME:
                if ($string('pid') !== '') {
                    $out['mode'] = self::MODE_PROGRAMME;
                    $out['pid'] = $string('pid');
                }
                break;
            case self::MODE_URL:
                // Checked on the way out as well as in, like footer links.
                if ($string('title') !== '' && LinkValidator::isValid($string('url'))) {
                    $out['mode'] = self::MODE_URL;
                    $out['title'] = $string('title');
                    $out['url'] = $string('url');
                    $out['synopsis'] = $string('synopsis');
                    $out['image_pid'] = $string('image_pid') !== '' ? $string('image_pid') : null;
                }
                break;
        }

        return $out;
    }

    /**
     * The welcome banner at the top of the front page. Nothing stored is the
     * banner as it was: shown, headed with the site name, the stock welcome
     * sentence, and the programme count. A blank heading or text means "the
     * default", not "empty" - hiding is what `visible` is for.
     *
     * @return array{visible: bool, heading: string, text: string, count: bool}
     */
    public function homepageBanner(): array
    {
        $stored = $this->get(self::HOMEPAGE_BANNER, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'visible' => !array_key_exists('visible', $stored) || (bool) $stored['visible'],
            'heading' => is_string($stored['heading'] ?? null) ? trim($stored['heading']) : '',
            'text' => is_string($stored['text'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $stored['text'])) : '',
            'count' => !array_key_exists('count', $stored) || (bool) $stored['count'],
        ];
    }

    /**
     * Every section, in the chosen order, with whether it is shown. Nothing
     * stored is all of them, in SECTION_NAMES order. A section the stored
     * list does not mention (one added to the code later) is appended, shown;
     * an unknown one is dropped.
     *
     * @return array<int, array{key: string, visible: bool}>
     */
    public function homepageSectionList(): array
    {
        $stored = $this->get(self::HOMEPAGE_SECTIONS, []);
        $out = [];
        $seen = [];
        foreach (is_array($stored) ? $stored : [] as $item) {
            $key = is_array($item) && is_string($item['key'] ?? null) ? $item['key'] : '';
            if (!isset(self::SECTION_NAMES[$key]) || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['key' => $key, 'visible' => !array_key_exists('visible', $item) || (bool) $item['visible']];
        }
        foreach (array_keys(self::SECTION_NAMES) as $key) {
            if (!isset($seen[$key])) {
                $out[] = ['key' => $key, 'visible' => true];
            }
        }

        return $out;
    }

    /** @return string[] the shown sections' keys, in order */
    public function homepageSections(): array
    {
        $keys = [];
        foreach ($this->homepageSectionList() as $section) {
            if ($section['visible']) {
                $keys[] = $section['key'];
            }
        }

        return $keys;
    }

    /**
     * @return array{mode: string, pids: string[]} pids in shelf order; empty
     *         and ignored in automatic mode
     */
    public function homepageShelves(): array
    {
        $stored = $this->get(self::HOMEPAGE_SHELVES, []);
        if (!is_array($stored) || ($stored['mode'] ?? null) !== self::MODE_CHOSEN) {
            return ['mode' => self::MODE_AUTOMATIC, 'pids' => []];
        }

        $pids = array_values(array_unique(array_filter(
            (array) ($stored['pids'] ?? []),
            function ($pid) {
                return is_string($pid) && $pid !== '';
            }
        )));

        return ['mode' => self::MODE_CHOSEN, 'pids' => $pids];
    }

    // ===================================================================

    /** @return array<string, mixed> */
    private function load(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }

        $this->values = [];
        try {
            foreach ($this->connection->fetchAll('SELECT name, value FROM admin_setting') as $row) {
                $decoded = json_decode((string) $row['value'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $this->values[(string) $row['name']] = $decoded;
                }
            }
        } catch (DBALException $e) {
            // No table: every setting is its default. See the class docblock.
        } catch (PDOException $e) {
            // The same, from a driver that does not wrap it.
        }

        return $this->values;
    }
}
