<?php
declare(strict_types = 1);

namespace App\Media;

use App\Media\Entity\Media;

/**
 * An uploaded picture at the size and shape a recipe asks for.
 *
 * Every image URL names a recipe - /images/ic/{recipe}/{pid}.{ext} - and the
 * templates lay out around it: a `240x135` slot in a list of clips is a 16:9
 * card. Serving the original for every recipe (which is what happened before
 * this) meant a portrait phone still or a square cover went into that card at
 * its own shape, so a list of cards had as many heights as it had pictures,
 * and an 80px thumbnail cost the full-size file.
 *
 *   320x180    exactly 320x180: scaled to COVER the box, then centre-cropped.
 *              What every card, list and promotion slot expects.
 *   320x180_b  exactly 320x180, BOUNDED: scaled to fit inside the box and
 *              letterboxed with the page background, so nothing is cut off.
 *   320xn      320 wide, the source's own shape. Never enlarged.
 *
 * ===================== DERIVED ONCE, KEPT FOREVER =========================
 *
 * A variant is made on first request and stored next to the originals, at
 * `variants/{recipe}/{original's stored name}`. The original's stored name is
 * its content hash (App\Media\MediaStorage::store()), so a variant can never
 * go stale: a new upload is a new hash and a new variant. That is also why
 * the response can keep the year-long cache lifetime the originals have.
 *
 * ===================== NEVER WORSE THAN BEFORE ============================
 *
 * Anything that stops a variant being made - no ffmpeg, a file ffmpeg cannot
 * read, a recipe that is not one of the three - is `null`, and the caller
 * serves the original exactly as it always did. A slow first request for a
 * picture is the only cost; a broken picture is never one.
 *
 * ffmpeg rather than gd: it is already in the application image for
 * App\Media\FrameGrabber, and it keeps an animated GIF animated.
 */
class ImageVariants
{
    private const VARIANT_DIRECTORY = 'variants';

    /** The letterbox colour for a bounded recipe: the page background. */
    private const BOUNDED_FILL = '0x212121';

    /** @var MediaStorage */
    private $storage;

    /** @var Ffmpeg */
    private $ffmpeg;

    public function __construct(MediaStorage $storage, string $ffmpegBinary = 'ffmpeg')
    {
        $this->storage = $storage;
        $this->ffmpeg = new Ffmpeg($ffmpegBinary);
    }

    /**
     * The stored path (relative to the media store, like Media::getPath()) of
     * $media at $recipe, making it if need be. Null means "serve the original".
     */
    public function pathFor(Media $media, string $recipe): ?string
    {
        $geometry = self::parse($recipe);
        if ($geometry === null || $media->getKind() !== MediaKind::IMAGE) {
            return null;
        }

        $relative = self::VARIANT_DIRECTORY . '/' . $recipe . '/' . basename($media->getPath());
        $destination = $this->storage->getRootPath() . '/' . $relative;

        if (is_file($destination) && filesize($destination) > 0) {
            return $relative;
        }

        if (!$this->ffmpeg->isAvailable() || !$this->storage->exists($media)) {
            return null;
        }

        $directory = dirname($destination);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return null;
        }

        // A sibling temp name that keeps the extension, because ffmpeg picks
        // the output format from it; renamed into place only when complete,
        // so a half-written variant is never served.
        $extension = strtolower(pathinfo($destination, PATHINFO_EXTENSION));
        $temp = $directory . '/.' . bin2hex(random_bytes(6)) . '.' . $extension;

        $made = $this->ffmpeg->run(array_merge(
            ['-i', $this->storage->absolutePath($media)],
            $this->filterArguments($geometry, $extension),
            $this->encoderArguments($extension),
            ['-y', $temp]
        ));

        if (!$made || !is_file($temp) || filesize($temp) === 0 || !@rename($temp, $destination)) {
            @unlink($temp);

            return null;
        }
        @chmod($destination, 0664);

        return $relative;
    }

    /**
     * @return array{width:int,height:?int,bounded:bool}|null null for anything
     *         that is not one of the three recipe shapes
     */
    public static function parse(string $recipe): ?array
    {
        if (!preg_match('/^(\d{1,4})x(\d{1,4}|n)(_b)?$/', $recipe, $m)) {
            return null;
        }

        $width = (int) $m[1];
        $height = $m[2] === 'n' ? null : (int) $m[2];
        $bounded = ($m[3] ?? '') === '_b';

        if ($width < 1 || ($height !== null && $height < 1) || ($bounded && $height === null)) {
            return null;
        }

        return ['width' => $width, 'height' => $height, 'bounded' => $bounded];
    }

    /**
     * @param array{width:int,height:?int,bounded:bool} $geometry
     * @return string[]
     */
    private function filterArguments(array $geometry, string $extension): array
    {
        $w = $geometry['width'];
        $h = $geometry['height'];

        if ($h === null) {
            // Even dimensions, because some encoders insist on them.
            $chain = sprintf("scale='min(%d,iw)':-2", $w);
        } elseif ($geometry['bounded']) {
            $chain = sprintf(
                'scale=%1$d:%2$d:force_original_aspect_ratio=decrease,pad=%1$d:%2$d:(ow-iw)/2:(oh-ih)/2:color=%3$s',
                $w,
                $h,
                self::BOUNDED_FILL
            );
        } else {
            $chain = sprintf('scale=%1$d:%2$d:force_original_aspect_ratio=increase,crop=%1$d:%2$d', $w, $h);
        }

        if ($extension === 'gif') {
            // A palette made from the scaled frames, or the result is
            // dithered mud; and every frame, so an animation stays one.
            return ['-filter_complex', $chain . ',split[a][b];[a]palettegen[p];[b][p]paletteuse'];
        }

        // Single picture out of a single picture.
        return ['-vf', $chain, '-frames:v', '1'];
    }

    /** @return string[] */
    private function encoderArguments(string $extension): array
    {
        switch ($extension) {
            case 'jpg':
            case 'jpeg':
                return ['-q:v', '3'];
            case 'webp':
                return ['-quality', '80'];
            default:
                return [];
        }
    }
}
