<?php
declare(strict_types = 1);
namespace Tests\App\Controller;

use Tests\App\BaseWebTestCase;

/**
 * @covers \App\Controller\HomeController
 *
 * ===================== WHAT THIS TEST USED TO ASSERT ======================
 *
 * Four lists of network names, one per `network.type` - television, national
 * radio, regional radio, local radio - each linking to a schedule. That was
 * the page: an index of schedules, grouped by a taxonomy two of whose four
 * values were always empty in this application.
 *
 * /programmes is now a list of MASTER BRANDS - the thing a programme belongs
 * to - and each entry links to its channel's schedule, or to that channel's
 * A-Z when nothing has ever been broadcast on it. So the four assertions
 * above could not be updated; they were about a page that no longer exists.
 *
 * ===================== WHY IT ASSERTS THE EMPTY STATE =====================
 *
 * `HomeFixture` and `NetworksAndServicesFixture` are the suite's own fixtures
 * and are not this wave's to change. Neither creates a MASTER BRAND, so the
 * page under test has no channels to list - which makes the empty state the
 * only behaviour reachable from here, and it is worth asserting on its own:
 * a brand-new installation that has not been seeded sees exactly this, and
 * the difference between "nothing is set up" and "everything is hidden" is
 * two different sentences the controller chooses between.
 *
 * The master-brand listing itself is exercised against the real seed instead
 * - `app:seed:catalogue` creates three channels and /programmes lists all
 * three, which local/bin/wysiwyg-structural-identity.sh then fetches twice as
 * its first surface.
 */
class HomeControllerTest extends BaseWebTestCase
{
    public function testController()
    {
        $this->loadFixtures(['HomeFixture']);

        $client = static::createClient();
        $crawler = $client->request('GET', '/programmes');

        $this->assertResponseStatusCode($client, 200);

        // The size of the catalogue, in the banner.
        $this->assertEquals('2', $crawler->filter('span[data-count]')->text());

        // No master brands in the fixture, so no channel cards at all...
        $this->assertCount(0, $crawler->filter('.home__channel'));

        // ...and the sentence that says so. NOT the "every channel is hidden"
        // one: that is for a catalogue that HAS channels and has had them all
        // turned off, and telling the two apart is the point of the
        // controller passing both the listed channels and the total.
        $this->assertCount(1, $crawler->filter('.home__nothing'));
        $this->assertContains(
            'No channels have been set up yet',
            $crawler->filter('.home__nothing')->text()
        );

        $this->assertHasRequiredResponseHeaders($client);
    }

    /**
     * The content sections: latest clips, one shelf per non-empty top-level
     * collection, and the brands on no shelf. Features are covered by
     * ArticlesAllControllerTest; the test database has no editorial tables,
     * so Featured and Latest features are absent here - which is itself the
     * "omit an empty section" behaviour.
     */
    public function testContentSections()
    {
        $this->loadFixtures(['ProgrammeItemsFixture', 'Clips\ClipsListFixture', 'Home\HomeShelvesFixture']);
        $client = static::createClient();
        $crawler = $client->request('GET', '/programmes');

        $this->assertResponseStatusCode($client, 200);

        // Latest clips: the shared clip cards, and the way to all of them.
        $this->assertCount(7, $crawler->filter('.home__clips .clips-grid-wrapper > li'));
        $this->assertCount(1, $crawler->filter('.home__clips a.home__more[href="/programmes/clips"]'));

        // One shelf - "Drama" - linking to the collection; the empty
        // collection is not a shelf at all.
        $this->assertCount(1, $crawler->filter('.home__shelf'));
        $this->assertEquals('Drama', trim($crawler->filter('.home__shelf .home__heading')->text()));
        $this->assertCount(1, $crawler->filter('.home__shelf .home__heading a[href="/programmes/p5000001"]'));
        $this->assertCount(1, $crawler->filter('.home__shelf a.home__tile__link[href="/programmes/b006q2x0"]'));
        $this->assertNotContains('Empty Shelf', $client->getResponse()->getContent());

        // B1 is shelved, so only B2 is under "More programmes", which links
        // to the A-Z.
        $more = $crawler->filter('.home__programmes a.home__tile__link')->each(function ($a) {
            return $a->attr('href');
        });
        $this->assertEquals(['/programmes/b006pnjk'], $more);
        $this->assertCount(1, $crawler->filter('.home__programmes a.home__more[href="/programmes/a-z/all"]'));

        $this->assertCount(0, $crawler->filter('.home__featured'));
        $this->assertCount(0, $crawler->filter('.home__features'));
    }

    public function testEmptySectionsAreOmitted()
    {
        $this->loadFixtures(['HomeFixture']);
        $client = static::createClient();
        $crawler = $client->request('GET', '/programmes');

        $this->assertResponseStatusCode($client, 200);
        foreach (['.home__featured', '.home__clips', '.home__shelf', '.home__programmes', '.home__features'] as $section) {
            $this->assertCount(0, $crawler->filter($section), $section);
        }
        // The channel line is always there, with its empty-state sentence.
        $this->assertCount(1, $crawler->filter('.home__channels .home__nothing'));
    }
}
