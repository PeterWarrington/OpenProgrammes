<?php
declare(strict_types = 1);

namespace Tests\App\Media;

use App\Media\MediaKind;
use PHPUnit\Framework\TestCase;

class MediaKindTest extends TestCase
{
    /** @dataProvider extensionProvider */
    public function testExtensionsMapToAKindAndAType(string $extension, ?string $kind, ?string $mimeType)
    {
        $this->assertSame($kind, MediaKind::kindForExtension($extension));
        $this->assertSame($mimeType, MediaKind::mimeTypeForExtension($extension));
    }

    public function extensionProvider(): array
    {
        return [
            'mp3' => ['mp3', MediaKind::AUDIO, 'audio/mpeg'],
            'm4a' => ['m4a', MediaKind::AUDIO, 'audio/mp4'],
            'mp4' => ['mp4', MediaKind::VIDEO, 'video/mp4'],
            'webm' => ['webm', MediaKind::VIDEO, 'video/webm'],
            'jpg' => ['jpg', MediaKind::IMAGE, 'image/jpeg'],
            'uppercase is accepted' => ['MP3', MediaKind::AUDIO, 'audio/mpeg'],
            'unknown' => ['exe', null, null],
            // An uploaded SVG would be a script-bearing document served from
            // this origin, so it is deliberately not an accepted image.
            'svg is refused' => ['svg', null, null],
            'php is refused' => ['php', null, null],
        ];
    }

    /**
     * The URL a stored file is served at is built from its Content-Type, so
     * the two directions have to agree.
     *
     * @dataProvider roundTripProvider
     */
    public function testExtensionAndMimeTypeRoundTrip(string $extension)
    {
        $mimeType = MediaKind::mimeTypeForExtension($extension);
        $this->assertNotNull($mimeType);
        $this->assertSame($mimeType, MediaKind::mimeTypeForExtension(MediaKind::extensionForMimeType($mimeType)));
    }

    public function roundTripProvider(): array
    {
        return [['mp3'], ['m4a'], ['mp4'], ['webm'], ['jpg'], ['png']];
    }

    public function testOnlyAudioAndVideoAreAudioVisual()
    {
        $this->assertTrue(MediaKind::isAudioVisual(MediaKind::AUDIO));
        $this->assertTrue(MediaKind::isAudioVisual(MediaKind::VIDEO));
        $this->assertFalse(MediaKind::isAudioVisual(MediaKind::IMAGE));
    }

    public function testKindsAreRecognised()
    {
        foreach (MediaKind::all() as $kind) {
            $this->assertTrue(MediaKind::isKind($kind));
            $this->assertNotEmpty(MediaKind::typesFor($kind));
        }
        $this->assertFalse(MediaKind::isKind('document'));
        $this->assertSame([], MediaKind::typesFor('document'));
    }
}
