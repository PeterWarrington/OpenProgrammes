<?php
declare(strict_types = 1);
namespace Tests\App\DataFixtures\ORM;

use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Network;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Service;
use BBC\ProgrammesPagesService\Domain\Enumeration\NetworkMediumEnum;
use DateTime;
use Doctrine\Common\DataFixtures\AbstractFixture;
use Doctrine\Common\Persistence\ObjectManager;

/**
 * The networks and services most functional tests run against.
 *
 * The channels are the EXAMPLE CATALOGUE'S channels (see
 * src/Seed/CatalogueSeeder.php), so there is one set of invented channel names
 * in this project rather than two. The service PIDS are unchanged - they are
 * opaque, and dozens of tests address a schedule by one of them.
 */
class NetworksAndServicesFixture extends AbstractFixture
{
    /** @var ObjectManager $manager */
    private $manager;

    public function load(ObjectManager $manager)
    {
        $this->manager = $manager;
        // TV
        $n1 = $this->buildNetwork('lantern_tv', 'Lantern TV', 'TV', NetworkMediumEnum::TV, null, null, 'lanterntv');
        $s1 = $this->buildService('lantern_tv', 'p00fzl6p', 'Lantern TV', 'National TV', 'audio_video', $n1);
        $n1->setDefaultService($s1);
        $this->manager->persist($n1);

        // National Radio
        // The url key carries a DIGIT on purpose: ByNetworkUrlKeyControllerTest
        // has a case for it, because the route requirement is
        // `[a-zA-Z0-9]{2,35}` and a url key of letters only would not exercise
        // it. The seeded catalogue's Nightwave is plain `nightwave`; this one
        // differs by that digit and nothing else.
        $n2 = $this->buildNetwork('nightwave', 'Nightwave', 'National Radio', NetworkMediumEnum::RADIO, null, null, 'nightwave2');
        $s2 = $this->buildService('nightwave', 'p00fzl8v', 'Nightwave', 'National Radio', 'audio', $n2, new DateTime('2000-04-08 02:03:04'), new DateTime('3000-04-08 02:03:05'));
        $n2->setDefaultService($s2);
        $this->manager->persist($n2);

        // Regional Radio
        $n3 = $this->buildNetwork('moorland_radio', 'Moorland Radio', 'Regional Radio', NetworkMediumEnum::RADIO, null, null, 'moorland');
        $s3 = $this->buildService('moorland_radio', 'p00fzl7b', 'Moorland Radio', 'Regional Radio', 'audio', $n3);
        $n3->setDefaultService($s3);
        $this->manager->persist($n3);

        // Local Radio
        $n4 = $this->buildNetwork('coastline_radio', 'Coastline Radio', 'Local Radio', NetworkMediumEnum::RADIO, null, null, 'coastline');
        $s4 = $this->buildService('coastline_radio', 'p00fzl74', 'Coastline Radio', 'Local Radio', 'audio', $n4);
        $n4->setDefaultService($s4);
        $this->manager->persist($n4);

        // Network with start and end
        $n5 = $this->buildNetwork('summerfest_radio', 'Summerfest Radio', 'National Radio', NetworkMediumEnum::RADIO, new DateTime('2012-07-25 00:00:00'), new DateTime('2012-08-13 22:59:59'), 'summerfest');
        $s5 = $this->buildService('summerfest_radio', 'p00rfdrb', 'Summerfest Radio', 'National Radio', 'audio', $n5, new DateTime('2012-07-25 21:00:00'), new DateTime('2012-08-13 23:00:00'));
        $n5->setDefaultService($s5);
        $this->manager->persist($n5);

        $this->manager->flush();
    }

    private function buildService(
        string $sid,
        string $pid,
        string $title,
        string $type,
        string $mediaType,
        Network $network,
        DateTime $startDate = null,
        DateTime $endDate = null
    ): Service {
        $entity = new Service($sid, $pid, $title, $type, $mediaType);
        $entity->setNetwork($network);
        $entity->setStartDate($startDate);
        $entity->setEndDate($endDate);
        $this->manager->persist($entity);
        $this->addReference($pid, $entity);
        return $entity;
    }

    private function buildNetwork(
        string $nid,
        string $title,
        string $type,
        string $medium,
        DateTime $startDate = null,
        DateTime $endDate = null,
        string $urlKey = null
    ): Network {
        $networkEntity = new Network($nid, $title);
        $networkEntity->setPosition(1);
        $networkEntity->setType($type);
        $networkEntity->setMedium($medium);
        $networkEntity->setStartDate($startDate);
        $networkEntity->setEndDate($endDate);
        $networkEntity->setUrlKey($urlKey);

        $this->manager->persist($networkEntity);
        $this->addReference('network_' . $nid, $networkEntity);

        return $networkEntity;
    }
}
