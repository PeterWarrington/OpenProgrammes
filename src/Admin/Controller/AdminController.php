<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Denormalisation\DenormalisationReport;
use App\Admin\Denormalisation\Denormaliser;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use App\Admin\Pid\PidGenerator;
use App\Admin\Security\AdminAuthenticator;
use App\Admin\Wysiwyg\ProgrammeCacheReset;
use App\Media\MediaUploader;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

/**
 * What every Admin screen has in common.
 *
 * The one rule worth stating: EVERY WRITE ENDS WITH A DENORMALISATION
 * REFRESH. save() is the only method that flushes, and it calls
 * App\Admin\Denormalisation\Denormaliser with the ids it touched. A write that
 * skips it produces rows that are correct and invisible - the read queries
 * filter and sort on columns that would still say zero. If you add a screen,
 * route its save through here.
 */
abstract class AdminController extends AbstractController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            AdminAuthenticator::class,
            CatalogueQueries::class,
            Denormaliser::class,
            EntityManagerInterface::class,
            MediaUploader::class,
            PidGenerator::class,
            ProgrammeCacheReset::class,
        ]);
    }

    protected function auth(): AdminAuthenticator
    {
        return $this->get(AdminAuthenticator::class);
    }

    protected function catalogue(): CatalogueQueries
    {
        return $this->get(CatalogueQueries::class);
    }

    protected function denormaliser(): Denormaliser
    {
        return $this->get(Denormaliser::class);
    }

    /**
     * Forget the 120-second read cache, after a write a reader would
     * otherwise not see for up to two minutes. See ProgrammeCacheReset.
     */
    protected function resetReadCache(): void
    {
        $this->get(ProgrammeCacheReset::class)->clear();
    }

    protected function em(): EntityManagerInterface
    {
        return $this->get(EntityManagerInterface::class);
    }

    protected function pids(): PidGenerator
    {
        return $this->get(PidGenerator::class);
    }

    protected function media(): MediaUploader
    {
        return $this->get(MediaUploader::class);
    }

    /**
     * @param Field[] $fields
     */
    protected function form(string $name, array $fields): Form
    {
        return new Form($name, $fields, $this->auth()->getCsrfToken());
    }

    /**
     * Flush, then bring the denormalised schema back in line.
     *
     * $touchedCoreEntityIds is the ids whose denormalisation can have moved.
     * Pass the entity that changed; Denormaliser works out the ancestors and
     * descendants itself. For a DELETE, pass the former parent - the row is
     * gone and it is the ancestors that need recounting.
     *
     * @param int[] $touchedCoreEntityIds
     */
    protected function save(array $touchedCoreEntityIds): DenormalisationReport
    {
        $this->em()->flush();

        return $this->denormaliser()->refresh($touchedCoreEntityIds);
    }

    /**
     * Render an admin page.
     *
     * Adds what the shell needs - the navigation, the current section, the
     * logged-in name - so that no screen has to remember to.
     *
     * @param array<string, mixed> $parameters
     */
    protected function renderAdmin(string $template, array $parameters = [], int $status = 200): Response
    {
        $parameters += [
            'admin_section' => '',
            'admin_title' => 'Admin',
            'admin_user' => $this->auth()->getUsername(),
            'admin_nav' => self::navigation(),
            'admin_nav_secondary' => self::secondaryNavigation(),
            'csrf_token' => $this->auth()->getCsrfToken(),
        ];

        return $this->render($template, $parameters, new Response('', $status));
    }

    /**
     * The admin navigation. One list, so the shell and any "where am I"
     * breadcrumb agree.
     *
     * @return array[] each: ['key' => string, 'label' => string, 'route' => string]
     */
    public static function navigation(): array
    {
        // ===================== WHAT IS AND IS NOT IN HERE =================
        //
        // Labelled by the JOB, not by the table. An editor thinks "I need to
        // put this on the schedule", not "I need to insert a broadcast row";
        // "People", not "Contributors"; "Channels", not "Services". The route
        // names and URLs keep the entity names, because those are developer
        // surface and renaming them would churn every link and test for no
        // editorial gain.
        //
        // THE LIST IS SHORTER THAN IT WAS, on purpose. Pictures, Promotions
        // and People came off it. They are not gone - the screens are all
        // still there and are linked from "Everything else" below and from
        // the "All settings" button on every editing surface - but they are
        // not DESTINATIONS any more, because nobody ever sets out to visit
        // the picture library: they set out to put a picture on a page, and
        // the picture chooser is now inside the page editor.
        //
        // The rule, for whatever is added next: if somebody would only ever
        // reach for it while working on a page, it belongs inside the page
        // editor and not in this list.
        // "SITE HEALTH" IS NOT HERE ANY MORE, and the route still works.
        //
        // /admin/maintenance rebuilds the denormalised columns, which is a
        // genuine recovery tool and reachable by URL - `admin:rebuild-
        // denormalised` is the same thing on the command line. But it is not
        // a place anybody sets out to go: the columns are maintained on every
        // write, and somebody publishing a podcast has no business meeting a
        // screen called "Site health". Putting it in the nav strip made it
        // one of five things the admin appears to be about.
        //
        // Same rule as the paragraph above: if somebody would only reach for
        // it when something has gone wrong, it is not a destination.
        return self::primaryNavigation();
    }

    /**
     * The places you go to START something: a programme, the schedule, a
     * page, the channels the schedule hangs off.
     *
     * @return array[]
     */
    public static function primaryNavigation(): array
    {
        return [
            ['key' => 'dashboard', 'label' => 'Overview', 'route' => 'admin_dashboard'],
            ['key' => 'programmes', 'label' => 'Programmes', 'route' => 'admin_programmes'],
            ['key' => 'broadcasts', 'label' => 'Schedule', 'route' => 'admin_broadcasts'],
            ['key' => 'documents', 'label' => 'Pages', 'route' => 'admin_documents'],
            ['key' => 'services', 'label' => 'Channels', 'route' => 'admin_services'],
            ['key' => 'homepage', 'label' => 'Homepage', 'route' => 'admin_homepage'],
            ['key' => 'site', 'label' => 'Site config', 'route' => 'admin_site'],
        ];
    }

    /**
     * The screens that used to be in the navigation and are now reached from
     * inside the thing being edited - kept, reachable, not foregrounded.
     *
     * Each one is a complete editor for its own kind of row and is the right
     * tool for the irreducible cases: a picture that needs its description
     * changing, a promotion that has to appear on forty episodes, a person
     * whose name is spelled wrong in sixty credits.
     *
     * @return array[]
     */
    public static function secondaryNavigation(): array
    {
        return [
            ['key' => 'images', 'label' => 'Picture library', 'route' => 'admin_images',
                'because' => 'Choosing and adding pictures is inside the page editor. This is the '
                    . 'whole library, for renaming and replacing them.'],
            ['key' => 'promotions', 'label' => 'Featured items', 'route' => 'admin_promotions',
                'because' => 'What is featured is edited on the page it appears on. This is every '
                    . 'one of them at once, including the ones set to cascade.'],
            ['key' => 'contributors', 'label' => 'People', 'route' => 'admin_contributors',
                'because' => 'Credits are edited on the programme. This is the list of people '
                    . 'behind them.'],
        ];
    }

    protected function notice(string $message): void
    {
        $this->addFlash('admin_notice', $message);
    }

    protected function problem(string $message): void
    {
        $this->addFlash('admin_problem', $message);
    }

    /**
     * Report a denormalisation pass in the flash message, when it did
     * anything. An editor adding a broadcast should be able to see that the
     * schedule and the counters moved with it - that is the whole mechanism
     * this application was missing.
     */
    protected function noticeWithDenormalisation(string $message, DenormalisationReport $report): void
    {
        if ($report->isNoOp()) {
            $this->notice($message);

            return;
        }

        $parts = [];
        foreach ($report->getSteps() as $step => $count) {
            if ($count > 0) {
                $parts[] = $step . ': ' . $count;
            }
        }

        $this->notice($message . ' Denormalised rows updated (' . implode(', ', $parts) . ').');
    }

    /**
     * A datetime from the database, formatted for a `datetime-local` input.
     *
     * These columns are UTC and are read and written as UTC throughout Admin;
     * see App\Admin\Form\Form. Going through the raw string rather than the
     * entity's getter is deliberate: the vendor data entities declare
     * `: ?DateTime` on these getters but the column hydrates to a Chronos
     * (a DateTimeImmutable), so calling one on a hydrated row is a TypeError.
     */
    protected function dateInput(?string $databaseValue): string
    {
        if ($databaseValue === null || $databaseValue === '' || strpos($databaseValue, '0000-00-00') === 0) {
            return '';
        }

        $parsed = DateTime::createFromFormat('Y-m-d H:i:s', $databaseValue);

        return $parsed === false ? '' : $parsed->format('Y-m-d\TH:i');
    }
}
