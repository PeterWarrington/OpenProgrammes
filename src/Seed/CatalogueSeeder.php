<?php
declare(strict_types = 1);

namespace App\Seed;

use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Brand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Broadcast;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Clip;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Collection;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Contribution;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Contributor;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CreditRole;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Episode;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Gallery;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\MasterBrand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Membership;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Network;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Podcast;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\ProgrammeContainer;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Promotion;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Season;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Series;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Service;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use BBC\ProgrammesPagesService\Domain\Enumeration\NetworkMediumEnum;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * WHAT A FRESH INSTALLATION COMES UP WITH: two example channels and nothing
 * else.
 *
 * Run it with `bin/console app:seed:catalogue`, which purges first, then calls
 * this, then rebuilds the denormalised columns. See "Seed data" in
 * local/README.md.
 *
 * ======================== THREE CHANNELS, NO PROGRAMMES ===================
 *
 * The default seed creates exactly four rows' worth of catalogue: a
 * television network called "TV" with one service, a radio network called
 * "Radio" with one service, and a master brand for each. There are no
 * programmes, no schedules, no galleries, no collections, no promotions, no
 * credits, no editorial pages and no media.
 *
 * That is deliberate and it is the product decision. This is an application
 * somebody installs to publish THEIR catalogue, and an invented broadcaster
 * with a market-town drama and six radio stations in it is something they
 * then have to delete before they can see their own work. Three channels is
 * the smallest thing that is still a working site: a programme cannot be
 * created without a master brand to commission it, `/schedules` lists
 * networks, and the admin's channel pickers need something to pick. Any of
 * the three can be hidden from the front of the site in Admin, so somebody
 * who only publishes a podcast ends up with one channel listed.
 *
 * The master brands are the only part that is not obviously "a channel".
 * They are here because `Episode::hasPlayableDestination()` - vendor code,
 * pinned - refuses to play an AUDIO episode whose master brand does not have
 * `streamable_in_playspace`, and because every admin form that creates a
 * programme asks which channel commissioned it. One per channel is the
 * minimum; there is nothing else.
 *
 * ================================ --demo ==================================
 *
 * `app:seed:catalogue --demo` additionally seeds the smallest piece of
 * content that makes the component styleguide and the verification scripts
 * work: one TV programme with a series and three episodes, one radio
 * programme with an episode, two clips, a gallery, a collection, a season,
 * one featured item, a few credits and a week of schedules around today.
 *
 * It exists because the styleguide under src/Controller/Styleguide/Ds2013
 * HARDCODES pids - it is a page of real components rendered from real rows,
 * which is the only honest way to show a component - and because
 * local/bin/wysiwyg-structural-identity.sh compares the editing render of a
 * page against its published render, which needs a page with something on
 * it. Neither of those is something a user of this application should have
 * to carry, so they are behind a flag and the default is empty.
 *
 * Everything in the demo is named for what it is: "A Programme", "Series 1",
 * "Episode 1". The names are not meant to be read as content.
 *
 * ===================== NO COUNTERS ARE WRITTEN HERE ========================
 *
 * Not one of `available_episodes_count`, `aggregated_episodes_count`,
 * `aggregated_broadcasts_count`, `contributions_count`, `promotions_count`,
 * `ancestry`, `tleo_id`, `first_broadcast_date` or a single
 * `collapsed_broadcast` row is set below, and `collapsed_broadcast` is left
 * empty. They are all derived, and
 * `bin/console admin:rebuild-denormalised` computes them from this - which is
 * also a check on the Denormaliser, because a freshly seeded catalogue is
 * exactly the "something else wrote this" case it exists for. Writing a
 * counter here would hide a bug in it.
 *
 * Availability is not written here either. `streamable`, `streamable_from`,
 * `streamable_until`, `streamable_version_id`, `downloadable_version_id` and
 * `media_type` describe the presence of a FILE, and App\Media\MediaUploader
 * owns them: App\Seed\MediaSeeder attaches the sample files and they become
 * true as a result. So a programme with no file is honestly unavailable.
 *
 * NO PICTURES ARE ATTACHED, in either mode. An `image` row with no file is
 * served as a flat placeholder at whatever recipe is asked for by
 * App\Controller\ImageController, which is a perfectly good holding image and
 * means this repository ships no sample pictures for anybody to mistake for
 * content.
 *
 * ========================= THE STYLEGUIDE CONTRACT =========================
 *
 * The controllers under src/Controller/Styleguide/Ds2013 hardcode the pids
 * and sids below. They now DEGRADE when a row is missing - each one says, in
 * a sentence, that it needs `--demo` - so this is no longer a contract whose
 * breach is a 500. It is still a contract whose breach is a styleguide page
 * that cannot show its component, so do not rename any of it without
 * changing those controllers in the same breath.
 *
 *   b006q2x0   the TV programme. A brand, with an active featured item whose
 *              context is it, credits, and past broadcasts.
 *   b0000sr1   its series
 *   p3000010   a video episode in the series, with credits
 *   p3000011   a second video episode in the series
 *   b0bfz5k0   an audio episode on a TELEVISION master brand - the mismatch
 *              the CTA styleguide exists to show
 *   p0170bpd   a video clip of b006q2x0
 *   b006qpgr   the radio programme. A brand, with past broadcasts.
 *   p3000020   an audio episode of it
 *   p017w3h4   an audio clip of it
 *   p019kj0y   a gallery, with member images
 *   p03f6313   a collection, with member episodes
 *   p02wzb51   a season, with a series and an episode of the OTHER programme
 *              in it - membership spans programmes, parentage does not
 *   p0000001   the TV service, by pid, sid `tv`
 *   p0000002   the radio service, by pid, sid `radio`
 *              Each service needs a 17:00-18:30 broadcast on the day before
 *              and the day after today, and something on air NOW.
 *
 * ========================== MECHANICS THAT BITE ============================
 *
 *  * A PID is 8-15 lower-case alphanumerics WITH NO VOWELS (the route
 *    requirement is `[0-9b-df-hj-np-tv-z]{8,15}`). A pid with a vowel inserts
 *    happily and then cannot have a URL generated for it at all, so the
 *    failure appears on every page about the thing. Generated pids below come
 *    from App\Admin\Pid\PidGenerator's alphabet.
 *  * `nid`, `sid` and `mid` must match `^[0-9a-z_]+$` - UNDERSCORES, NEVER
 *    HYPHENS. A hyphen saves fine and then 500s /schedules, which lists every
 *    network.
 *  * FLUSH PROGRAMMES BEFORE THE ROWS THAT REFERENCE THEM.
 *    `version.programme_item_id` is NOT NULL and Doctrine orders INSERTs
 *    within one flush however its commit-order calculator likes, so creating
 *    a programme item and its version in one flush can put the version first.
 *    Hence the explicit phases in seed().
 *  * `credit_role.credit_role_id` is UNIQUE: each role is created once and
 *    shared.
 */
class CatalogueSeeder
{
    /** The TV channel, as it appears everywhere. */
    public const TV_NID = 'tv';
    public const TV_SID = 'tv';
    public const TV_SERVICE_PID = 'p0000001';
    public const TV_MID = 'tv';

    /** The radio channel. */
    public const RADIO_NID = 'radio';
    public const RADIO_SID = 'radio';
    public const RADIO_SERVICE_PID = 'p0000002';
    public const RADIO_MID = 'radio';

    /**
     * The podcast channel, and the DEFAULT one.
     *
     * A podcaster is not running a station. They have a show, and asking them
     * which television or radio channel it is on is asking them to answer a
     * question about a schema. So there is a channel called "Podcasts" whose
     * whole job is to be the answer nobody has to give, and
     * App\Catalogue\DefaultChannel resolves to it.
     */
    public const PODCAST_NID = 'podcasts';
    public const PODCAST_SID = 'podcasts';
    public const PODCAST_SERVICE_PID = 'p0000003';
    public const PODCAST_MID = 'podcasts';

    /**
     * A TV broadcast day runs 06:00 to 06:00, so an undated schedule page
     * asks for the day that STARTED at 06:00 - which, before 06:00, is
     * yesterday. Seeding several days either side of today is what makes
     * /schedules/{pid} work at any hour.
     */
    private const SCHEDULE_DAYS = [-3, -2, -1, 0, 1, 2];

    /**
     * A television day, as [start time, minutes]. It is CONTIGUOUS and sums
     * to 1440, which is what guarantees something is on air now whatever the
     * clock says - a single "on air now" row would expire an hour after the
     * seed ran, and the styleguide's BroadcastObject page has nothing to show
     * without one.
     *
     * The 17:00 slot is 90 minutes ON PURPOSE: it is the 17:00-18:30 window
     * BroadcastObjectController asks for. See the styleguide contract above.
     */
    private const TV_DAY = [
        ['06:00', 90], ['07:30', 90], ['09:00', 120], ['11:00', 120],
        ['13:00', 90], ['14:30', 150], ['17:00', 90], ['18:30', 90],
        ['20:00', 120], ['22:00', 120], ['00:00', 360],
    ];

    /** The same, for radio. Also contiguous, also with a 17:00-18:30 slot. */
    private const RADIO_DAY = [
        ['06:00', 180], ['09:00', 180], ['12:00', 120], ['14:00', 180],
        ['17:00', 90], ['18:30', 90], ['20:00', 120], ['22:00', 120],
        ['00:00', 360],
    ];

    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var array<string, object> pid/nid/mid => entity, for cross-references */
    private $refs = [];

    /** One sequence per generated-pid family. */
    private $seq = ['image' => 0, 'contributor' => 0, 'contribution' => 0, 'broadcast' => 0, 'membership' => 0];

    /** @var CreditRole[] credit_role_id => role; the column is UNIQUE */
    private $creditRoles = [];

    /** @var array<string, DateTimeImmutable> programme pid => first broadcast */
    private $firstBroadcastDates = [];

    /** @var int[] counts, for the command's report */
    private $counts = [];

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    /**
     * @param bool $demo also seed the example content the styleguide and the
     *                   verification scripts need
     * @return int[] what was created, by kind
     */
    public function seed(bool $demo = false): array
    {
        // --- Phase 1: the channels. This is the whole of the default seed.
        $this->buildChannels();
        $this->entityManager->flush();

        if (!$demo) {
            return $this->counts;
        }

        // --- Phase 2: the programmes. Brands before series before episodes,
        //     because each sets the next one's parent.
        $this->buildDemoProgrammes();
        $this->entityManager->flush();

        // --- Phase 3: versions. Their programme items now have ids; see the
        //     flush-ordering note in the class docblock.
        $this->buildVersions();
        $this->entityManager->flush();

        // --- Phase 4: everything that references a programme or a version.
        $this->buildDemoGroups();
        $this->buildSchedules();
        $this->buildDemoExtras();
        $this->entityManager->flush();

        return $this->counts;
    }

    /**
     * Pids whose Version should get a sample file, and which kind, for
     * App\Seed\MediaSeeder. Declared here because it is a property of the
     * catalogue, not of the uploader: a programme's media_type and its master
     * brand's medium have to agree with what is attached, and the styleguide's
     * CTA page depends on one deliberate mismatch between the two.
     *
     * Empty for the default seed, because there are no programmes.
     *
     * @return array<string, string> programme pid => 'audio'|'video'
     */
    public function mediaPlan(): array
    {
        $plan = [];
        foreach ($this->refs as $entity) {
            if ($entity instanceof ProgrammeItem) {
                $mediaType = $entity->getMediaType();
                if ($mediaType === MediaTypeEnum::AUDIO || $mediaType === MediaTypeEnum::VIDEO) {
                    $plan[(string) $entity->getPid()] = $mediaType;
                }
            }
        }

        return $plan;
    }

    // ================================================================
    // The channels: the whole of the default seed
    // ================================================================

    /**
     * Three networks, one service each, one master brand each: TV, Radio and
     * Podcasts.
     *
     * `streamable_in_playspace` is set on both master brands, and has to be:
     * Episode::hasPlayableDestination() - vendor code, pinned - refuses to
     * play an AUDIO episode whose master brand does not have it, and the
     * symptom is a holding image on an episode that is streamable, has a file
     * and appears in every availability listing.
     */
    private function buildChannels(): void
    {
        // `position` is not decoration: NetworkRepository::
        // findPublishedNetworksByType() treats `position IS NULL` as
        // unpublished, so a network without one is absent from /programmes
        // and /schedules.
        $tv = $this->network(self::TV_NID, 'TV', 'TV', NetworkMediumEnum::TV, 1);
        $tv->setDefaultService(
            $this->service(self::TV_SID, self::TV_SERVICE_PID, 'TV', 'TV', 'audio_video', $tv)
        );
        $this->masterBrand(self::TV_MID, 'p2000001', 'TV', self::TV_NID, 1);

        // `network.type` is the free-text grouping /programmes and /schedules
        // put their columns under. It used to be four values - national,
        // regional and local radio as well as television - which is a big
        // broadcaster's distinction and not one this project has any use for.
        // There are two: TV and Radio.
        $radio = $this->network(self::RADIO_NID, 'Radio', 'Radio', NetworkMediumEnum::RADIO, 1);
        $radio->setDefaultService(
            $this->service(self::RADIO_SID, self::RADIO_SERVICE_PID, 'Radio', 'Radio', 'audio', $radio)
        );
        $this->masterBrand(self::RADIO_MID, 'p2000002', 'Radio', self::RADIO_NID, 2);

        // PODCASTS, which is a radio-medium channel because its programmes
        // are audio - `medium` is what decides whether the play button says
        // "listen" or "watch" - but a `type` of its own, so that it gets its
        // own column rather than appearing as a radio station.
        // SINGULAR in the display name, plural in the identifiers. "Podcast"
        // is what somebody publishing one calls the channel their show is on;
        // `nid`/`sid`/`mid` stay `podcasts` because they are internal, they
        // are referenced from App\Admin\Catalogue\DefaultChannel and from
        // the default_channel parameter, and churning them would move the
        // master-brand wiring for no visible gain.
        $podcasts = $this->network(self::PODCAST_NID, 'Podcast', 'Podcast', NetworkMediumEnum::RADIO, 2);
        $podcasts->setDefaultService(
            $this->service(self::PODCAST_SID, self::PODCAST_SERVICE_PID, 'Podcast', 'Podcast', 'audio', $podcasts)
        );
        $this->masterBrand(self::PODCAST_MID, 'p2000003', 'Podcast', self::PODCAST_NID, 3);
    }

    private function network(
        string $nid,
        string $name,
        string $type,
        string $medium,
        int $position
    ): Network {
        $network = new Network($nid, $name);
        $network->setPosition($position);
        $network->setType($type);
        $network->setMedium($medium);
        $network->setUrlKey($nid);
        $network->setIsPublicOutlet(true);
        $this->entityManager->persist($network);
        $this->refs['network_' . $nid] = $network;
        $this->counts['networks'] = ($this->counts['networks'] ?? 0) + 1;

        return $network;
    }

    private function service(
        string $sid,
        string $pid,
        string $name,
        string $type,
        string $mediaType,
        Network $network
    ): Service {
        $service = new Service($sid, $pid, $name, $type, $mediaType);
        $service->setNetwork($network);
        $service->setStartDate(new DateTime('2016-01-01 00:00:00'));
        $service->setUrlKey($sid);
        $this->entityManager->persist($service);
        $this->refs[$pid] = $service;
        $this->counts['services'] = ($this->counts['services'] ?? 0) + 1;

        return $service;
    }

    /**
     * @param int|null $position where it comes on the front of the site, or
     *                           null to leave it off (which is what Admin's
     *                           "show on the front of the site" clears)
     */
    private function masterBrand(string $mid, string $pid, string $name, string $nid, ?int $position = null): MasterBrand
    {
        $masterBrand = new MasterBrand($mid, $pid, $name);
        $masterBrand->setNetwork($this->refs['network_' . $nid]);
        $masterBrand->setStreamableInPlayspace(true);
        $masterBrand->setUrlKey($mid);
        // `position IS NULL` is "not listed on the front of the site", which
        // is the mechanism Admin presents as a checkbox. All three channels
        // are listed by default; hiding one is the administrator's choice.
        $masterBrand->setPosition($position);
        // NO PLACEHOLDER ARTWORK. An image row with no uploaded file renders
        // as the "no picture" placeholder, so seeding one per channel gave a
        // brand-new site three grey boxes on its front page and a dashboard
        // claiming three images nobody can see. A channel with no picture has
        // no picture; the front page leaves the space out, and Admin's
        // channel screen is where one gets added.
        $this->entityManager->persist($masterBrand);
        $this->refs['masterbrand_' . $mid] = $masterBrand;
        $this->counts['master brands'] = ($this->counts['master brands'] ?? 0) + 1;

        return $masterBrand;
    }

    // ================================================================
    // --demo: the example content
    // ================================================================

    /**
     * One TV programme and one radio programme, named for what they are.
     *
     * The shapes are chosen by what the styleguide needs to show a component
     * (see the contract in the class docblock), which is why there is an
     * audio episode on a television channel: the CTA component behaves
     * differently for it, and a styleguide that cannot show that is a
     * styleguide with a gap.
     */
    private function buildDemoProgrammes(): void
    {
        $programme = $this->brand(
            'b006q2x0',
            'A Programme',
            self::TV_MID,
            'An example television programme.',
            'An example television programme, created by `app:seed:catalogue --demo` so that '
                . 'the component styleguide and the editing-surface checks have a page with '
                . 'something on it. Everything about it is named for what it is.'
        );

        $series = $this->series('b0000sr1', 'Series 1', $programme, 1, 'An example series.');
        $this->episode('p3000010', 'Episode 1', $series, self::TV_MID, MediaTypeEnum::VIDEO, 1, 3540, '-3 weeks', 'An example episode.');
        $this->episode('p3000011', 'Episode 2', $series, self::TV_MID, MediaTypeEnum::VIDEO, 2, 3540, '-2 weeks', 'A second example episode.');

        // An AUDIO episode on a TELEVISION master brand. The one deliberate
        // mismatch in the demo: the CTA styleguide exists to show what the
        // play button does with each combination, and this is the awkward one.
        $this->episode('b0bfz5k0', 'Episode 3', $programme, self::TV_MID, MediaTypeEnum::AUDIO, 3, 3540, '-1 week', 'An example audio episode on a television channel.');

        $this->clip('p0170bpd', 'A video clip', $programme, self::TV_MID, MediaTypeEnum::VIDEO, 180, 'An example clip.');

        $radio = $this->brand(
            'b006qpgr',
            'A Radio Programme',
            self::RADIO_MID,
            'An example radio programme.',
            'An example radio programme, created by `app:seed:catalogue --demo`. It is '
                . 'podcastable, so that the downloads page and the RSS feed have something to '
                . 'render.'
        );
        $radio->setIsPodcastable(true);

        $this->episode('p3000020', 'Episode 1', $radio, self::RADIO_MID, MediaTypeEnum::AUDIO, 1, 1800, '-2 weeks', 'An example radio episode.');
        $this->clip('p017w3h4', 'An audio clip', $radio, self::RADIO_MID, MediaTypeEnum::AUDIO, 120, 'An example audio clip.');
    }

    /**
     * A gallery, a collection and a season, all of the TV programme.
     *
     * Built after the versions phase because the collection's members are
     * episodes, which have to exist and be flushed first.
     *
     * THE SEASON IS HERE SO THAT ITS PAGE CAN BE CHECKED. A collection and a
     * season share one template (templates/find_by_pid/group.html.twig) and
     * one editing surface, and
     * local/bin/wysiwyg-structural-identity.sh compares the editing render of
     * each surface against its published render - which it cannot do for a
     * kind of page no row in the catalogue produces. It is one row and two
     * membership rows; see principle 7 about placeholder data staying
     * minimal, which this is the documented exception to (the same reason the
     * gallery and the collection are here).
     */
    private function buildDemoGroups(): void
    {
        $programme = $this->refs['b006q2x0'];

        $gallery = new Gallery('p019kj0y', 'A gallery');
        $gallery->setParent($programme);
        $gallery->setMasterBrand($this->refs['masterbrand_' . self::TV_MID]);
        $gallery->setShortSynopsis('An example picture gallery.');
        $gallery->setImage($this->image('A gallery'));
        $this->entityManager->persist($gallery);
        $this->refs['p019kj0y'] = $gallery;
        $this->counts['galleries'] = ($this->counts['galleries'] ?? 0) + 1;

        // Member images. The styleguide's CTA page hands the first one
        // straight to a presenter that requires an Image, so there has to be
        // at least one. None of them has a file; see the note about
        // ImageController in the class docblock.
        foreach (['Picture 1', 'Picture 2', 'Picture 3'] as $i => $caption) {
            $membership = new Membership($this->pid('pm', 'membership'), $gallery, $this->image($caption));
            $membership->setPosition($i + 1);
            $this->entityManager->persist($membership);
        }

        $collection = new Collection('p03f6313', 'A collection');
        $collection->setParent($programme);
        $collection->setMasterBrand($this->refs['masterbrand_' . self::TV_MID]);
        $collection->setShortSynopsis('An example collection.');
        $collection->setLongSynopsis('An example collection. What is in a collection is '
            . 'membership rather than parentage, so an episode can be in one without moving.');
        $collection->setImage($this->image('A collection'));
        $collection->setIsPodcastable(false);
        $this->entityManager->persist($collection);
        $this->refs['p03f6313'] = $collection;
        $this->counts['collections'] = ($this->counts['collections'] ?? 0) + 1;

        foreach (['p3000010', 'p3000011'] as $i => $pid) {
            $membership = new Membership($this->pid('pm', 'membership'), $collection, $this->refs[$pid]);
            $membership->setPosition($i + 1);
            $this->entityManager->persist($membership);
        }

        // A SEASON. Same shape as the collection - parent, master brand,
        // picture, two members - because that shape is known to work and a
        // second shape in the demo seed would be a second thing to prove.
        //
        // Its members are the SERIES of this programme and an episode of the
        // OTHER one, because spanning programmes is what a season is for and
        // membership is what makes that possible: neither member moves, and
        // neither stops being where it was.
        $season = new Season('p02wzb51', 'A season');
        $season->setParent($programme);
        $season->setMasterBrand($this->refs['masterbrand_' . self::TV_MID]);
        $season->setShortSynopsis('An example season.');
        $season->setLongSynopsis('An example season. A season gathers things from more than one '
            . 'programme, which it can because what is in it is membership rather than parentage.');
        $season->setImage($this->image('A season'));
        $this->entityManager->persist($season);
        $this->refs['p02wzb51'] = $season;
        $this->counts['seasons'] = ($this->counts['seasons'] ?? 0) + 1;

        foreach (['b0000sr1', 'p3000020'] as $i => $pid) {
            $membership = new Membership($this->pid('pm', 'membership'), $season, $this->refs[$pid]);
            $membership->setPosition($i + 1);
            $this->entityManager->persist($membership);
        }
    }

    /**
     * One featured item, a few credits, and the radio brand's podcast row.
     *
     * The styleguide's PromotionController takes [0] of the ACTIVE promotions
     * whose context is b006q2x0, and CreditsController aggregates
     * contributions up from that brand's episodes, so both of those have to
     * exist for those two pages to show their component.
     */
    private function buildDemoExtras(): void
    {
        $programme = $this->refs['b006q2x0'];

        // THE PODCAST ROW. `is_podcastable` on the brand and a `podcast` row
        // are two different things: the flag turns the downloads page and the
        // feed on, and the row holds what the page says about the feed. The
        // demo set the flag and not the row, which is a state
        // App\Admin\Catalogue\PodcastQuickAdd never produces - and the page
        // then rendered "Updated:" with the untranslated msgid `updated_`
        // after it, because the frequency was null. The values are the
        // quick-add's own defaults.
        $this->entityManager->persist(new Podcast(
            $this->refs['b006qpgr'],
            'occasionally',
            -1,
            false,
            false
        ));

        $promotion = new Promotion('p8000001', $this->refs['b0000sr1'], new DateTime('-1 month'), new DateTime('+1 year'), 100);
        $promotion->setContext($programme);
        $promotion->setTitle('A featured item');
        $promotion->setShortSynopsis('An example featured item, pointing at the example series.');
        $promotion->setIsActive(true);
        $promotion->setCascadesToDescendants(false);
        $promotion->setUri('/programmes/b0000sr1');
        $this->entityManager->persist($promotion);
        $this->counts['featured items'] = ($this->counts['featured items'] ?? 0) + 1;

        // Credits. The names are placeholders for a role, not people.
        $this->credits('p3000010', [
            ['A Presenter', 'presenter', null],
            ['A Producer', 'producer', null],
            ['A Director', 'director', null],
        ]);
        $this->credits('b006q2x0', [
            ['An Executive Producer', 'executive-producer', null],
        ]);
    }

    // ================================================================
    // Programme helpers
    // ================================================================

    private function brand(
        string $pid,
        string $title,
        string $masterBrandMid,
        string $shortSynopsis,
        string $longSynopsis
    ): Brand {
        $brand = new Brand($pid, $title);
        $brand->setMasterBrand($this->refs['masterbrand_' . $masterBrandMid]);
        $brand->setIsPodcastable(false);
        $brand->setShortSynopsis($shortSynopsis);
        $brand->setLongSynopsis($longSynopsis);
        $brand->setImage($this->image($title));
        $this->entityManager->persist($brand);
        $this->refs[$pid] = $brand;
        $this->counts['brands'] = ($this->counts['brands'] ?? 0) + 1;

        return $brand;
    }

    private function series(
        string $pid,
        string $title,
        ProgrammeContainer $parent,
        int $position,
        string $shortSynopsis
    ): Series {
        $series = new Series($pid, $title);
        $series->setParent($parent);
        $series->setMasterBrand($parent->getMasterBrand());
        $series->setShortSynopsis($shortSynopsis);
        $series->setImage($this->image($title));
        $series->setPosition($position);
        $this->entityManager->persist($series);
        $this->refs[$pid] = $series;
        $this->counts['series'] = ($this->counts['series'] ?? 0) + 1;

        return $series;
    }

    /**
     * @param ProgrammeContainer|null $parent
     */
    private function episode(
        string $pid,
        string $title,
        $parent,
        string $masterBrandMid,
        string $mediaType,
        ?int $position,
        int $duration,
        string $firstBroadcast,
        string $shortSynopsis
    ): Episode {
        $episode = new Episode($pid, $title);
        if ($parent !== null) {
            $episode->setParent($parent);
        }
        $episode->setMasterBrand($this->refs['masterbrand_' . $masterBrandMid]);
        $episode->setShortSynopsis($shortSynopsis);
        $episode->setImage($this->image($title));
        // Overwritten by App\Media\MediaUploader for anything that gets a
        // file; it is set here so that a programme with no file still says
        // which kind of thing it is.
        $episode->setMediaType($mediaType);
        $episode->setDuration($duration);
        $episode->setPosition($position);
        $this->entityManager->persist($episode);
        $this->refs[$pid] = $episode;
        // Kept for App\Seed\MediaSeeder to use as the availability start, so
        // that "available since" reads like an archive rather than like the
        // moment the seed was run. `first_broadcast_date` on the CONTAINERS is
        // derived and is left to the Denormaliser.
        $this->firstBroadcastDates[$pid] = new DateTimeImmutable($firstBroadcast);
        $this->counts['episodes'] = ($this->counts['episodes'] ?? 0) + 1;

        return $episode;
    }

    private function clip(
        string $pid,
        string $title,
        CoreEntity $parent,
        string $masterBrandMid,
        string $mediaType,
        int $duration,
        string $shortSynopsis
    ): Clip {
        $clip = new Clip($pid, $title);
        $clip->setParent($parent);
        $clip->setMasterBrand($this->refs['masterbrand_' . $masterBrandMid]);
        $clip->setShortSynopsis($shortSynopsis);
        $clip->setImage($this->image($title));
        $clip->setMediaType($mediaType);
        $clip->setDuration($duration);
        $this->entityManager->persist($clip);
        $this->refs[$pid] = $clip;
        $this->counts['clips'] = ($this->counts['clips'] ?? 0) + 1;

        return $clip;
    }

    /**
     * One Version per programme item, named `p4` + the last six characters of
     * the item's pid - which is the convention local/README.md documents, so
     * that `bin/console app:media:add --for-version=p4000010` can be typed
     * from an episode pid without looking anything up.
     */
    private function buildVersions(): void
    {
        foreach ($this->refs as $entity) {
            if (!$entity instanceof ProgrammeItem) {
                continue;
            }
            $version = new Version('p4' . substr((string) $entity->getPid(), -6), $entity);
            $version->setDuration($entity->getDuration());
            $this->entityManager->persist($version);
            $this->refs['version_' . $entity->getPid()] = $version;
            // Which version is the authoritative one is editorial, and the
            // Denormaliser does not touch it. `streamable_version_id` is NOT
            // set: that is the uploader's, and means "there is a file".
            $entity->setCanonicalVersion($version);
            $this->counts['versions'] = ($this->counts['versions'] ?? 0) + 1;
        }
    }

    // ================================================================
    // Schedules
    // ================================================================

    /**
     * A contiguous 06:00-06:00 day on both services, repeated across six days
     * around today. See the TV_DAY / RADIO_DAY notes: this is what makes an
     * undated schedule page, an "on air now" lookup and the styleguide's
     * BroadcastObject page all work at any hour.
     *
     * With three TV episodes and one radio episode to put in eleven and nine
     * slots, the same programme appears several times a day. That is what a
     * repeat is, and a schedule grid with holes in it would not exercise the
     * page.
     */
    private function buildSchedules(): void
    {
        $sources = [
            self::TV_SERVICE_PID => ['p3000010', 'p3000011', 'b0bfz5k0'],
            self::RADIO_SERVICE_PID => ['p3000020'],
        ];

        foreach ($sources as $servicePid => $programmePids) {
            /** @var Service $service */
            $service = $this->refs[$servicePid];
            $day = $service->getNetwork()->getMedium() === NetworkMediumEnum::TV
                ? self::TV_DAY
                : self::RADIO_DAY;

            foreach (self::SCHEDULE_DAYS as $offset) {
                $date = (new DateTimeImmutable('today'))->modify($offset . ' days');
                foreach ($day as $slot => [$time, $minutes]) {
                    // A broadcast DAY runs 06:00 to 06:00, so the overnight
                    // slot belongs to this day but falls on the NEXT calendar
                    // date. Getting this wrong leaves a six-hour hole every
                    // night, which is exactly when an "on air now" lookup
                    // finds nothing.
                    $onDate = $time < '06:00' ? $date->modify('+1 day') : $date;
                    $start = new DateTime($onDate->format('Y-m-d') . ' ' . $time);
                    $end = (clone $start)->modify('+' . $minutes . ' minutes');
                    $this->broadcast($programmePids[$slot % count($programmePids)], $service, $start, $end);
                }
            }
        }
    }

    private function broadcast(string $programmePid, Service $service, DateTime $start, DateTime $end): Broadcast
    {
        /** @var ProgrammeItem $programmeItem */
        $programmeItem = $this->refs[$programmePid];
        $broadcast = new Broadcast(
            $this->pid('p5', 'broadcast'),
            $this->refs['version_' . $programmePid],
            $start,
            $end
        );
        $broadcast->setService($service);
        $broadcast->setProgrammeItem($programmeItem);
        $broadcast->setIsRepeat(false);
        $broadcast->setIsBlanked(false);
        $this->entityManager->persist($broadcast);
        $this->counts['broadcasts'] = ($this->counts['broadcasts'] ?? 0) + 1;

        return $broadcast;
    }

    // ================================================================
    // Credits
    // ================================================================

    /**
     * @param array[] $people each [name, credit role id, character or null]
     */
    private function credits(string $pid, array $people): void
    {
        $subject = $this->refs[$pid];
        $position = 0;
        foreach ($people as [$name, $roleId, $character]) {
            // Contributors are shared across programmes by name, which is
            // what makes /programmes/{pid} list the same person on two
            // episodes rather than two people with the same name.
            $contributorKey = 'contributor_' . $roleId . '_' . $name;
            if (!isset($this->refs[$contributorKey])) {
                $contributor = new Contributor($this->pid('p7', 'contributor'), 'person');
                $contributor->setName($name);
                $this->entityManager->persist($contributor);
                $this->refs[$contributorKey] = $contributor;
                $this->counts['contributors'] = ($this->counts['contributors'] ?? 0) + 1;
            }

            // credit_role_id is UNIQUE, so each role exists once and is shared.
            if (!isset($this->creditRoles[$roleId])) {
                $role = new CreditRole($roleId);
                $role->setName(ucwords(str_replace('-', ' ', $roleId)));
                $this->entityManager->persist($role);
                $this->creditRoles[$roleId] = $role;
            }

            $contribution = new Contribution(
                $this->pid('p6', 'contribution'),
                $this->refs[$contributorKey],
                $this->creditRoles[$roleId],
                $subject
            );
            $contribution->setPosition(++$position);
            if ($character !== null) {
                $contribution->setCharacterName($character);
            }
            $this->entityManager->persist($contribution);
            $this->counts['contributions'] = ($this->counts['contributions'] ?? 0) + 1;
        }
    }

    // ================================================================
    // Small helpers
    // ================================================================

    /**
     * A deterministic generated pid: a family prefix plus a sequence number.
     *
     * Deliberately NOT App\Admin\Pid\PidGenerator::generate(), which is
     * random: a seed that produces the same pids every time is one you can
     * write a URL down from. Both obey the same rule - digits and consonants
     * only, eight characters - and this is checked at the bottom of this
     * method rather than trusted, because a vowel here would 404 every page
     * about the row.
     */
    private function pid(string $prefix, string $kind): string
    {
        $pid = $prefix . sprintf('%06d', ++$this->seq[$kind]);
        if (!preg_match('/^[0-9b-df-hj-np-tv-z]{8,15}$/', $pid)) {
            throw new \LogicException(sprintf('Generated pid "%s" is not a valid pid.', $pid));
        }

        return $pid;
    }

    private function image(string $title): Image
    {
        $image = new Image($this->pid('p9', 'image'), $title);
        $image->setShortSynopsis($title);
        $this->entityManager->persist($image);
        $this->counts['images'] = ($this->counts['images'] ?? 0) + 1;

        return $image;
    }

    /**
     * When each episode was first broadcast, for App\Seed\MediaSeeder.
     *
     * @return array<string, DateTimeImmutable> programme pid => date
     */
    public function firstBroadcastDates(): array
    {
        return $this->firstBroadcastDates;
    }
}
