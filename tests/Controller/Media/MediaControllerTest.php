<?php
declare(strict_types=1);

namespace Tests\App\Controller\Media;

use Symfony\Bundle\FrameworkBundle\Client;
use Tests\App\BaseWebTestCase;

/**
 * The media endpoint's authorisation, which is the reason the files are
 * outside the web root and reached through a controller at all.
 *
 * The sending itself - the X-Accel-Redirect handoff, the 206 and the
 * Content-Range - is Tests\App\Media\MediaResponderTest, which can exercise it
 * without a store full of files.
 */
class MediaControllerTest extends BaseWebTestCase
{
    /** @var Client */
    private $client;

    public function setUp()
    {
        $this->loadFixtures(['ProgrammeEpisodes\EpisodesFixtures']);
        $this->client = static::createClient();
    }

    public function testAVersionWithNoUploadedFileIsNotFound()
    {
        $this->client->request('GET', '/programmes/p3000002');
        $this->client->request('GET', '/media/p3000002.mp3');

        $this->assertResponseStatusCode($this->client, 404);
    }

    public function testAnUnknownVersionIsNotFound()
    {
        $this->client->request('GET', '/media/p4999999.mp4');

        $this->assertResponseStatusCode($this->client, 404);
    }

    public function testTheDownloadVariantIsAlsoGuarded()
    {
        $this->client->request('GET', '/media/download/p4999999.mp3');

        $this->assertResponseStatusCode($this->client, 404);
    }

    /**
     * A pid is a pid: the route will not accept something that is not one, so
     * nothing request-shaped reaches the store.
     */
    public function testTheRouteOnlyAcceptsAPid()
    {
        $this->client->request('GET', '/media/..%2F..%2Fetc%2Fpasswd.mp3');

        $this->assertResponseStatusCode($this->client, 404);
    }

    /**
     * The internal nginx location that re-serves a stored file is not a URL
     * anyone can ask for - the application is the only door.
     */
    public function testTheInternalHandoffLocationIsNotRoutable()
    {
        $this->client->request('GET', '/_media/audio/aa/aa.mp3');

        $this->assertResponseStatusCode($this->client, 404);
    }
}
