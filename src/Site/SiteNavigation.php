<?php
declare(strict_types = 1);

namespace App\Site;

/**
 * THE PUBLIC SITE NAVIGATION: the built-in pages plus an editor's own links,
 * in the editor's order, with the editor's labels.
 *
 * Pure: it is given the stored configuration (SiteSettings::navigation()),
 * the built-in pages as SiteChrome knows them, and the request, and returns
 * what to print. That is what makes the rules below testable without a
 * kernel (tests/Site/SiteNavigationTest.php).
 *
 * ===================== THE STORED SHAPE ===================================
 *
 * An ordered list. Each entry is EITHER
 *
 *   {"builtin": "clips", "label": "", "visible": true}
 *       a built-in page. A blank label means "the translated default". The
 *       page's own address and its own availability rule (Schedules only when
 *       a service has a schedule) are not editable, so a renamed Schedules
 *       still disappears on a site that has none.
 *   {"label": "Drama", "url": "/programmes/p0c1abcd", "visible": true}
 *       a custom link, validated by LinkValidator on the way in AND on the
 *       way out.
 *
 * Nothing stored means the built-ins in their default order - the nav as it
 * was before it could be edited. A built-in missing from a stored list (one
 * added to the code after the list was saved) is appended, shown, so a new
 * page is never unreachable because an old list did not mention it.
 *
 * ===================== "CURRENT" ==========================================
 *
 * A built-in is current when the request's ROUTE is one of its routes (or,
 * for Schedules, starts with "schedules"), as before. A custom link is
 * current when the request PATH equals the link's path; an absolute URL is
 * never current, because it is somewhere else.
 */
final class SiteNavigation
{
    /**
     * @param array[]|null $stored SiteSettings::navigation()
     * @param array<string, array{label: string, href: string, routes: string[], available: bool}> $builtins
     *        in default order
     * @return array<int, array{label: string, href: string, current: bool}>
     */
    public static function items(?array $stored, array $builtins, string $route, string $path): array
    {
        $items = [];
        foreach (self::entries($stored, $builtins) as $entry) {
            if (!$entry['visible']) {
                continue;
            }

            if ($entry['builtin'] !== null) {
                $builtin = $builtins[$entry['builtin']];
                if (!$builtin['available']) {
                    continue;
                }
                $items[] = [
                    'label' => $entry['label'] !== '' ? $entry['label'] : $builtin['label'],
                    'href' => $builtin['href'],
                    'current' => self::routeMatches($route, $builtin['routes']),
                ];
                continue;
            }

            $items[] = [
                'label' => $entry['label'],
                'href' => $entry['url'],
                'current' => $entry['url'][0] === '/' && self::pathOf($entry['url']) === $path,
            ];
        }

        return $items;
    }

    /**
     * The stored list made whole and safe: every built-in present exactly
     * once, unknown built-ins and invalid custom links dropped. This is also
     * what the admin editor shows.
     *
     * @param array[]|null $stored
     * @param array<string, mixed> $builtins keyed by built-in name, in default order
     * @return array<int, array{builtin: ?string, label: string, url: string, visible: bool}>
     */
    public static function entries(?array $stored, array $builtins): array
    {
        $entries = [];
        $seen = [];

        foreach ($stored ?? [] as $raw) {
            $builtin = isset($raw['builtin']) && is_string($raw['builtin']) ? $raw['builtin'] : null;
            $label = trim((string) ($raw['label'] ?? ''));
            $visible = !array_key_exists('visible', $raw) || (bool) $raw['visible'];

            if ($builtin !== null) {
                if (!isset($builtins[$builtin]) || isset($seen[$builtin])) {
                    continue;
                }
                $seen[$builtin] = true;
                $entries[] = ['builtin' => $builtin, 'label' => $label, 'url' => '', 'visible' => $visible];
                continue;
            }

            $url = trim((string) ($raw['url'] ?? ''));
            if ($label !== '' && LinkValidator::isValid($url)) {
                $entries[] = ['builtin' => null, 'label' => $label, 'url' => $url, 'visible' => $visible];
            }
        }

        foreach (array_keys($builtins) as $name) {
            if (!isset($seen[$name])) {
                $entries[] = ['builtin' => $name, 'label' => '', 'url' => '', 'visible' => true];
            }
        }

        return $entries;
    }

    /** @param string[] $routes */
    private static function routeMatches(string $route, array $routes): bool
    {
        if ($route === '') {
            return false;
        }
        foreach ($routes as $candidate) {
            if ($route === $candidate || ($candidate === 'schedules' && strpos($route, 'schedules') === 0)) {
                return true;
            }
        }

        return false;
    }

    private static function pathOf(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return $path === '' ? '/' : $path;
    }
}
