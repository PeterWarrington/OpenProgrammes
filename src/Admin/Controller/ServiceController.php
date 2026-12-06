<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Form\Field;
use App\Admin\Form\Form;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\MasterBrand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Network;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Service;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use BBC\ProgrammesPagesService\Domain\Enumeration\NetworkMediumEnum;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Networks, services and master brands - the broadcaster's own structure.
 *
 * One screen, because they are one subject and because nothing else in the
 * catalogue works until all three exist:
 *
 *   NETWORK       what a viewer calls a channel or a station. Owns the url
 *                 key in /schedules/network/<key>, the schedule listing and
 *                 the logo. A network with no default service has no schedule
 *                 to redirect to.
 *   SERVICE       the actual stream a broadcast goes out on. A network can
 *                 have several (regional variants, an HD simulcast), which is
 *                 the entire reason `collapsed_broadcast` exists: the same
 *                 programme on six services at one time is one row in a
 *                 schedule.
 *   MASTER BRAND  what a programme is attributed to. Supplies its network,
 *                 and therefore its branding, when the programme does not say.
 *
 * `sid` (a service id), `nid` (a network id) and `mid` (a master brand id) are
 * human-readable keys, NOT pids - no vowel rule, and they appear in
 * configuration and in URLs. They are typed, and checked for uniqueness here,
 * because they are meaningful: "radio-four-fm" is the point of them. Each
 * also carries a pid, and that is generated.
 */
class ServiceController extends AdminController
{
    /**
     * WHICH SERVICES THIS SITE USES.
     *
     * ===================== WHY IT IS A SETUP TASK ========================
     *
     * The seed ships three channels - TV, Radio and Podcast - because a
     * programme cannot exist without one and because we cannot know which of
     * them an installation is for. Somebody publishing only a podcast should
     * not have to discover that turning the other two off means finding a
     * master brand and clearing its sort position.
     *
     * So this is one screen with one question on it, listed as a task on the
     * admin home. It stays reachable afterwards: it is a setting, not a
     * wizard step that vanishes once answered.
     *
     * ===================== WHAT IT WRITES ================================
     *
     * `master_brand.position` - NULL for off, a number for on - which is the
     * same mechanism the front page already filters on
     * (App\Admin\Catalogue\CatalogueQueries::homepageMasterBrands()) and the
     * same one the master-brand form offers as "Show on the front of the
     * site". There is no second flag: two ways to hide a channel is two ways
     * for them to disagree.
     *
     * ALL THREE ARE ON until somebody says otherwise, so an untouched
     * installation looks complete rather than empty.
     */
    public function site(Request $request): Response
    {
        $connection = $this->em()->getConnection();
        $rows = $connection->fetchAll(
            'SELECT m.id, m.name, m.position,'
            . ' (SELECT COUNT(*) FROM core_entity c WHERE c.master_brand_id = m.id) AS programme_count'
            . ' FROM master_brand m ORDER BY m.position IS NULL, m.position, m.name'
        );

        $fields = [];
        foreach ($rows as $index => $row) {
            $fields[] = Field::checkbox('use_' . $row['id'], (string) $row['name'])
                ->withValue($row['position'] !== null)
                ->help($row['programme_count'] > 0
                    ? sprintf(
                        '%d programme%s on it. Turning it off only takes it off the front of the '
                        . 'site; nothing is deleted and its programmes stay published.',
                        (int) $row['programme_count'],
                        $row['programme_count'] == 1 ? '' : 's'
                    )
                    : 'Nothing on it yet.');
        }

        $form = $this->form('site_services', $fields);

        if ($form->handle($request)) {
            $position = 0;
            $on = 0;
            foreach ($rows as $row) {
                /** @var MasterBrand|null $masterBrand */
                $masterBrand = $this->em()->find(MasterBrand::class, (int) $row['id']);
                if ($masterBrand === null) {
                    continue;
                }
                if ($form->getBool('use_' . $row['id'])) {
                    $masterBrand->setPosition($position++);
                    $on++;
                } else {
                    $masterBrand->setPosition(null);
                }
            }

            $this->save([]);
            $this->notice($on === 0
                ? 'Nothing is listed on the front of the site now. Turn at least one back on, '
                    . 'or visitors will land on an empty page.'
                : sprintf('Saved. %d listed on the front of the site.', $on));

            return $this->redirectToRoute('admin_site_services');
        }

        return $this->renderAdmin('admin/service/site.html.twig', [
            'admin_section' => 'services',
            'admin_title' => 'Which services this site uses',
            'form' => $form,
        ]);
    }

    public function index(): Response
    {
        $connection = $this->em()->getConnection();

        return $this->renderAdmin('admin/service/index.html.twig', [
            'admin_section' => 'services',
            'admin_title' => 'Services',
            'networks' => $connection->fetchAll(
                'SELECT n.*, d.name AS default_service_name, d.sid AS default_service_sid,'
                . ' (SELECT COUNT(*) FROM service s WHERE s.network_id = n.id) AS service_count'
                . ' FROM network n LEFT JOIN service d ON d.id = n.default_service_id'
                . ' ORDER BY n.position, n.name'
            ),
            'services' => $connection->fetchAll(
                'SELECT s.*, n.name AS network_name,'
                . ' (SELECT COUNT(*) FROM broadcast b WHERE b.service_id = s.id) AS broadcast_count'
                . ' FROM service s LEFT JOIN network n ON n.id = s.network_id'
                . ' ORDER BY n.name, s.name'
            ),
            'masterBrands' => $connection->fetchAll(
                'SELECT m.*, n.name AS network_name,'
                . ' (SELECT COUNT(*) FROM core_entity c WHERE c.master_brand_id = m.id) AS programme_count'
                . ' FROM master_brand m LEFT JOIN network n ON n.id = m.network_id'
                . ' ORDER BY m.position, m.name'
            ),
        ]);
    }

    // -- Networks ------------------------------------------------------------

    public function newNetwork(Request $request): Response
    {
        $form = $this->networkForm(null);

        if ($form->handle($request) && $this->keyIsFree($form, 'network', 'nid', null)) {
            $network = new Network($form->getString('nid'), $form->getString('name'));
            $this->applyNetwork($network, $form);
            $this->em()->persist($network);
            $this->em()->flush();

            $this->notice(sprintf('Created network "%s".', $network->getName()));

            return $this->redirectToRoute('admin_network_edit', ['id' => $network->getId()]);
        }

        return $this->renderOne($form, 'New network', 'network', $this->generateUrl('admin_network_new'));
    }

    public function editNetwork(Request $request, int $id): Response
    {
        /** @var Network|null $network */
        $network = $this->em()->find(Network::class, $id);
        $row = $this->row('network', $id);
        if ($network === null || $row === null) {
            $this->problem('That network no longer exists.');

            return $this->redirectToRoute('admin_services');
        }

        $form = $this->networkForm($row);

        if ($form->handle($request) && $this->keyIsFree($form, 'network', 'nid', $id)) {
            $network->setNid($form->getString('nid'));
            $network->setName($form->getString('name'));
            $this->applyNetwork($network, $form);
            $this->em()->flush();

            $this->notice(sprintf('Saved network "%s".', $network->getName()));

            return $this->redirectToRoute('admin_network_edit', ['id' => $id]);
        }

        return $this->renderOne(
            $form,
            (string) $row['name'],
            'network',
            $this->generateUrl('admin_network_edit', ['id' => $id])
        );
    }

    // -- Services ------------------------------------------------------------

    public function newService(Request $request): Response
    {
        $form = $this->serviceForm(null);

        if ($form->handle($request) && $this->keyIsFree($form, 'service', 'sid', null)) {
            $service = new Service(
                $form->getString('sid'),
                $this->pids()->generate('service'),
                $form->getString('name'),
                $form->getString('type'),
                $form->getString('media_type')
            );
            $this->applyService($service, $form);
            $this->em()->persist($service);
            $this->em()->flush();

            $this->notice(sprintf('Created service "%s".', $service->getName()));

            return $this->redirectToRoute('admin_service_edit', ['id' => $service->getId()]);
        }

        return $this->renderOne($form, 'New service', 'service', $this->generateUrl('admin_service_new'));
    }

    public function editService(Request $request, int $id): Response
    {
        /** @var Service|null $service */
        $service = $this->em()->find(Service::class, $id);
        $row = $this->row('service', $id);
        if ($service === null || $row === null) {
            $this->problem('That service no longer exists.');

            return $this->redirectToRoute('admin_services');
        }

        $form = $this->serviceForm($row);

        if ($form->handle($request) && $this->keyIsFree($form, 'service', 'sid', $id)) {
            $service->setSid($form->getString('sid'));
            $service->setName($form->getString('name'));
            $service->setType($form->getString('type'));
            $service->setMediaType($form->getString('media_type'));
            $this->applyService($service, $form);
            $this->em()->flush();

            $this->notice(sprintf('Saved service "%s".', $service->getName()));

            return $this->redirectToRoute('admin_service_edit', ['id' => $id]);
        }

        return $this->renderOne(
            $form,
            (string) $row['name'],
            'service',
            $this->generateUrl('admin_service_edit', ['id' => $id])
        );
    }

    // -- Master brands -------------------------------------------------------

    public function newMasterBrand(Request $request): Response
    {
        $form = $this->masterBrandForm(null);

        if ($form->handle($request) && $this->keyIsFree($form, 'master_brand', 'mid', null)) {
            $masterBrand = new MasterBrand(
                $form->getString('mid'),
                $this->pids()->generate('master_brand'),
                $form->getString('name')
            );
            $this->applyMasterBrand($masterBrand, $form);
            $this->em()->persist($masterBrand);
            $this->em()->flush();

            $this->notice(sprintf('Created master brand "%s".', $masterBrand->getName()));

            return $this->redirectToRoute('admin_master_brand_edit', ['id' => $masterBrand->getId()]);
        }

        return $this->renderOne(
            $form,
            'New master brand',
            'master brand',
            $this->generateUrl('admin_master_brand_new')
        );
    }

    public function editMasterBrand(Request $request, int $id): Response
    {
        /** @var MasterBrand|null $masterBrand */
        $masterBrand = $this->em()->find(MasterBrand::class, $id);
        $row = $this->row('master_brand', $id);
        if ($masterBrand === null || $row === null) {
            $this->problem('That master brand no longer exists.');

            return $this->redirectToRoute('admin_services');
        }

        $form = $this->masterBrandForm($row);

        if ($form->handle($request) && $this->keyIsFree($form, 'master_brand', 'mid', $id)) {
            $masterBrand->setMid($form->getString('mid'));
            $masterBrand->setName($form->getString('name'));
            $this->applyMasterBrand($masterBrand, $form);
            $this->em()->flush();

            $this->notice(sprintf('Saved master brand "%s".', $masterBrand->getName()));

            return $this->redirectToRoute('admin_master_brand_edit', ['id' => $id]);
        }

        return $this->renderOne(
            $form,
            (string) $row['name'],
            'master brand',
            $this->generateUrl('admin_master_brand_edit', ['id' => $id])
        );
    }

    // =======================================================================

    /** @param array<string, mixed>|null $row */
    private function networkForm(?array $row): Form
    {
        return $this->form('network', [
            Field::text('nid', 'Network id')
                ->required()
                ->maxLength(255)
                ->withValue($row['nid'] ?? '')
                ->narrow()
                ->section('Network')
                ->help('A stable key you choose, e.g. "radio_four". Lower-case letters, digits '
                    . 'and underscores only - a hyphen is refused, because the read queries '
                    . 'cannot map it. Not a pid: it is meant to be readable, and it is '
                    . 'referenced from configuration.'),
            Field::text('name', 'Name')
                ->required()
                ->maxLength(255)
                ->withValue($row['name'] ?? '')
                ->narrow(),
            Field::text('url_key', 'URL key')
                ->maxLength(255)
                ->withValue($row['url_key'] ?? '')
                ->narrow()
                ->help('Appears in /schedules/network/<key>. Letters and digits only.'),
            Field::select('medium', 'Medium', [
                NetworkMediumEnum::TV => 'Television',
                NetworkMediumEnum::RADIO => 'Radio',
            ])
                ->withValue((string) ($row['medium'] ?? ''))
                ->narrow()
                ->help('Decides which schedule layout and which player the pages use.'),
            Field::text('type', 'Type')
                ->maxLength(255)
                ->withValue($row['type'] ?? '')
                ->narrow()
                ->help('A free-text grouping shown on /schedules, e.g. "National Radio".'),
            Field::number('position', 'Position')
                ->withValue($row['position'] ?? null)
                ->range(0)
                ->narrow()
                ->help('Orders the networks on the schedules index.'),
            Field::select('default_service', 'Default service', $this->catalogue()->serviceChoices())
                ->searchable('service')
                ->withValue((string) ($row['default_service_id'] ?? ''))
                ->section('Schedule')
                ->help('/schedules/network/<key> redirects to this service\'s schedule. Without '
                    . 'one, that URL has nowhere to go.'),
            Field::select('image', 'Image', $this->catalogue()->imageChoices())
                ->searchable('picture')
                ->withValue((string) ($row['image_id'] ?? '')),
            Field::checkbox('is_public_outlet', 'Public outlet')
                ->withValue((bool) ($row['is_public_outlet'] ?? true))
                ->section('Flags')
                ->help('Off keeps this network out of the public network lists.'),
            Field::checkbox('is_childrens', 'Children\'s')
                ->withValue((bool) ($row['is_childrens'] ?? false)),
            Field::checkbox('is_international', 'International')
                ->withValue((bool) ($row['is_international'] ?? false)),
            Field::checkbox('is_world_service_international', 'World service, international')
                ->withValue((bool) ($row['is_world_service_international'] ?? false)),
            Field::checkbox('is_allowed_adverts', 'Allowed adverts')
                ->withValue((bool) ($row['is_allowed_adverts'] ?? false)),
        ]);
    }

    private function applyNetwork(Network $network, Form $form): void
    {
        $urlKey = $form->getString('url_key');
        $network->setUrlKey($urlKey === '' ? null : $urlKey);
        $network->setMedium($form->getString('medium') ?: NetworkMediumEnum::UNKNOWN);
        $type = $form->getString('type');
        $network->setType($type === '' ? null : $type);
        $network->setPosition($form->getInt('position'));

        $default = $form->getInt('default_service');
        $network->setDefaultService($default ? $this->em()->find(Service::class, $default) : null);

        $image = $form->getInt('image');
        $network->setImage($image ? $this->em()->find(Image::class, $image) : null);

        $network->setIsPublicOutlet($form->getBool('is_public_outlet'));
        $network->setIsChildrens($form->getBool('is_childrens'));
        $network->setIsInternational($form->getBool('is_international'));
        $network->setIsWorldServiceInternational($form->getBool('is_world_service_international'));
        $network->setIsAllowedAdverts($form->getBool('is_allowed_adverts'));
    }

    /** @param array<string, mixed>|null $row */
    private function serviceForm(?array $row): Form
    {
        return $this->form('service', [
            Field::text('sid', 'Service id')
                ->required()
                ->maxLength(255)
                ->withValue($row['sid'] ?? '')
                ->narrow()
                ->section('Service')
                ->help('A stable key you choose, e.g. "radio_four_fm". Lower-case letters, '
                    . 'digits and underscores only - a hyphen is refused. This is what a '
                    . 'schedule URL is built from, so it is readable rather than a pid.'),
            Field::text('name', 'Name')
                ->required()
                ->maxLength(255)
                ->withValue($row['name'] ?? '')
                ->narrow(),
            Field::text('short_name', 'Short name')
                ->maxLength(255)
                ->withValue($row['short_name'] ?? '')
                ->narrow()
                ->help('For tight spaces in a schedule grid. Blank uses the name.'),
            Field::text('url_key', 'URL key')
                ->maxLength(255)
                ->withValue($row['url_key'] ?? '')
                ->narrow(),
            Field::select('media_type', 'Media type', [
                MediaTypeEnum::AUDIO => 'Audio',
                MediaTypeEnum::VIDEO => 'Audio and video',
            ])
                ->required()
                ->withValue((string) ($row['media_type'] ?? MediaTypeEnum::AUDIO))
                ->narrow()
                ->help('What goes out on it.'),
            Field::text('type', 'Type')
                ->required()
                ->maxLength(255)
                ->withValue($row['type'] ?? '')
                ->narrow()
                ->help('Free text, e.g. "National Radio". Groups services on the schedules index.'),
            Field::select('network', 'Network', $this->catalogue()->networkChoices())
                ->withValue((string) ($row['network_id'] ?? ''))
                ->section('Belongs to')
                ->help('A service with no network does not appear on any schedule index.'),
            Field::select('master_brand', 'Master brand', $this->catalogue()->masterBrandChoices())
                ->withValue((string) ($row['master_brand_id'] ?? '')),
            Field::text('live_stream_url', 'Live stream URL')
                ->maxLength(255)
                ->withValue($row['live_stream_url'] ?? '')
                ->section('Streaming')
                ->help('Where "watch live" and "listen live" point, and it can be ANYWHERE - a '
                    . 'YouTube or Twitch stream, an audio manifest, a page on another site. A '
                    . 'service with one shows a live link on a programme that is on air now; '
                    . 'blank, there is no live link at all.'),
            Field::checkbox('is_sustaining_service', 'Sustaining service')
                ->withValue((bool) ($row['is_sustaining_service'] ?? false))
                ->help('A service that carries another\'s output when it has none of its own.'),
            Field::datetime('start_date', 'Started')
                ->withValue($this->dateInput($row['start_date'] ?? null))
                ->narrow()
                ->section('Lifetime')
                ->help('Schedules before this date are not offered.'),
            Field::datetime('end_date', 'Ended')
                ->withValue($this->dateInput($row['end_date'] ?? null))
                ->narrow()
                ->help('Blank for a service still on air.'),
        ]);
    }

    private function applyService(Service $service, Form $form): void
    {
        $shortName = $form->getString('short_name');
        $service->setShortName($shortName === '' ? $form->getString('name') : $shortName);
        $urlKey = $form->getString('url_key');
        $service->setUrlKey($urlKey === '' ? $form->getString('sid') : $urlKey);

        $network = $form->getInt('network');
        $service->setNetwork($network ? $this->em()->find(Network::class, $network) : null);

        $masterBrand = $form->getInt('master_brand');
        $service->setMasterBrand($masterBrand ? $this->em()->find(MasterBrand::class, $masterBrand) : null);

        $live = $form->getString('live_stream_url');
        $service->setLiveStreamUrl($live === '' ? null : $live);
        $service->setIsSustainingService($form->getBool('is_sustaining_service'));
        $service->setStartDate($form->getDate('start_date'));
        $service->setEndDate($form->getDate('end_date'));
    }

    /** @param array<string, mixed>|null $row */
    private function masterBrandForm(?array $row): Form
    {
        return $this->form('master_brand', [
            Field::text('mid', 'Master brand id')
                ->required()
                ->maxLength(255)
                ->withValue($row['mid'] ?? '')
                ->narrow()
                ->section('Master brand')
                ->help('A stable key you choose, e.g. "radio_four". Lower-case letters, digits '
                    . 'and underscores only - a hyphen is refused. Programmes are attributed '
                    . 'to it.'),
            Field::text('name', 'Name')
                ->required()
                ->maxLength(255)
                ->withValue($row['name'] ?? '')
                ->narrow(),
            Field::text('url_key', 'URL key')
                ->maxLength(255)
                ->withValue($row['url_key'] ?? '')
                ->narrow(),
            // SHOWN ON THE FRONT OF THE SITE, which is `position IS NOT NULL`
            // presented as a question somebody can answer. /programmes is a
            // list of master brands, and a channel with no position is not on
            // it - that is the mechanism, and nobody should have to learn
            // that hiding a channel means clearing a sort column. An
            // installation that only publishes a podcast turns TV and Radio
            // off here and the front page lists one thing.
            Field::checkbox('listed', 'Show on the front of the site')
                ->withValue($row === null ? true : $row['position'] !== null)
                ->help('/programmes is a list of channels. Untick this to keep this one off it; '
                    . 'everything about it still works and its programmes are still published.'),
            Field::number('position', 'Where in the list')
                ->withValue($row['position'] ?? null)
                ->range(0)
                ->narrow()
                ->help('Lowest first. Ignored when the box above is unticked.'),
            Field::select('network', 'Network', $this->catalogue()->networkChoices())
                ->withValue((string) ($row['network_id'] ?? ''))
                ->section('Belongs to')
                ->help('Where a programme attributed to this gets its branding and its '
                    . 'schedule link from.'),

            Field::select('image', 'Image', $this->catalogue()->imageChoices())
                ->searchable('picture')
                ->withValue((string) ($row['image_id'] ?? ''))
                ->help('The fallback image for every programme attributed to this.'),
            Field::text('colour', 'Colour')
                ->maxLength(32)
                ->withValue($row['colour'] ?? '')
                ->narrow()
                ->help('Kept because the read side exposes it. This site\'s theme comes from one '
                    . 'palette and does not use it, so leaving it blank changes nothing.'),
            // Defaults to TICKED for a new master brand, which is not where
            // the vendor entity's default is - and deliberately so. The vendor
            // domain Episode refuses to play an AUDIO episode whose master
            // brand does not have this set (Episode::hasPlayableDestination),
            // whatever else is true about it: the episode is marked
            // streamable, has a file, appears in the availability listings and
            // renders a holding image instead of a player, with nothing on the
            // page explaining why. "Playspace" was an external audio player
            // that no longer exists and the file is one this site serves, so
            // the gate is vestigial - but it is still the gate, and it is in
            // the pinned vendor package. Off has to be a deliberate choice,
            // not the default nobody knew about.
            Field::checkbox('streamable_in_playspace', 'Audio can be played on the site')
                ->withValue($row === null ? true : (bool) $row['streamable_in_playspace'])
                ->help('Leave this ticked. An AUDIO episode attributed to a master brand without '
                    . 'it shows a holding image instead of a player, however available it is - '
                    . 'the check is in the programmes library and cannot be changed here. '
                    . '(Video is unaffected.)'),
            Field::datetime('start_date', 'Started')
                ->withValue($this->dateInput($row['start_date'] ?? null))
                ->narrow()
                ->section('Lifetime'),
            Field::datetime('end_date', 'Ended')
                ->withValue($this->dateInput($row['end_date'] ?? null))
                ->narrow(),
        ]);
    }

    private function applyMasterBrand(MasterBrand $masterBrand, Form $form): void
    {
        $urlKey = $form->getString('url_key');
        $masterBrand->setUrlKey($urlKey === '' ? null : $urlKey);

        // "Show on the front of the site" IS the position column. Unticked
        // means NULL, which is what /programmes filters on; ticked with no
        // number means 0, so a channel somebody just switched on appears
        // rather than silently not appearing. See the field's comment.
        if ($form->getBool('listed')) {
            $masterBrand->setPosition($form->getInt('position') ?? 0);
        } else {
            $masterBrand->setPosition(null);
        }

        $network = $form->getInt('network');
        $masterBrand->setNetwork($network ? $this->em()->find(Network::class, $network) : null);

        $image = $form->getInt('image');
        $masterBrand->setImage($image ? $this->em()->find(Image::class, $image) : null);

        $colour = $form->getString('colour');
        $masterBrand->setColour($colour === '' ? null : $colour);
        $masterBrand->setStreamableInPlayspace($form->getBool('streamable_in_playspace'));
        $masterBrand->setStartDate($form->getDate('start_date'));
        $masterBrand->setEndDate($form->getDate('end_date'));
    }

    /**
     * These keys are unique in the database, so a duplicate would be a 500
     * from the driver. Check first and report it on the field.
     */
    /**
     * The pattern `nid`, `sid` and `mid` have to match.
     *
     * It is the vendor value objects' own rule, from Nid, Sid and Mid:
     * `/^[0-9a-z_]{1,}$/`. LOWER CASE, DIGITS AND UNDERSCORES - no hyphens,
     * which is the trap, because a hyphen is what anyone would reach for and
     * a hyphenated key inserts perfectly happily.
     *
     * The failure then turns up a long way from the form. `new Nid('slow-radio')`
     * throws InvalidArgumentException when the row is MAPPED, and /schedules
     * maps every network - so one bad key 500s a page that has nothing
     * obviously to do with it. This is the same class of problem as a pid with
     * a vowel in it; pids are generated by App\Admin\Pid\PidGenerator and
     * cannot go wrong, and these three are the ones that slipped through
     * because they are typed by hand.
     */
    private const KEY_PATTERN = '/^[0-9a-z_]+$/';

    private function keyIsFree(Form $form, string $table, string $column, ?int $exceptId): bool
    {
        $value = $form->getString($column);
        if ($value === '') {
            return false;
        }

        if (preg_match(self::KEY_PATTERN, $value) !== 1) {
            $form->addError($column, sprintf(
                '"%s" cannot be used: this key may only contain lower-case letters, digits and '
                . 'UNDERSCORES - not hyphens, spaces or capitals. Try "%s".',
                $value,
                self::suggestKey($value)
            ));

            return false;
        }

        $sql = 'SELECT id FROM ' . $table . ' WHERE ' . $column . ' = :value';
        $params = ['value' => $value];
        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $exceptId;
        }

        $clash = $this->em()->getConnection()->fetchColumn($sql, $params);
        if ($clash === false || $clash === null) {
            return true;
        }

        $form->addError($column, sprintf('"%s" is already in use. These have to be unique.', $value));

        return false;
    }

    /**
     * What the editor probably meant: the obvious corrections applied, so the
     * message can offer something to paste rather than only a rule.
     */
    private static function suggestKey(string $value): string
    {
        $suggestion = strtolower($value);
        $suggestion = (string) preg_replace('/[^0-9a-z]+/', '_', $suggestion);
        $suggestion = trim($suggestion, '_');

        return $suggestion === '' ? 'a_key' : $suggestion;
    }

    /** @return array<string, mixed>|null */
    private function row(string $table, int $id): ?array
    {
        // $table is one of three literals from this class, never from input.
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT * FROM ' . $table . ' WHERE id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : null;
    }

    private function renderOne(Form $form, string $title, string $what, string $action): Response
    {
        return $this->renderAdmin('admin/service/form.html.twig', [
            'admin_section' => 'services',
            'admin_title' => $title,
            'what' => $what,
            'form' => $form,
            'action' => $action,
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }
}
