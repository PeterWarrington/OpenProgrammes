<?php
declare(strict_types = 1);
namespace App\Controller\Schedules;

use App\Catalogue\ServiceProgrammes;
use App\Controller\BaseController;
use BBC\ProgrammesPagesService\Domain\ApplicationTime;
use BBC\ProgrammesPagesService\Domain\Entity\Service;
use BBC\ProgrammesPagesService\Service\ServicesService;
use Cake\Chronos\Chronos;

class HomeController extends BaseController
{
    public function __invoke(ServicesService $servicesService, ServiceProgrammes $serviceProgrammes)
    {
        $this->setBrandingId('br-08368');
        $this->setIstatsProgsPageType('programmes_schedule_index');

        // The same two groupings as /programmes. See the note in
        // App\Controller\HomeController: `network.type` used to carry four
        // values and now carries two.
        $groups = [
            'TV' => [],
            'Radio' => [],
            'Podcast' => [],
            'Other' => [],
            'Historic' => [],
        ];

        $services = $servicesService->getAllInNetworks();

        $now = ApplicationTime::getLocalTime();
        $earliestBroadcastDate = new Chronos('1920-01-01T00:00:00Z');
        $latestBroadcastDate = $now->endOfDecade();

        $diff = $earliestBroadcastDate->diff($latestBroadcastDate);
        $pointsPerDay = 100 / $diff->days;

        $earliestDecade = $earliestBroadcastDate->startOfDecade()->year;
        $latestDecade = $latestBroadcastDate->startOfDecade()->year;

        $decades = range($earliestDecade, $latestDecade, 10);

        foreach ($services as $service) {
            /** @var Service $service */
            // We only care about services with a startDate
            if (!$service->getStartDate()) {
                continue;
            }

            // ================ THERE IS NO BLOCK LIST HERE ANY MORE ==========
            //
            // Forty-one service pids used to be skipped here by name - the
            // upstream broadcaster's international channels and its World
            // Service language stations, which it wanted in the catalogue but
            // not in this index. Those pids name nothing in a catalogue that
            // is not theirs.
            //
            // What remains is the two conditions that are properties of the
            // DATA rather than of a list: a service with no start date was
            // never on air, and a network that redirects elsewhere is not
            // worth linking to.
            $network = $service->getNetwork();

            if ($network->getOption('pid_override_url') && $network->getOption('pid_override_code')) {
                continue; // These pages redirect, no point linking to them
            }

            // A CHANNEL WITH NO SCHEDULE IS NOT IN THE SCHEDULE INDEX.
            //
            // Nothing is ever broadcast on a podcast channel, so listing one
            // here offered a "schedule" that is an empty grid for ever - which
            // is what was reported. The test is the real one and the same one
            // the front page uses (App\Catalogue\ServiceProgrammes, one
            // method, so the two pages cannot disagree): has anything ever
            // been broadcast on this service.
            //
            // It applies to every channel, not to podcasts specially. A
            // television channel that has not been given a schedule yet is
            // also not in here, and that is right: there is nothing to show.
            // What is on a channel, schedule or not, is its A-Z.
            if (!$serviceProgrammes->hasSchedule((int) $service->getDbId())) {
                continue;
            }

            // AND A CHANNEL THE SITE DOES NOT USE IS NOT HERE EITHER.
            //
            // The same flag the front page filters on and the same one the
            // admin's "Which of these does this site use?" task writes - see
            // ServiceProgrammes::networkIsListed(). A channel hidden on one
            // page and present on the other would be worse than having no
            // control at all.
            if (!$serviceProgrammes->networkIsListedByNid((string) $network->getNid())) {
                continue;
            }

            $groupKey = $this->groupKeyForService($service);

            $nid = (string) $network->getNid();
            if (!isset($groups[$groupKey][$nid])) {
                $groups[$groupKey][$nid] = [
                    'network' => $network,
                    'services' => [],
                ];
            }

            $groups[$groupKey][$nid]['services'][] = $this->createServiceItem(
                $service,
                $earliestBroadcastDate,
                $now,
                $pointsPerDay
            );
        }

        // Remove any groups that have no networks within them
        foreach ($groups as $key => $networks) {
            if (!$networks) {
                unset($groups[$key]);
            }
        }

        return $this->renderWithChrome('schedules/home.html.twig', [
            'groups' => $groups,
            'decades' => $decades,
        ]);
    }

    private function createServiceItem(
        Service $service,
        Chronos $earliestBroadcastDate,
        Chronos $now,
        $pointsPerDay
    ): array {
        // We've already filtered out all services that don't have a startDate
        $diffFromStart = $earliestBroadcastDate->diff($service->getStartDate());
        $endDate = $service->getEndDate() ?? $now;
        $diffForLength = $service->getStartDate()->diff($endDate);

        return [
            'service' => $service,
            'isOngoing' => !$service->getEndDate(),
            'offset' => $diffFromStart->days * $pointsPerDay,
            'width' => $diffForLength->days * $pointsPerDay,
        ];
    }

    private function groupKeyForService(Service $service): string
    {
        $endDate = $service->getEndDate();
        if ($endDate && $endDate->isPast()) {
            return 'Historic';
        }

        $type = $service->getNetwork()->getType();
        if (in_array($type, ['TV', 'Radio', 'Podcast'])) {
            return $type;
        }

        return 'Other';
    }
}
