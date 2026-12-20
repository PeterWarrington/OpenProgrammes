<?php
declare(strict_types = 1);

namespace App\Controller\Clips;

use App\Catalogue\SiteCatalogue;
use App\Controller\BaseController;
use App\Ds2013\Presenters\Utilities\Paginator\PaginatorPresenter;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\ProgrammesService;
use InvalidArgumentException;

/**
 * EVERY CLIP ON THE SITE, NEWEST FIRST: /programmes/clips.
 *
 * The per-programme clips page (ListController) only answers "what clips
 * does THIS programme have", so a clip with no parent - which is what an
 * import makes - was reachable from nowhere on the public site. This is where
 * every streamable clip can be found, and it is linked from the site nav and
 * from the front page.
 *
 * The cards are the per-programme page's cards: the same `ds2013('programme')`
 * call with the same options, in templates/clips/_grid.html.twig, which both
 * pages include. With no context programme the title format `item::ancestry`
 * prints "Brand: Clip", which is what a site-wide list needs.
 *
 * Which clips, and in what order, is App\Catalogue\SiteCatalogue's; the
 * entities come from ProgrammesService::findByPids(), which keeps that order.
 */
class IndexController extends BaseController
{
    public const PER_PAGE = 24;

    public function __invoke(SiteCatalogue $catalogue, ProgrammesService $programmesService)
    {
        $this->setIstatsProgsPageType('clips_index');

        $page = $this->getPage();
        $total = $catalogue->countStreamableClips();

        // A page past the end is a 404, not an empty grid that looks like a
        // site with no clips. Page 1 of an empty catalogue is a normal state
        // and renders the empty sentence.
        if ($page > 1 && ($page - 1) * self::PER_PAGE >= $total) {
            throw $this->createNotFoundException('No such page of clips.');
        }

        $pids = [];
        foreach ($catalogue->latestClipPids(self::PER_PAGE, ($page - 1) * self::PER_PAGE) as $pid) {
            try {
                $pids[] = new Pid($pid);
            } catch (InvalidArgumentException $e) {
                // A pid the domain layer would refuse cannot be rendered or
                // linked to; leaving it out is better than a 500.
            }
        }

        $clips = $pids ? array_values($programmesService->findByPids($pids, 'Clip')) : [];

        return $this->renderWithChrome('clips/index.html.twig', [
            'clips' => $clips,
            'clipsCount' => $total,
            'programmes' => $catalogue->programmesWithClips(),
            'paginatorPresenter' => $total > self::PER_PAGE
                ? new PaginatorPresenter($page, self::PER_PAGE, $total)
                : null,
        ]);
    }
}
