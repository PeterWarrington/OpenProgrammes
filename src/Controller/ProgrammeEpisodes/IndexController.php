<?php
declare(strict_types=1);

namespace App\Controller\ProgrammeEpisodes;

use App\Controller\BaseController;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeContainer;

/**
 * `/programmes/{pid}/episodes` - where "the episodes" goes.
 */
class IndexController extends BaseController
{
    public function __invoke(ProgrammeContainer $programmeContainer)
    {
        // A PODCAST HAS ONE EPISODE LIST, and it is the downloads page.
        //
        // The guide and the downloads page are two views of the same thing -
        // the show's episodes - and offering both was reported as confusing.
        // The downloads page is the canonical one for a podcast: it is where
        // the brand page redirects, it is where the feed address is, and it
        // is the page the navigation's single "Episodes" entry points at
        // (App\Branding\BrandingPlaceholderResolver::availableSections()).
        // So this address sends you there too, and there is exactly one URL
        // for "the episodes" rather than three that all work.
        //
        // 302 AND CACHED FOR TEN MINUTES, like the branch below it. Not a
        // 301: the brand page's own redirect to the same place is
        // configurable, and a 301 is cached by a browser indefinitely - so
        // somebody who turned it off would keep being bounced with no way to
        // clear it. Ten minutes of shared cache is a window that closes.
        if ($programmeContainer->isPodcastable()) {
            $this->response()->setPublic()->setMaxAge(600);

            return $this->cachedRedirectToRoute(
                'programme_podcast_episodes_download',
                ['pid' => (string) $programmeContainer->getPid()],
                302
            );
        }

        if ($programmeContainer->getAvailableEpisodesCount()) {
            $route = 'programme_episodes_player';
        } else {
            $route = 'programme_episodes_guide';
        }

        $this->response()->setPublic()->setMaxAge(600);
        return $this->cachedRedirectToRoute(
            $route,
            ['pid' => $programmeContainer->getPid()]
        );
    }
}
