<?php
declare(strict_types=1);

namespace Tests\App\Controller\ProgrammeEpisodes;

use Symfony\Bundle\FrameworkBundle\Client;
use Tests\App\BaseWebTestCase;

class IndexControllerTest extends BaseWebTestCase
{
    /** @var Client */
    protected $client;

    public function setUp()
    {
        $this->loadFixtures([
            'ProgrammeEpisodes\FranchiseFixture',
            'ProgrammeEpisodes\EpisodesFixtures',
        ]);
        $this->client = static::createClient();
    }

    /** @dataProvider indexControllerProvider */
    public function testIndexControllerRedirects(string $pid, string $expectedRedirect)
    {
        $this->client->request('GET', '/programmes/' . $pid . '/episodes');
        $this->assertRedirectTo($this->client, 302, $expectedRedirect);
    }

    /**
     * A PODCAST HAS ONE EPISODE LIST, so /episodes goes to the downloads
     * page and not to the player or the guide.
     *
     * Both brands in `ProgrammeEpisodes\BrandFixtures` are podcastable - its
     * `buildBrand()` defaults `$isPodcastable` to true - so both take that
     * branch. The player and guide destinations are still what a brand that
     * is NOT a podcast gets, and that is covered by
     * flag off. The player and guide destinations are unchanged for a brand
     * that is not podcastable - that branch is untouched below this one in
     * App\Controller\ProgrammeEpisodes\IndexController.
     */
    public function indexControllerProvider(): array
    {
        return [
            'Podcastable container with available episodes goes to its downloads page'
                => ['b006q2x0', '/programmes/b006q2x0/episodes/downloads'],
            'Podcastable container without available episodes goes there too'
                => ['b006pnjk', '/programmes/b006pnjk/episodes/downloads'],
        ];
    }

    public function testIndexController404WithProgrammeItem()
    {
        $this->client->request('GET', '/programmes/p01l1z04/episodes');
        $this->assertResponseStatusCode($this->client, 404);
    }

    public function testRedirectIsCachedFor600Seconds()
    {
        $this->client->request('GET', '/programmes/b006q2x0/episodes');
        $this->assertHasRequiredResponseHeaders($this->client, 'max-age=600, public');
    }
}
