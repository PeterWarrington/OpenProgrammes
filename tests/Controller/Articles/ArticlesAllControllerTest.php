<?php
declare(strict_types = 1);

namespace Tests\App\Controller\Articles;

use Doctrine\DBAL\Connection;
use Tests\App\BaseWebTestCase;

/**
 * @covers \App\Controller\Articles\AllController
 * @covers \App\Admin\Editorial\DocumentStore::listPublished
 *
 * The editorial tables are created by a migration, not by Doctrine's schema
 * tool, so the test database does not have them. The empty test is exactly
 * that state - DocumentReader logs and answers "nothing" - and the listing
 * test creates the one table it needs, with the columns the store reads.
 */
class ArticlesAllControllerTest extends BaseWebTestCase
{
    public function testEmptyStateWithoutEditorialTables()
    {
        $this->loadFixtures([]);
        $client = static::createClient();
        $crawler = $client->request('GET', '/programmes/articles');

        $this->assertResponseStatusCode($client, 200);
        $this->assertCount(1, $crawler->filter('.features-index__nothing'));
    }

    public function testListsPublishedNewestFirst()
    {
        $this->loadFixtures([]);
        $client = static::createClient();
        $this->createDocumentTable($client->getContainer()->get('doctrine')->getConnection());

        $crawler = $client->request('GET', '/programmes/articles');

        $this->assertResponseStatusCode($client, 200);
        $titles = $crawler->filter('.programme__title a')->each(function ($a) {
            return trim($a->text());
        });
        $this->assertEquals(['Newer feature', 'Older feature'], $titles, 'drafts are left out');
        $this->assertContains('/programmes/articles/', $crawler->filter('.programme__title a')->attr('href'));
        $this->assertContains('/newer-feature', $crawler->filter('.programme__title a')->attr('href'));
        // No picture: a flat block, not a request for /images/ic/.../.jpg.
        $this->assertNotRegExp('~/images/ic/[0-9x]+/\.jpg~', $client->getResponse()->getContent());
    }

    private function createDocumentTable(Connection $db): void
    {
        $db->exec('CREATE TABLE admin_document (id INTEGER PRIMARY KEY, parent_id INT, type VARCHAR(16),'
            . ' content_id VARCHAR(36), file_id VARCHAR(64), project_space VARCHAR(64), parent_pid VARCHAR(15),'
            . ' title VARCHAR(255), profile_type VARCHAR(16), short_synopsis TEXT, long_synopsis TEXT,'
            . ' tagline VARCHAR(255), branding_id VARCHAR(32), image_pid VARCHAR(15), portrait_image_pid VARCHAR(15),'
            . ' group_size INT, site_key VARCHAR(64), position INT, state VARCHAR(16), published_at DATETIME,'
            . ' created_at DATETIME, updated_at DATETIME)');

        $rows = [
            [1, 'Older feature', 'published', '2026-01-01 10:00:00', 'a1a1a1a1-0000-4000-8000-000000000001'],
            [2, 'Newer feature', 'published', '2026-02-01 10:00:00', 'a1a1a1a1-0000-4000-8000-000000000002'],
            [3, 'Draft feature', 'draft', null, 'a1a1a1a1-0000-4000-8000-000000000003'],
        ];
        foreach ($rows as [$id, $title, $state, $published, $guid]) {
            $db->insert('admin_document', [
                'id' => $id, 'type' => 'article', 'content_id' => $guid, 'file_id' => 'file-' . $id,
                'project_space' => 'progs-test', 'title' => $title, 'short_synopsis' => 'About ' . $title,
                'branding_id' => '', 'image_pid' => '', 'position' => 0, 'state' => $state,
                'published_at' => $published, 'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ]);
        }
    }
}
