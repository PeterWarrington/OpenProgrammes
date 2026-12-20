<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\ORM\Home;

use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Collection;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Membership;
use Doctrine\Common\DataFixtures\AbstractFixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Common\Persistence\ObjectManager;
use Tests\App\DataFixtures\ORM\ProgrammeEpisodes\BrandFixtures;

/**
 * Two top-level collections for the front page's shelves: "Drama", holding
 * brand B1 (b006q2x0), and "Empty Shelf", holding nothing - which must not
 * appear at all. Brand B2 (b006pnjk) is on no shelf and so belongs under
 * "More programmes".
 */
class HomeShelvesFixture extends AbstractFixture implements DependentFixtureInterface
{
    public function getDependencies()
    {
        return [BrandFixtures::class];
    }

    public function load(ObjectManager $manager)
    {
        $drama = new Collection('p5000001', 'Drama');
        $manager->persist($drama);

        $empty = new Collection('p5000002', 'Empty Shelf');
        $manager->persist($empty);

        $membership = new Membership('p5000003', $drama, $this->getReference('b006q2x0'));
        $membership->setPosition(1);
        $manager->persist($membership);

        $manager->flush();
    }
}
