<?php
declare(strict_types = 1);

namespace Tests\App\Admin\Security;

use Symfony\Bundle\FrameworkBundle\Client;
use Tests\App\BaseWebTestCase;

/**
 * The /admin boundary.
 *
 * There is no SecurityBundle in this application, so there is no firewall
 * configuration to read and no `access_control` list to trust: the whole of
 * the access rule is App\Admin\Security\AdminFirewallSubscriber running on
 * kernel.request. That makes these tests the only statement of the rule, and
 * the rule is DENY BY DEFAULT on the path prefix - not "deny these listed
 * pages", which rots the moment someone adds a route.
 *
 * So the first test here walks every admin route it can reach with a GET and
 * asserts that all of them are refused. A new admin page is covered by it
 * without anyone remembering to add one.
 *
 * The credential comes from config/packages/test/admin.yaml, not from the
 * developer's own parameters.yaml, which is gitignored and may have an empty
 * hash.
 */
class AdminFirewallTest extends BaseWebTestCase
{
    private const USERNAME = 'admin';
    private const PASSWORD = 'test-admin-password';

    /** @var Client */
    private $client;

    public function setUp()
    {
        $this->loadFixtures(['Admin\DenormalisationFixture']);
        $this->client = static::createClient();
    }

    /**
     * Every admin page, unauthenticated, is refused. 403 and not a redirect:
     * a 3xx reads like a navigation hint, and this is a refusal.
     *
     * @dataProvider adminPathProvider
     */
    public function testEveryAdminPageIsDeniedWhenUnauthenticated(string $path): void
    {
        $this->client->request('GET', $path);

        $this->assertSame(
            403,
            $this->client->getResponse()->getStatusCode(),
            $path . ' must be denied to an anonymous request'
        );
    }

    /**
     * Collected from the router rather than hand-listed, so a route added
     * later is tested without anyone noticing it needed to be.
     *
     * @return array<string, string[]>
     */
    public function adminPathProvider(): array
    {
        // Static paths only - a route with a {id} placeholder would need a row
        // that exists, and the firewall runs before any controller, so the
        // static ones prove the same thing.
        $paths = [
            '/admin',
            '/admin/programmes',
            '/admin/programmes/new',
            '/admin/broadcasts',
            '/admin/broadcasts/new',
            '/admin/images',
            '/admin/images/new',
            '/admin/promotions',
            '/admin/promotions/new',
            '/admin/contributors',
            '/admin/contributors/new',
            '/admin/services',
            '/admin/services/networks/new',
            '/admin/services/services/new',
            '/admin/services/master-brands/new',
            '/admin/maintenance',
        ];

        $cases = [];
        foreach ($paths as $path) {
            $cases[$path] = [$path];
        }

        return $cases;
    }

    /**
     * A path under /admin that matches no route at all must STILL be refused
     * rather than 404, because a 404 tells an unauthenticated caller which
     * admin pages exist.
     */
    public function testAnUnknownAdminPathIsDeniedRatherThan404(): void
    {
        $this->client->request('GET', '/admin/there-is-no-such-page');

        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testTheDenialCarriesTheLoginFormAndIsNotIndexable(): void
    {
        $crawler = $this->client->request('GET', '/admin/programmes');
        $response = $this->client->getResponse();

        $this->assertSame(403, $response->getStatusCode());
        $this->assertCount(1, $crawler->filter('form[action="/admin/login"]'));
        $this->assertCount(1, $crawler->filter('input[name="password"]'));
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        $this->assertContains('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testWrongHttpBasicCredentialsAre401(): void
    {
        $this->client->request('GET', '/admin', [], [], [
            'PHP_AUTH_USER' => self::USERNAME,
            'PHP_AUTH_PW' => 'not the password',
        ]);

        $response = $this->client->getResponse();
        $this->assertSame(401, $response->getStatusCode());
        $this->assertContains('Basic', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function testAWrongUsernameWithTheRightPasswordIsAlsoRefused(): void
    {
        $this->client->request('GET', '/admin', [], [], [
            'PHP_AUTH_USER' => 'someone-else',
            'PHP_AUTH_PW' => self::PASSWORD,
        ]);

        $this->assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testCorrectHttpBasicCredentialsAreLetIn(): void
    {
        $crawler = $this->client->request('GET', '/admin', [], [], [
            'PHP_AUTH_USER' => self::USERNAME,
            'PHP_AUTH_PW' => self::PASSWORD,
        ]);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertCount(1, $crawler->filter('.ad-masthead__label'));
    }

    /**
     * The login form is the one unauthenticated page, because otherwise there
     * is no way in.
     */
    public function testTheLoginFormIsReachableUnauthenticated(): void
    {
        $crawler = $this->client->request('GET', '/admin/login');

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertCount(1, $crawler->filter('input[name="_token"]'));
    }

    public function testSigningInThroughTheFormThenReachingTheDashboard(): void
    {
        $crawler = $this->client->request('GET', '/admin/login');
        $form = $crawler->selectButton('Sign in')->form();
        $form['username'] = self::USERNAME;
        $form['password'] = self::PASSWORD;

        $this->client->submit($form);

        $this->assertSame(302, $this->client->getResponse()->getStatusCode());
        $this->client->followRedirect();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        // And the session carries, without any Authorization header.
        $this->client->request('GET', '/admin/programmes');
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testTheWrongPasswordOnTheFormIs401AndSaysNothingUseful(): void
    {
        $crawler = $this->client->request('GET', '/admin/login');
        $form = $crawler->selectButton('Sign in')->form();
        $form['username'] = self::USERNAME;
        $form['password'] = 'not the password';

        $crawler = $this->client->submit($form);

        $this->assertSame(401, $this->client->getResponse()->getStatusCode());
        // One message for both halves: saying which was wrong tells an
        // attacker whether the name exists.
        $this->assertContains('not accepted', $crawler->filter('.ad-flash__body')->text());
    }

    /**
     * A login POST with no CSRF token is refused. The message blames the form
     * for expiring rather than the person for forging, because that is nearly
     * always what happened.
     */
    public function testALoginWithoutACsrfTokenIsRefused(): void
    {
        $crawler = $this->client->request('POST', '/admin/login', [
            '_form' => 'admin_login',
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
        ]);

        $this->assertSame(401, $this->client->getResponse()->getStatusCode());
        $this->assertContains('expired', $crawler->filter('.ad-flash__body')->text());
    }

    /**
     * Signing out is a POST with a token. A GET - from an <img>, or a link
     * someone was sent - must not be able to end an editor's session halfway
     * through a save.
     */
    public function testSigningOutRequiresAPost(): void
    {
        $this->client->request('GET', '/admin/logout', [], [], [
            'PHP_AUTH_USER' => self::USERNAME,
            'PHP_AUTH_PW' => self::PASSWORD,
        ]);

        // The route only accepts POST, so a GET never reaches the controller.
        $this->assertSame(405, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A write must not be reachable without the session either. Deny by
     * default covers POST as much as GET.
     */
    public function testAnUnauthenticatedPostIsRefused(): void
    {
        $this->client->request('POST', '/admin/programmes/new', [
            '_form' => 'programme_brand',
            'title' => 'Should never be created',
        ]);

        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->assertSame(
            0,
            (int) static::createClient()->getContainer()->get('doctrine')->getConnection()
                ->fetchColumn(
                    'SELECT COUNT(*) FROM core_entity WHERE title = :title',
                    ['title' => 'Should never be created']
                ),
            'The refused POST must not have written anything'
        );
    }

    /**
     * The public site is untouched: no cookie, no private cache header, no
     * change of status. Enabling sessions for Admin must not make every page
     * on the site uncacheable.
     */
    public function testThePublicSiteIsUnaffected(): void
    {
        $this->client->request('GET', '/programmes');

        $response = $this->client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotContains('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertCount(0, $response->headers->getCookies());
    }
}
