<?php
declare(strict_types=1);

namespace Tests\App\Controller\Podcast;

use Symfony\Bundle\FrameworkBundle\Client;
use Tests\App\BaseWebTestCase;

/**
 * The podcast feed, which this application now generates.
 *
 * /programmes/{pid}/episodes/downloads.rss used to be a 301 to an external
 * feed host, so there was nothing here to test. These assert the three things
 * a podcast client depends on: that the document is served as RSS, that it is
 * well-formed XML whose channel metadata comes from the brand parameters
 * rather than a literal, and that the feed belongs to the top-level programme.
 */
class PodcastRssControllerTest extends BaseWebTestCase
{
    /** @var Client */
    private $client;

    public function setUp()
    {
        $this->loadFixtures(['ProgrammeEpisodes\EpisodesFixtures']);
        $this->client = static::createClient();
    }

    public function testFeedIsServedAsRss()
    {
        $this->client->request('GET', '/programmes/b006q2x0/episodes/downloads.rss');

        $this->assertResponseStatusCode($this->client, 200);
        $this->assertSame(
            'application/rss+xml; charset=UTF-8',
            $this->client->getResponse()->headers->get('Content-Type')
        );
    }

    public function testFeedIsWellFormedXmlWithChannelMetadata()
    {
        $this->client->request('GET', '/programmes/b006q2x0/episodes/downloads.rss');
        $body = $this->client->getResponse()->getContent();

        // The declaration has to be the very first byte or no parser will
        // touch it - a stray newline ahead of it is the easy mistake.
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $body);

        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml, 'feed is well-formed XML');

        $channel = $xml->channel;
        $this->assertSame('B1', (string) $channel->title);
        $this->assertStringEndsWith('/programmes/b006q2x0', (string) $channel->link);
        // The feed states its own address, and absolutely - a feed is read
        // somewhere else entirely.
        $self = $xml->channel->children('http://www.w3.org/2005/Atom')->link;
        $this->assertStringStartsWith('http://', (string) $self->attributes()['href']);
        $this->assertStringEndsWith('/programmes/b006q2x0/episodes/downloads.rss', (string) $self->attributes()['href']);
    }

    /**
     * The broadcaster name is configuration. These come from the brand_*
     * parameters, so a fork that changes config/parameters.yaml gets its own
     * name in the feed without touching a template.
     */
    public function testChannelMetadataComesFromTheBrandParameters()
    {
        $this->client->request('GET', '/programmes/b006q2x0/episodes/downloads.rss');
        $xml = simplexml_load_string($this->client->getResponse()->getContent());

        $brandName = static::$kernel->getContainer()->getParameter('brand_name');
        $this->assertSame($brandName, (string) $xml->channel->generator);
        $this->assertSame($brandName, (string) $xml->channel->copyright);
        $this->assertSame(
            $brandName,
            (string) $xml->channel->children('http://www.itunes.com/dtds/podcast-1.0.dtd')->author
        );
    }

    public function testNothingInTheFeedPointsAtAnExternalFeedHost()
    {
        $this->client->request('GET', '/programmes/b006q2x0/episodes/downloads.rss');

        $this->assertNotContains('podcasts.files.bbci.co.uk', $this->client->getResponse()->getContent());
        $this->assertNotContains('open.live.bbc.co.uk', $this->client->getResponse()->getContent());
    }

    /**
     * One feed per top-level programme, same rule as the HTML downloads page.
     */
    public function testANonTleoRedirectsUpToItsTleo()
    {
        $this->client->request('GET', '/programmes/p3000002/episodes/downloads.rss');

        // b0000sr3 is what this fixture's ancestry makes p3000002's TLEO; the
        // point is that an episode never serves its own feed.
        $this->assertRedirectTo($this->client, 301, '/programmes/b0000sr3/episodes/downloads.rss');
    }

    /**
     * An item with no enclosure is not a podcast episode, so a version that is
     * flagged downloadable but has no uploaded file is left out rather than
     * published as something no client can play.
     */
    public function testEpisodesWithNoUploadedFileAreNotPublishedAsItems()
    {
        $this->client->request('GET', '/programmes/b006q2x0/episodes/downloads.rss');
        $xml = simplexml_load_string($this->client->getResponse()->getContent());

        $this->assertCount(0, $xml->channel->item);
    }
}
