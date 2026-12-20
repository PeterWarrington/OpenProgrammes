<?php
declare(strict_types = 1);

namespace Tests\App\Controller\Clips;

use Tests\App\BaseWebTestCase;

/**
 * @covers \App\Controller\Clips\IndexController
 * @covers \App\Catalogue\SiteCatalogue
 */
class ClipsIndexControllerTest extends BaseWebTestCase
{
    public function testListsEveryStreamableClipWithBrowseByProgramme()
    {
        $this->loadFixtures(['ProgrammeItemsFixture', 'Clips\ClipsListFixture']);
        $client = static::createClient();
        $crawler = $client->request('GET', '/programmes/clips');

        $this->assertResponseStatusCode($client, 200);
        // The same grid and card as the per-programme page.
        $this->assertCount(1, $crawler->filter('.clips-grid-wrapper'));
        $this->assertCount(7, $crawler->filter('.clips-grid-wrapper > li'));
        $this->assertCount(0, $crawler->filter('.pagination'));

        // Browse by programme: the brand with its six clips, and the
        // parentless episode that is its own clip's top-level entity.
        $links = $crawler->filter('.clips-index__programme a')->each(function ($a) {
            return $a->attr('href');
        });
        $this->assertContains('/programmes/b006q2x0/clips', $links);
        $this->assertContains('/programmes/p1000001/clips', $links);
        $this->assertEquals(
            '6',
            $crawler->filter('a[href="/programmes/b006q2x0/clips"] + .clips-index__programme-count')->text()
        );

        $this->assertHasRequiredResponseHeaders($client);
    }

    public function testPaginatesNewestFirstAndHidesUnlistable()
    {
        $this->loadFixtures(['Clips\ClipsIndexFixture']);
        $client = static::createClient();

        $crawler = $client->request('GET', '/programmes/clips');
        $this->assertResponseStatusCode($client, 200);
        $this->assertCount(24, $crawler->filter('.clips-grid-wrapper > li'));
        $this->assertGreaterThan(0, $crawler->filter('.pagination')->count());
        $first = $crawler->filter('.clips-grid-wrapper > li')->first()->html();
        $this->assertContains('c3000030', $first, 'newest release date first');

        // 30 listable clips: the non-streamable and embargoed ones are not.
        $crawler = $client->request('GET', '/programmes/clips?page=2');
        $this->assertResponseStatusCode($client, 200);
        $this->assertCount(6, $crawler->filter('.clips-grid-wrapper > li'));
        $this->assertNotContains('c4000001', $client->getResponse()->getContent());
        $this->assertNotContains('c4000002', $client->getResponse()->getContent());

        // Clips with no parent have no programme to browse by.
        $this->assertCount(0, $crawler->filter('.clips-index__programmes'));

        $client->request('GET', '/programmes/clips?page=3');
        $this->assertResponseStatusCode($client, 404);
    }

    public function testEmptyState()
    {
        $this->loadFixtures([]);
        $client = static::createClient();
        $crawler = $client->request('GET', '/programmes/clips');

        $this->assertResponseStatusCode($client, 200);
        $this->assertCount(0, $crawler->filter('.clips-grid-wrapper'));
        $this->assertCount(1, $crawler->filter('p.no_clips_page'));
        $this->assertCount(0, $crawler->filter('.clips-index__programmes'));
    }
}
