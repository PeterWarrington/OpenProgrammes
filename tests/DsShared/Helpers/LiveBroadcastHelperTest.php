<?php
declare(strict_types = 1);

namespace Tests\App\DsShared\Helpers;

use App\DsShared\Helpers\LiveBroadcastHelper;
use BBC\ProgrammesPagesService\Domain\ApplicationTime;
use BBC\ProgrammesPagesService\Domain\Entity\CollapsedBroadcast;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Domain\Entity\Service;
use BBC\ProgrammesPagesService\Domain\ValueObject\Sid;
use Cake\Chronos\Chronos;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use PHPUnit_Framework_MockObject_MockObject;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollectionBuilder;

class LiveBroadcastHelperTest extends TestCase
{
    /** @var LiveBroadcastHelper */
    private $helper;

    /** @var UrlGeneratorInterface|PHPUnit_Framework_MockObject_MockObject */
    private $router;

    public function setUp()
    {
        $routeCollectionBuilder = new RouteCollectionBuilder();
        $routeCollectionBuilder->add('/iplayer/live/{sid}', '', 'iplayer_live');
        $routeCollectionBuilder->add('/radio/play/live:{sid}', '', 'playspace_live');
        $routeCollectionBuilder->add('/news/av/world-africa-29144792/bbc-world-service-africa', '', 'worldservice_news_west_africa');

        $router = new UrlGenerator(
            $routeCollectionBuilder->build(),
            new RequestContext()
        );

        $this->router = $this->createMock(UrlGeneratorInterface::class);
        $this->helper = new LiveBroadcastHelper($router);
        ApplicationTime::setTime((new Chronos('2017-06-01 00:00:00'))->getTimestamp());
    }

    public function testIsWatchableTrue()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_one_london', 'bbc_one_cambridge'],
            new DateTimeImmutable('2017-05-31 23:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00')
        );

        $result = $this->helper->isWatchableLive($collapsedBroadcast);
        $this->assertTrue($result);
    }

    public function testIsWatchableLiveRespectsBlanked()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_one_london', 'bbc_one_cambridge'],
            new DateTimeImmutable('2017-05-31 23:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00'),
            true
        );

        $result = $this->helper->isWatchableLive($collapsedBroadcast);
        $this->assertFalse($result);
    }

    public function testIsWatchableWrongTime()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_one_london', 'bbc_one_cambridge'],
            new DateTimeImmutable('2017-06-01 00:00:01'),
            new DateTimeImmutable('2017-06-01 01:00:00')
        );

        $result = $this->helper->isWatchableLive($collapsedBroadcast);
        $this->assertFalse($result);
    }

    public function testIsWatchableWrongService()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['russia_today'],
            new DateTimeImmutable('2017-05-31 23:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00')
        );

        $result = $this->helper->isWatchableLive($collapsedBroadcast);
        $this->assertFalse($result);
    }

    public function testIsWatchableAdvancedLive()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_one_london', 'bbc_one_cambridge'],
            new DateTimeImmutable('2017-06-01 00:05:00'),
            new DateTimeImmutable('2017-06-01 01:00:00')
        );

        $result = $this->helper->isWatchableLive($collapsedBroadcast, true);
        $this->assertTrue($result);
    }

    public function testSimulcastUrlBasic()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_one_london'],
            new DateTimeImmutable('2017-06-01 00:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00')
        );

        $result = $this->helper->simulcastUrl($collapsedBroadcast);
        $this->assertEquals('http://localhost/iplayer/live/bbcone', $result);
    }

    public function testSimulcastUrlOrdering()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_news24', 'bbc_parliament', 'bbc_one_london'],
            new DateTimeImmutable('2017-06-01 00:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00')
        );

        $result = $this->helper->simulcastUrl($collapsedBroadcast);
        $this->assertEquals('http://localhost/iplayer/live/bbcone', $result);
    }

    public function testSimulcastUrlPreferredService()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_news24', 'bbc_parliament', 'bbc_one_london'],
            new DateTimeImmutable('2017-06-01 00:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00')
        );
        $preferredService = $this->createMock(Service::class);
        $preferredService->method('getSid')->willReturn(new Sid('bbc_news24'));

        $result = $this->helper->simulcastUrl($collapsedBroadcast, $preferredService);
        $this->assertEquals('http://localhost/iplayer/live/bbcnews', $result);
    }

    public function testSimulcastGenerateTheCorrectLinkForPlayspaceUrls()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_radio_cornwall'],
            new DateTimeImmutable(),
            new DateTimeImmutable()
        );

        $this->assertEquals(
            'http://localhost/radio/play/live:bbc_radio_cornwall',
            $this->helper->simulcastUrl($collapsedBroadcast)
        );
    }

    public function testBBCWSWestAfricaCorrectLinking()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_world_service_west_africa'],
            new DateTimeImmutable(),
            new DateTimeImmutable()
        );

        $this->assertEquals(
            'http://localhost/news/av/world-africa-29144792/bbc-world-service-africa',
            $this->helper->simulcastUrl($collapsedBroadcast)
        );
    }

    /**
     * A SERVICE THAT CARRIES ITS OWN ADDRESS IS WATCHABLE LIVE.
     *
     * `LIVE_SERVICE_URLS` is one broadcaster's channels mapped to that
     * broadcaster's player routes, and a site whose channel is called "TV" has
     * no entry in it - so before this, every broadcast on every service here
     * was not watchable live and no link was ever rendered.
     * `service.live_stream_url` is a column Admin already edits, and it can
     * hold any address at all.
     */
    public function testServiceWithItsOwnLiveStreamUrlIsWatchableAndLinksThere()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['tv'],
            new DateTimeImmutable('2017-05-31 23:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00'),
            false,
            ['tv' => 'https://www.youtube.com/watch?v=live']
        );

        $this->assertTrue($this->helper->isWatchableLive($collapsedBroadcast));
        $this->assertSame(
            'https://www.youtube.com/watch?v=live',
            $this->helper->simulcastUrl($collapsedBroadcast)
        );
    }

    /** With none of either, there is still nothing to link to. */
    public function testServiceWithNoLiveStreamUrlAndNoRouteIsNotWatchable()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['tv'],
            new DateTimeImmutable('2017-05-31 23:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00')
        );

        $this->assertFalse($this->helper->isWatchableLive($collapsedBroadcast));
        $this->assertSame('', $this->helper->simulcastUrl($collapsedBroadcast));
    }

    /** The service's own address wins over the routed one. */
    public function testOwnLiveStreamUrlBeatsTheRoutedOne()
    {
        $collapsedBroadcast = $this->createCollapsedBroadcast(
            ['bbc_one_london'],
            new DateTimeImmutable('2017-05-31 23:00:00'),
            new DateTimeImmutable('2017-06-01 01:00:00'),
            false,
            ['bbc_one_london' => 'https://example.com/live']
        );

        $this->assertSame(
            'https://example.com/live',
            $this->helper->simulcastUrl($collapsedBroadcast)
        );
    }

    private function createCollapsedBroadcast(
        array $sids,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        bool $isBlanked = false,
        array $liveStreamUrls = []
    ): CollapsedBroadcast {
        $programmeItem = $this->createMock(ProgrammeItem::class);
        $services = [];
        foreach ($sids as $sid) {
            $service = $this->createMock(Service::class);
            $sidObject = new Sid($sid);
            $service->method('getSid')->willReturn($sidObject);
            $service->method('getLiveStreamUrl')->willReturn($liveStreamUrls[$sid] ?? null);
            $services[] = $service;
        }
        return new CollapsedBroadcast(
            $programmeItem,
            $services,
            $start,
            $end,
            30,
            $isBlanked
        );
    }
}
