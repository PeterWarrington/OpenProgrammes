<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use Symfony\Component\HttpFoundation\Response;

/**
 * /admin - what is in the catalogue, and what to do next.
 */
class DashboardController extends AdminController
{
    public function __invoke(): Response
    {
        $counts = $this->catalogue()->counts();

        return $this->renderAdmin('admin/dashboard.html.twig', [
            'admin_section' => 'dashboard',
            'admin_title' => 'Dashboard',
            'counts' => $counts,
            'recent' => $this->catalogue()->coreEntities(null, '', 1)['rows'],
            // The "which services does this site use" task. Two numbers
            // rather than a list, because the task's own screen is the list.
            'listed_channels' => count($this->catalogue()->homepageMasterBrands()),
            'total_channels' => $this->catalogue()->masterBrandCount(),
            // The things a new catalogue needs before anything can be
            // published, in the order they have to exist. Nothing can be
            // broadcast without a Service, and nothing can be attributed
            // without a MasterBrand, so an empty install is otherwise a
            // guessing game.
            'prerequisites' => [
                [
                    'label' => 'a network',
                    'count' => $counts['network'] ?? 0,
                    'route' => 'admin_network_new',
                    'why' => 'Groups services together and gives the schedule pages something to list.',
                ],
                [
                    'label' => 'a service',
                    'count' => $counts['service'] ?? 0,
                    'route' => 'admin_service_new',
                    'why' => 'A broadcast goes out on a service. No service, no schedule.',
                ],
                [
                    'label' => 'a master brand',
                    'count' => $counts['master_brand'] ?? 0,
                    'route' => 'admin_master_brand_new',
                    'why' => 'What a programme is attributed to, and where its branding comes from.',
                ],
                // NOT "a brand". Every way in creates one: "Add a podcast
                // episode" makes the show, "New episode" asks which
                // programme and offers to make it, and "New brand" is a brand.
                // Telling somebody they must make a brand before they can do
                // anything is telling them to do the first half of the thing
                // they were about to do anyway - and it was the only
                // prerequisite a seeded installation ever showed, so the
                // whole "before anything can be published" block appeared on
                // a site that was ready to publish.
            ],
        ]);
    }
}
