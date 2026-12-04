<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\PagesService;

use App\Builders\BrandBuilder;
use BBC\ProgrammesPagesService\Domain\Entity\Brand;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Synopses;

class BrandsFixtures
{
    public static function quayside(): Brand
    {
        return new Brand(
            [1],
            new Pid('b006m86d'),
            'Quayside',
            'Quayside',
            new Synopses(
                'Three boats, one harbour, and the paperwork that comes with both.',
                'Three boats, one harbour, and the paperwork that comes with both.'
            ),
            ImagesFixtures::quayside(),
            0, // promotions count
            0, //related links count
            false, //hasSupportingContent
            true, // isStreamable
            true, // isStreamableAlternate
            0, //ContributionsCount
            0, //agg broadcasts count
            5, // aggregated episodes count
            0, //available clips count
            1, //available episodes count
            0, //aggregated galleries count
            false,
            OptionsFixture::quayside(),
            null, //parent
            null, //position
            MasterBrandsFixtures::lanternTv(),
            [], //genres
            [], //formats
            null, //first broadcast date
            5 //expected child count
        );
    }

    public static function theReadingRoom()
    {
        return new Brand(
            [2],
            new Pid('b006qftk'),
            'The Reading Room',
            'The Reading Room',
            new Synopses(
                'Serialised book readings, featuring works from various genres',
                'Serialised book readings, featuring works of non-fiction, biography, autobiography, travel, diaries, essays, humour and history'
            ),
            ImagesFixtures::theReadingRoom(),
            0, // promotions count
            0, //related links count
            false, //hasSupportingContent
            true, // isStreamable
            false, // isStreamableAlternate
            0, //ContributionsCount
            0, //agg broadcasts count
            500, // aggregated episodes count
            0, //available clips count
            30, //available episodes count
            0, //aggregate galleries count
            false,
            OptionsFixture::empty(),
            null, //parent
            null, //position
            MasterBrandsFixtures::riversideRadio(),
            null, //genres
            null, //formats
            null, //first broadcast date
            null //expected child count
        );
    }

    public static function theLongInterview(): Brand
    {
        return new Brand(
            [3],
            new Pid('p004t1s0'),
            'The Long Interview',
            'The Long Interview',
            new Synopses(
                'Half an hour, one guest, and no second question until the first is answered.',
                'Half an hour, one guest, and no second question until the first is answered.'
            ),
            ImagesFixtures::theLongInterview(),
            0,
            6,
            false,
            true,
            false,
            0,
            0,
            1005,
            5,
            297,
            0,
            false,
            OptionsFixture::lanternWorld(),
            null,
            null,
            MasterBrandsFixtures::lanternWorld(),
            []
        );
    }

    public static function verseAndVariation(): Brand
    {
        return BrandBuilder::any()->with([
            'pid' => new Pid('b006x35f'),
            'title' => 'Verse and Variation',
            'searchTitle' => 'Verse and Variation',
            'synopses' => new Synopses(
                'New music set against poems and prose, chosen to argue with each other',
                'New music set against poems and prose, chosen to argue with each other, read by the people who found them',
                ''
            ),
            'image' => ImagesFixtures::aFieldGuideToNowhere(),
            'promotionsCount' => 0,
            'relatedLinksCount' => 0,
            'hasSupportingContent' => false,
            'isStreamable' => true,
            'isStreamableAlternate' => false,
            'contributionsCount' => 0,
            'aggregatedBroadcastsCount' => 100,
            'aggregatedEpisodesCount' => 1,
            'availableClipsCount' => 0,
            'availableEpisodesCount' => 1,
            'aggregatedGalleriesCount' => 0,
            'isPodcastable' => false,
            'options' => OptionsFixture::nightwave(),
            // optional
            'parent' => null,
            'position' => null,
            'masterBrand' => MasterBrandsFixtures::nightwave(),
            'genres' => null,
            'formats' => null,
            'firstBroadcastDate' => null,
            'expectedChildCount' => null,
        ])->build();
    }
}
