<?php
declare(strict_types = 1);

namespace Tests\App\Controller;

use Tests\App\BaseWebTestCase;

/**
 * @covers \App\Controller\AtozAllController
 * @covers \App\Catalogue\SiteCatalogue::atozByLetter
 */
class AtozAllControllerTest extends BaseWebTestCase
{
    public function testListsTopLevelProgrammesButNotStandaloneClips()
    {
        $this->loadFixtures(['ProgrammeItemsFixture', 'Clips\ClipsListFixture', 'Clips\ClipsIndexFixture']);
        $client = static::createClient();
        $crawler = $client->request('GET', '/programmes/a-z/all');

        $this->assertResponseStatusCode($client, 200);
        $hrefs = $crawler->filter('.atoz__item__link')->each(function ($a) {
            return $a->attr('href');
        });
        $this->assertContains('/programmes/b006q2x0', $hrefs);
        $this->assertContains('/programmes/p1000001', $hrefs);
        // Clips (parentless or not) have /programmes/clips instead.
        foreach ($hrefs as $href) {
            $this->assertNotRegExp('~/programmes/c[0-9]~', $href);
        }
        // Grouped, with a jump list of only the letters that have entries.
        $this->assertEquals(
            $crawler->filter('.atoz__group')->count(),
            $crawler->filter('.atoz__jump__item')->count()
        );
    }

    public function testEmptyStateAndShortUrl()
    {
        $this->loadFixtures([]);
        $client = static::createClient();
        $crawler = $client->request('GET', '/programmes/a-z/all');
        $this->assertResponseStatusCode($client, 200);
        $this->assertCount(1, $crawler->filter('.atoz__nothing'));

        $client->request('GET', '/programmes/a-z');
        $this->assertTrue($client->getResponse()->isRedirection());
        $this->assertStringEndsWith('/programmes/a-z/all', $client->getResponse()->headers->get('Location'));
    }
}
