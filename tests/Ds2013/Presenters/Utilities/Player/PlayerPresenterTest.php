<?php
declare(strict_types = 1);

namespace Tests\App\Ds2013\Presenters\Utilities\Player;

use App\Builders\ClipBuilder;
use App\Builders\EpisodeBuilder;
use App\Builders\MasterBrandBuilder;
use App\Builders\NetworkBuilder;
use App\Ds2013\Presenters\Utilities\Player\PlayerPresenter;
use App\DsShared\Helpers\StreamableHelper;
use App\Media\Entity\Media;
use App\Media\MediaKind;
use App\Media\MediaUrlGenerator;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use BBC\ProgrammesPagesService\Domain\Enumeration\NetworkMediumEnum;
use PHPUnit\Framework\TestCase;

class PlayerPresenterTest extends TestCase
{
    public function testConfiguration()
    {
        $presenter = $this->presenter($this->streamableClip(), $this->media(MediaKind::VIDEO));

        $this->assertEquals('@Ds2013/Presenters/Utilities/Player/player.html.twig', $presenter->getTemplatePath());
        $this->assertEquals('player', $presenter->getTemplateVariableName());
    }

    public function testAnAvailableItemWithAFileIsPlayable()
    {
        $presenter = $this->presenter($this->streamableClip(), $this->media(MediaKind::VIDEO));

        $this->assertTrue($presenter->isPlayable());
        $this->assertSame('/media/stubbed.mp4', $presenter->getSrc());
        $this->assertSame('video/mp4', $presenter->getMimeType());
    }

    /**
     * Metadata with no uploaded file is the normal case for an import, and it
     * renders the unavailable state rather than an empty media element.
     */
    public function testWithoutAFileThereIsNothingToPlay()
    {
        $presenter = $this->presenter($this->streamableClip(), null);

        $this->assertFalse($presenter->isPlayable());
        $this->assertNull($presenter->getSrc());
        $this->assertNull($presenter->getMimeType());
    }

    public function testAnItemOutsideItsAvailabilityWindowIsNotPlayable()
    {
        $notStreamable = ClipBuilder::any()->with([
            'isStreamable' => false,
            'mediaType' => MediaTypeEnum::VIDEO,
        ])->build();

        $presenter = $this->presenter($notStreamable, $this->media(MediaKind::VIDEO));

        $this->assertFalse($presenter->isPlayable());
    }

    /**
     * The element follows the uploaded file, because that is what has to play:
     * an audio file on a video-typed programme still gets <audio>.
     */
    public function testTheElementFollowsTheUploadedFile()
    {
        $videoItem = $this->streamableClip(MediaTypeEnum::VIDEO);

        $this->assertSame('video', $this->presenter($videoItem, $this->media(MediaKind::VIDEO))->getElement());
        $this->assertSame('audio', $this->presenter($videoItem, $this->media(MediaKind::AUDIO))->getElement());
        $this->assertTrue($this->presenter($videoItem, $this->media(MediaKind::VIDEO))->isVideo());
        $this->assertFalse($this->presenter($videoItem, $this->media(MediaKind::AUDIO))->isVideo());
    }

    /**
     * With no file to go on it falls back to how the item would be presented -
     * which is the same rule the CTAs and the wording use.
     */
    public function testWithoutAFileTheElementFollowsTheProgrammesMediaType()
    {
        $network = NetworkBuilder::any()->with(['medium' => NetworkMediumEnum::RADIO])->build();
        $masterBrand = MasterBrandBuilder::any()->with(['network' => $network])->build();
        $radioEpisode = EpisodeBuilder::any()->with([
            'mediaType' => MediaTypeEnum::UNKNOWN,
            'masterBrand' => $masterBrand,
        ])->build();

        $this->assertSame('audio', $this->presenter($radioEpisode, null)->getElement());
        $this->assertSame('video', $this->presenter($this->streamableClip(MediaTypeEnum::VIDEO), null)->getElement());
    }

    public function testTheContainerIdAndAnchorAreStable()
    {
        $clip = $this->streamableClip();
        $presenter = $this->presenter($clip, $this->media(MediaKind::VIDEO));

        $this->assertSame('playout-' . $clip->getPid(), $presenter->getContainerId());
        $this->assertSame('play', $presenter->getAnchor());
    }

    public function testTheAnchorCanBeOverriddenForSeveralPlayersOnAPage()
    {
        $presenter = $this->presenter($this->streamableClip(), null, ['anchor' => 'clips-p1-play']);

        $this->assertSame('clips-p1-play', $presenter->getAnchor());
    }

    private function streamableClip(string $mediaType = MediaTypeEnum::VIDEO): ProgrammeItem
    {
        return ClipBuilder::any()->with([
            'isStreamable' => true,
            'mediaType' => $mediaType,
        ])->build();
    }

    private function media(string $kind): Media
    {
        $types = [MediaKind::VIDEO => ['video/mp4', 'clip.mp4'], MediaKind::AUDIO => ['audio/mpeg', 'clip.mp3']];
        [$mimeType, $filename] = $types[$kind];

        return new Media($kind, $kind . '/aa/aa', $mimeType, 1024, $filename);
    }

    private function presenter(ProgrammeItem $programmeItem, ?Media $media, array $options = []): PlayerPresenter
    {
        $urlGenerator = $this->createConfiguredMock(MediaUrlGenerator::class, [
            'streamUrl' => '/media/stubbed.mp4',
        ]);

        return new PlayerPresenter($programmeItem, $media, $urlGenerator, new StreamableHelper(), $options);
    }
}
