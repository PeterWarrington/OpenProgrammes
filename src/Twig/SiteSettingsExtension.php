<?php
declare(strict_types = 1);

namespace App\Twig;

use App\Site\SiteSettings;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;

/**
 * The brand_* Twig globals, from App\Site\SiteSettings.
 *
 * They used to be `globals:` in config/packages/twig.yaml, bound straight to
 * the parameters - which made them compile-time constants that an editor
 * could not change. Read from SiteSettings instead, a value stored at
 * /admin/site overrides the parameter and a blank one falls back to it, and
 * templates still say {{ brand_name }}.
 *
 * Twig asks for globals when it first renders in a request, so this is one
 * settings read per request, shared with SiteChrome through the same
 * memoised service.
 */
class SiteSettingsExtension extends AbstractExtension implements GlobalsInterface
{
    /** @var SiteSettings */
    private $settings;

    public function __construct(SiteSettings $settings)
    {
        $this->settings = $settings;
    }

    public function getGlobals(): array
    {
        $brand = $this->settings->brand();

        return [
            'brand_name' => $brand['name'],
            'brand_short_name' => $brand['shortName'],
            'brand_tagline' => $brand['tagline'],
            'brand_url' => $brand['url'],
        ];
    }
}
