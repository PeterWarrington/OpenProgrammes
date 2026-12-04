<?php
declare(strict_types = 1);

namespace App\Branding;

/**
 * Where image URLs point.
 *
 * Every image on the site used to be resized on the fly by an external image
 * service at https://ichef.bbci.co.uk/images/ic/{recipe}/{pid}.{ext}, and that
 * absolute URL was hardcoded in half a dozen presenters (and in the pinned
 * programmes-pages-service package, which is why `localise()` exists). The
 * browser fetched it on every page, so the app was not self-contained.
 *
 * The path shape is kept deliberately - {recipe}/{filename}, where a recipe is
 * `320x180`, `320x180_b` or `320xn` - and only the origin changes, so the
 * media wave can serve real uploaded files from this route without any of the
 * presenters changing again. Until it does, App\Controller\ImageController
 * answers with a flat placeholder at the requested aspect ratio.
 *
 * Change BASE_PATH to put images somewhere else (a CDN, a separate host).
 */
final class ImageUrlBuilder
{
    /**
     * Local, origin-relative. Served by the `local_image` route in
     * config/routes.yaml.
     */
    public const BASE_PATH = '/images/ic';

    /** The external service this replaces. */
    private const UPSTREAM_BASE = 'https://ichef.bbci.co.uk/images/ic';

    private function __construct()
    {
    }

    public static function recipe(string $recipe, string $filename): string
    {
        return self::BASE_PATH . '/' . $recipe . '/' . $filename;
    }

    /**
     * Rewrite an already-built upstream image URL onto the local base.
     *
     * Needed where the URL is built inside a pinned vendor package
     * (BBC\ProgrammesPagesService\Domain\Entity\Image::getUrl(), which holds
     * the filename and its extension privately) and cannot be built from
     * parts on our side.
     */
    public static function localise(string $url): string
    {
        if (strpos($url, self::UPSTREAM_BASE) === 0) {
            return self::BASE_PATH . substr($url, strlen(self::UPSTREAM_BASE));
        }

        return $url;
    }
}
