<?php
declare(strict_types = 1);

namespace App\Media;

/**
 * The three kinds of file this application stores, and the file types each
 * kind accepts.
 *
 * Audio and video are what the HTML5 player puts in an <audio>/<video> tag and
 * what a podcast enclosure points at; images are what /images/ic/{recipe}/...
 * serves. The allow-lists are the whole of the upload policy: a file whose
 * extension is not a key here cannot be stored, and the value is the
 * Content-Type it is served with, so the browser is never asked to sniff.
 *
 * Extension decides the served type rather than the sniffed magic bytes,
 * because container formats are routinely mis-sniffed (an .m4a is reported as
 * video/mp4, an .ogv as application/ogg) and the tag that plays the file is
 * chosen from this type. The sniffed type still has to belong to the same
 * top-level family - see MediaUploader::validate().
 */
final class MediaKind
{
    public const AUDIO = 'audio';
    public const VIDEO = 'video';
    public const IMAGE = 'image';

    private const TYPES = [
        self::AUDIO => [
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'aac' => 'audio/aac',
            'oga' => 'audio/ogg',
            'ogg' => 'audio/ogg',
            'opus' => 'audio/ogg',
            'flac' => 'audio/flac',
            'wav' => 'audio/wav',
        ],
        self::VIDEO => [
            'mp4' => 'video/mp4',
            'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'ogv' => 'video/ogg',
            'mov' => 'video/quicktime',
        ],
        // No SVG. Images are served inline from this origin, and an SVG is a
        // script-bearing document: one uploaded image would be able to act as
        // the site.
        self::IMAGE => [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
        ],
    ];

    private function __construct()
    {
    }

    /**
     * @return string[] audio, video, image
     */
    public static function all(): array
    {
        return array_keys(self::TYPES);
    }

    public static function isKind(string $kind): bool
    {
        return isset(self::TYPES[$kind]);
    }

    /**
     * Playable in an <audio> or <video> tag, i.e. attachable to a Version.
     */
    public static function isAudioVisual(string $kind): bool
    {
        return $kind === self::AUDIO || $kind === self::VIDEO;
    }

    /**
     * Every accepted extension for a kind, mapped to the Content-Type it is
     * served with. This is what an upload form shows as its accept list.
     *
     * @return string[] extension => mime type
     */
    public static function typesFor(string $kind): array
    {
        return self::TYPES[$kind] ?? [];
    }

    /**
     * The kind an extension belongs to, or null if it is not accepted.
     */
    public static function kindForExtension(string $extension): ?string
    {
        $extension = strtolower($extension);
        foreach (self::TYPES as $kind => $types) {
            if (isset($types[$extension])) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * The Content-Type an extension is served with, or null if not accepted.
     */
    public static function mimeTypeForExtension(string $extension): ?string
    {
        $extension = strtolower($extension);
        foreach (self::TYPES as $types) {
            if (isset($types[$extension])) {
                return $types[$extension];
            }
        }

        return null;
    }

    /**
     * The canonical extension for a stored Content-Type - the reverse of
     * mimeTypeForExtension(), used to build the URL a stored file is served
     * at.
     */
    public static function extensionForMimeType(string $mimeType): ?string
    {
        foreach (self::TYPES as $types) {
            $extension = array_search($mimeType, $types, true);
            if ($extension !== false) {
                return (string) $extension;
            }
        }

        return null;
    }
}
