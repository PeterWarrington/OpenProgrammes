<?php
namespace Tests\App\Controller\Schedules;

use Symfony\Component\DomCrawler\Crawler;
use Tests\App\BaseWebTestCase;

/**
 * @covers \App\Controller\Schedules\ByNetworkUrlKeyController
 */
class ByNetworkUrlKeyControllerTest extends BaseWebTestCase
{
    private $client;

    /** @var Crawler */
    private $crawler;

    public function setUp()
    {
        $this->loadFixtures(["NetworksAndServicesFixture"]);
    }

    /**
     * @dataProvider validNetworkUrlKeyProvider
     */
    public function testCanRedirectFromNetworkUrlKeyToDefaultPidService($expectedRedirectUrl, $userUrlInput)
    {
        $this->userRequestUrlUsingNetworkUrlKey($userUrlInput);

        $this->assertResponseStatusCode($this->client, 301);
        $this->assertEquals($expectedRedirectUrl, $this->client->getResponse()->headers->get('location'));
    }

    public function validNetworkUrlKeyProvider()
    {
        return [
            // redirected url, user requests url
            // The url keys come from NetworksAndServicesFixture. "CASE 2"
            // used to be `radio2`, which carried the digit this case is here
            // to cover; `nightwave2` keeps the case meaningful now that no
            // network in the fixture has a digit in its real url key.
            'CASE 1: url key with only letters' => ['/schedules/p00fzl6p', '/schedules/network/lanterntv'],
            'CASE 2: url key can contains digits' => ['/schedules/p00fzl8v', '/schedules/network/nightwave2'],
        ];
    }

    /**
     * @dataProvider invalidNetworkUrlKeyProvider
     */
    public function test404ResponseIsGivenForInvalidUrlKeyNetwork($userUrlInput)
    {
        $this->userRequestUrlUsingNetworkUrlKey($userUrlInput);

        $this->assertResponseStatusCode($this->client, 404);
        $this->assertEquals('Network not found', $this->crawler->filter('.exception-message-wrapper h1')->text());
    }

    /**
     * @return string[][]
     */
    public function invalidNetworkUrlKeyProvider(): array
    {
        return [
            // user input url
            'CASE 1: network with specified url_key doesnt exist' => ['/schedules/network/wrongurlkey'],
            'CASE 2: network with specified url_key has not default service' => ['/schedules/network/bbcsix'],
        ];
    }

    private function userRequestUrlUsingNetworkUrlKey($url): void
    {
        $this->client = static::createClient();
        $this->crawler = $this->client->request('GET', $url);
    }
}
