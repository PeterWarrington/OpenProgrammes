<?php

namespace App\Twig;

use Symfony\Component\Asset\Packages;
use Twig_Extension;
use Twig_Function;

/**
 * `get_network_logo(nid, size)` - the URL of a network's logo, or '' if there
 * is not one.
 *
 * ================== WHY THERE IS NO LIST OF NETWORK NAMES HERE ==============
 *
 * This used to hold an allow-list of ninety-odd network ids - the upstream
 * broadcaster's whole line-up - and return a URL for any nid on it, falling
 * back to a generic house logo for everything else. Both halves of that were
 * wrong for a catalogue that is not theirs: the list named networks this
 * installation does not have, and the fallback emitted an <img> for a file
 * that is not shipped, which renders as a broken-image glyph on every page
 * with a footer.
 *
 * Which logos exist is a function of which networks the catalogue has, so it
 * is a question about the filesystem and not about a list in code. A fork
 * ships a `{nid}.png` under `web/assets/images/logos/{112x63,64x36}/` for each
 * network it wants a logo for, and ships none for the rest. The callers emit
 * the network's NAME when this returns '', so a catalogue with no logo files
 * renders a clean wordmark footer rather than a row of broken images.
 *
 * One stat per nid+size per request, memoised, and only on the pages that
 * render a logo at all (the footer and the broadcast-event badges).
 */
class NetworkLogoExtension extends Twig_Extension
{
    /** The two sizes the templates ask for. 112x63 is the default. */
    private const SIZES = ['112x63', '64x36'];

    /**
     * @var Packages
     */
    private $packages;

    /** @var string absolute path of the document root */
    private $webRoot;

    /** @var array<string, string> nid+size => url, or '' for absent */
    private $resolved = [];

    public function __construct(
        Packages $packages,
        string $webRoot
    ) {
        $this->packages = $packages;
        $this->webRoot = rtrim($webRoot, '/');
    }

    /**
     * {@inheritdoc}
     */
    public function getFunctions(): array
    {
        return [
            new Twig_Function('get_network_logo', [$this, 'getNetworkLogo']),
        ];
    }

    public function getNetworkLogo(string $nid, string $size): string
    {
        if (!in_array($size, self::SIZES, true)) {
            $size = self::SIZES[0];
        }

        $key = $nid . '/' . $size;
        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        $this->resolved[$key] = '';

        // A nid is `^[0-9a-z_]+$` by the time it is stored, but this builds a
        // filesystem path out of it, so it is checked here too rather than
        // trusted.
        if (preg_match('/^[0-9a-z_]+$/', $nid)) {
            $path = 'images/logos/' . $size . '/' . $nid . '.png';
            $url = $this->packages->getUrl($path);
            if (is_file($this->webRoot . '/' . ltrim($url, '/'))) {
                $this->resolved[$key] = $url;
            }
        }

        return $this->resolved[$key];
    }
}
