<?php
declare(strict_types = 1);

namespace Tests\App\DataFixtures\ORM\Admin;

use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Brand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Broadcast;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Clip;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Contribution;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Contributor;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CreditRole;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Episode;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Gallery;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Promotion;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\RelatedLink;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Series;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Service;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use DateTime;
use Doctrine\Common\DataFixtures\AbstractFixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Common\Persistence\ObjectManager;
use Tests\App\DataFixtures\ORM\NetworksAndServicesFixture;

/**
 * A catalogue with a known shape, for App\Admin\Denormalisation\Denormaliser.
 *
 * Purpose-built rather than reused, because the thing under test is a set of
 * counts and the test should be able to assert exact numbers that are obvious
 * from reading this file:
 *
 *   brnd0001  Brand
 *     |- srs00001  Series
 *     |    |- psd00001  Episode   streamable, 2 broadcasts (one pair collapses)
 *     |    |- psd00002  Episode   not streamable, 1 broadcast
 *     |    '- clp00001  Clip      streamable
 *     |- psd00003  Episode        streamable, no broadcast
 *     |- clp00002  Clip           NOT streamable
 *     '- glry0001  Gallery
 *
 * So, counted over descendants (self excluded for the type counts, included
 * for broadcasts - see Denormaliser):
 *
 *   brand   aggregated_episodes_count   3
 *           available_episodes_count    2   (psd00001, psd00003)
 *           available_clips_count       1   (clp00001; clp00002 is not streamable)
 *           aggregated_galleries_count  1
 *           aggregated_broadcasts_count 4   (2 + 1 + the second service's)
 *           contributions_count         1   (directly on the brand)
 *           promotions_count            1   (context = the brand)
 *           related_links_count         1
 *   series  aggregated_episodes_count   2
 *           available_episodes_count    1
 *           available_clips_count       1
 *           aggregated_broadcasts_count 4
 *
 * The two broadcasts of psd00001 at 10:00 on two different services are the
 * interesting case: they must collapse into ONE collapsed_broadcast row
 * carrying both ids, because that is the whole reason the table exists.
 *
 * The pids are VOWEL-FREE, like every pid in this system has to be: the
 * routes match `[0-9b-df-hj-np-tv-z]{8,15}`, so a pid with an `e` in it
 * inserts fine and then cannot have a URL generated for it at all. (This
 * fixture had `epsd0001` first, and it took down the admin programme list -
 * which is why that list now tolerates an unroutable pid instead of throwing.)
 *
 * NOTE that every counter is left at its default of 0 and
 * collapsed_broadcast is left empty. That is deliberate: it is the state a
 * catalogue is in when something other than Admin wrote it, and it is what
 * the rebuild has to be able to fix.
 */
class DenormalisationFixture extends AbstractFixture implements DependentFixtureInterface
{
    public const BRAND = 'brnd0001';
    public const SERIES = 'srs00001';
    public const EPISODE_STREAMABLE = 'psd00001';
    public const EPISODE_UNAVAILABLE = 'psd00002';
    public const EPISODE_LOOSE = 'psd00003';
    public const CLIP_STREAMABLE = 'clp00001';
    public const CLIP_UNAVAILABLE = 'clp00002';
    public const GALLERY = 'glry0001';

    /** The two broadcasts that must collapse into one row. */
    public const BROADCAST_PAIR_START = '2026-03-01 10:00:00';

    /** @var ObjectManager */
    private $manager;

    public function getDependencies()
    {
        return [NetworksAndServicesFixture::class];
    }

    public function load(ObjectManager $manager)
    {
        $this->manager = $manager;

        // --- The tree. Created and flushed BEFORE anything that references
        //     it: version.programme_item_id is NOT NULL, and interleaving
        //     creates and flushes lets Doctrine order a Version's INSERT
        //     before its ProgrammeItem's. This is the trap the whole of Admin
        //     is shaped around; the fixture keeps the same discipline.
        $brand = new Brand(self::BRAND, 'The Longest Afternoon');
        $this->manager->persist($brand);

        $series = new Series(self::SERIES, 'Series 1');
        $series->setParent($brand);
        $series->setPosition(1);
        $this->manager->persist($series);

        $episodeOne = $this->episode(self::EPISODE_STREAMABLE, 'The Towpath', $series, true);
        $episodeTwo = $this->episode(self::EPISODE_UNAVAILABLE, 'The Car Park', $series, false);
        $episodeThree = $this->episode(self::EPISODE_LOOSE, 'The Allotment', $brand, true);

        $this->clip(self::CLIP_STREAMABLE, 'Behind the towpath', $series, true);
        $this->clip(self::CLIP_UNAVAILABLE, 'An unpublished clip', $brand, false);

        $gallery = new Gallery(self::GALLERY, 'Pictures from the towpath');
        $gallery->setParent($brand);
        $this->manager->persist($gallery);

        $this->manager->flush();

        // --- Versions, now that their programme items have ids.
        $versionOne = new Version('vrsn0001', $episodeOne);
        $versionOne->setDuration(2700);
        $this->manager->persist($versionOne);

        $versionTwo = new Version('vrsn0002', $episodeTwo);
        $versionTwo->setDuration(1800);
        $this->manager->persist($versionTwo);

        $versionThree = new Version('vrsn0003', $episodeThree);
        $versionThree->setDuration(900);
        $this->manager->persist($versionThree);

        $this->manager->flush();

        // --- Broadcasts. The first two are at the same instant on two
        //     services and must collapse together.
        /** @var Service $radio */
        $radio = $this->getReference('p00fzl8v');
        /** @var Service $tv */
        $tv = $this->getReference('p00fzl6p');

        $this->broadcast(
            'brdc0001',
            $versionOne,
            $radio,
            self::BROADCAST_PAIR_START,
            '2026-03-01 10:45:00'
        );
        $this->broadcast(
            'brdc0002',
            $versionOne,
            $tv,
            self::BROADCAST_PAIR_START,
            '2026-03-01 10:45:00'
        );
        // A later, separate slot for the same episode.
        $this->broadcast('brdc0003', $versionOne, $radio, '2026-03-08 10:00:00', '2026-03-08 10:45:00');
        // And one for the episode that is not available on demand.
        $this->broadcast('brdc0004', $versionTwo, $radio, '2026-03-02 11:00:00', '2026-03-02 11:30:00');

        // --- Things the direct counts count.
        $role = new CreditRole('producer');
        $role->setName('Producer');
        $this->manager->persist($role);

        $contributor = new Contributor('cntr0001', 'person');
        $contributor->setName('Marianne Deacon');
        $this->manager->persist($contributor);

        $this->manager->flush();

        $contribution = new Contribution('cntb0001', $contributor, $role, $brand);
        $this->manager->persist($contribution);

        $promotion = new Promotion(
            'prmt0001',
            $episodeOne,
            new DateTime('2026-01-01 00:00:00'),
            new DateTime('2030-01-01 00:00:00'),
            100
        );
        $promotion->setContext($brand);
        $promotion->setTitle('Start with The Towpath');
        $this->manager->persist($promotion);

        $relatedLink = new RelatedLink(
            'rltd0001',
            'The canal trust',
            'https://example.org/canal',
            'standard',
            $brand,
            true
        );
        $this->manager->persist($relatedLink);

        $this->manager->flush();

        $this->addReference(self::BRAND, $brand);
        $this->addReference(self::SERIES, $series);
        $this->addReference(self::EPISODE_STREAMABLE, $episodeOne);
        $this->addReference(self::EPISODE_UNAVAILABLE, $episodeTwo);
        $this->addReference(self::EPISODE_LOOSE, $episodeThree);
        $this->addReference(self::GALLERY, $gallery);
        $this->addReference('vrsn0001', $versionOne);
    }

    private function episode(string $pid, string $title, $parent, bool $streamable): Episode
    {
        $episode = new Episode($pid, $title);
        $episode->setParent($parent);
        // `streamable` is normally set by App\Media\MediaUploader when a file
        // is attached. The Denormaliser READS it (to count what is available)
        // and never writes it, so the fixture sets it directly.
        $episode->setStreamable($streamable);
        $this->manager->persist($episode);

        return $episode;
    }

    private function clip(string $pid, string $title, $parent, bool $streamable): Clip
    {
        $clip = new Clip($pid, $title);
        $clip->setParent($parent);
        $clip->setStreamable($streamable);
        $this->manager->persist($clip);

        return $clip;
    }

    private function broadcast(
        string $pid,
        Version $version,
        Service $service,
        string $start,
        string $end
    ): Broadcast {
        $broadcast = new Broadcast($pid, $version, new DateTime($start), new DateTime($end));
        $broadcast->setService($service);
        $broadcast->setProgrammeItem($version->getProgrammeItem());
        $this->manager->persist($broadcast);

        return $broadcast;
    }
}
