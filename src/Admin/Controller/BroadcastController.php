<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Broadcast;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Service;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Broadcasts: a version going out on a service at a time.
 *
 * ===================== WHY THIS IS THE INTERESTING ONE =====================
 *
 * No schedule page reads the `broadcast` table. They read
 * `collapsed_broadcast`, which is a wholly derived table: every broadcast of
 * one programme item that starts at the same instant is rolled into one row
 * with the broadcast ids and service ids flattened into comma-separated TEXT
 * columns. So a broadcast that is inserted correctly and not collapsed does
 * not exist as far as /schedules is concerned.
 *
 * Which is why every write here ends with a denormalisation refresh, and why
 * the ORDER matters: the collapsed row stores broadcast IDS, so the broadcast
 * has to be flushed - and therefore have an id - before it can be collapsed.
 * AdminController::save() does exactly that, flush then refresh, and nothing
 * in this controller is allowed to collapse anything itself.
 *
 * The same refresh moves aggregated_broadcasts_count and
 * first_broadcast_date up the tree, which is what gets a new episode into the
 * episode guide in the right order.
 *
 * ============================ programme_item_id ============================
 *
 * `broadcast.programme_item_id` is nullable and is a denormalisation of
 * version.programme_item_id. Every read query groups and filters on it, so it
 * is set from the chosen version here rather than offered as a field: there is
 * no such thing as a broadcast of one version attributed to a different
 * programme, and offering the choice would only let someone create one.
 */
class BroadcastController extends AdminController
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query->get('q', ''));
        $page = max(1, (int) $request->query->get('page', 1));
        $itemId = (int) $request->query->get('programme', 0);

        $result = $this->catalogue()->broadcasts($search, $page, $itemId ?: null);

        return $this->renderAdmin('admin/broadcast/index.html.twig', [
            'admin_section' => 'broadcasts',
            'admin_title' => 'Broadcasts',
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'perPage' => CatalogueQueries::PER_PAGE,
            'search' => $search,
            'programme' => $itemId ? $this->catalogue()->coreEntity($itemId) : null,
            'collapsedTotal' => (int) $this->em()->getConnection()
                ->fetchColumn('SELECT COUNT(*) FROM collapsed_broadcast'),
        ]);
    }

    public function new(Request $request): Response
    {
        $form = $this->buildForm(null, (int) $request->query->get('version', 0) ?: null);

        if ($form->handle($request)) {
            $version = $this->versionFrom($form);
            if ($version === null) {
                return $this->renderForm($form, null, 'New broadcast');
            }

            $start = $form->getDate('start_at');
            $end = $this->endFrom($form, $version);
            if ($end === null) {
                return $this->renderForm($form, null, 'New broadcast');
            }

            $broadcast = new Broadcast(
                $this->pids()->generate('broadcast'),
                $version,
                $start,
                $end
            );
            $this->apply($broadcast, $form, $version);
            $this->em()->persist($broadcast);

            // Flush, THEN collapse. The collapsed row records this
            // broadcast's id.
            $report = $this->save([(int) $version->getProgrammeItem()->getId()]);

            $this->noticeWithDenormalisation(sprintf(
                'Added broadcast %s at %s.',
                $broadcast->getPid(),
                $start->format('Y-m-d H:i')
            ), $report);

            return $this->redirectToRoute('admin_broadcast_edit', ['id' => $broadcast->getId()]);
        }

        return $this->renderForm($form, null, 'New broadcast');
    }

    public function edit(Request $request, int $id): Response
    {
        $row = $this->broadcastRow($id);
        /** @var Broadcast|null $broadcast */
        $broadcast = $this->em()->find(Broadcast::class, $id);
        if ($row === null || $broadcast === null) {
            $this->problem('That broadcast no longer exists.');

            return $this->redirectToRoute('admin_broadcasts');
        }

        $form = $this->buildForm($row, null);

        if ($form->handle($request)) {
            $version = $this->versionFrom($form);
            if ($version === null) {
                return $this->renderForm($form, $row, 'Broadcast ' . $row['pid']);
            }

            $end = $this->endFrom($form, $version);
            if ($end === null) {
                return $this->renderForm($form, $row, 'Broadcast ' . $row['pid']);
            }

            // The programme item can change if the version does, so BOTH the
            // old and the new item need recollapsing and recounting.
            $formerItem = (int) ($row['programme_item_id'] ?? 0);

            $broadcast->setVersion($version);
            $broadcast->setStart($form->getDate('start_at'));
            $broadcast->setEnd($end);
            $this->apply($broadcast, $form, $version);

            $report = $this->save(array_filter([
                $formerItem,
                (int) $version->getProgrammeItem()->getId(),
            ]));

            $this->noticeWithDenormalisation(
                sprintf('Saved broadcast %s.', $broadcast->getPid()),
                $report
            );

            return $this->redirectToRoute('admin_broadcast_edit', ['id' => $id]);
        }

        return $this->renderForm($form, $row, 'Broadcast ' . $row['pid']);
    }

    public function delete(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_broadcast_edit', ['id' => $id]);
        }

        $row = $this->broadcastRow($id);
        /** @var Broadcast|null $broadcast */
        $broadcast = $this->em()->find(Broadcast::class, $id);
        if ($row === null || $broadcast === null) {
            return $this->redirectToRoute('admin_broadcasts');
        }

        $itemId = (int) ($row['programme_item_id'] ?? 0);
        $pid = (string) $row['pid'];

        $this->em()->remove($broadcast);
        // The refresh deletes the orphaned collapsed_broadcast row. Nothing
        // else would: there is no foreign key from collapsed_broadcast to
        // broadcast, only the flattened id list.
        $report = $this->save(array_filter([$itemId]));

        $this->noticeWithDenormalisation(sprintf('Deleted broadcast %s.', $pid), $report);

        return $this->redirectToRoute('admin_broadcasts');
    }

    // =======================================================================

    /**
     * @param array<string, mixed>|null $row
     */
    private function buildForm(?array $row, ?int $defaultVersion): Form
    {
        $fields = [];

        if ($row !== null) {
            $fields[] = Field::readOnly('pid', 'Pid', $row['pid'])->section('Broadcast')->narrow();
        }

        $fields[] = Field::select('version', 'Version', $this->catalogue()->versionChoices())
            ->searchable('version')
            ->required()
            ->withValue((string) ($row['version_id'] ?? $defaultVersion ?? ''))
            ->section('Broadcast')
            ->help('Which cut of which programme went out. The programme itself is taken from '
                . 'this, because a broadcast of one version cannot belong to another programme.');

        $fields[] = Field::select('service', 'Service', $this->catalogue()->serviceChoices())
            ->searchable('service')
            ->required()
            ->withValue((string) ($row['service_id'] ?? ''))
            ->help('The channel or station. This is what puts it on a schedule page.');

        $fields[] = Field::datetime('start_at', 'Starts at')
            ->required()
            ->withValue($this->dateInput($row['start_at'] ?? null))
            ->narrow()
            ->section('Timing')
            ->help('In UTC, like every date in this system.');

        $fields[] = Field::datetime('end_at', 'Ends at')
            ->withValue($this->dateInput($row['end_at'] ?? null))
            ->narrow()
            ->help('Leave blank to work it out from the version\'s duration.');

        $fields[] = Field::checkbox('is_repeat', 'Repeat')
            ->withValue((bool) ($row['is_repeat'] ?? false))
            ->section('Flags')
            ->help('Shown as "Repeat" in listings, and excluded from "first shown" dates.');

        $fields[] = Field::checkbox('is_live', 'Live')
            ->withValue((bool) ($row['is_live'] ?? false));

        $fields[] = Field::checkbox('is_blanked', 'Blanked')
            ->withValue((bool) ($row['is_blanked'] ?? false))
            ->help('The slot exists but carries no programme - an opt-out. Rendered as a gap.');

        $fields[] = Field::checkbox('is_webcast', 'Webcast')
            ->withValue((bool) ($row['is_webcast'] ?? false))
            ->help('Online only. A collapsed broadcast where every member is a webcast is marked '
                . 'webcast-only and kept off the broadcast schedule.');

        $fields[] = Field::checkbox('is_audio_described', 'Audio described')
            ->withValue((bool) ($row['is_audio_described'] ?? false));

        $fields[] = Field::checkbox('is_critical', 'Critical')
            ->withValue((bool) ($row['is_critical'] ?? false))
            ->help('Marks a broadcast that must not be missed; used by monitoring, not by a page.');

        return $this->form('broadcast', $fields);
    }

    private function apply(Broadcast $broadcast, Form $form, Version $version): void
    {
        $service = $form->getInt('service');
        $broadcast->setService($service ? $this->em()->find(Service::class, $service) : null);

        // The denormalisation of version.programme_item_id that every read
        // query groups by. Derived, never asked for.
        $broadcast->setProgrammeItem($version->getProgrammeItem());

        $broadcast->setIsRepeat($form->getBool('is_repeat'));
        $broadcast->setIsLive($form->getBool('is_live'));
        $broadcast->setIsBlanked($form->getBool('is_blanked'));
        $broadcast->setIsWebcast($form->getBool('is_webcast'));
        $broadcast->setIsAudioDescribed($form->getBool('is_audio_described'));
        $broadcast->setIsCritical($form->getBool('is_critical'));
    }

    private function versionFrom(Form $form): ?Version
    {
        $id = $form->getInt('version');
        /** @var Version|null $version */
        $version = $id ? $this->em()->find(Version::class, $id) : null;

        if ($version === null) {
            $form->addError('version', 'That version no longer exists. Pick another.');
        }

        return $version;
    }

    /**
     * The end time: what was typed, or start + the version's duration.
     *
     * Reported as a problem on the right field rather than guessed at, because
     * a broadcast with a wrong end time corrupts a whole schedule page - the
     * next programme appears to start before this one finishes.
     */
    private function endFrom(Form $form, Version $version): ?\DateTime
    {
        $start = $form->getDate('start_at');
        if ($start === null) {
            return null;
        }

        $end = $form->getDate('end_at');
        if ($end === null) {
            $duration = $version->getDuration();
            if ($duration === null || $duration <= 0) {
                $form->addError(
                    'end_at',
                    'This version has no duration, so the end time cannot be worked out. '
                    . 'Type an end time, or give the version a duration.'
                );

                return null;
            }

            $end = (clone $start)->modify('+' . $duration . ' seconds');
        }

        if ($end <= $start) {
            $form->addError('end_at', 'The end time has to be after the start time.');

            return null;
        }

        return $end;
    }

    /** @param array<string, mixed>|null $row */
    private function renderForm(Form $form, ?array $row, string $title): Response
    {
        return $this->renderAdmin('admin/broadcast/form.html.twig', [
            'admin_section' => 'broadcasts',
            'admin_title' => $title,
            'form' => $form,
            'broadcast' => $row,
            'collapsed' => $row === null ? [] : $this->collapsedFor((int) ($row['programme_item_id'] ?? 0)),
            'action' => $row === null
                ? $this->generateUrl('admin_broadcast_new')
                : $this->generateUrl('admin_broadcast_edit', ['id' => $row['id']]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /** @return array<string, mixed>|null */
    private function broadcastRow(int $id): ?array
    {
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT * FROM broadcast WHERE id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : null;
    }

    /**
     * The collapsed rows for a programme item, shown on the form so that the
     * derived table is visible rather than magic.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collapsedFor(int $itemId): array
    {
        if ($itemId === 0) {
            return [];
        }

        return $this->em()->getConnection()->fetchAll(
            'SELECT id, start_at, end_at, duration, broadcast_ids, service_ids, is_webcast_only'
            . ' FROM collapsed_broadcast WHERE programme_item_id = :item ORDER BY start_at',
            ['item' => $itemId]
        );
    }
}
