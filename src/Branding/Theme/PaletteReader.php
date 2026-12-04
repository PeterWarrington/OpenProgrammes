<?php
declare(strict_types = 1);

namespace App\Branding\Theme;

/**
 * Reads the theme palette out of src/Branding/Css/_palette.scss.
 *
 * The palette has exactly one definition, and it is that Sass partial: it is
 * what every stylesheet compiles against and it is the one file you edit to
 * fork the theme. A handful of those colours also have to be reported from
 * PHP - Branding::getColours() is a public API that templates read (the
 * <meta name="theme-color"> in base_ds2013.html.twig, for one). Rather than
 * keep a second copy of the hexes here and let the two drift, we parse them
 * back out of the partial.
 *
 * The declarations we want are plain and one-per-line by convention:
 *
 *     $theme-accent: #15e2ce;
 *
 * Anything we cannot find falls back to DEFAULTS, so a malformed or missing
 * partial degrades to a sane dark theme rather than a 500.
 */
class PaletteReader
{
    private const RELATIVE_PATH = 'src/Branding/Css/_palette.scss';

    /**
     * Mirrors the partial only as a safety net for when the file cannot be
     * read. The partial is authoritative.
     */
    private const DEFAULTS = [
        'bg' => '#212121',
        'surface' => '#393737',
        'surface-subtle' => '#2b2b2b',
        'fg' => '#ffffff',
        'fg-muted' => '#bdbdbd',
        'accent' => '#15e2ce',
        'accent-hover' => '#6ff0e4',
        'accent-fg' => '#0b1f1d',
        'keyline' => '#4b4949',
        'keyline-strong' => '#ffffff',
        'quote-bar' => '#dce6f0',
        'code-fg' => '#b4d4e2',
    ];

    /** @var string */
    private $projectDir;

    /** @var string[]|null */
    private $colours;

    public function __construct(string $projectDir)
    {
        $this->projectDir = $projectDir;
    }

    public function get(string $name): string
    {
        $colours = $this->all();

        return $colours[$name] ?? (self::DEFAULTS[$name] ?? '#000000');
    }

    /**
     * @return string[] colour name (without the `$theme-` prefix) => value
     */
    public function all(): array
    {
        if ($this->colours !== null) {
            return $this->colours;
        }

        $this->colours = self::DEFAULTS;

        $path = $this->projectDir . '/' . self::RELATIVE_PATH;
        $contents = is_readable($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            return $this->colours;
        }

        // `$theme-<name>: <value>;` - values that are not a colour (the font
        // stacks, the measure) are matched too and simply never asked for.
        preg_match_all('/^\s*\$theme-([a-z0-9-]+)\s*:\s*([^;]+);/mi', $contents, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $this->colours[$match[1]] = trim($match[2]);
        }

        return $this->colours;
    }

    /**
     * The four branding palettes, in the shape Branding::getColours() returns.
     *
     * @return array<string, array<string, string>>
     */
    public function palettes(): array
    {
        return [
            'page' => [
                'bg' => $this->get('bg'),
                'text' => $this->get('fg'),
                'link' => $this->get('accent'),
                'linkhover' => $this->get('accent-hover'),
            ],
            'secondary' => [
                'bg' => $this->get('surface'),
                'text' => $this->get('fg'),
                'link' => $this->get('accent'),
                'linkhover' => $this->get('accent-hover'),
            ],
            'subtle' => [
                'bg' => $this->get('surface-subtle'),
                'text' => $this->get('fg'),
                'link' => $this->get('accent'),
                'linkhover' => $this->get('accent-hover'),
            ],
            'highlight' => [
                'bg' => $this->get('accent'),
                'text' => $this->get('accent-fg'),
                'link' => $this->get('accent-fg'),
                'linkhover' => $this->get('accent-fg'),
            ],
        ];
    }
}
