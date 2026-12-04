<?php
declare(strict_types = 1);

namespace App\Media;

use App\Branding\ImageUrlBuilder;
use App\Media\Entity\Media;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The URLs uploaded media is served at.
 *
 * Audio and video are addressed by the pid of the Version they belong to plus
 * the extension of the stored file - `/media/{version pid}.mp3` to stream,
 * `/media/download/{version pid}.mp3` to download. A version pid rather than a
 * media row id because it is stable, already public, and makes the podcast
 * enclosure a URL that ends in `.mp3`, which some podcast clients still insist
 * on. Images keep the shape every image presenter already builds, through
 * App\Branding\ImageUrlBuilder.
 */
class MediaUrlGenerator
{
    /** @var UrlGeneratorInterface */
    private $router;

    public function __construct(UrlGeneratorInterface $router)
    {
        $this->router = $router;
    }

    /**
     * For an <audio src> / <video src>. Origin-relative by default.
     */
    public function streamUrl(Media $media, int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): ?string
    {
        return $this->generate('media_file', $media, $referenceType);
    }

    /**
     * For a download button or a podcast <enclosure url>. Pass
     * UrlGeneratorInterface::ABSOLUTE_URL for a feed.
     */
    public function downloadUrl(Media $media, int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): ?string
    {
        return $this->generate('media_download', $media, $referenceType);
    }

    public function imageUrl(Media $media, string $recipe = '480xn'): ?string
    {
        $filename = $media->getImageFilename();

        return $filename === null ? null : ImageUrlBuilder::recipe($recipe, $filename);
    }

    private function generate(string $route, Media $media, int $referenceType): ?string
    {
        $version = $media->getVersion();
        if ($version === null) {
            return null;
        }

        return $this->router->generate(
            $route,
            ['pid' => $version->getPid(), 'extension' => $media->getServedExtension()],
            $referenceType
        );
    }
}
