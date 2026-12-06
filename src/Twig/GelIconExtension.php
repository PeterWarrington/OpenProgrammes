<?php
declare(strict_types = 1);
namespace App\Twig;

use Psr\Log\LoggerInterface;
use Twig_Extension;
use Twig_Function;

class GelIconExtension extends Twig_Extension
{
    private $usedIcons = [];

    /** Icons already reported, so a page of forty does not log forty times. */
    private $missing = [];

    /** @var LoggerInterface|null */
    private $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     */
    public function getFunctions()
    {
        return [
            new Twig_Function('gelicons_source', [$this, 'gelIconsSource'], [
                'is_safe' => ['html'],
            ]),
            new Twig_Function('gelicon', [$this, 'gelIcon'], [
                'is_safe' => ['html'],
            ]),
        ];
    }

    public function gelIconsSource()
    {
        if (empty($this->usedIcons)) {
            return '';
        }
        $iconsSource = '<svg xmlns="http://www.w3.org/2000/svg" class="gelicons-source"><defs>';
        foreach ($this->usedIcons as $usedIcon) {
            $iconsSource .= $this->loadSvgSymbol($usedIcon['set'], $usedIcon['icon']);
        }
        $iconsSource .= '</defs></svg>';
        return $iconsSource;
    }

    public function gelIcon(string $set, string $icon, string $extraClasses = '')
    {
        $set = preg_replace('/[^A-Za-z0-9_-]/', '', $set);
        $icon = preg_replace('/[^A-Za-z0-9_-]/', '', $icon);
        $this->addIcon($set, $icon);
        $classes = 'gelicon ' . $extraClasses;
        $iconId = "#gelicon--$set--$icon";

        return '<svg tabindex="-1" aria-hidden="true" focusable="false" class="' . htmlspecialchars($classes, ENT_HTML5) . '"><use xlink:href="' . $iconId . '" /></svg>';
    }

    private function addIcon(string $set, string $icon): void
    {
        $key = "${set}|${icon}";
        if (!isset($this->usedIcons[$key])) {
            $this->usedIcons[$key] = ['set' => $set, 'icon' => $icon];
        }
    }

    /**
     * ONE MISSING ICON IS NOT A BROKEN SITE.
     *
     * `assets/gelicons` is GENERATED - 5,811 files, not in the repository,
     * made by `python3 local/make-gelicons.py` as the first-run instructions
     * say. Sixty templates ask for an icon, including the episode page and
     * the admin dashboard, and this used to throw when a file was not there:
     * a clone where that step was skipped, or where it half-finished because
     * the network dropped, answered 500 on nearly every page with
     * "…/core/duration.svg does not contain a valid svg" in the log and
     * nothing on the page.
     *
     * A missing icon is now a missing icon. The `<use>` that references it
     * renders nothing, which is a page with a gap in it rather than no page
     * at all, and the reason is logged once per icon.
     */
    private function loadSvgSymbol(string $set, string $icon): string
    {
        $path = dirname(dirname(__DIR__)) . join(DIRECTORY_SEPARATOR, ['', 'assets', 'gelicons', $set, $icon]) . '.svg';
        $contents = is_readable($path) ? file_get_contents($path) : false;
        if ($contents === false || trim($contents) === '') {
            if ($this->logger !== null && !isset($this->missing["$set|$icon"])) {
                $this->missing["$set|$icon"] = true;
                $this->logger->warning(sprintf(
                    'Icon %s/%s is missing from assets/gelicons, so it is not drawn. Generate '
                    . 'the icon set with `python3 local/make-gelicons.py`.',
                    $set,
                    $icon
                ));
            }

            return '';
        }

        return $contents;
    }
}
