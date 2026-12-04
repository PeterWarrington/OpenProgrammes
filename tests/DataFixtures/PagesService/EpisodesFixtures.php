<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\PagesService;

use App\Builders\EpisodeBuilder;
use BBC\ProgrammesPagesService\Domain\Entity\Episode;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Synopses;
use DateTimeImmutable;

class EpisodesFixtures
{
    public static function quaysideAvailable(): Episode
    {
        return EpisodeBuilder::any()->with([
                'pid' => new Pid('p0000001'),
                'dbAncestryIds' => [1],
                'title' => 'An Episode of Quayside',
                'synopses' => new Synopses('Short Synopsis', 'Medium Synopsis', 'Long Synopsis'),
                'image' => ImagesFixtures::quayside(),
                'isExternallyEmbeddable' => false,
                'mediaType' => MediaTypeEnum::VIDEO,
                'options' => OptionsFixture::quayside(),
                'parent' => BrandsFixtures::quayside(),
                'position' => 2,
                'isStreamable' => true,
                'masterBrand' => MasterBrandsFixtures::lanternTv(),
                'streamableUntil' => new DateTimeImmutable('2017-07-01 20:00:00'),
            ])->build();
    }

    public static function quaysideUnavailable(): Episode
    {
        return EpisodeBuilder::any()->with([
            'pid' => new Pid('p0000001'),
            'dbAncestryIds' => [1],
            'title' => 'An Unavailable Episode of Quayside',
            'synopses' => new Synopses('Short Synopsis', 'Medium Synopsis', 'Long Synopsis'),
            'image' => ImagesFixtures::quayside(),
            'mediaType' => MediaTypeEnum::VIDEO,
            'options' => OptionsFixture::quayside(),
            'parent' => BrandsFixtures::quayside(),
            'position' => 1,
            'isStreamable' => false,
            'masterBrand' => MasterBrandsFixtures::lanternTv(),
        ])->build();
    }

    public static function theLastMileAvailable(): Episode
    {
        return EpisodeBuilder::any()->with([
            'dbAncestryIds' => [2, 17, 222],
            'pid' => new Pid('b0849ccf'),
            'title' => 'The Last Mile',
            'synopses' => new Synopses(
                'The last reading: eleven miles of sea wall, and what is written on the last gate',
                'The last of five readings from a winter walking journal. Eleven miles of sea wall, two locked gates and a sentence scratched into the second one.',
                "A long, short walk, kept as a journal over one winter on the salt marshes - where almost nothing is marked on a map and almost everything has a name, usually given by one family and used by everybody since.\n\nThe readings move outward from the sea wall: the borrow dykes, the counter-wall, the saltings, and finally the mud, which is where the names run out.\n\nEpisode 5: The Last Mile\nEleven miles of sea wall, two locked gates, and a sentence scratched into the second one.\n\nAll names and places in this fixture are invented."
            ),
            'image' => ImagesFixtures::aFieldGuideToNowhere(),
            'mediaType' => MediaTypeEnum::AUDIO,
            'options' => OptionsFixture::empty(),
            'parent' => SeriesFixtures::theReadingRoomAFieldGuideToNowhere(),
            'position' => 5,
            'isStreamable' => true,
            'masterBrand' => MasterBrandsFixtures::riversideRadio(),
            'streamableFrom' => new DateTimeImmutable('2017-06-01 20:00:00'),
        ])->build();
    }

    public static function verseAndVariationAvailable(): Episode
    {
        return EpisodeBuilder::any()->with([
            'pid' => new Pid('p0000221'),
            'dbAncestryIds' => [12345],
            'title' => 'The Harbour Suite',
            'synopses' => new Synopses(
                'Four movements written for a working harbour, with readings between them',
                'Four movements written for a working harbour, with readings between them: tide tables, a chandler\'s invoice from 1911, and two poems nobody has been able to date.',
                'Four movements written for a working harbour, with readings between them: tide tables, a chandler\'s invoice from 1911, and two poems nobody has been able to date.'
            ),
            'image' => ImagesFixtures::theHarbourSuite(),
            'mediaType' => MediaTypeEnum::AUDIO,
            'options' => OptionsFixture::nightwave(),
            'parent' => BrandsFixtures::verseAndVariation(),
            'position' => 3,
            'isStreamable' => true,
            'isExternallyEmbeddable' => false,
            'masterBrand' => MasterBrandsFixtures::nightwave(),
            'streamableUntil' => null,
            'streamableFrom' => new DateTimeImmutable('2017-06-01 20:00:00'),
        ])->build();
    }
}
