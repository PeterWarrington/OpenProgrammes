<?php
declare(strict_types = 1);

namespace App\Media;

use App\Admin\Pid\PidGenerator;
use App\Media\Entity\Media;
use App\Media\Exception\MediaException;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use SplFileInfo;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\File\MimeType\MimeTypeGuesser;

/**
 * Putting media into the system. The write-side API for the admin UI.
 *
 * ============================== PUBLIC API ==============================
 *
 *   attachToVersion(Version $version, SplFileInfo $file, array $options = []): Media
 *       Store an audio or video file and attach it to a Version. Picks the
 *       kind from the file's extension, and maintains every denormalised flag
 *       the pages-service read queries select on, so the file becomes visible
 *       to /programmes, the episode and clip pages, the downloads page and the
 *       podcast feed without anything else being touched.
 *       Options (all optional):
 *         streamable      bool          play it on site. Default true.
 *         downloadable    bool          offer it as a podcast enclosure.
 *                                       Default: true for audio, false for video.
 *         duration        int|null      seconds. Default: the Version's duration.
 *         available_from  DateTime|null default now.
 *         available_until DateTime|null default: the Version's, else indefinite.
 *         flush           bool          default true.
 *       If the programme item has no picture of its own, it is given one made
 *       from the file: a representative frame of a video, or the cover art
 *       embedded in an audio file (App\Media\FrameGrabber). Never fatal: an
 *       upload with no frame to take is an upload with no picture.
 *
 *   attachToImage(Image $image, SplFileInfo $file, array $options = []): Media
 *       Store an image and make it the file served for that Image entity, at
 *       /images/ic/{recipe}/{pid}.{ext}. Replaces any file already attached.
 *       Options: flush (bool, default true).
 *
 *   remove(Media $media, bool $flush = true): void
 *       Detach a file, clearing the flags it set if it was the last one on the
 *       Version, and delete the bytes if no other row shares them.
 *
 *   acceptedTypes(?string $kind = null): array
 *       extension => Content-Type, for an upload form's accept list.
 *   getMaxUploadBytes(): int
 *
 * Every failure is an App\Media\Exception\MediaException whose message is safe
 * to show to the person uploading.
 *
 * Note it takes DATA entities (BBC\...\Data\ProgrammesDb\Entity\Version), not
 * the domain entities the read services return: it writes to them, and only
 * the data entities are managed by Doctrine. The admin UI will be loading them
 * from the entity manager to edit them anyway.
 * ========================================================================
 */
class MediaUploader
{
    /**
     * Ceiling on a single upload. nginx also has a say -
     * `client_max_body_size` in local/nginx/default.conf.template - and so
     * does php.ini's upload_max_filesize; this is the application's own limit
     * and the one whose error message is legible.
     */
    public const DEFAULT_MAX_BYTES = 2147483648; // 2 GiB

    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var MediaStorage */
    private $storage;

    /** @var int */
    private $maxBytes;

    /** @var FrameGrabber|null */
    private $frames;

    /** @var PidGenerator|null */
    private $pids;

    /** @var ProgrammeImageFallback|null */
    private $fallback;

    /**
     * $frames and $pids are optional so that something constructing an
     * uploader by hand (the tests) gets one that stores files and does
     * nothing else. The container autowires both.
     */
    public function __construct(
        EntityManagerInterface $entityManager,
        MediaStorage $storage,
        int $mediaMaxUploadBytes = self::DEFAULT_MAX_BYTES,
        ?FrameGrabber $frames = null,
        ?PidGenerator $pids = null,
        ?ProgrammeImageFallback $fallback = null
    ) {
        $this->fallback = $fallback;
        $this->entityManager = $entityManager;
        $this->storage = $storage;
        $this->maxBytes = $mediaMaxUploadBytes;
        $this->frames = $frames;
        $this->pids = $pids;
    }

    /**
     * extension => Content-Type. With no argument, every accepted type.
     *
     * @return string[]
     */
    public function acceptedTypes(?string $kind = null): array
    {
        if ($kind !== null) {
            return MediaKind::typesFor($kind);
        }

        $all = [];
        foreach (MediaKind::all() as $eachKind) {
            $all += MediaKind::typesFor($eachKind);
        }

        return $all;
    }

    public function getMaxUploadBytes(): int
    {
        return $this->maxBytes;
    }

    /**
     * @param mixed[] $options see the class docblock
     * @throws MediaException
     */
    public function attachToVersion(Version $version, SplFileInfo $file, array $options = []): Media
    {
        [$kind, $mimeType, $extension, $originalFilename, $byteSize] = $this->inspect($file);

        if (!MediaKind::isAudioVisual($kind)) {
            throw new MediaException(sprintf(
                'A %s file cannot be attached to a version; audio or video is expected.',
                $kind
            ));
        }

        $media = new Media(
            $kind,
            $this->storage->store($file, $kind, $extension),
            $mimeType,
            $byteSize,
            $originalFilename
        );
        $media->setVersion($version);

        $duration = $options['duration'] ?? $version->getDuration();
        if ($duration !== null) {
            $media->setDuration((int) $duration);
        }

        $streamable = (bool) ($options['streamable'] ?? true);
        $downloadable = (bool) ($options['downloadable'] ?? ($kind === MediaKind::AUDIO));
        $media->setIsDownloadable($downloadable);

        $this->entityManager->persist($media);

        $this->applyFlags($version, $kind, $streamable, $downloadable, $duration === null ? null : (int) $duration, [
            'available_from' => $options['available_from'] ?? null,
            'available_until' => $options['available_until'] ?? null,
        ]);

        $this->pictureFromMedia($version, $media, $kind, $duration === null ? null : (int) $duration);

        // A clip's picture - its own, or the still just made - goes to any
        // series or brand above it that has none. See ProgrammeImageFallback.
        if ($this->fallback !== null) {
            $this->fallback->lendToAncestors($version->getProgrammeItem());
        }

        if ($options['flush'] ?? true) {
            $this->entityManager->flush();
        }

        return $media;
    }

    /**
     * Give a programme item with no picture one made from its own media.
     *
     * Only the item's OWN image counts: one it would inherit from its brand
     * is a picture of the brand, and a still from the thing itself is a
     * better picture of the thing. An item that has an image is never
     * touched, so an editor's choice is never replaced, and uploading a
     * second file does not replace the first file's still either.
     */
    private function pictureFromMedia(Version $version, Media $media, string $kind, ?int $duration): void
    {
        if ($this->frames === null || $this->pids === null) {
            return;
        }

        $item = $version->getProgrammeItem();
        if ($item->getImage() !== null) {
            return;
        }

        $frame = $this->frames->grab($this->storage->absolutePath($media), $kind, $duration);
        if ($frame === null) {
            return;
        }

        $image = null;

        try {
            // The title is the alt text: say what the picture is.
            $title = mb_substr(
                ($kind === MediaKind::VIDEO ? 'A still from ' : 'Artwork for ') . $item->getTitle(),
                0,
                128
            );
            $image = new Image($this->pids->generate('image'), $title);
            $image->setType('standard');
            $this->entityManager->persist($image);
            $this->attachToImage($image, new SplFileInfo($frame), ['flush' => false]);
            $item->setImage($image);
        } catch (\Throwable $e) {
            // The file is stored and its flags are set; a missing picture is
            // not a reason to report the upload as failed. An image row with
            // no file behind it would be worse than none, so it goes.
            if ($image !== null) {
                $this->entityManager->remove($image);
            }
        } finally {
            @unlink($frame);
        }
    }

    /**
     * @param mixed[] $options see the class docblock
     * @throws MediaException
     */
    public function attachToImage(Image $image, SplFileInfo $file, array $options = []): Media
    {
        [$kind, $mimeType, $extension, $originalFilename, $byteSize] = $this->inspect($file);

        if ($kind !== MediaKind::IMAGE) {
            throw new MediaException('That file is not an image.');
        }

        // The Image entity holds the extension that every presenter builds its
        // URL from, so uploading a .png for an image recorded as .jpg has to
        // move the entity, not rename the file.
        $image->setExtension($extension);
        $filename = $image->getPid() . '.' . $extension;

        /** @var MediaRepository $repository */
        $repository = $this->entityManager->getRepository(Media::class);
        $existing = $repository->findImageByFilename($filename);
        if ($existing !== null) {
            $this->remove($existing, false);
        }

        $media = new Media(
            $kind,
            $this->storage->store($file, $kind, $extension),
            $mimeType,
            $byteSize,
            $originalFilename
        );
        $media->setImageFilename($filename);
        $this->entityManager->persist($media);

        if ($options['flush'] ?? true) {
            $this->entityManager->flush();
        }

        return $media;
    }

    /**
     * Detach a file and, if nothing else references the bytes, delete them.
     */
    public function remove(Media $media, bool $flush = true): void
    {
        $version = $media->getVersion();
        $path = $media->getPath();

        /** @var MediaRepository $repository */
        $repository = $this->entityManager->getRepository(Media::class);
        // Counted before the row goes, so no flush is needed to decide either
        // of these.
        $sharedCopies = $repository->countByPath($path);
        $remainingOnVersion = $version === null
            ? 0
            : count(array_filter(
                $repository->findAllByVersionPid($version->getPid()),
                function (Media $other) use ($media) {
                    return $other !== $media;
                }
            ));

        $this->entityManager->remove($media);

        if ($version !== null && $remainingOnVersion === 0) {
            $this->clearFlags($version);
        }

        if ($flush) {
            $this->entityManager->flush();
        }

        if ($sharedCopies <= 1) {
            $this->storage->delete($path);
        }
    }

    /**
     * Read the file, decide what it is and refuse it if it is not acceptable.
     *
     * @return array{0:string,1:string,2:string,3:string,4:int} kind, mime type, extension, original filename, bytes
     * @throws MediaException
     */
    private function inspect(SplFileInfo $file): array
    {
        $originalFilename = $file instanceof UploadedFile
            ? (string) $file->getClientOriginalName()
            : $file->getFilename();
        $originalFilename = basename(str_replace('\\', '/', $originalFilename));

        $extension = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if ($extension === '') {
            $extension = strtolower($file->getExtension());
        }

        $kind = MediaKind::kindForExtension($extension);
        $mimeType = MediaKind::mimeTypeForExtension($extension);
        if ($kind === null || $mimeType === null) {
            throw new MediaException(sprintf(
                'Files of type "%s" are not accepted. Accepted types are: %s.',
                $extension === '' ? 'unknown' : $extension,
                implode(', ', array_keys($this->acceptedTypes()))
            ));
        }

        $path = $file->getPathname();
        if (!is_file($path) || !is_readable($path)) {
            throw new MediaException('The uploaded file could not be read.');
        }

        $byteSize = (int) filesize($path);
        if ($byteSize <= 0) {
            throw new MediaException('The uploaded file is empty.');
        }
        if ($byteSize > $this->maxBytes) {
            throw new MediaException(sprintf(
                'That file is %s and the limit is %s.',
                $this->formatBytes($byteSize),
                $this->formatBytes($this->maxBytes)
            ));
        }

        // The extension decides how the file is served (container formats are
        // routinely mis-sniffed), but the bytes still have to be the same
        // *family*: a .mp3 whose content is a PHP script or a PDF is refused.
        $sniffed = $this->sniff($path);
        if ($sniffed !== null && !$this->familiesAgree($sniffed, $mimeType)) {
            throw new MediaException(sprintf(
                'That file is named ".%s" but its contents are %s.',
                $extension,
                $sniffed
            ));
        }

        return [$kind, $mimeType, $extension, $originalFilename, $byteSize];
    }

    private function sniff(string $path): ?string
    {
        try {
            $guessed = MimeTypeGuesser::getInstance()->guess($path);
            if (is_string($guessed) && $guessed !== '') {
                return $guessed;
            }
        } catch (\Throwable $e) {
            // No guesser is supported on this platform (no fileinfo, no
            // `file` binary). Then there is nothing to cross-check against
            // and the extension allow-list is the whole of the check.
        }

        return null;
    }

    /**
     * Whether a sniffed type is compatible with the type we would serve.
     *
     * Same top-level family is the rule, with the one exception that every
     * MPEG-4/Ogg/Matroska container sniffs as either audio/* or video/*
     * depending on which track finfo noticed first, so audio and video are
     * accepted for each other. `application/octet-stream` means finfo had
     * nothing to say, which is not evidence of anything.
     */
    private function familiesAgree(string $sniffed, string $served): bool
    {
        if ($sniffed === 'application/octet-stream') {
            return true;
        }

        $sniffedFamily = strstr($sniffed, '/', true);
        $servedFamily = strstr($served, '/', true);
        if ($sniffedFamily === $servedFamily) {
            return true;
        }

        $audioVisual = ['audio', 'video'];

        return in_array($sniffedFamily, $audioVisual, true) && in_array($servedFamily, $audioVisual, true);
    }

    /**
     * Maintain the denormalised availability flags the vendor read queries
     * select on. This - not the media row - is what makes a programme show up
     * as streamable or downloadable in every listing, aggregation and
     * schedule query, none of which know this table exists.
     *
     * @param mixed[] $dates
     */
    private function applyFlags(
        Version $version,
        string $kind,
        bool $streamable,
        bool $downloadable,
        ?int $duration,
        array $dates
    ): void {
        $programmeItem = $version->getProgrammeItem();
        $existing = $this->readDates($version);

        if ($duration !== null) {
            $version->setDuration($duration);
            if (!$programmeItem->getDuration()) {
                $programmeItem->setDuration($duration);
            }
        }

        if ($streamable) {
            $from = $dates['available_from'] instanceof DateTime
                ? $dates['available_from']
                : ($existing['streamable_from'] ?? new DateTime());
            $until = $dates['available_until'] instanceof DateTime
                ? $dates['available_until']
                : $existing['streamable_until'];

            $version->setStreamable(true);
            $version->setStreamableFrom($from);
            $version->setStreamableUntil($until);

            $programmeItem->setStreamable(true);
            $programmeItem->setStreamableFrom($from);
            $programmeItem->setStreamableUntil($until);
            $programmeItem->setStreamableVersion($version);

            if ($programmeItem->getCanonicalVersion() === null) {
                $programmeItem->setCanonicalVersion($version);
            }

            // On-demand listings sort by this, and an episode with a null one
            // sorts last whatever its broadcast date says.
            if ($existing['on_demand_sort_date'] === null) {
                $programmeItem->setOnDemandSortDate($existing['first_broadcast_date'] ?? $from);
            }

            $programmeItem->setMediaType(
                $kind === MediaKind::VIDEO ? MediaTypeEnum::VIDEO : MediaTypeEnum::AUDIO
            );
        }

        if ($downloadable) {
            // `audio-nondrm-download` is the media-set name the Version
            // carries and that the downloads UI switches on. It is kept
            // because the vendor entity and the page both read it; it no
            // longer names anything external.
            $mediaSets = ['audio-nondrm-download'];
            $version->setDownloadable(true);
            $version->setDownloadableMediaSets($mediaSets);
            $programmeItem->setDownloadableVersion($version);
            $programmeItem->setDownloadableMediaSets($mediaSets);
        }
    }

    /**
     * Undo applyFlags() for a Version that has no files left.
     */
    private function clearFlags(Version $version): void
    {
        $programmeItem = $version->getProgrammeItem();

        $version->setStreamable(false);
        $version->setDownloadable(false);
        $version->setDownloadableMediaSets(null);

        if ($this->isSameVersion($programmeItem->getStreamableVersion(), $version)) {
            $programmeItem->setStreamableVersion(null);
            $programmeItem->setStreamable(false);
        }
        if ($this->isSameVersion($programmeItem->getDownloadableVersion(), $version)) {
            $programmeItem->setDownloadableVersion(null);
            $programmeItem->setDownloadableMediaSets(null);
        }
    }

    private function isSameVersion(?Version $candidate, Version $version): bool
    {
        return $candidate !== null && $candidate->getPid() === $version->getPid();
    }

    /**
     * The dates already on a Version and its ProgrammeItem, read straight
     * from the connection.
     *
     * Not through the entities' getters, deliberately. The `datetime` Doctrine
     * type is the vendor package's UtcDateTimeType, which hydrates a
     * Cake\Chronos\Chronos (a DateTimeImmutable) - but the data entities
     * declare `: ?DateTime` on these getters, so calling one on a hydrated row
     * is an outright TypeError. The vendor ingest code only ever writes these
     * columns, so it never hits that; anything that wants to read one has to
     * go round the entity, as here.
     *
     * @return array{streamable_from: ?DateTime, streamable_until: ?DateTime, on_demand_sort_date: ?DateTime, first_broadcast_date: ?DateTime}
     */
    private function readDates(Version $version): array
    {
        $empty = [
            'streamable_from' => null,
            'streamable_until' => null,
            'on_demand_sort_date' => null,
            'first_broadcast_date' => null,
        ];

        $id = $version->getId();
        if ($id === null) {
            // A brand new Version, not yet in the database; nothing to read.
            return $empty;
        }

        $row = $this->entityManager->getConnection()->fetchAssoc(
            'SELECT v.streamable_from, v.streamable_until, c.on_demand_sort_date, c.first_broadcast_date'
            . ' FROM version v INNER JOIN core_entity c ON c.id = v.programme_item_id'
            . ' WHERE v.id = :id',
            ['id' => $id]
        );

        if (!is_array($row)) {
            return $empty;
        }

        foreach (array_keys($empty) as $column) {
            $empty[$column] = $this->toDateTime($row[$column] ?? null);
        }

        return $empty;
    }

    /**
     * These columns are stored in UTC (UtcDateTimeType), so they are read
     * back as UTC.
     */
    private function toDateTime(?string $value): ?DateTime
    {
        if ($value === null || $value === '' || strpos($value, '0000-00-00') === 0) {
            return null;
        }

        $parsed = DateTime::createFromFormat('Y-m-d H:i:s', $value, new DateTimeZone('UTC'));

        return $parsed === false ? null : $parsed;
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
