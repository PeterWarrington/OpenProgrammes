<?php
declare(strict_types = 1);

namespace App\Media\Entity;

use App\Media\MediaKind;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * An uploaded media file.
 *
 * This is the one app-owned table in ProgrammesDB. Everything else this
 * application maps lives in the pinned vendor package
 * (bbc/programmes-pages-service) and cannot be edited, which is why this
 * entity sits in src/ with its own Doctrine mapping (see the `Media` mapping
 * in config/packages/doctrine.yaml) and arrives by migration.
 *
 * Three kinds of row:
 *
 *   audio/video - `version` is set, and the file is what the HTML5 player puts
 *                 in an <audio>/<video> tag and what a podcast <enclosure>
 *                 points at. Attached to the Version rather than to the
 *                 ProgrammeItem because every existing read query in the
 *                 vendor package reaches media through a Version.
 *   image       - `imageFilename` is set to the name the image is addressed by
 *                 (`{image pid}.jpg`, the filename half of
 *                 /images/ic/{recipe}/{filename}); `version` is null.
 *
 * `mimeType` and `byteSize` are not derivable at serve time: the first is the
 * Content-Type the file is served with and the <enclosure type>, and the
 * second is the mandatory <enclosure length>. `path` is relative to the
 * storage root (App\Media\MediaStorage), never absolute, so the store can be
 * moved without rewriting rows.
 *
 * Rows here are only half the picture. The vendor read queries select on
 * denormalised flags on ProgrammeItem and Version
 * (streamable/streamable_from/streamable_until/streamable_version/media_type/
 * duration, downloadable/downloadable_media_sets/downloadable_version), so
 * attaching a file has to maintain those too - App\Media\MediaUploader does
 * that, and is the only thing that should be writing this table.
 *
 * @ORM\Entity(repositoryClass="App\Media\MediaRepository")
 * @ORM\Table(
 *     name="media",
 *     uniqueConstraints={
 *         @ORM\UniqueConstraint(name="media_image_filename_unique", columns={"image_filename"})
 *     },
 *     indexes={
 *         @ORM\Index(name="media_version_idx", columns={"version_id"}),
 *         @ORM\Index(name="media_kind_idx", columns={"kind"}),
 *         @ORM\Index(name="media_path_idx", columns={"path"})
 *     }
 * )
 */
class Media
{
    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     * @var int|null
     */
    private $id;

    /**
     * audio, video or image. See App\Media\MediaKind.
     *
     * @ORM\Column(type="string", length=16)
     * @var string
     */
    private $kind;

    /**
     * Storage-relative path, e.g. `audio/3f/3fa1....mp3`.
     *
     * @ORM\Column(type="string", length=255)
     * @var string
     */
    private $path;

    /**
     * @ORM\Column(name="mime_type", type="string", length=127)
     * @var string
     */
    private $mimeType;

    /**
     * @ORM\Column(name="byte_size", type="bigint")
     * @var int|string
     */
    private $byteSize;

    /**
     * Seconds. Null when unknown - there is no media probe in this
     * deployment, so it is supplied by whoever uploads the file (or inherited
     * from the Version).
     *
     * @ORM\Column(type="integer", nullable=true)
     * @var int|null
     */
    private $duration;

    /**
     * The name the file was uploaded under. Used as the download filename and
     * shown in the admin UI; never used to build a path.
     *
     * @ORM\Column(name="original_filename", type="string", length=255)
     * @var string
     */
    private $originalFilename;

    /**
     * Images only: the filename half of /images/ic/{recipe}/{filename}, which
     * is how every image presenter addresses an image. Null for audio/video.
     *
     * @ORM\Column(name="image_filename", type="string", length=80, nullable=true)
     * @var string|null
     */
    private $imageFilename;

    /**
     * Audio/video only.
     *
     * @ORM\ManyToOne(targetEntity="BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version")
     * @ORM\JoinColumn(name="version_id", referencedColumnName="id", nullable=true, onDelete="CASCADE")
     * @var Version|null
     */
    private $version;

    /**
     * Whether this file is offered as a download (a podcast enclosure) as well
     * as streamed. Mirrors Version.downloadable, which is what the vendor
     * queries select on.
     *
     * @ORM\Column(name="is_downloadable", type="boolean", options={"default": false})
     * @var bool
     */
    private $isDownloadable = false;

    /**
     * The `datetime` type is the vendor package's UtcDateTimeType (see
     * config/packages/doctrine.yaml), so these are normalised to UTC on write
     * and come back as Cake\Chronos\Chronos, which is a DateTimeImmutable.
     *
     * @ORM\Column(name="created_at", type="datetime")
     * @var DateTimeImmutable
     */
    private $createdAt;

    /**
     * @ORM\Column(name="updated_at", type="datetime")
     * @var DateTimeImmutable
     */
    private $updatedAt;

    public function __construct(string $kind, string $path, string $mimeType, int $byteSize, string $originalFilename)
    {
        $this->kind = $kind;
        $this->path = $path;
        $this->mimeType = $mimeType;
        $this->byteSize = $byteSize;
        $this->originalFilename = $originalFilename;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function isAudio(): bool
    {
        return $this->kind === MediaKind::AUDIO;
    }

    public function isVideo(): bool
    {
        return $this->kind === MediaKind::VIDEO;
    }

    public function isImage(): bool
    {
        return $this->kind === MediaKind::IMAGE;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    /**
     * A bigint comes back from the driver as a string; callers want an int
     * (Content-Length, <enclosure length>).
     */
    public function getByteSize(): int
    {
        return (int) $this->byteSize;
    }

    public function getDuration(): ?int
    {
        return $this->duration;
    }

    public function setDuration(?int $duration): void
    {
        $this->duration = $duration;
        $this->touch();
    }

    public function getOriginalFilename(): string
    {
        return $this->originalFilename;
    }

    public function getImageFilename(): ?string
    {
        return $this->imageFilename;
    }

    public function setImageFilename(?string $imageFilename): void
    {
        $this->imageFilename = $imageFilename;
        $this->touch();
    }

    public function getVersion(): ?Version
    {
        return $this->version;
    }

    public function setVersion(?Version $version): void
    {
        $this->version = $version;
        $this->touch();
    }

    public function isDownloadable(): bool
    {
        return $this->isDownloadable;
    }

    public function setIsDownloadable(bool $isDownloadable): void
    {
        $this->isDownloadable = $isDownloadable;
        $this->touch();
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * The extension the file is served under, from its stored Content-Type -
     * not from `path` or `originalFilename`, neither of which is trusted to
     * still agree with the type.
     */
    public function getServedExtension(): string
    {
        return MediaKind::extensionForMimeType($this->mimeType) ?? 'bin';
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
