<?php
declare(strict_types = 1);

namespace App\Admin\Catalogue;

use App\Seed\CatalogueSeeder;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\MasterBrand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

/**
 * THE ANSWER TO A QUESTION NOBODY SHOULD BE ASKED.
 *
 * ===================== WHY A RESOLVER AND NOT A FALLBACK EACH TIME ========
 *
 * This is a broadcaster's schema, and it insists on a chain: an episode needs
 * a MASTER BRAND or `Episode::hasPlayableDestination()` - vendor code, pinned
 * - silently refuses to play its audio; a master brand needs a NETWORK; a
 * broadcast needs a SERVICE. Somebody publishing a podcast is not running a
 * station and has no opinion about any of it.
 *
 * So the chain still exists and the user never meets it. Everywhere one of
 * those three is required and not given, this says which one. One resolver
 * rather than a fallback at each call site, because four call sites with four
 * fallbacks is four answers that drift apart, and the way that shows up is an
 * episode that will not play with nothing on the page saying why.
 *
 * ===================== WHAT IT RESOLVES TO ================================
 *
 * In order:
 *
 *   1. the mid / sid named by the `default_channel` parameter, if it exists;
 *   2. `podcasts`, which the seed creates and which exists for this;
 *   3. any master brand whose network can carry playable audio;
 *   4. any master brand at all.
 *
 * It is a FALLBACK CHAIN rather than a single lookup because a catalogue this
 * runs against may have been built by hand, by an import, or by a seed from
 * before "Podcasts" existed. Throwing because a particular mid is absent
 * would make a working catalogue unusable; the last step means the only way
 * to get nothing is to have no channels at all, which is a thing worth
 * saying out loud.
 *
 * ===================== STREAMABLE_IN_PLAYSPACE ============================
 *
 * Step 3 is not decoration. `hasPlayableDestination()` returns false for an
 * AUDIO episode whose master brand lacks `streamable_in_playspace`, and the
 * symptom is a holding image on an episode that is streamable, has a file and
 * appears in every availability listing. There is nothing on the page, in the
 * log or in the admin that says so. So a default that cannot play audio is
 * not a default, and anything this hands back is checked for it.
 */
class DefaultChannel
{
    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var string the mid/sid an installation has nominated, or '' */
    private $nominated;

    public function __construct(EntityManagerInterface $entityManager, string $nominated = '')
    {
        $this->entityManager = $entityManager;
        $this->nominated = trim($nominated);
    }

    /**
     * The master brand a programme gets when nobody said which channel.
     *
     * @throws RuntimeException when the catalogue has no channels at all
     */
    public function masterBrand(): MasterBrand
    {
        $repository = $this->entityManager->getRepository(MasterBrand::class);

        foreach ($this->candidateMids() as $mid) {
            /** @var MasterBrand|null $masterBrand */
            $masterBrand = $repository->findOneBy(['mid' => $mid]);
            if ($masterBrand !== null) {
                return $this->playable($masterBrand);
            }
        }

        // Anything that can play audio, then anything at all. `findOneBy()`
        // is called through the entity manager's repository rather than the
        // Persistence interface so that the ORDER BY argument type-checks -
        // Doctrine\Persistence\ObjectRepository declares one parameter and
        // Doctrine\ORM\EntityRepository declares four.
        /** @var \Doctrine\ORM\EntityRepository $ormRepository */
        $ormRepository = $repository;
        /** @var MasterBrand|null $masterBrand */
        $masterBrand = $ormRepository->findOneBy(['streamableInPlayspace' => true], ['id' => 'ASC'])
            ?: $ormRepository->findOneBy([], ['id' => 'ASC']);

        if ($masterBrand === null) {
            throw new RuntimeException(
                'This catalogue has no channels in it, so there is nothing for a programme to '
                . 'belong to. Run `bin/console app:seed:catalogue`, which creates TV, Radio and '
                . 'Podcasts, or add a channel under Channels in the admin.'
            );
        }

        return $this->playable($masterBrand);
    }

    /**
     * The master brand to use when something may already have one.
     *
     * A quick-add that hangs an episode off an existing show wants to keep
     * that show's channel rather than move it onto the default - but it
     * still needs the playspace guarantee, because a show created before
     * this resolver existed, or imported, may be attributed to a channel
     * that cannot play audio. So the preference is honoured and then
     * CHECKED, by the same check `masterBrand()` applies to its own answer;
     * with nothing preferred this is `masterBrand()`.
     *
     * One method rather than a call site that reads the flag itself: the
     * whole reason this class exists is that four call sites with four
     * answers drift apart.
     *
     * @throws RuntimeException when there is nothing preferred and the
     *                          catalogue has no channels at all
     */
    public function masterBrandFor(?MasterBrand $preferred): MasterBrand
    {
        if ($preferred !== null) {
            return $this->playable($preferred);
        }

        return $this->masterBrand();
    }

    /**
     * The service a broadcast gets when nobody said which channel.
     *
     * A podcast has no broadcasts, so this is only reached by the parts of
     * the admin that schedule something.
     */
    public function service(): ?Service
    {
        $repository = $this->entityManager->getRepository(Service::class);

        foreach ($this->candidateMids() as $sid) {
            /** @var Service|null $service */
            $service = $repository->findOneBy(['sid' => $sid]);
            if ($service !== null) {
                return $service;
            }
        }

        /** @var \Doctrine\ORM\EntityRepository $ormRepository */
        $ormRepository = $repository;

        return $ormRepository->findOneBy([], ['id' => 'ASC']);
    }

    /**
     * The mid/sid to try, in order. The seed gives the podcast channel the
     * same string for both, which is what makes one list serve both lookups.
     *
     * @return string[]
     */
    private function candidateMids(): array
    {
        $candidates = [];
        if ($this->nominated !== '') {
            $candidates[] = $this->nominated;
        }
        $candidates[] = CatalogueSeeder::PODCAST_MID;

        return array_values(array_unique($candidates));
    }

    /**
     * Make sure what we hand back can actually play audio.
     *
     * Setting the flag here rather than refusing: the alternative is a
     * resolver that throws on a catalogue somebody built by hand, and the
     * flag means "this channel has somewhere its audio can be played", which
     * for this application - which plays its own media from its own store -
     * is true of every channel it has.
     */
    private function playable(MasterBrand $masterBrand): MasterBrand
    {
        if (!$masterBrand->getStreamableInPlayspace()) {
            $masterBrand->setStreamableInPlayspace(true);
            $this->entityManager->flush();
        }

        return $masterBrand;
    }
}
