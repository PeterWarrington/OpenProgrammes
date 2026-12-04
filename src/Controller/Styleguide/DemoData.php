<?php
declare(strict_types = 1);

namespace App\Controller\Styleguide;

use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\CoreEntitiesService;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Symfony\Component\HttpFoundation\Request;

/**
 * WHAT A STYLEGUIDE PAGE DOES WHEN THE THING IT IS ABOUT IS NOT THERE.
 *
 * ======================== WHY THESE PAGES NEED DATA =======================
 *
 * The styleguide renders REAL components from REAL rows. That is the only
 * honest way to show a component: a card built from a hand-made stub shows
 * what the stub says, not what the catalogue does, and the four occasions
 * this page has caught a rendering fault were all cases where a real row had
 * a shape a stub would not have had.
 *
 * The consequence is that these controllers look rows up by hardcoded pid,
 * and the rows are seeded by `app:seed:catalogue --demo`. The DEFAULT seed is
 * two channels and no programmes - see App\Seed\CatalogueSeeder - so on a
 * normal installation most of them are absent.
 *
 * ===================== WHAT USED TO HAPPEN, AND WHY IT WAS WRONG ==========
 *
 * They indexed `[0]` into an empty array, or called a method on null, and the
 * page 500'd. That made the styleguide a hidden dependency of the seed: a
 * fork that seeded nothing - which is every fork, since nobody is obliged to
 * seed anything - had seven pages that threw, and the only way to find out
 * was to click them.
 *
 * So each page now SAYS SO, in a sentence, and the rest of the page renders.
 * That is the right behaviour for an open-source project: the styleguide is
 * documentation, and documentation that cannot show you an example should
 * tell you how to get one rather than crash.
 *
 * ========================= BRANDING CONTEXTS TOO ==========================
 *
 * Every one of these pages takes an optional `?branding_context=` or
 * `?service=`, which the styleguide's own navigation links to. That is also a
 * pid lookup, and it was also a 500 when the pid was absent - on a page that
 * would otherwise have rendered. `applyBranding()` ignores one it cannot
 * resolve, because the branding of a styleguide page is a demonstration and
 * not the point of it.
 */
trait DemoData
{
    /**
     * Set the page's branding from the query string, if what it names exists.
     *
     * @return string|null what was asked for and not found, for the page to mention
     */
    protected function applyBranding(
        Request $request,
        ?CoreEntitiesService $coreEntitiesService = null,
        ?ServicesService $servicesService = null
    ): ?string {
        $missing = null;

        if ($coreEntitiesService !== null && $request->query->has('branding_context')) {
            $pid = (string) $request->query->get('branding_context');
            $coreEntity = $this->pidIsValid($pid)
                ? $coreEntitiesService->findByPidFull(new Pid($pid))
                : null;
            if ($coreEntity !== null) {
                $this->setContextAndPreloadBranding($coreEntity);
            } else {
                $missing = $pid;
            }
        }

        if ($servicesService !== null && $request->query->has('service')) {
            $pid = (string) $request->query->get('service');
            $service = $this->pidIsValid($pid)
                ? $servicesService->findByPidFull(new Pid($pid))
                : null;
            if ($service !== null) {
                $this->setContextAndPreloadBranding($service);
            } else {
                $missing = $pid;
            }
        }

        return $missing;
    }

    /**
     * The page, with one sentence where the component would have been.
     *
     * @param string $component what this page is about, in the author's words
     * @param string $needs     what is missing, as a reader can act on it
     */
    protected function renderWithoutDemoData(string $component, string $needs)
    {
        return $this->renderWithChrome('styleguide/needs_demo.html.twig', [
            'component' => $component,
            'needs' => $needs,
        ]);
    }

    /**
     * A pid that cannot be a pid is not looked up at all.
     *
     * `new Pid('nonsense')` throws from the value object's own constructor,
     * which would be a 500 from a query string - so the guard is here rather
     * than in a try/catch around every call.
     */
    private function pidIsValid(string $pid): bool
    {
        return (bool) preg_match('/^[0-9b-df-hj-np-tv-z]{8,15}$/', $pid);
    }
}
