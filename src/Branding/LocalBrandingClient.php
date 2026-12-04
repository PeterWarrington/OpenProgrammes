<?php
declare(strict_types = 1);

namespace App\Branding;

use BBC\BrandingClient\Branding;
use BBC\BrandingClient\BrandingClient;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;

/**
 * Serves this site's own branding, locally.
 *
 * `app.branding_client.class` used to point at BBC\BrandingClient
 * \BrandingStubClient, which answered every request with literal
 * `<branding-head/>` placeholders and `['body' => ['bg' => '#eeeeee']]`. That
 * is why all 52 `br-*` classes were inert and the site rendered unstyled.
 *
 * There is no branding web service to talk to and nothing to cache, so the
 * guzzle client and cache pool the service definition passes in are accepted
 * and ignored - the signature is kept compatible with the stub and the real
 * client so the parameter can be pointed back at either.
 *
 * $projectId and $themeVersionId are likewise ignored. Upstream they selected
 * a per-network theme ('br-00001' and friends) and a preview version; this
 * site has one theme, defined in src/Branding/Css/_palette.scss.
 */
class LocalBrandingClient extends BrandingClient
{
    /** @var SiteChrome */
    private $siteChrome;

    public function __construct(
        Client $client = null,
        CacheItemPoolInterface $cache = null,
        array $options = [],
        SiteChrome $siteChrome = null
    ) {
        if ($siteChrome === null) {
            throw new RuntimeException(sprintf(
                '%s requires a SiteChrome; check the fourth argument of the BBC\BrandingClient\BrandingClient service definition in config/services.yaml',
                self::class
            ));
        }

        $this->siteChrome = $siteChrome;
    }

    /**
     * @param string $projectId
     * @param string|null $themeVersionId
     */
    public function getContent($projectId, $themeVersionId = null): Branding
    {
        return $this->siteChrome->getBranding();
    }

    /**
     * @param string $projectId
     * @param string|null $themeVersionId
     */
    public function getContentAsync($projectId, $themeVersionId = null): PromiseInterface
    {
        return new FulfilledPromise($this->getContent($projectId, $themeVersionId));
    }

    /**
     * Nothing is cached, so there is nothing to flush. The parameter is
     * untyped to match BrandingClient's own signature.
     *
     * @param bool $flushCacheItems
     */
    public function setFlushCacheItems($flushCacheItems): void
    {
    }
}
