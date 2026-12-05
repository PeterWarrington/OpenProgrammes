<?php
declare(strict_types = 1);

namespace App\Admin\Catalogue;

use App\Admin\Denormalisation\DenormalisationReport;
use App\Admin\Denormalisation\Denormaliser;
use App\Admin\Pid\PidGenerator;
use App\Admin\Wysiwyg\ProgrammeCacheReset;
use App\Media\Exception\MediaException;
use App\Media\MediaKind;
use App\Media\MediaUploader;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Brand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Episode;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Podcast;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\ProgrammeContainer;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use SplFileInfo;

/**
 * PUBLISH A PODCAST EPISODE IN ONE ACTION.
 *
 * ===================== WHY THIS EXISTS ===================================
 *
 * Principle 8: the simplest real user has one show and an audio file, and
 * should never meet a channel question. Until now the admin could not serve
 * that person at all. Creating an episode through the catalogue screens
 * produced a row with NO VERSION and therefore no file, and an episode with
 * no file is - correctly - absent from the downloads page and from the RSS
 * feed. Everything needed to finish the job already existed; what was missing
 * was something that performed the whole sequence.
 *
 * A title, an audio file and a description go in. A published episode, a
 * playable page, a downloads entry and a line in the feed come out.
 *
 * ===================== IT IS A SHORTCUT, NOT A SECOND WRITER ==============
 *
 * Every row this creates is created through the service that already owns it:
 *
 *   the channel        App\Admin\Catalogue\DefaultChannel - which also
 *                      guarantees `streamable_in_playspace`, without which
 *                      Episode::hasPlayableDestination() refuses to play
 *                      AUDIO with nothing on the page saying why.
 *   the file and all
 *   its flags          App\Media\MediaUploader::attachToVersion(). It sets
 *                      `streamable`, `downloadable`, the media sets, the
 *                      media type and the availability dates on BOTH the
 *                      Version and the Episode. NONE of them is set here;
 *                      that is the entire reason the feed and the page agree.
 *   the counters       App\Admin\Denormalisation\Denormaliser::refresh(),
 *                      which is what makes the brand's
 *                      `available_episodes_count` move and therefore what
 *                      makes the Downloads section appear in the nav.
 *   the read cache     App\Admin\Wysiwyg\ProgrammeCacheReset.
 *
 * A parallel implementation writing its own rows would drift from those five
 * and the symptom would be a malformed feed nobody notices.
 *
 * ===================== THREE FLUSHES, IN THIS ORDER ======================
 *
 * Not an optimisation that was never done - a constraint:
 *
 *   1. THE SHOW, if one is being created. `position` for the episode is one
 *      past the highest among the show's children, which is a query against
 *      a row that has to have an id.
 *   2. THE EPISODE, on its own.
 *   3. THE VERSION, after it. `version.programme_item_id` is NOT NULL and
 *      Doctrine orders INSERTs within a flush however its commit-order
 *      calculator likes, so a Version in the same flush as its ProgrammeItem
 *      can be written first and fail hard.
 *
 * The uploader's own flush is the fourth, and it is left switched on because
 * the flags it writes have to be in the database before the denormalisation
 * refresh reads them back.
 *
 * ===================== WHAT IT DOES NOT ASK ==============================
 *
 * Not the channel, not the pid, not the position, not the media type, not
 * the availability window, not the version, not whether any of it is
 * streamable or downloadable. Those are either derivable or the consequence
 * of a schema the podcaster did not choose. The one question it will ask is
 * what the show is called, and only when there is no show to put the episode
 * in - and even then the answer can be changed afterwards in place.
 */
class PodcastQuickAdd
{
    /**
     * How often the feed claims to publish, before anybody says otherwise.
     *
     * `podcast.frequency` is published in the feed so a client knows how
     * often to poll, and it is NOT NULL. Somebody uploading their first
     * episode has no answer and should not be asked for one; "occasionally"
     * is the honest default and the programme's own form can change it.
     *
     * THE SPELLING MATTERS. templates/podcast/podcast.html.twig renders
     * `tr('updated_' ~ podcast.frequency)`, and a msgid with no translation
     * renders as itself - so while this said `occasional`, every podcast made
     * with the primary button showed "Updated: updated_occasional" on its own
     * page. `updated_occasionally` is the key that exists.
     */
    public const DEFAULT_FREQUENCY = 'occasionally';

    /**
     * How long a new feed says its episodes stay available.
     *
     * `-1` is the stored value for "indefinitely", and it is the only
     * truthful default: nothing in this application removes an episode from a
     * feed, so a number of days would be a promise to expire something that
     * is never expired. It was `30`, which the public page renders as
     * "Episodes available: 1 month" about episodes that stay forever.
     *
     * The column's only reader is one line of
     * templates/podcast/podcast.html.twig; the RSS feed does not consult it.
     */
    public const DEFAULT_AVAILABILITY = -1;

    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var PidGenerator */
    private $pids;

    /** @var DefaultChannel */
    private $channel;

    /** @var MediaUploader */
    private $uploader;

    /** @var Denormaliser */
    private $denormaliser;

    /** @var ProgrammeCacheReset */
    private $cacheReset;

    /** @var CatalogueQueries */
    private $catalogue;

    /** @var string */
    private $brandName;

    public function __construct(
        EntityManagerInterface $entityManager,
        PidGenerator $pids,
        DefaultChannel $channel,
        MediaUploader $uploader,
        Denormaliser $denormaliser,
        ProgrammeCacheReset $cacheReset,
        CatalogueQueries $catalogue,
        string $brandName = 'OpenProgrammes'
    ) {
        $this->entityManager = $entityManager;
        $this->pids = $pids;
        $this->channel = $channel;
        $this->uploader = $uploader;
        $this->denormaliser = $denormaliser;
        $this->cacheReset = $cacheReset;
        $this->catalogue = $catalogue;
        $this->brandName = $brandName;
    }

    /**
     * The shows an episode could go into. Empty means one has to be created.
     *
     * @return array[] see CatalogueQueries::podcastShows()
     */
    public function shows(): array
    {
        return $this->catalogue->podcastShows();
    }

    /**
     * The show to use without asking, or null when there is a question.
     *
     * One show is assumed silently; several is the only case that needs a
     * picker, and no shows is the case that needs a name.
     */
    public function soleShow(): ?array
    {
        $shows = $this->shows();

        return count($shows) === 1 ? $shows[0] : null;
    }

    /**
     * What the show should be called if nobody says. The site's own name:
     * a one-podcast install's show IS the site, and this is a default to be
     * renamed in place rather than a label to live with.
     */
    public function suggestedShowName(): string
    {
        return $this->brandName;
    }

    /**
     * Publish an episode.
     *
     * @param string      $title       the episode's title
     * @param SplFileInfo $file        the audio
     * @param string      $description free text; becomes the synopses, and
     *                                 therefore the feed item's description
     * @param int|null    $showId      which show, when there is a choice
     * @param string      $newShowName what to call the show, when there is
     *                                 none to put it in
     *
     * @return array{show: CoreEntity, episode: Episode, version: Version,
     *               media: \App\Media\Entity\Media, createdShow: bool,
     *               report: DenormalisationReport}
     *
     * @throws InvalidArgumentException with a message written to be shown
     * @throws MediaException           likewise - see MediaUploader
     */
    public function publish(
        string $title,
        SplFileInfo $file,
        string $description = '',
        ?int $showId = null,
        string $newShowName = ''
    ): array {
        $title = trim($title);
        if ($title === '') {
            throw new InvalidArgumentException('Give the episode a title. Everything else can wait.');
        }

        // Refused HERE rather than by the uploader, because the uploader
        // would accept a video file quite happily and then - correctly - not
        // mark it downloadable, and the result would be an episode that is
        // published, plays, and is silently missing from the feed. That is
        // the failure this whole screen exists to remove, so it is not
        // allowed in through the front door.
        $this->refuseAnythingButAudio($file);

        [$show, $createdShow] = $this->resolveShow($showId, $newShowName);

        $episode = new Episode($this->pids->generate('core_entity'), $title);
        $episode->setParent($show);
        $episode->setPosition($this->nextPosition((int) $show->getId()));
        // Inherited, then vetted for the playspace gate; never asked about.
        $episode->setMasterBrand($this->channel->masterBrandFor($show->getMasterBrand()));
        // Overwritten by the uploader from the file's own kind. Set here so
        // that the row says what it is even in the moment before the file
        // lands, and so a failed upload does not leave an episode claiming
        // to be of unknown type.
        $episode->setMediaType(MediaTypeEnum::AUDIO);
        $this->describe($episode, $description);
        $this->entityManager->persist($episode);

        // FLUSH 2. On its own: see the class docblock.
        $this->entityManager->flush();

        // FLUSH 3. The Version cannot share a flush with its programme item.
        $version = new Version($this->pids->generate('version'), $episode);
        $this->entityManager->persist($version);
        $episode->setCanonicalVersion($version);
        $this->entityManager->flush();

        // The uploader sets the streamable AND downloadable flags for audio
        // itself, on the Version and on the Episode, and flushes. Nothing
        // here second-guesses it: passing `downloadable` by hand is how the
        // two halves of this feature would come apart.
        $media = $this->uploader->attachToVersion($version, $file, ['flush' => true]);

        // The uploader cannot know about ancestors, and the show's
        // `available_episodes_count` is what puts the Downloads section in
        // its navigation at all.
        $report = $this->denormaliser->refresh([(int) $episode->getId()]);

        // `cache.programmes` holds mapped domain objects for 120 seconds, and
        // `cache:clear` does not empty it. Without this the episode is in the
        // feed and absent from the page - or the other way round - for two
        // minutes, and the person who just uploaded it concludes it did not
        // work.
        $this->cacheReset->clear();

        return [
            'show' => $show,
            'episode' => $episode,
            'version' => $version,
            'media' => $media,
            'createdShow' => $createdShow,
            'report' => $report,
        ];
    }

    /**
     * Which show the episode goes into, creating one if there is none.
     *
     * @return array{0: ProgrammeContainer, 1: bool} the show, and whether it
     *                                               was just created
     */
    private function resolveShow(?int $showId, string $newShowName): array
    {
        if ($showId !== null) {
            $show = $this->entityManager->find(CoreEntity::class, $showId);
            if (!$show instanceof ProgrammeContainer) {
                throw new InvalidArgumentException(
                    'That show is no longer in the catalogue. Reload and try again.'
                );
            }

            // Asked for by id, so it may not be podcastable - a show chosen
            // from somewhere other than this screen's own list, or one whose
            // flag was turned off since the page loaded. Turning it on is
            // the only answer that leaves the author with what they asked
            // for: an episode in a feed.
            $this->makePodcastable($show);
            $this->entityManager->flush();

            return [$show, false];
        }

        $shows = $this->shows();
        if (count($shows) === 1) {
            $show = $this->entityManager->find(CoreEntity::class, (int) $shows[0]['id']);
            if ($show instanceof ProgrammeContainer) {
                // Podcastable by definition - that is what put it in the
                // list - but not necessarily carrying a `podcast` row: the
                // flag and the row are set in different places and an
                // imported or seeded brand can have one without the other.
                // The row is where the feed's frequency and episode count
                // come from, so it is made good here rather than publishing
                // into a feed with half its channel metadata missing.
                $this->makePodcastable($show);
                $this->entityManager->flush();

                return [$show, false];
            }
        }

        if (count($shows) > 1) {
            throw new InvalidArgumentException(
                'There is more than one podcast on this site, so say which one this episode '
                . 'belongs to.'
            );
        }

        return [$this->createShow($newShowName), true];
    }

    /**
     * The show, when there was not one.
     *
     * A Brand, because a brand is the top of a programme tree and the feed
     * belongs to the top-level programme - PodcastRssController redirects
     * anything below one up to it. A series would publish a feed that
     * immediately redirected somewhere else.
     *
     * FLUSH 1. Before the episode, because the episode's position is a query
     * against this row.
     */
    private function createShow(string $name): ProgrammeContainer
    {
        $name = trim($name);
        if ($name === '') {
            $name = $this->suggestedShowName();
        }
        if ($name === '') {
            throw new InvalidArgumentException('Give the podcast a name. You can change it later.');
        }

        $show = new Brand($this->pids->generate('core_entity'), $name);
        $show->setMasterBrand($this->channel->masterBrand());
        $this->makePodcastable($show);
        $this->entityManager->persist($show);
        $this->entityManager->flush();

        return $show;
    }

    /**
     * `is_podcastable` AND the `podcast` row.
     *
     * Both, because they gate different things and either one alone is a
     * half-published podcast: the flag is what puts the Downloads section in
     * the programme's navigation and switches the feed route on, and the
     * `podcast` row is what the feed's channel metadata comes from.
     */
    private function makePodcastable(ProgrammeContainer $show): void
    {
        if (!$show->getIsPodcastable()) {
            $show->setIsPodcastable(true);
        }

        $podcast = $this->entityManager->getRepository(Podcast::class)
            ->findOneBy(['coreEntity' => $show]);
        if ($podcast === null) {
            $this->entityManager->persist(new Podcast(
                $show,
                self::DEFAULT_FREQUENCY,
                self::DEFAULT_AVAILABILITY,
                false,
                false
            ));
        }
    }

    /**
     * One description, three synopsis columns.
     *
     * The schema has short, medium and long and the public templates each
     * read a different one, so a podcaster who typed one paragraph gets that
     * paragraph everywhere rather than a card with no summary under it. The
     * short one is cut to a length that fits a card; the long one is what the
     * feed item carries, because PodcastRssController asks for the longest.
     */
    private function describe(Episode $episode, string $description): void
    {
        $description = trim(preg_replace('/\s+/u', ' ', $description) ?? '');
        if ($description === '') {
            return;
        }

        $short = $this->shorten($description, 255);
        $episode->setShortSynopsis($short);
        $episode->setMediumSynopsis($this->shorten($description, 1000));
        if ($description !== $short) {
            $episode->setLongSynopsis($description);
        }
    }

    /** Cut at a word boundary, with an ellipsis, or leave it alone. */
    private function shorten(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $cut = mb_substr($text, 0, $limit - 1);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > $limit / 2) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }

        return rtrim($cut, " ,;:.-") . '…';
    }

    /**
     * A podcast episode is audio. Anything else is refused by name.
     */
    private function refuseAnythingButAudio(SplFileInfo $file): void
    {
        $name = $file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile
            ? (string) $file->getClientOriginalName()
            : $file->getFilename();
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($extension === '') {
            $extension = strtolower($file->getExtension());
        }

        $kind = MediaKind::kindForExtension($extension);
        if ($kind === MediaKind::AUDIO) {
            return;
        }

        if ($kind === MediaKind::VIDEO) {
            throw new InvalidArgumentException(sprintf(
                'A podcast episode has to be audio, and that is a video file. Convert it to '
                . 'audio first (%s), or add it as an ordinary episode and attach the video '
                . 'to it.',
                implode(', ', array_keys($this->uploader->acceptedTypes(MediaKind::AUDIO)))
            ));
        }

        throw new InvalidArgumentException(sprintf(
            'That is not an audio file. Accepted: %s.',
            implode(', ', array_keys($this->uploader->acceptedTypes(MediaKind::AUDIO)))
        ));
    }

    /** One past the highest position among a show's children. */
    private function nextPosition(int $showId): int
    {
        $highest = (int) $this->entityManager->getConnection()->fetchColumn(
            'SELECT COALESCE(MAX(position), 0) FROM core_entity WHERE parent_id = :parent',
            ['parent' => $showId]
        );

        return $highest + 1;
    }
}
