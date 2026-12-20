<?php
declare(strict_types = 1);

namespace App\Site;

/**
 * Whether an editor-supplied link is one the public site may print.
 *
 * Two shapes are allowed and nothing else:
 *
 *   /programmes/b0c93l0q     a path on this site - starts with ONE slash
 *   https://example.org/x    an absolute http or https URL with a host
 *
 * Everything else is refused, and the refusals are the point:
 * `javascript:`, `data:`, `vbscript:` and every other scheme (they run
 * script or smuggle content in a link a reader trusts because it is in the
 * site's own chrome); `//evil.example`, which a browser reads as an absolute
 * URL to another host while looking like a path; and anything with
 * whitespace or control characters, which is how scheme filters are usually
 * slipped past ("java\tscript:"). Output is escaped as well, separately -
 * validation decides what is a link, escaping decides how it is printed.
 */
final class LinkValidator
{
    public const MAX_LENGTH = 255;

    public static function isValid(string $url): bool
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\s\x00-\x1f\x7f]/', $url)) {
            return false;
        }

        if ($url[0] === '/') {
            return !isset($url[1]) || ($url[1] !== '/' && $url[1] !== '\\');
        }

        if (!preg_match('~^https?://~i', $url)) {
            return false;
        }

        $parts = parse_url($url);

        return $parts !== false && !empty($parts['host']);
    }
}
