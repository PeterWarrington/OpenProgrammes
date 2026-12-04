<?php
declare(strict_types = 1);

namespace App\Branding\Twig;

use App\Branding\ImageUrlBuilder;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig_Extension;
use Twig_Filter;

/**
 * `|local_image` - rewrite an image URL onto this site's own image base.
 *
 * Templates get image URLs from
 * BBC\ProgrammesPagesService\Domain\Entity\Image::getUrl(), which hardcodes
 * the external image service's host inside a pinned vendor package. This
 * filter moves them onto the local base (App\Branding\ImageUrlBuilder) so the
 * browser never fetches from a third party.
 *
 * Pass `true` for the metadata that needs an absolute URL - og:image and
 * friends are consumed by crawlers, not the page.
 */
class ImageUrlExtension extends Twig_Extension
{
    /** @var RequestStack */
    private $requestStack;

    public function __construct(RequestStack $requestStack)
    {
        $this->requestStack = $requestStack;
    }

    public function getFilters()
    {
        return [
            new Twig_Filter('local_image', [$this, 'localImage']),
        ];
    }

    public function localImage(?string $url, bool $absolute = false): string
    {
        if ($url === null || $url === '') {
            return '';
        }

        $local = ImageUrlBuilder::localise($url);

        if (!$absolute || strpos($local, '/') !== 0) {
            return $local;
        }

        $request = $this->requestStack->getCurrentRequest();

        return $request ? $request->getSchemeAndHttpHost() . $local : $local;
    }
}
