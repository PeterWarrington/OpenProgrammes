<?php
declare(strict_types = 1);

namespace App\Controller;

use App\Media\MediaLibrary;
use App\Media\MediaResponder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves uploaded images.
 *
 * Images are addressed as /images/ic/{recipe}/{filename} - the shape an
 * external image-resizing service used to answer, kept so that every image
 * presenter (see App\Branding\ImageUrlBuilder) stays as it is. A recipe is
 * `320x180`, `320x180_b` (bounded) or `320xn` (height from the source);
 * {filename} is `{image pid}.{ext}` and is the key an uploaded image is stored
 * under (App\Media\MediaUploader::attachToImage()).
 *
 * ## Resizing
 *
 * There is none. This PHP has neither gd nor imagick (see `php -m` in the
 * application image), so there is nothing to resample with: a recipe is parsed
 * and then the *original* bytes are served for every recipe of a given file.
 * That is correct but not cheap - a 3000px original is sent to a slot asking
 * for 320px - and the pages compensate only in that every presenter emits
 * `srcset`/`sizes`, so a browser at least picks one size rather than several.
 *
 * To add real resizing: install gd in local/Dockerfile, then derive a variant
 * per recipe in the media store next to the original (the recipe belongs in
 * the derived file's name) and serve that, falling back to the original when
 * the variant cannot be produced. Nothing outside this action and
 * App\Media\MediaStorage has to change for that, and no URL changes.
 *
 * ## No upload yet
 *
 * An image with no uploaded file answers with a flat placeholder SVG at the
 * requested aspect ratio, as this action did for every image before uploads
 * existed. That keeps page layout honest for seeded or imported metadata that
 * has image pids but no files - a column of broken-image glyphs would make
 * every such page look broken instead.
 */
class ImageController
{
    /** Same surface the stylesheets use for an empty media box. */
    /**
     * The holding image, for a picture row with no file behind it.
     *
     * ===================== IT HAS TO LOOK LIKE A PICTURE ==================
     *
     * It used to be a flat `#2b2b2b` rectangle - `$theme-surface-subtle`,
     * one step off the page background. On a dark page that is very nearly
     * invisible, and the reported symptom was "the page has no image": a
     * programme with no picture looked like a programme whose picture had
     * failed to load, or like a hole in the layout.
     *
     * It is now the same surface with a 1px keyline around it and a picture
     * glyph in the middle, which is a HOLDING IMAGE rather than a gap. The
     * values are the palette's own (src/Branding/Css/_palette.scss) because
     * this is an SVG served from PHP and cannot reach a CSS custom property;
     * they are the only duplicate of them outside PaletteReader, and the
     * reason is that the file is not a stylesheet.
     *
     * This matters more than it looks: the seed attaches NO pictures at all
     * any more, so every programme a fresh installation has is served from
     * here until somebody uploads something.
     */
    private const PLACEHOLDER_FILL = '#2b2b2b';
    private const PLACEHOLDER_KEYLINE = '#4b4949';
    private const PLACEHOLDER_GLYPH = '#6b6868';

    private const DEFAULT_SIZE = 320;

    public function __invoke(
        Request $request,
        MediaLibrary $mediaLibrary,
        MediaResponder $responder,
        string $recipe,
        string $filename
    ): Response {
        $media = $mediaLibrary->findImageByFilename($filename);

        // ===================== THE EXTENSION IS ADVISORY ==================
        //
        // The exact filename wins, so nothing that was already right
        // changes. But three callers have only a PID and have to assume an
        // extension - a content block stores a pid, a promotion's picture is
        // a pid, and App\DsShared\Utilities\Image\ImagePresenter is
        // constructed with a pid string and no services - and all three
        // assumed `.jpg`. A PNG therefore rendered correctly on a programme
        // page (where ImageEntityPresenter asks the Image entity for its own
        // URL) and as a flat placeholder everywhere else.
        //
        // Falling back to the pid fixes every one of those at once, and is
        // honest rather than lenient: the pid is the picture's identity, the
        // extension is not, and nothing here resamples or converts anything -
        // the original bytes are served for every recipe, with the stored
        // mime type. See App\Media\MediaRepository::findImageByPid().
        if ($media === null) {
            $media = $mediaLibrary->findImageByPid($this->pidFrom($filename));
        }

        if ($media !== null) {
            return $responder->serve($request, $media);
        }

        return $this->placeholder($recipe);
    }

    /**
     * The pid part of `{pid}.{ext}`.
     *
     * Restricted to what a pid can be rather than "everything before the
     * dot": this value reaches a LIKE pattern, and a filename is the one
     * part of the URL a request chooses freely.
     */
    private function pidFrom(string $filename): string
    {
        $pid = (string) pathinfo($filename, PATHINFO_FILENAME);

        return preg_match('/^[0-9a-z]{1,15}$/', $pid) === 1 ? $pid : '';
    }

    private function placeholder(string $recipe): Response
    {
        [$width, $height] = $this->parseRecipe($recipe);

        // A picture glyph, sized off the shorter edge and centred, with the
        // keyline inset by half a pixel so a 1px stroke lands on the pixel
        // grid rather than straddling it. Flat shapes only: no gradient and
        // no shadow, per docs/design-tokens.md.
        $short = min($width, $height);
        $glyph = max(16, (int) round($short * 0.22));
        $cx = $width / 2;
        $cy = $height / 2;

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%2$d" viewBox="0 0 %1$d %2$d" role="presentation">'
            . '<rect width="%1$d" height="%2$d" fill="%3$s"/>'
            . '<rect x="0.5" y="0.5" width="%4$s" height="%5$s" fill="none" stroke="%6$s" stroke-width="1"/>'
            . '<rect x="%7$s" y="%8$s" width="%9$d" height="%10$d" fill="none" stroke="%11$s" stroke-width="2"/>'
            . '<circle cx="%12$s" cy="%13$s" r="%14$s" fill="%11$s"/>'
            . '<path d="M %15$s %16$s L %17$s %18$s L %19$s %20$s Z" fill="%11$s"/>'
            . '</svg>',
            $width,
            $height,
            self::PLACEHOLDER_FILL,
            // the keyline
            $this->svgNumber($width - 1),
            $this->svgNumber($height - 1),
            self::PLACEHOLDER_KEYLINE,
            // the glyph's frame
            $this->svgNumber($cx - $glyph * 0.7),
            $this->svgNumber($cy - $glyph * 0.5),
            (int) round($glyph * 1.4),
            $glyph,
            self::PLACEHOLDER_GLYPH,
            // a sun, and a hill
            $this->svgNumber($cx - $glyph * 0.35),
            $this->svgNumber($cy - $glyph * 0.18),
            $this->svgNumber($glyph * 0.11),
            $this->svgNumber($cx - $glyph * 0.5),
            $this->svgNumber($cy + $glyph * 0.46),
            $this->svgNumber($cx - $glyph * 0.05),
            $this->svgNumber($cy - $glyph * 0.1),
            $this->svgNumber($cx + $glyph * 0.45),
            $this->svgNumber($cy + $glyph * 0.46)
        );

        return new Response($svg, 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * A number in an SVG attribute: at most two decimals, and no trailing
     * ".00", so the markup stays short and byte-identical between renders.
     */
    private function svgNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * @return int[] [width, height]
     */
    private function parseRecipe(string $recipe): array
    {
        if (!preg_match('/^(\d{1,4})x(\d{1,4}|n)(_b)?$/', $recipe, $matches)) {
            return [self::DEFAULT_SIZE, self::DEFAULT_SIZE];
        }

        $width = (int) $matches[1];
        // `n` means "whatever height the source image is". 16x9 is the ratio
        // the templates ask for by default, so it is the honest guess.
        $height = $matches[2] === 'n' ? (int) round($width * 9 / 16) : (int) $matches[2];

        return [max($width, 1), max($height, 1)];
    }
}
