<?php

namespace Tests\App\Controller\Clips;

use Symfony\Bundle\FrameworkBundle\Client;
use Tests\App\BaseWebTestCase;

class ClipsListControllerTest extends BaseWebTestCase
{
    /** @var Client */
    protected $client;

    public function setUp()
    {
        $this->loadFixtures([
            'ProgrammeItemsFixture',
            'Clips\ClipsListFixture',
        ]);
        $this->client = static::createClient();
    }

    public function testClipsListControllerCanLoadClipsList()
    {
        $crawler = $this->client->request('GET', '/programmes/b006q2x0/clips');

        $this->assertResponseStatusCode($this->client, 200);
        // THE PROGRAMME FOOTER IS GONE, and this used to assert it was there
        // as a proxy for "this is the full template, not the partial".
        // Everything in that footer pointed at a route this fork deliberately
        // 404s - the RecEng recommendations, the genre and format links, the
        // service logo and the watch-live strip - so it renders nothing now
        // and the element is not emitted at all. See
        // src/Ds2013/Presenters/Section/Footer/footer.html.twig.
        //
        // The assertion on <title> at the bottom of this method is the
        // distinction that is left: a partial render has no <head>.
        $this->assertCount(1, $crawler->filter('.clips-grid-wrapper'));
        $this->assertCount(6, $crawler->filter('.clips-grid-wrapper > li'));
        $this->assertEquals('Nightwave - B1 - Clips', $crawler->filter('title')->text());
    }

    public function testClipsListControllerCanLoadNoClipsPage()
    {
        $crawler = $this->client->request('GET', '/programmes/b006pnjk/clips');

        $this->assertResponseStatusCode($this->client, 200);
        $this->assertCount(
            1,
            $crawler->filter('p.no_clips_page')
        );
    }

    public function testClipsPageWithNonParentTleoHaveNoFiltersList()
    {
        $crawler = $this->client->request('GET', '/programmes/p1000001/clips');

        $this->assertResponseStatusCode($this->client, 200);
        $this->assertCount(
            0,
            $crawler->filter('ul.clips-series')
        );
        $this->assertCount(1, $crawler->filter('.clips-grid-wrapper'));
        $this->assertCount(1, $crawler->filter('.clips-grid-wrapper > li'));
    }
}
