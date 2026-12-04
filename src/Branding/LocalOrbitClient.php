<?php
declare(strict_types = 1);

namespace App\Branding;

use BBC\BrandingClient\Orbit;
use BBC\BrandingClient\OrbitClient;
use GuzzleHttp\Client;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Orbit emits nothing.
 *
 * There were two page-furniture services upstream: orbit (the global
 * masthead, search and footer, shared across every site) and branding
 * (per-network colours, typography and the per-programme strip). Both injected
 * markup into <head> and around <body>.
 *
 * This site keeps ALL of its chrome in branding (App\Branding\SiteChrome) and
 * has orbit contribute nothing. Splitting a masthead across two providers buys
 * nothing when both are local, and branding is already the half the templates
 * consult for colours, language and the programme placeholders - so that is
 * where the masthead and footer live. Anything orbit used to smuggle in
 * alongside its markup (RequireJS, most notably) is emitted by the branding
 * head instead.
 *
 * The class stays rather than being deleted because `orb.getHead()`,
 * `orb.getBodyfirst()` and `orb.getBodylast()` are called unconditionally by
 * the base templates, and OrbitClient is a constructor typehint in
 * App\Controller\ExceptionController. It replaces BBC\BrandingClient
 * \OrbitStubClient, which printed visible `<orbit-head>` /
 * `<orbit-request-params data-values="...">` debug markup into every page.
 */
class LocalOrbitClient extends OrbitClient
{
    public function __construct(
        Client $client = null,
        CacheItemPoolInterface $cache = null,
        array $options = []
    ) {
    }

    public function getContent(array $requestParams = [], array $templateParams = []): Orbit
    {
        return new Orbit('', '', '');
    }

    /** Nothing is cached, so there is nothing to flush. */
    public function setFlushCacheItems(bool $flushCacheItems): void
    {
    }
}
