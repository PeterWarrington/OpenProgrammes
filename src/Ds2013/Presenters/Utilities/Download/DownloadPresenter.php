<?php
namespace App\Ds2013\Presenters\Utilities\Download;

use App\Ds2013\Presenter;
use App\Media\Entity\Media;
use App\Media\MediaUrlGenerator;
use BBC\ProgrammesPagesService\Domain\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Domain\Entity\Podcast;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Domain\Entity\Version;

/**
 * The download button under an episode or clip, and on the podcast page.
 *
 * There used to be up to two of these per version - a 128kbps and a 64kbps
 * encode, named by the `audio-nondrm-download` / `-low` media sets and served
 * by a redirect into an external media selector. A version now has one
 * uploaded file, so there is one download, and it comes from this application
 * (App\Controller\Media\MediaController, with an attachment disposition).
 *
 * getPodcastUrls() keeps returning a translation-key => URL map rather than a
 * single URL, because the template renders a chooser when there is more than
 * one and a plain link when there is one - which is what should happen if
 * alternative encodes ever come back.
 */
class DownloadPresenter extends Presenter
{
    /** @var ProgrammeItem */
    private $programme;

    /** @var Version */
    private $version;

    /** @var Podcast|null */
    private $podcast;

    /** @var Media|null */
    private $media;

    /** @var MediaUrlGenerator|null */
    private $urlGenerator;

    public function __construct(
        ProgrammeItem $programme,
        Version $version,
        ?Podcast $podcast,
        ?Media $media,
        ?MediaUrlGenerator $urlGenerator,
        array $options = []
    ) {
        $this->programme = $programme;
        $this->version = $version;
        $this->podcast = $podcast;
        $this->media = $media;
        $this->urlGenerator = $urlGenerator;
        parent::__construct($options);
    }

    public function getProgramme(): ProgrammeItem
    {
        return $this->programme;
    }

    public function getMedia(): ?Media
    {
        return $this->media;
    }

    /**
     * True when there is actually something to download. The button's
     * container also checks ProgrammeItem::isDownloadable(), which is the
     * denormalised flag; this is the file itself.
     */
    public function hasDownload(): bool
    {
        return $this->getDownloadUrl() !== null;
    }

    public function getDownloadUrl(): ?string
    {
        if ($this->media === null || $this->urlGenerator === null) {
            return null;
        }

        return $this->urlGenerator->downloadUrl($this->media);
    }

    /**
     * @return string[] translation key => URL
     */
    public function getPodcastUrls(): array
    {
        $url = $this->getDownloadUrl();

        return $url === null ? [] : ['downloads' => $url];
    }

    public function getPodcastFileName(): string
    {
        /** @var CoreEntity[] $ancestry */
        $ancestry = array_reverse($this->programme->getAncestry());
        $titles = [];
        foreach ($ancestry as $ancestor) {
            $titles[] = $ancestor->getTitle();
        }

        $extension = $this->media === null ? 'mp3' : $this->media->getServedExtension();

        return implode(', ', $titles) . ' - ' . $this->programme->getPid() . '.' . $extension;
    }

    public function isUkOnlyPodcast(): bool
    {
        if ($this->podcast) {
            return $this->podcast->getIsUkOnly();
        }

        return false;
    }
}
