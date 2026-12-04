<?php
declare(strict_types=1);

namespace App\Controller\Podcast;

use App\Branding\ImageUrlBuilder;
use App\Controller\BaseController;
use App\Media\MediaLibrary;
use App\Media\MediaUrlGenerator;
use BBC\ProgrammesPagesService\Domain\Entity\Collection;
use BBC\ProgrammesPagesService\Domain\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Domain\Entity\Image;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeContainer;
use BBC\ProgrammesPagesService\Service\PodcastsService;
use BBC\ProgrammesPagesService\Service\VersionsService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The podcast RSS feed: /programmes/{pid}/episodes/downloads.rss
 *
 * This URL used to 301 to podcasts.files.bbci.co.uk/{pid}.rss - the feed was
 * generated and hosted by someone else, and this application never had one.
 * Now that media is uploaded files this application serves, the feed has to be
 * generated here too, and this is it.
 *
 * It is the machine-readable twin of the downloads page
 * (App\Controller\Podcast\PodcastController): same entity, same TLEO-only
 * redirect, same query, so the feed and the page it belongs to cannot disagree
 * about what is in it. What a podcast client needs and the page does not show
 * - absolute URLs, and an <enclosure> with a byte length and a media type -
 * comes from the media rows.
 *
 * Every URL in the feed is absolute and every bit of channel metadata comes
 * from the brand_* parameters; see config/parameters.yaml.dist.
 */
class PodcastRssController extends BaseController
{
    /**
     * The feed is a window on the most recent episodes, not an archive. 100 is
     * what podcast clients can be relied on to parse; older episodes stay on
     * the paginated HTML page.
     */
    private const FEED_LIMIT = 100;

    /** The square artwork podcast directories ask for. */
    private const ARTWORK_RECIPE = '1600x1600';

    public function __invoke(
        Request $request,
        CoreEntity $coreEntity,
        PodcastsService $podcastsService,
        VersionsService $versionsService,
        MediaLibrary $mediaLibrary,
        MediaUrlGenerator $mediaUrlGenerator
    ): Response {
        // Same rule as the HTML page: a feed belongs to the top-level
        // programme, so anything below one redirects up to it rather than
        // publishing a second feed for the same episodes.
        if ((!$coreEntity instanceof Collection) && !$coreEntity->isTleo()) {
            return $this->cachedRedirectToRoute(
                'programme_episode_downloads_rss',
                ['pid' => $coreEntity->getTleo()->getPid()],
                301
            );
        }

        // Context, but no branding: this document is XML for a podcast client,
        // so there is no page chrome to fetch.
        $this->setContext($coreEntity);

        if ($coreEntity instanceof Collection) {
            $programme = $coreEntity->getParent();
            $downloadableVersions = $versionsService->findDownloadableForGroupsDescendantEpisodes(
                $coreEntity,
                self::FEED_LIMIT,
                1
            );
        } else {
            $programme = $coreEntity;
            $downloadableVersions = $versionsService->findDownloadableForProgrammesDescendantEpisodes(
                $coreEntity,
                self::FEED_LIMIT,
                1
            );
        }

        // One query for every enclosure in the feed, rather than one each.
        $media = $mediaLibrary->findDownloadableForVersions($downloadableVersions);

        $items = [];
        $lastBuildDate = null;
        foreach ($downloadableVersions as $version) {
            $file = $media[(string) $version->getPid()] ?? null;
            if ($file === null) {
                // No uploaded file means no enclosure, and an item without an
                // enclosure is not a podcast episode - leave it out rather
                // than publish something no client can play.
                continue;
            }

            $episode = $version->getProgrammeItem();
            $published = $episode->getFirstBroadcastDate() ?? $file->getCreatedAt();

            $items[] = [
                'title' => $episode->getTitle(),
                'link' => $this->absoluteUrl('find_by_pid', ['pid' => (string) $episode->getPid()]),
                'guid' => (string) $episode->getPid(),
                'pub_date' => $published,
                'description' => $episode->getSynopses()->getLongestSynopsis() ?: $episode->getTitle(),
                'duration' => $file->getDuration() ?? $version->getDuration(),
                'image' => $this->artworkUrl($request, $episode->getImage()),
                'enclosure_url' => $mediaUrlGenerator->downloadUrl($file, UrlGeneratorInterface::ABSOLUTE_URL),
                'enclosure_length' => $file->getByteSize(),
                'enclosure_type' => $file->getMimeType(),
            ];

            if ($lastBuildDate === null || $published > $lastBuildDate) {
                $lastBuildDate = $published;
            }
        }

        $response = $this->render('podcast/podcast_rss.xml.twig', [
            'entity' => $coreEntity,
            'podcast' => $podcastsService->findByCoreEntity($coreEntity),
            'channel_link' => $this->absoluteUrl('find_by_pid', ['pid' => (string) $coreEntity->getPid()]),
            'feed_url' => $this->absoluteUrl('programme_episode_downloads_rss', ['pid' => (string) $coreEntity->getPid()]),
            'channel_description' => $coreEntity->getSynopses()->getLongestSynopsis() ?: $coreEntity->getTitle(),
            'channel_image' => $this->artworkUrl($request, $coreEntity->getImage()),
            'language' => $request->getLocale() ?: 'en',
            'genres' => $this->genreTitles($programme),
            'last_build_date' => $lastBuildDate,
            'items' => $items,
        ], $this->response());

        $response->headers->set('Content-Type', 'application/rss+xml; charset=UTF-8');
        // A feed is polled, never framed, and no browser renders it.
        $response->headers->remove('X-Frame-Options');

        return $response;
    }

    private function absoluteUrl(string $route, array $parameters): string
    {
        return $this->generateUrl($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Square artwork, absolute. The image entity builds its own URL against
     * the external image service's host, so it goes through ImageUrlBuilder
     * like every other image on the site.
     */
    private function artworkUrl(Request $request, ?Image $image): ?string
    {
        if ($image === null) {
            return null;
        }

        [$width, $height] = explode('x', self::ARTWORK_RECIPE);
        $url = ImageUrlBuilder::localise($image->getUrl((int) $width, (int) $height));

        return strpos($url, '/') === 0 ? $request->getSchemeAndHttpHost() . $url : $url;
    }

    /**
     * @return string[]
     */
    private function genreTitles($programme): array
    {
        if (!$programme instanceof ProgrammeContainer) {
            return [];
        }

        $titles = [];
        foreach ($programme->getGenres() as $genre) {
            $titles[] = $genre->getTitle();
        }

        return $titles;
    }
}
