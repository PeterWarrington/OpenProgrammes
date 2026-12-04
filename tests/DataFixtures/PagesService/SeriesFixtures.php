<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\PagesService;

use BBC\ProgrammesPagesService\Domain\Entity\Series;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Synopses;

class SeriesFixtures
{
    public static function theReadingRoomAFieldGuideToNowhere(): Series
    {
        return new Series(
            [2, 17],
            new Pid('b084ntjl'),
            'A Field Guide to Nowhere',
            'A Field Guide to Nowhere',
            new Synopses(
                'Five readings from a walking journal kept over one winter on the salt marshes',
                'Five readings from a walking journal kept over one winter on the salt marshes, where almost nothing is marked on a map and almost everything has a name.'
            ),
            ImagesFixtures::aFieldGuideToNowhere(),
            0,
            0,
            false,
            true,
            false,
            0,
            0,
            5,
            0,
            5,
            0,
            true, //ispodcastable, not used yet
            OptionsFixture::empty(),
            BrandsFixtures::theReadingRoom(),
            null,
            MasterBrandsFixtures::riversideRadio(),
            null, // genres
            null, //formats
            null,
            5
        );
    }
}
