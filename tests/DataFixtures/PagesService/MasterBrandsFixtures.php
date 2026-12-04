<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\PagesService;

use App\Builders\MasterBrandBuilder;
use App\Builders\VersionBuilder;
use BBC\ProgrammesPagesService\Domain\Entity\MasterBrand;
use BBC\ProgrammesPagesService\Domain\ValueObject\Mid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;

class MasterBrandsFixtures
{
    public static function lanternTv(): MasterBrand
    {
        return MasterBrandBuilder::any()->with([
            'mid' => new Mid('lantern_tv'),
            'name' => 'Lantern TV',
            'image' => ImagesFixtures::lanternTvLogo(),
            'network' => ServicesAndNetworksFixtures::networkLanternTv(),
            'streamableInPlayspace' => true,
            'competitionWarning' => null,
        ])->build();
    }

    public static function nightwave(): MasterBrand
    {
        return MasterBrandBuilder::any()->with([
            'mid' => new Mid('nightwave'),
            'name' => 'Nightwave',
            'image' => ImagesFixtures::nightwaveLogo(),
            'network' => ServicesAndNetworksFixtures::networkNightwave(),
            'streamableInPlayspace' => true,
            'competitionWarning' => VersionBuilder::any()->with([
                'pid' => new Pid('p00px5zn'),
            ])->build(),
        ])->build();
    }

    public static function riversideRadio(): MasterBrand
    {
        return MasterBrandBuilder::any()->with([
            'mid' => new Mid('riverside_radio'),
            'name' => 'Riverside Radio',
            'image' => ImagesFixtures::riversideRadioLogo(),
            'network' => ServicesAndNetworksFixtures::networkRiversideRadio(),
            'streamableInPlayspace' => true,
            'competitionWarning' => null,
        ])->build();
    }

    public static function lanternWorld(): MasterBrand
    {
        return MasterBrandBuilder::any()->with([
            'mid' => new Mid('lantern_world'),
            'name' => 'Lantern World',
            'image' => ImagesFixtures::lanternWorldLogo(),
            'network' => ServicesAndNetworksFixtures::networkLanternWorld(),
            'streamableInPlayspace' => true,
            'competitionWarning' => null,
        ])->build();
    }
}
