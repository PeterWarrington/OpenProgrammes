<?php
declare(strict_types = 1);

namespace Tests\App\Admin\Denormalisation;

use App\Admin\Denormalisation\Denormaliser;
use Doctrine\DBAL\Connection;
use Tests\App\BaseWebTestCase;
use Tests\App\DataFixtures\ORM\Admin\DenormalisationFixture as Fx;

/**
 * The denormalised schema is what makes a write visible.
 *
 * These tests are against a real database, because every claim being made here
 * is a claim about SQL: that a count over a materialized path is right, that a
 * derived table reconciles, and - the one that matters most - that the
 * incremental path and the full rebuild agree.
 *
 * Read Tests\App\DataFixtures\ORM\Admin\DenormalisationFixture first: the
 * expected numbers below are obvious from the tree drawn in its docblock, and
 * are written as literals on purpose. Recomputing them in the test with the
 * same logic as the code would assert nothing.
 */
class DenormaliserTest extends BaseWebTestCase
{
    /** @var Denormaliser */
    private $denormaliser;

    /** @var Connection */
    private $connection;

    public function setUp()
    {
        // BaseWebTestCase::loadFixtures() prefixes Tests\App\DataFixtures\ORM\,
        // so this is the FQCN of Fx relative to that.
        $this->loadFixtures(['Admin\DenormalisationFixture']);

        $client = static::createClient();
        // Through the `test.` alias in config/services_test.yaml: Admin's
        // services are private, as everything in this application is.
        $this->denormaliser = $client->getContainer()->get('test.' . Denormaliser::class);
        $this->connection = $client->getContainer()->get('doctrine')->getConnection();
    }

    /**
     * The fixture leaves every counter at 0 and collapsed_broadcast empty,
     * which is the state a catalogue is in when something other than Admin
     * wrote it. A rebuild has to be able to fix all of it.
     */
    public function testRebuildFixesACatalogueWrittenWithoutDenormalisation(): void
    {
        $this->assertSame(0, $this->counterOf(Fx::BRAND, 'aggregated_episodes_count'));
        $this->assertSame(0, $this->collapsedCount());

        $report = $this->denormaliser->rebuild();

        $this->assertGreaterThan(0, $report->getTotalChanged(), 'A zeroed catalogue has work to do');

        // Counted over descendants. See the tree in the fixture's docblock.
        $this->assertSame(3, $this->counterOf(Fx::BRAND, 'aggregated_episodes_count'));
        $this->assertSame(2, $this->counterOf(Fx::BRAND, 'available_episodes_count'));
        $this->assertSame(1, $this->counterOf(Fx::BRAND, 'available_clips_count'));
        $this->assertSame(1, $this->counterOf(Fx::BRAND, 'aggregated_galleries_count'));
        $this->assertSame(4, $this->counterOf(Fx::BRAND, 'aggregated_broadcasts_count'));

        $this->assertSame(2, $this->counterOf(Fx::SERIES, 'aggregated_episodes_count'));
        $this->assertSame(1, $this->counterOf(Fx::SERIES, 'available_episodes_count'));
        $this->assertSame(1, $this->counterOf(Fx::SERIES, 'available_clips_count'));
        $this->assertSame(0, $this->counterOf(Fx::SERIES, 'aggregated_galleries_count'));

        // An episode's own broadcast count is its own broadcasts: three for
        // the one broadcast three times, and self IS included for this family.
        $this->assertSame(3, $this->counterOf(Fx::EPISODE_STREAMABLE, 'aggregated_broadcasts_count'));
        $this->assertSame(1, $this->counterOf(Fx::EPISODE_UNAVAILABLE, 'aggregated_broadcasts_count'));
        $this->assertSame(0, $this->counterOf(Fx::EPISODE_LOOSE, 'aggregated_broadcasts_count'));

        // ...whereas the type counts EXCLUDE self, so an episode does not
        // count itself as an episode. See the long comment on
        // Denormaliser::computeAggregates().
        $this->assertSame(0, $this->counterOf(Fx::EPISODE_STREAMABLE, 'aggregated_episodes_count'));
        $this->assertSame(0, $this->counterOf(Fx::CLIP_STREAMABLE, 'available_clips_count'));
        $this->assertSame(0, $this->counterOf(Fx::GALLERY, 'aggregated_galleries_count'));
    }

    public function testRebuildMaintainsTheDirectCounts(): void
    {
        $this->denormaliser->rebuild();

        $this->assertSame(1, $this->counterOf(Fx::BRAND, 'contributions_count'));
        $this->assertSame(1, $this->counterOf(Fx::BRAND, 'promotions_count'));
        $this->assertSame(1, $this->counterOf(Fx::BRAND, 'related_links_count'));

        // The counts are DIRECT, not aggregated: the series has none of its
        // own, even though its parent does.
        $this->assertSame(0, $this->counterOf(Fx::SERIES, 'contributions_count'));
        $this->assertSame(0, $this->counterOf(Fx::SERIES, 'promotions_count'));
    }

    public function testRebuildSetsFirstBroadcastDateFromTheEarliestBroadcast(): void
    {
        $this->denormaliser->rebuild();

        $this->assertSame(
            Fx::BROADCAST_PAIR_START,
            $this->columnOf(Fx::EPISODE_STREAMABLE, 'first_broadcast_date')
        );
        // The brand takes the earliest over all its descendants.
        $this->assertSame(
            Fx::BROADCAST_PAIR_START,
            $this->columnOf(Fx::BRAND, 'first_broadcast_date')
        );
        // ...and an episode with no broadcasts keeps a null rather than
        // getting someone else's date.
        $this->assertNull($this->columnOf(Fx::EPISODE_LOOSE, 'first_broadcast_date'));
    }

    /**
     * No schedule page reads `broadcast`; they read this.
     */
    public function testRebuildRegeneratesCollapsedBroadcasts(): void
    {
        $this->denormaliser->rebuild();

        // Four broadcasts, but two of them are at the same instant on two
        // services and collapse into one row: three rows.
        $this->assertSame(3, $this->collapsedCount());

        $pair = $this->connection->fetchAssoc(
            'SELECT broadcast_ids, service_ids, are_webcasts, duration, is_webcast_only'
            . ' FROM collapsed_broadcast WHERE start_at = :start',
            ['start' => Fx::BROADCAST_PAIR_START]
        );

        $this->assertInternalType('array', $pair);
        $this->assertCount(
            2,
            explode(',', $pair['broadcast_ids']),
            'The two simultaneous broadcasts share one collapsed row'
        );
        $this->assertCount(2, explode(',', $pair['service_ids']));
        // The three flattened lists are read positionally by
        // CollapsedBroadcastsService, so they must be the same length.
        $this->assertCount(2, explode(',', $pair['are_webcasts']));
        $this->assertSame(2700, (int) $pair['duration']);
        $this->assertSame(0, (int) $pair['is_webcast_only']);
    }

    /**
     * Deleting a broadcast has to take its collapsed row with it. There is no
     * foreign key from collapsed_broadcast to broadcast - only a flattened id
     * list - so nothing else would.
     */
    public function testRefreshRemovesCollapsedRowsForDeletedBroadcasts(): void
    {
        $this->denormaliser->rebuild();
        $this->assertSame(3, $this->collapsedCount());

        $episodeId = $this->idOf(Fx::EPISODE_UNAVAILABLE);
        $this->connection->executeUpdate(
            'DELETE FROM broadcast WHERE programme_item_id = :id',
            ['id' => $episodeId]
        );

        $report = $this->denormaliser->refresh([$episodeId]);

        $this->assertSame(1, $report->getSteps()['collapsed_broadcast deleted'] ?? 0);
        $this->assertSame(2, $this->collapsedCount());
        $this->assertSame(0, $this->counterOf(Fx::EPISODE_UNAVAILABLE, 'aggregated_broadcasts_count'));
        $this->assertSame(3, $this->counterOf(Fx::BRAND, 'aggregated_broadcasts_count'));
    }

    /**
     * Gedmo's materialized-path listener maintains ancestry and tleo_id on
     * persist, and the Denormaliser recomputes them from parent_id anyway.
     * "Verify, don't assume" - and a re-parent has to rewrite a subtree.
     */
    public function testRebuildRepairsAncestryAndTleo(): void
    {
        $this->denormaliser->rebuild();

        $brandId = $this->idOf(Fx::BRAND);
        $seriesId = $this->idOf(Fx::SERIES);
        $episodeId = $this->idOf(Fx::EPISODE_STREAMABLE);

        $this->assertSame($brandId . ',', $this->columnOf(Fx::BRAND, 'ancestry'));
        $this->assertSame($brandId . ',' . $seriesId . ',', $this->columnOf(Fx::SERIES, 'ancestry'));
        $this->assertSame(
            $brandId . ',' . $seriesId . ',' . $episodeId . ',',
            $this->columnOf(Fx::EPISODE_STREAMABLE, 'ancestry')
        );
        $this->assertSame((string) $brandId, $this->columnOf(Fx::EPISODE_STREAMABLE, 'tleo_id'));

        // Corrupt it the way a bad import would, and ask for a repair.
        $this->connection->executeUpdate(
            "UPDATE core_entity SET ancestry = '999,', tleo_id = 999 WHERE id = :id",
            ['id' => $episodeId]
        );

        $report = $this->denormaliser->refresh([$episodeId]);

        $this->assertSame(1, $report->getSteps()['ancestry and tleo_id'] ?? 0);
        $this->assertSame(
            $brandId . ',' . $seriesId . ',' . $episodeId . ',',
            $this->columnOf(Fx::EPISODE_STREAMABLE, 'ancestry')
        );
    }

    /**
     * THE TEST THAT MATTERS.
     *
     * Admin calls refresh() after every write. If that is correct, a full
     * rebuild afterwards has nothing to do - and because the report counts
     * rows whose stored value actually differed, "nothing to do" is
     * observable rather than a matter of faith.
     */
    public function testAFullRebuildAfterIncrementalRefreshesIsANoOp(): void
    {
        $this->denormaliser->rebuild();

        // A write, the way Admin does one: the row, then the refresh for the
        // id that changed.
        $brandId = $this->idOf(Fx::BRAND);
        $seriesId = $this->idOf(Fx::SERIES);

        $newEpisodeId = $this->insertEpisode('psd00009', 'The Reservoir', $seriesId, true);
        $this->denormaliser->refresh([$newEpisodeId]);

        // The incremental pass walked up to the series and the brand.
        $this->assertSame(3, $this->counterOf(Fx::SERIES, 'aggregated_episodes_count'));
        $this->assertSame(4, $this->counterOf(Fx::BRAND, 'aggregated_episodes_count'));
        $this->assertSame(3, $this->counterOf(Fx::BRAND, 'available_episodes_count'));

        // And now the whole point:
        $report = $this->denormaliser->rebuild();

        $this->assertTrue(
            $report->isNoOp(),
            'A full rebuild found ' . $report->getTotalChanged() . ' rows the incremental refresh '
            . 'should have fixed: ' . json_encode($report->getSteps())
        );
    }

    public function testRefreshWalksUpFromABroadcastsProgrammeItem(): void
    {
        $this->denormaliser->rebuild();

        $episodeId = $this->idOf(Fx::EPISODE_LOOSE);
        $versionId = (int) $this->connection->fetchColumn(
            'SELECT id FROM version WHERE programme_item_id = :id',
            ['id' => $episodeId]
        );

        $this->connection->insert('broadcast', [
            'pid' => 'brdc0009',
            'version_id' => $versionId,
            'programme_item_id' => $episodeId,
            'service_id' => $this->connection->fetchColumn('SELECT id FROM service LIMIT 1'),
            'start_at' => '2026-04-01 09:00:00',
            'end_at' => '2026-04-01 09:15:00',
            'duration' => 900,
            'is_live' => 0,
            'is_blanked' => 0,
            'is_repeat' => 0,
            'is_critical' => 0,
            'is_audio_described' => 0,
            'is_webcast' => 0,
            'created_at' => '2026-04-01 00:00:00',
            'updated_at' => '2026-04-01 00:00:00',
            'partner_pid' => 's0000001',
        ]);

        $this->denormaliser->refresh([$episodeId]);

        $this->assertSame(1, $this->counterOf(Fx::EPISODE_LOOSE, 'aggregated_broadcasts_count'));
        $this->assertSame(5, $this->counterOf(Fx::BRAND, 'aggregated_broadcasts_count'));
        $this->assertSame(4, $this->collapsedCount());
        $this->assertSame(
            '2026-04-01 09:00:00',
            $this->columnOf(Fx::EPISODE_LOOSE, 'first_broadcast_date')
        );

        $this->assertTrue($this->denormaliser->rebuild()->isNoOp());
    }

    /**
     * Deleting a programme means recounting its FORMER parent: the row is
     * gone, so passing its own id would find nothing to walk up from.
     */
    public function testRefreshingAFormerParentAfterADeleteRecounts(): void
    {
        $this->denormaliser->rebuild();

        $seriesId = $this->idOf(Fx::SERIES);
        $clipId = $this->idOf(Fx::CLIP_STREAMABLE);

        $this->connection->executeUpdate('DELETE FROM core_entity WHERE id = :id', ['id' => $clipId]);

        $this->denormaliser->refresh([$seriesId]);

        $this->assertSame(0, $this->counterOf(Fx::SERIES, 'available_clips_count'));
        $this->assertSame(0, $this->counterOf(Fx::BRAND, 'available_clips_count'));
        $this->assertTrue($this->denormaliser->rebuild()->isNoOp());
    }

    public function testRefreshWithNoIdsDoesNothing(): void
    {
        $report = $this->denormaliser->refresh([]);

        $this->assertTrue($report->isNoOp());
        $this->assertSame(0, $report->getEntitiesInScope());
    }

    /**
     * expected_child_count and is_podcastable are EDITORIAL, not derived. A
     * rebuild that recomputed them would silently overwrite a human decision.
     */
    public function testRebuildLeavesEditorialColumnsAlone(): void
    {
        $brandId = $this->idOf(Fx::BRAND);
        $this->connection->executeUpdate(
            'UPDATE core_entity SET expected_child_count = 6, is_podcastable = 1 WHERE id = :id',
            ['id' => $brandId]
        );

        $this->denormaliser->rebuild();

        $this->assertSame(6, $this->counterOf(Fx::BRAND, 'expected_child_count'));
        $this->assertSame(1, $this->counterOf(Fx::BRAND, 'is_podcastable'));
    }

    /**
     * streamable and friends belong to App\Media\MediaUploader, which sets
     * them when a file is attached. A rebuild must never clear them - that
     * would un-publish every programme on the site.
     */
    public function testRebuildDoesNotTouchTheAvailabilityFlags(): void
    {
        $this->denormaliser->rebuild();

        $this->assertSame(1, $this->counterOf(Fx::EPISODE_STREAMABLE, 'streamable'));
        $this->assertSame(0, $this->counterOf(Fx::EPISODE_UNAVAILABLE, 'streamable'));
    }

    // =======================================================================

    private function insertEpisode(string $pid, string $title, int $parentId, bool $streamable): int
    {
        $this->connection->insert('core_entity', [
            'type' => 'episode',
            'pid' => $pid,
            'title' => $title,
            'search_title' => $title,
            'parent_id' => $parentId,
            // Deliberately WRONG, as a raw insert that knows nothing about the
            // denormalisation would leave it.
            'ancestry' => '',
            'tleo_id' => null,
            'related_links_count' => 0,
            'is_embargoed' => 0,
            'partner_pid' => 's0000001',
            'short_synopsis' => '',
            'medium_synopsis' => '',
            'long_synopsis' => '',
            'streamable' => $streamable ? 1 : 0,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function idOf(string $pid): int
    {
        return (int) $this->connection->fetchColumn(
            'SELECT id FROM core_entity WHERE pid = :pid',
            ['pid' => $pid]
        );
    }

    private function counterOf(string $pid, string $column): int
    {
        return (int) $this->columnOf($pid, $column);
    }

    /**
     * @return string|null
     */
    private function columnOf(string $pid, string $column)
    {
        $value = $this->connection->fetchColumn(
            // $column is a literal from this test, never from input.
            'SELECT ' . $column . ' FROM core_entity WHERE pid = :pid',
            ['pid' => $pid]
        );

        return $value === false ? null : ($value === null ? null : (string) $value);
    }

    private function collapsedCount(): int
    {
        return (int) $this->connection->fetchColumn('SELECT COUNT(*) FROM collapsed_broadcast');
    }
}
