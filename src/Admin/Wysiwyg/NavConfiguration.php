<?php
declare(strict_types = 1);

namespace App\Admin\Wysiwyg;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;

/**
 * The stored navigation, over the top of the automatic one.
 *
 * ===================== THE RULE ===========================================
 *
 * The automatic navigation stays the default. App\Branding
 * \BrandingPlaceholderResolver asks the catalogue which sections a programme
 * actually has - episodes, clips, pictures, features, profiles, a podcast -
 * and offers one item for each. A programme with nothing configured gets
 * exactly what it got before, which matters: a publishing tool whose
 * navigation has to be built before it works is a worse tool than one whose
 * navigation follows the content.
 *
 * This class is the layer that lets a person disagree with it. Three verbs,
 * and no more:
 *
 *   RENAME   a built-in item, for one programme or for all of them
 *   HIDE     a built-in item that has content but should not be offered
 *   REORDER  the strip, and ADD items of your own pointing anywhere
 *
 * What it cannot do is SHOW a section the programme has nothing in, because
 * that link would 404 and a navigation item that 404s is worse than a missing
 * one. Availability is a fact about the catalogue; this is the editorial
 * layer over it.
 *
 * ===================== SCOPE ==============================================
 *
 * A row with `scope_pid` NULL applies to every programme; a row with a pid
 * applies to that one. When a programme has any rows of its own, its rows are
 * the whole answer for the items they mention - so "rename Episodes
 * everywhere" is one row and "and hide it on this one brand" is one more,
 * rather than a copy of the list per programme.
 */
class NavConfiguration
{
    /**
     * The built-in sections that CAN be configured, in their default order,
     * named as a reader meets them. These keys are what a stored row's
     * `section` column may contain; they are NOT route names or translation
     * keys, which is deliberate - the configuration should survive a route
     * being renamed.
     *
     * HOME IS IN THE LIST, BUT ONLY ITS VISIBILITY IS READ. It can be hidden
     * and it can be renamed; it can NOT be moved, and
     * App\Branding\BrandingPlaceholderResolver never looks at its position.
     *
     * That distinction is the whole of the earlier bug and the reason for the
     * careful wording. Home used to be fully unconfigurable because making it
     * configurable produced it: an override with position 0 given to
     * `episodes` sorted ahead of a Home that had no override at all, so the
     * strip read "All episodes - Home - Galleries" and the programme's own
     * page was in the middle of its own navigation. HIDING something cannot
     * reintroduce that, because hiding does not participate in the sort - so
     * the rule is relaxed exactly as far as it needs to be and no further.
     *
     * What needed it: a PODCAST. A podcast's page is its list of episodes to
     * download, not a programme page with a map on it, so a podcastable brand
     * hides Home BY DEFAULT - see `homeIsHiddenByDefault()`. A stored row
     * overrides that either way, which is what makes it the default rather
     * than the behaviour.
     */
    public const SECTIONS = ['home', 'episodes', 'clips', 'galleries', 'features', 'profiles', 'podcasts'];

    /** What each built-in section is called when nothing has renamed it. */
    public const SECTION_LABELS = [
        'home' => 'Home',
        'episodes' => 'Episodes',
        'clips' => 'Clips',
        'galleries' => 'Pictures',
        'features' => 'Features',
        'profiles' => 'Profiles',
        'podcasts' => 'Podcast',
    ];

    /** @var Connection */
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Is "Home" offered on this programme unless somebody says otherwise?
     *
     * NO, FOR A PODCAST. A podcast is a feed of episodes; the page somebody
     * wants is `/programmes/{pid}/episodes/downloads`, which is the one with
     * the episodes and the feed address on it. Offering "Home" first sends
     * them to a programme page with a synopsis and a map, which for a podcast
     * is the least useful page about it.
     *
     * A fact about the programme, not a setting: `is_podcastable` is what the
     * publisher ticked, and the same flag already decides whether the Podcast
     * section and the RSS feed exist at all. An `admin_nav_item` row for the
     * `home` section overrides this in either direction.
     */
    public static function homeIsHiddenByDefault(bool $isPodcastable): bool
    {
        return $isPodcastable;
    }

    /**
     * The overrides that apply to one programme: the site-wide rows with that
     * programme's own rows laid on top.
     *
     * Returned keyed by section for the built-ins, plus a list of custom
     * items, because that is how the one consumer uses it - it walks the
     * sections it has found and asks "has this been renamed, hidden or
     * moved?".
     *
     * @return array{sections: array<string, array{label: ?string, position: int, visible: bool}>, custom: array[]}
     */
    public function forProgramme(string $pid): array
    {
        try {
            $rows = $this->connection->fetchAll(
                'SELECT scope_pid, section, label, url, position, is_visible FROM admin_nav_item'
                . ' WHERE scope_pid IS NULL OR scope_pid = :pid'
                // NULL scope first, so a programme's own row overwrites it.
                . ' ORDER BY (scope_pid IS NOT NULL) ASC, position ASC, id ASC',
                ['pid' => $pid]
            );
        } catch (DBALException $e) {
            // This query runs on EVERY public page, from the navigation in the
            // page chrome, so a database without
            // migrations/Version20261201120000 applied - the fixture database
            // the tests build with schema:create from the vendor entities, a
            // half-migrated deployment - must not turn every programme page
            // into a 500. "Nothing configured" is the right answer and it is
            // also the true one: the automatic navigation is the default and
            // an empty answer leaves it exactly as it was.
            //
            // Exactly the same reasoning, and the same shape, as
            // DocumentStore::publishedCountsForProgramme().
            return ['sections' => [], 'custom' => []];
        }

        $sections = [];
        $custom = [];

        foreach ($rows as $row) {
            $section = $row['section'] === null ? null : (string) $row['section'];
            $entry = [
                'label' => $row['label'] === null || $row['label'] === '' ? null : (string) $row['label'],
                'position' => (int) $row['position'],
                'visible' => (bool) (int) $row['is_visible'],
            ];

            if ($section === null) {
                if ($entry['visible'] && (string) ($row['url'] ?? '') !== '') {
                    $custom[] = $entry + ['url' => (string) $row['url']];
                }
                continue;
            }

            $sections[$section] = $entry;
        }

        usort($custom, function (array $a, array $b): int {
            return $a['position'] <=> $b['position'];
        });

        return ['sections' => $sections, 'custom' => $custom];
    }

    /**
     * Everything stored, for the editor's inspector.
     *
     * @return array[]
     */
    public function all(?string $pid): array
    {
        try {
            $rows = $this->connection->fetchAll(
                'SELECT id, scope_pid, section, label, url, position, is_visible FROM admin_nav_item'
                . ' WHERE scope_pid IS NULL OR scope_pid = :pid'
                . ' ORDER BY (scope_pid IS NOT NULL) ASC, position ASC, id ASC',
                ['pid' => (string) $pid]
            );
        } catch (DBALException $e) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'scope' => $row['scope_pid'] === null ? 'everywhere' : (string) $row['scope_pid'],
                'section' => $row['section'] === null ? null : (string) $row['section'],
                'label' => (string) ($row['label'] ?? ''),
                'url' => (string) ($row['url'] ?? ''),
                'position' => (int) $row['position'],
                'visible' => (bool) (int) $row['is_visible'],
            ];
        }

        return $out;
    }

    /**
     * Replace the configuration for one scope with what was sent.
     *
     * One write of the whole strip rather than a verb per item: reordering
     * three items, renaming one and hiding another is one editorial action,
     * and the same argument that made the document API a single POST applies
     * to six navigation items.
     *
     * @param array[] $items
     */
    public function replace(?string $pid, array $items): void
    {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->connection->beginTransaction();
        try {
            if ($pid === null || $pid === '') {
                $this->connection->executeUpdate('DELETE FROM admin_nav_item WHERE scope_pid IS NULL');
                $scope = null;
            } else {
                $this->connection->executeUpdate(
                    'DELETE FROM admin_nav_item WHERE scope_pid = :pid',
                    ['pid' => $pid]
                );
                $scope = $pid;
            }

            $position = 0;
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $section = isset($item['section']) && in_array($item['section'], self::SECTIONS, true)
                    ? (string) $item['section']
                    : null;
                $label = trim((string) ($item['label'] ?? ''));
                $url = trim((string) ($item['url'] ?? ''));

                // A custom item with nowhere to go is not an item.
                if ($section === null && ($url === '' || $label === '')) {
                    continue;
                }
                // Same-site or absolute http(s) only. A navigation item is the
                // one link on a page a reader has most reason to trust.
                if ($section === null && !$this->isAcceptableUrl($url)) {
                    continue;
                }

                $this->connection->insert('admin_nav_item', [
                    'scope_pid' => $scope,
                    'section' => $section,
                    'label' => $label === '' ? null : mb_substr($label, 0, 64),
                    'url' => $section === null ? mb_substr($url, 0, 255) : null,
                    'position' => $position,
                    'is_visible' => ($item['visible'] ?? true) ? 1 : 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $position++;
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();

            throw $e;
        }
    }

    private function isAcceptableUrl(string $url): bool
    {
        if ($url[0] === '/' && strpos($url, '//') !== 0) {
            return true;
        }

        return (bool) preg_match('#^https?://#i', $url);
    }
}
