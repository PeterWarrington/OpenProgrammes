<?php
declare(strict_types = 1);

namespace RMP\Comscore;

/**
 * LOCAL DEV STUB for the private bbc/rmp-comscore package.
 *
 * It implements only the surface that this application touches:
 * construction from App\ValueObject\ComscoreAnalyticsLabels, and the four
 * getters plus setLabel() called by templates/base_ds_common_js_partial.html.twig.
 *
 * Analytics are not reported anywhere. Comscore is only instantiated for
 * international (World Service) networks, so most pages never touch this.
 */
class Comscore
{
    /** @var string */
    private $site;

    /** @var array */
    private $labels;

    public function __construct(string $site, array $data = [])
    {
        $this->site = $site;
        $this->labels = $data;
    }

    public function setLabel(string $key, $value): void
    {
        $this->labels[$key] = $value;
    }

    public function getLabel(string $key)
    {
        return $this->labels[$key] ?? null;
    }

    public function getLabels(): array
    {
        return $this->labels;
    }

    public function getSite(): string
    {
        return $this->site;
    }

    public function getBaseUrl(): string
    {
        return 'https://sb.scorecardresearch.com';
    }

    public function getScorecardUrl(): string
    {
        return $this->getBaseUrl() . '/beacon.js';
    }

    public function getTrackingUrl(): string
    {
        return $this->getBaseUrl() . '/p?' . http_build_query(
            array_filter($this->labels, function ($value) {
                return $value !== null && $value !== '';
            })
        );
    }
}
