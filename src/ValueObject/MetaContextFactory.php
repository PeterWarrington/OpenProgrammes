<?php
declare(strict_types = 1);

namespace App\ValueObject;

use App\Site\SiteSettings;

/**
 * The one place the broadcaster's name reaches a MetaContext.
 *
 * MetaContext decides two things that used to be hardcoded as "BBC": the
 * `<title>` prefix for a programme with no network, and the social-card image
 * for a page whose subject has no image of its own. Both are now the
 * `brand_name` parameter, and a value object cannot read a parameter.
 *
 * It is a factory rather than a constructor argument on every controller
 * because `new MetaContext(...)` happens in App\Controller\BaseController,
 * which some seventy controllers extend without calling a parent constructor:
 * giving it a constructor argument would mean editing all of them. Instead
 * BaseController asks the container for this (see getSubscribedServices()),
 * which is how it already gets the branding client and the translations.
 *
 * The brand name is App\Site\SiteSettings', read when a page asks for its
 * context rather than at construction, so a name set at /admin/site is the
 * page-title prefix too.
 */
class MetaContextFactory
{
    /** @var SiteSettings */
    private $settings;

    public function __construct(SiteSettings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * @param mixed $context               a CoreEntity, a Service, or null
     * @param mixed $overriddenDescription
     */
    public function create(
        $context = null,
        string $canonicalUrl = '',
        bool $metaNoIndex = false,
        $overriddenDescription = null
    ): MetaContext {
        return new MetaContext(
            $context,
            $canonicalUrl,
            $metaNoIndex,
            $overriddenDescription,
            $this->settings->brandName()
        );
    }
}
