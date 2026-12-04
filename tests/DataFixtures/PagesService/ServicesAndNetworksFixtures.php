<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\PagesService;

use App\Builders\NetworkBuilder;
use App\Builders\ServiceBuilder;
use BBC\ProgrammesPagesService\Domain\Entity\Network;
use BBC\ProgrammesPagesService\Domain\Entity\Service;
use BBC\ProgrammesPagesService\Domain\Enumeration\NetworkMediumEnum;
use BBC\ProgrammesPagesService\Domain\ValueObject\Nid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Sid;
use DateTimeImmutable;

/**
 * In-memory DOMAIN entities for the presenter and value-object unit tests -
 * as opposed to Tests\App\DataFixtures\ORM, which inserts rows.
 *
 * The channels here are the EXAMPLE CATALOGUE'S channels
 * (src/Seed/CatalogueSeeder.php), so that this project has ONE set of invented
 * channel names rather than one for the site and another for the tests. The
 * pids are unchanged: they are opaque, and several tests address a service by
 * one of them.
 *
 * Deliberately NOT renamed, here or anywhere: the service sids in
 * Tests\App\DsShared\Helpers\LiveBroadcastHelperTest,
 * LiveCtaPresenterTest, BroadcastEventPresenterTest and
 * IstatsAnalyticsLabelsTest. Those tests cover lookup TABLES in
 * App\DsShared\Helpers\LiveBroadcastHelper and
 * App\ValueObject\IstatsAnalyticsLabels that map the upstream broadcaster's
 * own service ids to its own products. The tables are what is under test, so
 * renaming their keys in the test would leave the test asserting nothing.
 */
class ServicesAndNetworksFixtures
{
    public static function serviceLanternTv(): Service
    {
        return self::internalServiceLanternTv(self::networkLanternTv());
    }

    public static function serviceNightwave(): Service
    {
        return self::internalServiceNightwave(self::networkNightwave());
    }

    public static function serviceRiversideRadioFm(): Service
    {
        return self::internalServiceRiversideRadioFm(self::networkRiversideRadio());
    }

    public static function serviceLanternWorld(): Service
    {
        return self::internalServiceLanternWorld(self::networkLanternWorld());
    }

    public static function networkLanternTv(): Network
    {
        return new Network(
            new Nid('lantern_tv'),
            'Lantern TV',
            ImagesFixtures::lanternTvLogo(),
            OptionsFixture::lanternTv(),
            'lanterntv',
            'TV',
            NetworkMediumEnum::TV,
            self::internalServiceLanternTv(),
            true,
            false,
            false,
            false,
            false
        );
    }

    public static function networkRiversideRadio(): Network
    {
        return new Network(
            new Nid('riverside_radio'),
            'Riverside Radio',
            ImagesFixtures::riversideRadioLogo(),
            OptionsFixture::riversideRadio(),
            'riverside',
            'National Radio',
            NetworkMediumEnum::RADIO,
            self::internalServiceRiversideRadioFm(),
            true,
            false,
            false,
            false,
            false
        );
    }

    public static function networkNightwave(): Network
    {
        return NetworkBuilder::any()->with([
            'nid' => new Nid('nightwave'),
            'name' => 'Nightwave',
            'image' => ImagesFixtures::nightwaveLogo(),
            'options' => OptionsFixture::nightwave(),
            'type' => 'National Radio',
            'medium' => NetworkMediumEnum::RADIO,
            'defaultService' => self::internalServiceNightwave(),
        ])->build();
    }

    public static function networkLanternWorld(): Network
    {
        return new Network(
            new Nid('lantern_world'),
            'Lantern World',
            ImagesFixtures::lanternWorldLogo(),
            OptionsFixture::lanternWorld(),
            'lanternworld',
            'National Radio',
            NetworkMediumEnum::RADIO,
            self::internalServiceLanternWorld(),
            true,
            false,
            true,
            true,
            false
        );
    }


    private static function internalServiceLanternTv(Network $network = null): Service
    {
        // Dodgy way to deal with circular dependencies...
        return new Service(
            100,
            new Sid('lantern_tv'),
            new Pid('p00fzl6p'),
            'Lantern TV',
            'Lantern',
            'lantern',
            $network,
            new DateTimeImmutable('1964-04-20 00:01:00'),
            null,
            null
        );
    }

    private static function internalServiceNightwave(Network $network = null): Service
    {
        return ServiceBuilder::anyRadioService()->with([
            'sid' => new Sid('nightwave'),
            'pid' => new Pid('p00fzl8t'),
            'name' => 'Nightwave',
            'shortName' => 'Nightwave',
            'urlKey' => 'nightwave',
            'network' => $network,
            'startDate' => new DateTimeImmutable('1967-09-30 08:00:00'),
            'endDate' => null,
            'liveStreamUrl' => null,
        ])->build();
    }

    private static function internalServiceRiversideRadioFm(Network $network = null): Service
    {
        return new Service(
            200,
            new Sid('riverside_radio_fm'),
            new Pid('p00fzl7j'),
            'Riverside Radio FM',
            'FM',
            'fm',
            $network,
            new DateTimeImmutable('1967-09-30 05:30:00'),
            null,
            null
        );
    }

    private static function internalServiceLanternWorld(Network $network = null): Service
    {
        return new Service(
            300,
            new Sid('lantern_world'),
            new Pid('p00fzl9p'),
            'Lantern World Online',
            'Online',
            'lantern_world',
            $network,
            new DateTimeImmutable('2000-04-01 00:00:00'),
            null,
            null
        );
    }
}
