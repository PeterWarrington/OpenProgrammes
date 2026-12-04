<?php
declare(strict_types=1);

namespace Tests\App\Controller\Media;

use Symfony\Bundle\FrameworkBundle\Client;
use Tests\App\BaseWebTestCase;

/**
 * /images/ic/{recipe}/{filename} - the URL shape every image presenter builds,
 * served from this application instead of an external image service.
 *
 * With no uploaded file for a filename the action answers with a flat
 * placeholder at the requested aspect ratio, so pages whose metadata has image
 * pids but no files still lay out. These assert the placeholder geometry,
 * because that is what the recipe is parsed for.
 */
class ImageControllerTest extends BaseWebTestCase
{
    /** @var Client */
    private $client;

    public function setUp()
    {
        $this->client = static::createClient();
    }

    /** @dataProvider recipeProvider */
    public function testPlaceholderMatchesTheRequestedRecipe(string $recipe, int $width, int $height)
    {
        $this->client->request('GET', '/images/ic/' . $recipe . '/p01vg679.jpg');

        $this->assertResponseStatusCode($this->client, 200);
        $response = $this->client->getResponse();
        $this->assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        $this->assertContains(sprintf('width="%d" height="%d"', $width, $height), $response->getContent());
    }

    public function recipeProvider(): array
    {
        return [
            'fixed size' => ['320x180', 320, 180],
            'bounded' => ['640x360_b', 640, 360],
            // `n` means "whatever height the source is", and 16x9 is what the
            // templates ask for by default.
            'height from source' => ['640xn', 640, 360],
            'square' => ['1600x1600', 1600, 1600],
        ];
    }

    public function testAFilenameThatIsNotAFilenameDoesNotRoute()
    {
        $this->client->request('GET', '/images/ic/320x180/..%2F..%2Fconfig%2Fparameters.yaml');

        $this->assertResponseStatusCode($this->client, 404);
    }

    public function testAnUnparseableRecipeDoesNotRoute()
    {
        $this->client->request('GET', '/images/ic/enormous/p01vg679.jpg');

        $this->assertResponseStatusCode($this->client, 404);
    }
}
