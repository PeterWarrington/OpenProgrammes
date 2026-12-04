<?php
declare(strict_types = 1);

namespace App\Controller;

use App\Catalogue\ServiceProgrammes;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Service\ServicesService;

/**
 * EVERY PROGRAMME ON ONE CHANNEL, A TO Z.
 *
 * ===================== WHY THIS PAGE EXISTS ===============================
 *
 * The front page links a channel to its schedule. A PODCAST CHANNEL HAS NO
 * SCHEDULE - nothing is ever broadcast on it - and neither does any channel
 * on a brand-new installation, so for the publisher this application is now
 * shaped around the front page linked to an empty grid.
 *
 * This is where those link instead: a plain index of what is on the channel.
 * It is also linked from every schedule page, because "what else is on this
 * channel" is a question a schedule cannot answer - a schedule only knows
 * about the day it is showing.
 *
 * ===================== WHAT IS ON IT, AND WHAT IS NOT =====================
 *
 * TOP-LEVEL programmes whose master brand belongs to this service's network.
 * See App\Catalogue\ServiceProgrammes for why it is by master brand rather
 * than by broadcast, and why only top-level: an A-Z that listed every episode
 * of everything would be a dump rather than an index.
 */
class AtozController extends BaseController
{
    public function __invoke(
        string $pid,
        ServicesService $servicesService,
        ServiceProgrammes $serviceProgrammes
    ) {
        $this->setIstatsProgsPageType('atoz_index');

        $row = $serviceProgrammes->service($pid);
        if ($row === null) {
            throw $this->createNotFoundException('No such channel.');
        }

        // Branding from the service, exactly as the schedule page does, so
        // the two pages about one channel look like one channel.
        $service = $servicesService->findByPidFull(new Pid($pid));
        if ($service !== null) {
            $this->setContextAndPreloadBranding($service);
        }

        $networkId = $row['network_id'] === null ? null : (int) $row['network_id'];

        return $this->renderWithChrome('atoz/show.html.twig', [
            'service' => $service,
            'service_row' => $row,
            'letters' => $serviceProgrammes->atozByLetter($networkId),
            // The schedule link is only offered when there IS a schedule, by
            // the same test the front page uses - one method, so the two
            // pages cannot disagree about whether a channel has one.
            'has_schedule' => $serviceProgrammes->hasSchedule((int) $row['id']),
        ]);
    }
}
