<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Form\Field;
use App\Admin\Form\Form;
use App\Media\Entity\Media;
use App\Media\Exception\MediaException;
use App\Media\MediaKind;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Versions, and the audio or video attached to them.
 *
 * A Version is the thing that is actually broadcast and actually played: an
 * Episode is editorial, a Version is a cut of it with a duration. Broadcasts
 * hang off a Version, and so does media, which is why this screen sits
 * between an episode and both of those.
 *
 * ========================= THE FLUSH-ORDERING TRAP =========================
 *
 * `version.programme_item_id` is NOT NULL, and Doctrine is free to order
 * INSERTs within one flush however its commit-order calculator likes. Create
 * a programme item and a version in the same flush and the version's INSERT
 * can go first, which is a hard failure on that column. This screen cannot
 * hit it - it only ever exists for an item that is already in the database -
 * and that is on purpose: ProgrammeController saves a new episode and then
 * redirects HERE, so the ordering is enforced by the shape of the UI rather
 * than by remembering.
 *
 * ============================== MEDIA ======================================
 *
 * Uploads go to App\Media\MediaUploader and nothing here touches storage.
 * That service also maintains the availability flags the read queries select
 * on - version.streamable/downloadable, core_entity.streamable,
 * streamable_from/until, streamable_version_id, downloadable_version_id,
 * media_type, duration, on_demand_sort_date - so attaching a file is what
 * makes a programme appear as playable on /programmes, on its own page, in the
 * downloads list and in the podcast feed. Admin then runs the denormalisation
 * refresh, because those flags feed the ancestors' available_episodes_count
 * and available_clips_count, which MediaUploader does not know about.
 */
class VersionController extends AdminController
{
    public function index(int $id): Response
    {
        $item = $this->catalogue()->coreEntity($id);
        if ($item === null || !in_array($item['type'], ['episode', 'clip'], true)) {
            $this->problem('Versions belong to an episode or a clip.');

            return $this->redirectToRoute('admin_programmes');
        }

        return $this->renderAdmin('admin/version/index.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => 'Versions of ' . $item['title'],
            'item' => $item,
            'versions' => $this->catalogue()->versionsOf($id),
            'media' => $this->mediaByVersion($id),
            'uploadForms' => $this->uploadForms($id),
            'acceptAudioVisual' => $this->acceptAttribute(),
            'maxUpload' => $this->media()->getMaxUploadBytes(),
        ]);
    }

    public function new(Request $request, int $id): Response
    {
        // find() on CoreEntity, not on ProgrammeItem: ProgrammeItem is a
        // mapped superclass, so it is not a queryable entity. CoreEntity is
        // the root of the single-table inheritance and returns the right
        // subclass, which is then checked.
        $item = $this->em()->find(CoreEntity::class, $id);
        $row = $this->catalogue()->coreEntity($id);
        if (!$item instanceof ProgrammeItem || $row === null) {
            $this->problem('Versions belong to an episode or a clip.');

            return $this->redirectToRoute('admin_programmes');
        }

        $form = $this->buildForm(null, $row);

        if ($form->handle($request)) {
            $version = new Version($this->pids()->generate('version'), $item);
            $this->apply($version, $form);
            $this->em()->persist($version);

            $report = $this->save([$id]);
            $this->noticeWithDenormalisation(
                sprintf('Added version %s.', $version->getPid()),
                $report
            );

            return $this->redirectToRoute('admin_versions', ['id' => $id]);
        }

        return $this->renderAdmin('admin/version/form.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => 'New version',
            'form' => $form,
            'item' => $row,
            'version' => null,
            'action' => $this->generateUrl('admin_version_new', ['id' => $id]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function edit(Request $request, int $id): Response
    {
        /** @var Version|null $version */
        $version = $this->em()->find(Version::class, $id);
        if ($version === null) {
            $this->problem('That version no longer exists.');

            return $this->redirectToRoute('admin_programmes');
        }

        $itemId = (int) $version->getProgrammeItem()->getId();
        $row = $this->catalogue()->coreEntity($itemId);
        $versionRow = $this->versionRow($id);

        $form = $this->buildForm($versionRow, $row);

        if ($form->handle($request)) {
            $this->apply($version, $form);
            $report = $this->save([$itemId]);
            $this->noticeWithDenormalisation(sprintf('Saved version %s.', $version->getPid()), $report);

            return $this->redirectToRoute('admin_version_edit', ['id' => $id]);
        }

        return $this->renderAdmin('admin/version/form.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => 'Version ' . $version->getPid(),
            'form' => $form,
            'item' => $row,
            'version' => $versionRow,
            'media' => $this->mediaOf($id),
            'uploadForm' => $this->uploadForm($id),
            'acceptAudioVisual' => $this->acceptAttribute(),
            'action' => $this->generateUrl('admin_version_edit', ['id' => $id]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function delete(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_version_edit', ['id' => $id]);
        }

        /** @var Version|null $version */
        $version = $this->em()->find(Version::class, $id);
        if ($version === null) {
            return $this->redirectToRoute('admin_programmes');
        }

        $itemId = (int) $version->getProgrammeItem()->getId();
        $pid = $version->getPid();

        // Remove the files first, through the service that owns them: it
        // clears the availability flags this version set and collects the
        // bytes. Deleting the row on its own would cascade the media rows away
        // (ON DELETE CASCADE) and leave both the files and the flags behind.
        foreach ($this->mediaEntitiesOf($id) as $media) {
            $this->media()->remove($media, false);
        }

        $this->em()->remove($version);
        $report = $this->save([$itemId]);

        $this->noticeWithDenormalisation(sprintf('Deleted version %s.', $pid), $report);

        return $this->redirectToRoute('admin_versions', ['id' => $itemId]);
    }

    /**
     * Attach an audio or video file to a version.
     */
    public function upload(Request $request, int $id): Response
    {
        /** @var Version|null $version */
        $version = $this->em()->find(Version::class, $id);
        if ($version === null) {
            $this->problem('That version no longer exists.');

            return $this->redirectToRoute('admin_programmes');
        }

        $itemId = (int) $version->getProgrammeItem()->getId();
        $form = $this->uploadForm($id);

        if (!$form->handle($request)) {
            foreach ($form->getErrorSummary() as $message) {
                $this->problem($message);
            }
            foreach ($form->getFormErrors() as $message) {
                $this->problem($message);
            }

            return $this->redirectToRoute('admin_version_edit', ['id' => $id]);
        }

        try {
            $media = $this->media()->attachToVersion(
                $version,
                $form->getFile('file'),
                [
                    'streamable' => $form->getBool('streamable'),
                    'downloadable' => $form->getBool('downloadable'),
                    'available_from' => $form->getDate('available_from'),
                    'available_until' => $form->getDate('available_until'),
                    // MediaUploader flushes by default; let it, because the
                    // flags it sets have to be in the database before the
                    // denormalisation refresh reads them back.
                    'flush' => true,
                ]
            );
        } catch (MediaException $e) {
            // Every MediaException message is written to be shown to the
            // person uploading, so it is shown.
            $this->problem($e->getMessage());

            return $this->redirectToRoute('admin_version_edit', ['id' => $id]);
        }

        // MediaUploader maintains the flags on this version and its programme
        // item. It cannot know about the ancestors' available_* counters, so
        // this is what makes the new audio visible in a brand's counts.
        $report = $this->denormaliser()->refresh([$itemId]);
        // The upload can also have given the item a picture (a still from the
        // video, or the audio's cover art), which the cached page would not
        // show - nor would it show the new media - for two minutes.
        $this->resetReadCache();

        $this->noticeWithDenormalisation(sprintf(
            'Attached %s (%s).',
            $media->getOriginalFilename(),
            $this->formatBytes($media->getByteSize())
        ), $report);

        $this->warnIfAudioCannotPlay($itemId);

        return $this->redirectToRoute('admin_version_edit', ['id' => $id]);
    }

    public function removeMedia(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was removed.');

            return $this->redirectToRoute('admin_programmes');
        }

        /** @var Media|null $media */
        $media = $this->em()->find(Media::class, $id);
        if ($media === null) {
            return $this->redirectToRoute('admin_programmes');
        }

        $version = $media->getVersion();
        $versionId = $version === null ? null : (int) $version->getId();
        $itemId = $version === null ? null : (int) $version->getProgrammeItem()->getId();
        $name = $media->getOriginalFilename();

        $this->media()->remove($media);

        $report = $itemId === null
            ? $this->denormaliser()->refresh([])
            : $this->denormaliser()->refresh([$itemId]);
        $this->resetReadCache();

        $this->noticeWithDenormalisation(sprintf('Removed %s.', $name), $report);

        return $versionId === null
            ? $this->redirectToRoute('admin_programmes')
            : $this->redirectToRoute('admin_version_edit', ['id' => $versionId]);
    }

    // =======================================================================

    /**
     * @param array<string, mixed>|null $version
     * @param array<string, mixed>|null $item
     */
    private function buildForm(?array $version, ?array $item): Form
    {
        $fields = [];

        if ($version !== null) {
            $fields[] = Field::readOnly('pid', 'Pid', $version['pid'])
                ->section('Version')
                ->narrow();
        }
        if ($item !== null) {
            $fields[] = Field::readOnly('programme', 'Programme', $item['title'] . ' (' . $item['pid'] . ')')
                ->section('Version')
                ->narrow();
        }

        $fields[] = Field::number('duration', 'Duration (seconds)')
            ->withValue($version['duration'] ?? ($item['duration'] ?? null))
            ->range(0)
            ->narrow()
            ->help('How long this cut is. Set automatically from the file when one is attached, '
                . 'and copied onto the programme if that has no duration yet.');

        $fields[] = Field::text('guidance_warning_codes', 'Guidance warning codes')
            ->withValue($version['guidance_warning_codes'] ?? '')
            ->maxLength(255)
            ->narrow()
            ->help('Comma-separated codes shown as a guidance warning on the player, e.g. "strong-language".');

        $fields[] = Field::checkbox('competition_warning', 'Competition warning')
            ->withValue((bool) ($version['competition_warning'] ?? false))
            ->help('Shows the "this competition is now closed" notice.');

        // -- Availability ---------------------------------------------------
        //
        // Read-only. These columns are maintained by App\Media\MediaUploader
        // when a file is attached or removed, and showing them here as
        // editable would invite an editor to mark a version streamable when
        // there is nothing to stream - which is a programme that appears in
        // every "available now" listing and then 404s in the player.
        if ($version !== null) {
            $fields[] = Field::readOnly(
                'streamable',
                'Streamable',
                $version['streamable'] ? 'Yes' : 'No'
            )->section('Availability')->narrow()
                ->help('Set by attaching a file below, not by hand.');

            $fields[] = Field::readOnly(
                'downloadable',
                'Downloadable',
                $version['downloadable'] ? 'Yes' : 'No'
            )->narrow()->help('Whether the podcast feed offers this as an enclosure.');

            $fields[] = Field::readOnly(
                'streamable_window',
                'Available',
                $this->window($version['streamable_from'] ?? null, $version['streamable_until'] ?? null)
            );
        }

        return $this->form('version', $fields);
    }

    private function apply(Version $version, Form $form): void
    {
        $version->setDuration($form->getInt('duration'));
        $codes = $form->getString('guidance_warning_codes');
        $version->setGuidanceWarningCodes($codes === '' ? null : $codes);
        $version->setCompetitionWarning($form->getBool('competition_warning'));
    }

    /**
     * The upload form for one version. Separate from the version's own form
     * because a file field needs a multipart form and because an upload is a
     * different action with a different failure mode.
     */
    private function uploadForm(int $versionId): Form
    {
        return $this->form('media_upload_' . $versionId, [
            Field::file('file', 'Audio or video file')
                ->required()
                ->accept($this->acceptAttribute())
                ->help(sprintf(
                    'Accepted: %s. Up to %s.',
                    implode(', ', array_keys($this->audioVisualTypes())),
                    $this->formatBytes($this->media()->getMaxUploadBytes())
                )),
            Field::checkbox('streamable', 'Play it on the site')
                ->withValue(true)
                ->help('Makes the programme appear as available to play, and puts it in the '
                    . '"available now" listings.'),
            Field::checkbox('downloadable', 'Offer it for download')
                ->withValue(true)
                ->help('Adds it to the downloads page, and to the podcast feed if the brand or '
                    . 'series is marked podcastable.'),
            Field::datetime('available_from', 'Available from')
                ->narrow()
                ->help('Defaults to now.'),
            Field::datetime('available_until', 'Available until')
                ->narrow()
                ->help('Blank means indefinitely.'),
        ]);
    }

    /**
     * One upload form per version, for the list screen.
     *
     * @return array<int, Form>
     */
    private function uploadForms(int $programmeItemId): array
    {
        $forms = [];
        foreach ($this->catalogue()->versionsOf($programmeItemId) as $version) {
            $forms[(int) $version['id']] = $this->uploadForm((int) $version['id']);
        }

        return $forms;
    }

    /** @return array<string, string> */
    private function audioVisualTypes(): array
    {
        return $this->media()->acceptedTypes(MediaKind::AUDIO)
            + $this->media()->acceptedTypes(MediaKind::VIDEO);
    }

    /**
     * The `accept` attribute: both the extensions and the media types, since
     * browsers filter on different ones.
     */
    private function acceptAttribute(): string
    {
        $types = $this->audioVisualTypes();
        $extensions = array_map(function (string $extension): string {
            return '.' . $extension;
        }, array_keys($types));

        return implode(',', array_merge($extensions, array_values(array_unique($types))));
    }

    /**
     * The one rule in this system that an editor could never guess.
     *
     * BBC\...\Domain\Entity\Episode::hasPlayableDestination() - vendor code,
     * pinned, not ours to change - refuses to play an AUDIO episode unless its
     * MasterBrand has `streamable_in_playspace` set:
     *
     *     if ($isAudio && !$isPlayspaceMasterbrand) {
     *         // Audio episodes not supported by Playspace will not playout anywhere
     *         return false;
     *     }
     *
     * "Playspace" was an external audio player that no longer exists, and the
     * file is now one this site serves itself, so the gate is vestigial - but
     * it is still the gate. The symptom is an episode that is marked
     * streamable, has a file, appears in every availability listing, and shows
     * a holding image instead of a player. Nothing on the page says why.
     *
     * So Admin says why, at the moment the file is attached, with the fix.
     */
    private function warnIfAudioCannotPlay(int $programmeItemId): void
    {
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT c.type, c.media_type, c.title, m.name AS master_brand,'
            . ' m.streamable_in_playspace, m.id AS master_brand_id'
            . ' FROM core_entity c LEFT JOIN master_brand m ON m.id = c.master_brand_id'
            . ' WHERE c.id = :id',
            ['id' => $programmeItemId]
        );

        if (!is_array($row) || $row['type'] !== 'episode' || $row['media_type'] !== 'audio') {
            return;
        }

        if ($row['master_brand_id'] === null) {
            $this->problem(sprintf(
                '"%s" is an audio episode with no master brand, so the player will not appear on '
                . 'its page - it will show the holding image instead. Audio needs a master brand '
                . 'whose "streamable in playspace" is ticked. Set one on the episode.',
                $row['title']
            ));

            return;
        }

        if (!$row['streamable_in_playspace']) {
            $this->problem(sprintf(
                '"%s" is audio and its master brand "%s" does not have "streamable in playspace" '
                . 'ticked, so the player will not appear on its page. Tick it on that master brand.',
                $row['title'],
                $row['master_brand']
            ));
        }
    }

    /** @return array<string, mixed>|null */
    private function versionRow(int $id): ?array
    {
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT * FROM version WHERE id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<int, array<string, mixed>> */
    private function mediaOf(int $versionId): array
    {
        return $this->em()->getConnection()->fetchAll(
            'SELECT * FROM media WHERE version_id = :id ORDER BY id',
            ['id' => $versionId]
        );
    }

    /**
     * @return array<int, array<int, array<string, mixed>>> version id => media rows
     */
    private function mediaByVersion(int $programmeItemId): array
    {
        $rows = $this->em()->getConnection()->fetchAll(
            'SELECT m.* FROM media m INNER JOIN version v ON v.id = m.version_id'
            . ' WHERE v.programme_item_id = :item ORDER BY m.id',
            ['item' => $programmeItemId]
        );

        $byVersion = [];
        foreach ($rows as $row) {
            $byVersion[(int) $row['version_id']][] = $row;
        }

        return $byVersion;
    }

    /** @return Media[] */
    private function mediaEntitiesOf(int $versionId): array
    {
        return $this->em()->getRepository(Media::class)->findBy(['version' => $versionId]);
    }

    private function window(?string $from, ?string $until): string
    {
        if ($from === null && $until === null) {
            return 'Not available';
        }

        return sprintf(
            '%s until %s',
            $from === null ? 'now' : substr($from, 0, 16),
            $until === null ? 'further notice' : substr($until, 0, 16)
        );
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['bytes', 'KB', 'MB', 'GB'];
        $unit = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) (int) $value : sprintf('%.1f', $value)) . ' ' . $units[$unit];
    }
}
