<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\ORM\Clips;

use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Clip;
use BBC\ProgrammesPagesService\Domain\ValueObject\PartialDate;
use Doctrine\Common\DataFixtures\AbstractFixture;
use Doctrine\Common\Persistence\ObjectManager;

/**
 * Thirty streamable clips with NO PARENT - what an import makes - each with
 * its own release date, so /programmes/clips has more than one page and a
 * known order: c3000030 (released on the 30th) is newest.
 *
 * Plus one clip that is not streamable and one that is embargoed, which
 * must not be listed anywhere.
 */
class ClipsIndexFixture extends AbstractFixture
{
    public function load(ObjectManager $manager)
    {
        for ($i = 1; $i <= 30; $i++) {
            $n = sprintf('%02d', $i);
            $clip = new Clip('c30000' . $n, 'Standalone clip ' . $n);
            $clip->setStreamable(true);
            $clip->setDuration(60);
            $clip->setReleaseDate(new PartialDate(2026, 1, $i));
            $manager->persist($clip);
        }

        $offline = new Clip('c4000001', 'Not streamable clip');
        $offline->setStreamable(false);
        $manager->persist($offline);

        $embargoed = new Clip('c4000002', 'Embargoed clip');
        $embargoed->setStreamable(true);
        $embargoed->setIsEmbargoed(true);
        $manager->persist($embargoed);

        $manager->flush();
    }
}
