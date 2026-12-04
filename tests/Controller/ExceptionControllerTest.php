<?php
declare(strict_types = 1);
namespace Tests\App\Controller;

use Tests\App\BaseWebTestCase;

/**
 * @covers \App\Controller\ExceptionController
 */
class ExceptionControllerTest extends BaseWebTestCase
{
    public function test404Error()
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/_error/404');

        // The test page for all errors, always returns a 200 status
        $this->assertResponseStatusCode($client, 200);

        $this->assertHasRequiredResponseHeaders($client, 'max-age=60, public');

        $this->assertEquals(
            'Sorry, that page was not found',
            $crawler->filter('.programmes-page h1')->text()
        );
    }

    public function test500Error()
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/_error/500');

        // The test page for all errors, always returns a 200 status
        $this->assertResponseStatusCode($client, 200);

        $this->assertHasRequiredResponseHeaders($client, 'no-cache, private');

        $this->assertEquals(
            'Internal server error',
            $crawler->filter('.programmes-page h1')->text()
        );

        // The error pages carry no artwork any more - the template shows the
        // status code instead, which is the only thing on them that differs
        // between a 404 and a 500. The matching assertion was dropped from
        // test404Error; this is the same change.
        $this->assertEquals('500', $crawler->filter('.error-code-display')->text());
    }
}
