<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The denormalisation rebuild, from the browser.
 *
 * The same thing `bin/console admin:rebuild-denormalised` does - it calls the
 * same Denormaliser::rebuild() - put where an editor can reach it, because the
 * person who notices that a programme is missing from /programmes is usually
 * not the person with a shell.
 *
 * It USED to be the place that explained the mechanism, in four paragraphs
 * naming every denormalised column. That explanation now lives in
 * App\Admin\Denormalisation\Denormaliser, where the code is; the screen is
 * one button and one sentence. See the template.
 *
 * It is also no longer in the admin navigation - see
 * AdminController::navigation(). A recovery tool is not a destination.
 */
class MaintenanceController extends AdminController
{
    public function index(): Response
    {
        return $this->renderAdmin('admin/maintenance.html.twig', [
            'admin_section' => 'maintenance',
            'admin_title' => 'Maintenance',
            'report' => null,
        ]);
    }

    public function rebuild(Request $request): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was rebuilt; try again.');

            return $this->redirectToRoute('admin_maintenance');
        }

        $report = $this->denormaliser()->rebuild();

        // ONE SENTENCE, in the author's words. This used to say "Rebuilt 56
        // core entities" and attach a per-step breakdown naming
        // `aggregated_episodes_count` and `collapsed_broadcast`. Nobody
        // publishing a programme should meet either phrase; the breakdown is
        // in `bin/console admin:rebuild-denormalised` for whoever is
        // debugging.
        if ($report->isNoOp()) {
            $this->notice('Checked everything. Nothing needed changing.');
        } else {
            $this->notice(sprintf(
                'Brought %d thing%s up to date.',
                $report->getTotalChanged(),
                $report->getTotalChanged() === 1 ? '' : 's'
            ));
        }

        return $this->renderAdmin('admin/maintenance.html.twig', [
            'admin_section' => 'maintenance',
            'admin_title' => 'Maintenance',
            'report' => $report,
        ]);
    }
}
