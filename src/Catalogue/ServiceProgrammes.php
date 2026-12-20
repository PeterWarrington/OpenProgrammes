<?php
declare(strict_types = 1);

namespace App\Catalogue;

use Doctrine\DBAL\Connection;

/**
 * WHAT IS ON A CHANNEL, AND WHETHER IT HAS A SCHEDULE.
 *
 * ===================== WHY "ON A CHANNEL" NEEDED DECIDING =================
 *
 * A programme is not attached to a service. It has a MASTER BRAND, the master
 * brand belongs to a NETWORK, and the network owns the services. Broadcasts
 * also connect a programme to a service, which is the other candidate
 * definition - and it is the wrong one:
 *
 *     A PODCAST HAS NO BROADCASTS AT ALL.
 *
 * So an A-Z derived from broadcasts would be permanently empty for exactly
 * the kind of publisher this application is now shaped around. The definition
 * is therefore BY MASTER BRAND: a top-level programme is on a channel when
 * its master brand belongs to that channel's network. That answer is also
 * right for television and radio, where everything commissioned by a network
 * is on it whether or not it has been transmitted yet.
 *
 * ===================== WHY "HAS A SCHEDULE" IS HERE TOO ===================
 *
 * The front page links a channel to its schedule when it has one and to its
 * A-Z when it does not, and the schedule page itself links to the A-Z. If
 * those two pages answered the question differently - if the front page sent
 * somebody to a schedule the schedule page then renders as empty - the result
 * would be worse than either answer on its own. So there is ONE method, and
 * both consult it.
 *
 * A service has a schedule when something has ever been broadcast on it. Not
 * "something is on today", which would make the link come and go; not
 * "the network is a television network", which is a guess.
 *
 * ===================== WHY THIS QUERIES DIRECTLY ==========================
 *
 * `bbc/programmes-pages-service` is PINNED (composer.json) and has no
 * repository method for either question. Adding one would mean patching
 * vendor code, which is not a thing this project does. So these are two SQL
 * statements in application code, which is the same choice
 * App\Admin\Catalogue\CatalogueQueries already makes for the admin, and they
 * return rows rather than pretending to be domain objects.
 */
class ServiceProgrammes
{
    /** @var Connection */
    private $connection;

    /** @var array<int, bool> service id => has a schedule */
    private $scheduleCache = [];

    /** @var bool|null whether anything at all has ever been broadcast */
    private $anySchedule;

    /** @var array<int, bool> network id => has a channel listed on the front of the site */
    private $listedCache = [];

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Has anything ever been broadcast on this service?
     *
     * @param int $serviceId the `service` row id
     */
    public function hasSchedule(int $serviceId): bool
    {
        if (!isset($this->scheduleCache[$serviceId])) {
            $this->scheduleCache[$serviceId] = (bool) $this->connection->fetchColumn(
                'SELECT 1 FROM broadcast WHERE service_id = :id LIMIT 1',
                ['id' => $serviceId]
            );
        }

        return $this->scheduleCache[$serviceId];
    }

    /**
     * Does ANYTHING in this catalogue have a schedule?
     *
     * The site chrome offers a "Schedules" link, and an installation that
     * only publishes a podcast has nothing for it to lead to - a schedule
     * index listing channels that have never transmitted anything is a page
     * about an empty grid. One query, cached for the request.
     */
    public function anyServiceHasSchedule(): bool
    {
        if ($this->anySchedule === null) {
            $this->anySchedule = (bool) $this->connection->fetchColumn(
                'SELECT 1 FROM broadcast LIMIT 1'
            );
        }

        return $this->anySchedule;
    }

    /** The same question, from a service pid. */
    public function hasScheduleByPid(string $servicePid): bool
    {
        $id = $this->connection->fetchColumn(
            'SELECT id FROM service WHERE pid = :pid',
            ['pid' => $servicePid]
        );

        return $id !== false && $id !== null && $this->hasSchedule((int) $id);
    }

    /**
     * IS THIS CHANNEL ONE THE SITE USES?
     *
     * ===================== ONE FLAG, NOT TWO =============================
     *
     * The admin's "Which of these does this site use?" task
     * (App\Admin\Controller\ServiceController::site) writes
     * `master_brand.position`: NULL for off, a number for on. The front page
     * filters on exactly that column
     * (App\Admin\Catalogue\CatalogueQueries::homepageMasterBrands), so the
     * task and the front page cannot disagree - there is one notion of
     * "enabled" and it lives in one column.
     *
     * This method is that same question asked from the SERVICE end, which is
     * what the schedule index has. A service belongs to a network; a network
     * owns the master brands. So a service is one the site uses when its
     * network has at least one master brand that is listed. Introducing a
     * second flag on the service would be a second answer, and the way that
     * shows up is a channel somebody turned off still appearing on one page
     * of two.
     */
    public function networkIsListedByNid(string $nid): bool
    {
        $id = $this->connection->fetchColumn('SELECT id FROM network WHERE nid = :nid', ['nid' => $nid]);

        return $this->networkIsListed(($id === false || $id === null) ? null : (int) $id);
    }

    public function networkIsListed(?int $networkId): bool
    {
        if ($networkId === null) {
            return false;
        }

        if (!isset($this->listedCache[$networkId])) {
            $this->listedCache[$networkId] = (bool) $this->connection->fetchColumn(
                'SELECT 1 FROM master_brand WHERE network_id = :id AND position IS NOT NULL LIMIT 1',
                ['id' => $networkId]
            );
        }

        return $this->listedCache[$networkId];
    }

    /**
     * A service, by pid, with what the A-Z page needs to head itself.
     *
     * @return array|null id, pid, sid, name, network_id, network_name
     */
    public function service(string $servicePid): ?array
    {
        $row = $this->connection->fetchAssoc(
            'SELECT s.id, s.pid, s.sid, s.name, s.network_id, n.name AS network_name'
            . ' FROM service s LEFT JOIN network n ON n.id = s.network_id'
            . ' WHERE s.pid = :pid',
            ['pid' => $servicePid]
        );

        return $row === false ? null : $row;
    }

    /**
     * The TOP-LEVEL programmes on a channel, A to Z.
     *
     * Top-level only - `parent_id IS NULL` - because an A-Z listing every
     * episode of everything is not an index, it is a dump. A series or an
     * episode is found through its programme.
     *
     * Embargoed rows are excluded, which is the one piece of publication
     * state this query has to respect: an embargoed programme is one somebody
     * deliberately has not published.
     *
     * @return array[] each: pid, title, type, short_synopsis, image_pid, letter
     */
    public function atoz(?int $networkId): array
    {
        if ($networkId === null) {
            return [];
        }

        $sql = 'SELECT c.pid, c.title, c.type, c.short_synopsis, i.pid AS image_pid'
            . ' FROM core_entity c'
            . ' INNER JOIN master_brand m ON m.id = c.master_brand_id'
            . ' LEFT JOIN image i ON i.id = c.image_id'
            . ' WHERE m.network_id = :network'
            . ' AND c.parent_id IS NULL'
            . ' AND (c.is_embargoed IS NULL OR c.is_embargoed = 0)'
            . ' ORDER BY c.title ASC';

        $rows = $this->connection->fetchAll($sql, ['network' => $networkId]);

        foreach ($rows as $index => $row) {
            $rows[$index]['letter'] = self::letterOf((string) $row['title']);
        }

        return $rows;
    }

    /**
     * The A-Z, grouped by initial letter, in order.
     *
     * Grouped here rather than in the template because the template would
     * have to carry the "is this a new letter" state, and a listing that
     * groups wrongly at one page size and rightly at another is the sort of
     * fault nobody reproduces.
     *
     * @return array<string, array[]> letter => rows
     */
    public function atozByLetter(?int $networkId): array
    {
        $grouped = [];
        foreach ($this->atoz($networkId) as $row) {
            $grouped[$row['letter']][] = $row;
        }

        return $grouped;
    }

    /**
     * The letter a title files under.
     *
     * A leading article is NOT stripped: "The Archers" files under T here,
     * which is the simple rule and the one a reader can predict. Stripping
     * articles is a per-language decision and this application has no list of
     * them. Anything that does not begin with a letter files under "0-9",
     * which is the conventional bucket for a title beginning with a digit or
     * a symbol.
     */
    public static function letterOf(string $title): string
    {
        $first = strtoupper(substr(trim($title), 0, 1));

        return preg_match('/^[A-Z]$/', $first) ? $first : '0-9';
    }
}
