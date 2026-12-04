<?php
namespace Tests\App\Controller\FindByPid\EpisodeController;

use Symfony\Bundle\FrameworkBundle\Client;
use Symfony\Component\DomCrawler\Crawler;
use Tests\App\BaseWebTestCase;

/**
 * @group podcast
 *
 * It makes sure that podcast panel section appear properly in the episode page.
 */
class EpisodeControllerPodcastTest extends BaseWebTestCase
{
    /** @var Client */
    protected $client;

    /** @var Crawler */
    private $crawler;

    public function setUp()
    {
        $this->loadFixtures([
            'ProgrammeEpisodes\EpisodesFixtures',
        ]);
        $this->client = static::createClient();
    }

    /**
     * p3000002 has a version flagged downloadable with media sets on it, which
     * used to be enough to render two download links into an external media
     * selector. A download is now an uploaded file, and there is none here, so
     * the button has nothing to point at and is not rendered - the flag alone
     * no longer promises a file.
     */
    public function testDownloadButtonIsNotShownForADownloadableVersionWithNoUploadedFile()
    {
        $this->userVisitEpisode("programmes/p3000002");

        $this->thenNoPodcastPanelIsDisplayed();
        $this->thenDownloadButtonDoesntAppear();
    }

    public function testPodcastPanelIsNotLoadedForEpisodesWithNoPodcastableVersions()
    {
        $this->userVisitEpisode("programmes/b000sr21");

        $this->thenNoPodcastPanelIsDisplayed();
        $this->thenDownloadButtonDoesntAppear();
    }

    /**
     * Helpers
     */
    private function userVisitEpisode(string $url)
    {
        $crawler = $this->client->request('GET', $url);
        $this->assertResponseStatusCode($this->client, 200);
        $this->crawler = $crawler;
    }

    private function thenNoPodcastPanelIsDisplayed()
    {
        $this->assertSame(0, $this->crawler->filter('#podcast')->count());
    }

    private function thenDownloadButtonDoesntAppear()
    {
        $this->assertSame(
            0,
            $this->crawler->filter('.episode-panel__intro .popup__button label')->count()
        );
    }
}
