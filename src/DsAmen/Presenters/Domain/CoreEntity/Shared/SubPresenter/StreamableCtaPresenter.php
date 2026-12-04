<?php
declare(strict_types = 1);

namespace App\DsAmen\Presenters\Domain\CoreEntity\Shared\SubPresenter;

use App\DsAmen\Presenters\Domain\CoreEntity\Base\SubPresenter\BaseCtaPresenter;
use App\DsShared\Helpers\StreamableHelper;
use BBC\ProgrammesPagesService\Domain\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Domain\Entity\Episode;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class StreamableCtaPresenter extends BaseCtaPresenter
{
    protected $additionalOptions = [
        'show_duration' => true,
    ];
    /** @var StreamableHelper */
    private $streamableHelper;

    public function __construct(StreamableHelper $streamableHelper, CoreEntity $coreEntity, UrlGeneratorInterface $router, array $options = [])
    {
        $options = array_merge($this->additionalOptions, $options);
        parent::__construct($coreEntity, $router, $options);
        $this->streamableHelper = $streamableHelper;
    }

    public function getMediaIconName(): string
    {
        if ($this->coreEntity instanceof Episode
            && $this->streamableHelper->shouldTreatProgrammeItemAsAudio($this->coreEntity)
        ) {
            return 'listen';
        }

        // Was the iPlayer glyph for video episodes. There is no iPlayer in
        // this deployment - play happens on the item's own page - so a plain
        // play triangle is what the link actually does.
        return 'play';
    }

    public function getMediaIconType(): string
    {
        return 'audio-visual';
    }

    public function getLinkLocation(): string
    {
        // An analytics label, not a URL. `force_playout_linking` is set by the
        // MAP, which used to send video episodes off to iPlayer and wanted
        // those clicks counted separately; the destination is now the item's
        // own page either way, so the label just says which component the
        // click came from.
        if ($this->getOption('force_playout_linking')) {
            return 'map_playout_calltoaction';
        }

        return $this->getOption('link_location_prefix') . 'calltoaction';
    }


    public function getLabelTranslation(): string
    {
        return '';
    }

    public function getUrl(): string
    {
        return $this->router->generate(
            $this->streamableHelper->getRouteForProgrammeItem($this->coreEntity),
            ['pid' => $this->coreEntity->getPid()],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    public function getDuration(): int
    {
        if ($this->showDuration()) {
            return $this->coreEntity->getDuration();
        }

        return 0;
    }

    private function showDuration(): bool
    {
        $isTvEpisode = ($this->coreEntity instanceof Episode && $this->coreEntity->isVideo());
        $isProgrammeItem = ($this->coreEntity instanceof ProgrammeItem);
        return ($isProgrammeItem && !$isTvEpisode && $this->getOption('show_duration') && $this->coreEntity->getDuration());
    }
}
