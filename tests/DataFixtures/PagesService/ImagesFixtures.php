<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\PagesService;

use App\Builders\ImageBuilder;
use BBC\ProgrammesPagesService\Domain\Entity\Image;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;

class ImagesFixtures
{
    public static function lanternTvLogo(): Image
    {
        return ImageBuilder::any()->with([
                'pid' => new Pid('p02lrnkz'),
                'title' => 'Lantern TV Logo',
                'shortSynopsis' => 'Lantern TV Logo',
                'longestSynopsis' => 'Lantern TV Logo',
        ])->build();
    }

    public static function nightwaveLogo(): Image
    {
        return ImageBuilder::any()->with([
            'pid' => new Pid('p04drxhn'),
            'title' => 'Nightwave Logo',
            'shortSynopsis' => 'Nightwave Logo',
            'longestSynopsis' => 'Nightwave Logo',
        ])->build();
    }

    public static function riversideRadioLogo(): Image
    {
        return ImageBuilder::any()->with([
             'pid' => new Pid('p04drxhs'),
             'title' => 'Riverside Radio Logo',
             'shortSynopsis' => 'Riverside Radio Logo',
             'longestSynopsis' => 'Riverside Radio Logo',
         ])->build();
    }

    public static function lanternWorldLogo(): Image
    {
        return ImageBuilder::any()->with([
             'pid' => new Pid('p02wkrw1'),
             'title' => 'Lantern World logo',
             'shortSynopsis' => 'Lantern World logo',
             'longestSynopsis' => 'Lantern World logo',
         ])->build();
    }

    public static function theReadingRoom(): Image
    {
        return ImageBuilder::any()->with([
             'pid' => new Pid('p04p12bc'),
             'title' => 'The Reading Room',
             'shortSynopsis' => 'Image for The Reading Room Brand',
             'longestSynopsis' => 'Image for The Reading Room Brand',
         ])->build();
    }

    public static function aFieldGuideToNowhere(): Image
    {
        return ImageBuilder::any()->with([
             'pid' => new Pid('p04hc8d1'),
             'title' => 'A Field Guide to Nowhere',
             'shortSynopsis' => 'A Field Guide to Nowhere',
             'longestSynopsis' => 'A Field Guide to Nowhere',
         ])->build();
    }

    public static function quayside(): Image
    {
        return ImageBuilder::any()->with([
                'pid' => new Pid('p01vg679'),
                'title' => 'Quayside',
                'shortSynopsis' => 'Image for Quayside Brand',
                'longestSynopsis' => 'Image for Quayside Brand',
        ])->build();
    }

    public static function theLongInterview(): Image
    {
        return ImageBuilder::any()->with([
             'pid' => new Pid('p01tgdld'),
             'title' => 'The Long Interview',
             'shortSynopsis' => 'Half an hour, one guest, and no second question until the first is answered.',
             'longestSynopsis' => 'Half an hour, one guest, and no second question until the first is answered.',
         ])->build();
    }

    public static function theHarbourSuite(): Image
    {
        return ImageBuilder::any()->with([
            'pid' => new Pid('p069d242'),
            'title' => 'The Harbour Suite',
            'shortSynopsis' => 'Four movements written for a working harbour, with readings between them.',
        ])->build();
    }
}
