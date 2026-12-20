<?php
declare(strict_types = 1);

namespace App\Ds2013\Presenters\Utilities\Player;

use App\Ds2013\Presenter;
use App\Media\Entity\Media;
use App\Media\MediaUrlGenerator;
use App\DsShared\Helpers\StreamableHelper;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;

/**
 * The on-page media player: a plain <audio> or <video controls>.
 *
 * Replaces the Standard Media Player, which was ~700 lines of AMD modules
 * booting an external player bundle that fetched a playlist from this app and
 * then the media itself from a media-selector service. Media is now a file
 * this application stores and serves (App\Media), so the player is the
 * element the browser already has: it does Range requests, seeking, volume,
 * fullscreen, captions, keyboard control, Picture-in-Picture and the OS media
 * keys without any script at all.
 *
 * Deliberately unskinned. `controls` draws the platform's own controls, which
 * are better than anything hand-rolled here would be and are what the flat
 * design language asks for (no gradients, no shadows); the stylesheet does
 * layout and the poster frame only.
 *
 * The presenter renders one of three states, and `getMedia()` being null is
 * the normal case for metadata that has no file attached yet:
 *   - a file, and the item is available  -> the media element
 *   - no file, availability is in future -> "available shortly"
 *   - otherwise                          -> "not available"
 */
class PlayerPresenter extends Presenter
{
    protected $options = [
        // Poster/fallback image geometry, as the SMP presenter had it, so the
        // holding frame is the same size the page already reserved.
        // A `sizes` value is a FRACTION of the viewport, or a literal CSS
        // length as a string (ImagePresenter::buildSizes) - so pixel widths
        // must be strings, or 976 becomes "97600vw" and every browser fetches
        // the largest rendition there is.
        'sizes' => [
            0 => 1,
            695 => '976px',
        ],
        'srcsets' => [80, 160, 320, 480, 640, 768, 896, 976, 1008],
        'default_width' => 640,
        // Autoplay is off: a page that starts making noise by itself is
        // hostile, and every browser blocks unmuted autoplay anyway.
        'autoplay' => false,
        // Anchor the play CTAs link to.
        'anchor' => 'play',
    ];

    /** @var ProgrammeItem */
    private $programmeItem;

    /** @var Media|null */
    private $media;

    /** @var MediaUrlGenerator|null */
    private $urlGenerator;

    /** @var StreamableHelper */
    private $streamableHelper;

    public function __construct(
        ProgrammeItem $programmeItem,
        ?Media $media,
        ?MediaUrlGenerator $urlGenerator,
        StreamableHelper $streamableHelper,
        array $options = []
    ) {
        parent::__construct($options);
        $this->programmeItem = $programmeItem;
        $this->media = $media;
        $this->urlGenerator = $urlGenerator;
        $this->streamableHelper = $streamableHelper;
    }

    public function getProgrammeItem(): ProgrammeItem
    {
        return $this->programmeItem;
    }

    public function getMedia(): ?Media
    {
        return $this->media;
    }

    /**
     * True when there is a file to play and the item is inside its
     * availability window.
     */
    public function isPlayable(): bool
    {
        return $this->media !== null
            && $this->getSrc() !== null
            && $this->programmeItem->hasPlayableDestination();
    }

    /**
     * `audio` or `video` - which element to render. Taken from the uploaded
     * file where there is one, because that is what actually has to play;
     * only a video file gets a <video> element.
     */
    public function getElement(): string
    {
        if ($this->media !== null) {
            return $this->media->isVideo() ? 'video' : 'audio';
        }

        return $this->streamableHelper->shouldTreatProgrammeItemAsAudio($this->programmeItem) ? 'audio' : 'video';
    }

    public function isVideo(): bool
    {
        return $this->getElement() === 'video';
    }

    public function getSrc(): ?string
    {
        if ($this->media === null || $this->urlGenerator === null) {
            return null;
        }

        return $this->urlGenerator->streamUrl($this->media);
    }

    public function getMimeType(): ?string
    {
        return $this->media === null ? null : $this->media->getMimeType();
    }

    public function getContainerId(): string
    {
        return 'playout-' . (string) $this->programmeItem->getPid();
    }

    public function getAnchor(): string
    {
        return (string) $this->options['anchor'];
    }

    /**
     * An accessible name for the element, since a bare media element is
     * announced only as "audio"/"video".
     */
    public function getLabel(): string
    {
        return (string) $this->programmeItem->getTitle();
    }

    /**
     * The message shown instead of a player, as a translation key.
     */
    public function getUnavailableTranslation(): string
    {
        if ($this->programmeItem->hasFutureAvailability()) {
            return 'available_shortly';
        }

        return $this->programmeItem->isAudio() ? 'episode_availability_none_radio' : 'episode_availability_none';
    }
}
