<?php
declare(strict_types = 1);
namespace Tests\App\DataFixtures\ORM;

use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Episode;
use Doctrine\Common\DataFixtures\AbstractFixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Common\Persistence\ObjectManager;

class HomeFixture extends AbstractFixture implements DependentFixtureInterface
{
    /** @var ObjectManager $manager */
    private $manager;

    public function getDependencies()
    {
        return [
            NetworksAndServicesFixture::class,
        ];
    }

    public function load(ObjectManager $manager)
    {
        $this->manager = $manager;

        // Programmes
        // Two one-off documentaries, matching the example catalogue
        // (src/Seed/CatalogueSeeder.php). Nothing asserts on the titles -
        // HomeControllerTest counts them - but there is no reason for a
        // published repository to carry somebody else's programme names.
        $manager->persist(new Episode('b00pk64v', 'The Lighthouse Keeper\'s Year'));
        $manager->persist(new Episode('b016kd9s', 'Two Thousand Winters'));

        $this->manager->flush();
    }
}
