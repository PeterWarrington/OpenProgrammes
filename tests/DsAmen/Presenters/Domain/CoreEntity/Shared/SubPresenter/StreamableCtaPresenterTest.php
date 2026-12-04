<?php
declare(strict_types=1);

namespace Tests\App\DsAmen\Presenters\Domain\CoreEntity\Shared\SubPresenter;

use App\DsAmen\Presenters\Domain\CoreEntity\Shared\SubPresenter\StreamableCtaPresenter;
use App\DsShared\Helpers\StreamableHelper;
use BBC\ProgrammesPagesService\Domain\Entity\Clip;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tests\App\DsAmen\Presenters\Domain\CoreEntity\BaseSubPresenterTest;

class StreamableCtaPresenterTest extends BaseSubPresenterTest
{
    /** @var UrlGeneratorInterface */
    private $router;

    protected function setUp()
    {
        $this->router = $this->createRouter();
    }

    /** @dataProvider getDurationProvider */
    public function testGetDuration(ProgrammeItem $programme, int $expected): void
    {
        $ctaPresenter = new StreamableCtaPresenter($this->createMock(StreamableHelper::class), $programme, $this->router);
        $this->assertSame($expected, $ctaPresenter->getDuration());
    }

    public function getDurationProvider(): array
    {
        $tvEpisode = $this->createMockTvEpisode();
        $clip = $this->createMockClip();
        $radioEpisode = $this->createMockRadioEpisode();
        $nullDurationClip = $this->createConfiguredMock(Clip::class, ['getDuration' => null]);

        return [
            "TV episode doesn't show duration" => [$tvEpisode, 0],
            "Clip shows duration" => [$clip, 10],
            "Clip with null duration doesn't show duration" => [$nullDurationClip, 0],
            "Radio episode shows duration" => [$radioEpisode, 30],
        ];
    }

    /**
     * The link location is an analytics label. It used to depend on whether
     * the item would have gone to iPlayer; the destination is now the item's
     * own page whatever it is, so the label only says which component the
     * click came from.
     *
     * @dataProvider getLinkLocationPrefixProvider
     */
    public function testGetLinkLocationPrefix(bool $forcePlayoutLinking, string $expected): void
    {
        $ctaPresenter = new StreamableCtaPresenter(
            $this->createMock(StreamableHelper::class),
            $this->createMockClip(),
            $this->router,
            [
                'force_playout_linking' => $forcePlayoutLinking,
                'link_location_prefix' => 'programmeobject_',
            ]
        );

        $this->assertSame($expected, $ctaPresenter->getLinkLocation());
    }

    public function getLinkLocationPrefixProvider(): array
    {
        return [
            'Forcing playout linking' => [true, 'map_playout_calltoaction'],
            'Not forcing playout linking' => [false, 'programmeobject_calltoaction'],
        ];
    }

    /** @dataProvider getMediaIconNameProvider */
    public function testGetMediaIconName(ProgrammeItem $programme, string $expected, ?bool $isAudio): void
    {
        $streamableHelper = $this->createMock(StreamableHelper::class);
        $streamableHelper->method('shouldTreatProgrammeItemAsAudio')->willReturn($isAudio);
        $ctaPresenter = new StreamableCtaPresenter($streamableHelper, $programme, $this->router);
        $this->assertSame($expected, $ctaPresenter->getMediaIconName());
    }

    public function getMediaIconNameProvider(): array
    {
        $tvEpisode = $this->createMockTvEpisode();
        $clip = $this->createMockClip();
        $radioEpisode = $this->createMockRadioEpisode();

        return [
            'TV episode shows play CTA icon' => [$tvEpisode, 'play', false],
            'Clip shows play CTA icon' => [$clip, 'play', null],
            'Radio episode shows listen CTA icon' => [$radioEpisode, 'listen', true],
        ];
    }


    public function testGetPlayTranslation(): void
    {
        $programme = $this->createMockTvEpisode();
        $ctaPresenter = new StreamableCtaPresenter($this->createMock(StreamableHelper::class), $programme, $this->router);
        $this->assertSame('', $ctaPresenter->getLabelTranslation(), 'None streamable CTA presenter has label translations');
    }

    public function testGetUrl(): void
    {
        $episode = $this->createMockTvEpisode();
        $urlHelper = $this->createMock(StreamableHelper::class);
        $urlHelper->expects($this->once())->method('getRouteForProgrammeItem')->with($episode)->willReturn('find_by_pid');
        $ctaPresenter = new StreamableCtaPresenter($urlHelper, $episode, $this->router);
        $ctaPresenter->getUrl();
    }
}
