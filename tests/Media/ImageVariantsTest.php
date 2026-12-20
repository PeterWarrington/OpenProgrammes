<?php
declare(strict_types = 1);

namespace Tests\App\Media;

use App\Media\Entity\Media;
use App\Media\ImageVariants;
use App\Media\MediaKind;
use App\Media\MediaStorage;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

/**
 * Against the real ffmpeg, when there is one: the filter chains are the part
 * most likely to be wrong, and only real output shows whether they are.
 */
class ImageVariantsTest extends TestCase
{
    /** @var string */
    private $root;

    /** @var MediaStorage */
    private $storage;

    public function setUp()
    {
        $this->root = sys_get_temp_dir() . '/image-variants-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
        $this->storage = new MediaStorage($this->root);
    }

    public function tearDown()
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @dataProvider recipes */
    public function testEachRecipeIsParsed(string $recipe, ?array $expected)
    {
        $this->assertSame($expected, ImageVariants::parse($recipe));
    }

    public function recipes(): array
    {
        return [
            'box' => ['240x135', ['width' => 240, 'height' => 135, 'bounded' => false]],
            'bounded' => ['640x360_b', ['width' => 640, 'height' => 360, 'bounded' => true]],
            'width only' => ['640xn', ['width' => 640, 'height' => null, 'bounded' => false]],
            'bounded needs a height' => ['640xn_b', null],
            'zero' => ['0x0', null],
            'nonsense' => ['enormous', null],
            'a path' => ['../../etc', null],
        ];
    }

    public function testABoxIsFilledExactlyWhateverTheSourceShape()
    {
        // Portrait, like a phone video's still: the case that broke the cards.
        $media = $this->picture(1080, 1920, 'jpg');

        $path = $this->variants()->pathFor($media, '240x135');

        $this->assertNotNull($path);
        $this->assertSame([240, 135], $this->size($path));
    }

    public function testABoundedBoxIsExactAndLetterboxed()
    {
        $media = $this->picture(500, 500, 'png');

        $path = $this->variants()->pathFor($media, '320x180_b');

        $this->assertSame([320, 180], $this->size($path));
    }

    public function testWidthOnlyKeepsTheShapeAndNeverEnlarges()
    {
        $media = $this->picture(400, 300, 'jpg');

        $this->assertSame([200, 150], $this->size($this->variants()->pathFor($media, '200xn')));
        $this->assertSame([400, 300], $this->size($this->variants()->pathFor($media, '976xn')));
    }

    public function testAnAnimatedGifStaysAnimated()
    {
        $media = $this->picture(320, 240, 'gif', 5);

        $path = $this->variants()->pathFor($media, '160x90');

        $this->assertSame([160, 90], $this->size($path));
        $this->assertGreaterThan(1, $this->frames($path));
    }

    public function testAVariantIsMadeOnceAndThenReused()
    {
        $media = $this->picture(640, 480, 'jpg');
        $first = $this->variants()->pathFor($media, '320x180');
        $absolute = $this->root . '/' . $first;
        touch($absolute, 1000000000);
        clearstatcache();

        $second = $this->variants()->pathFor($media, '320x180');

        $this->assertSame($first, $second);
        $this->assertSame(1000000000, filemtime($absolute), 'it was made again');
    }

    public function testNoFfmpegMeansTheOriginal()
    {
        $media = $this->picture(640, 480, 'jpg');

        $this->assertNull((new ImageVariants($this->storage, '/nonexistent/ffmpeg'))->pathFor($media, '320x180'));
    }

    public function testAnUnreadableFileMeansTheOriginal()
    {
        $path = $this->storage->store($this->write('broken.jpg', str_repeat('x', 512)), MediaKind::IMAGE, 'jpg');
        $media = new Media(MediaKind::IMAGE, $path, 'image/jpeg', 512, 'broken.jpg');

        $this->assertNull($this->requireFfmpeg()->pathFor($media, '320x180'));
        $this->assertSame([], glob($this->root . '/variants/320x180/.*.jpg') ?: [], 'a temp file was left behind');
    }

    public function testOnlyPicturesHaveVariants()
    {
        $media = new Media(MediaKind::AUDIO, 'audio/aa/x.mp3', 'audio/mpeg', 1, 'x.mp3');

        $this->assertNull((new ImageVariants($this->storage))->pathFor($media, '320x180'));
    }

    // ---------------------------------------------------------------------

    private function variants(): ImageVariants
    {
        return $this->requireFfmpeg();
    }

    private function requireFfmpeg(): ImageVariants
    {
        $variants = new ImageVariants($this->storage);
        if (!(new \App\Media\FrameGrabber())->isAvailable()) {
            $this->markTestSkipped('ffmpeg is not installed here.');
        }

        return $variants;
    }

    private function picture(int $width, int $height, string $extension, int $frames = 1): Media
    {
        $this->requireFfmpeg();
        $source = $this->root . '/source-' . bin2hex(random_bytes(4)) . '.' . $extension;
        $rate = $frames > 1 ? 5 : 1;
        exec(sprintf(
            'ffmpeg -nostdin -loglevel error -f lavfi -i %s -frames:v %d -y %s',
            escapeshellarg(sprintf('testsrc=size=%dx%d:rate=%d', $width, $height, $rate)),
            $frames,
            escapeshellarg($source)
        ), $output, $status);
        $this->assertSame(0, $status, 'could not make a test picture');

        $path = $this->storage->store(new SplFileInfo($source), MediaKind::IMAGE, $extension);

        return new Media(MediaKind::IMAGE, $path, 'image/' . $extension, (int) filesize($source), basename($source));
    }

    private function write(string $name, string $contents): SplFileInfo
    {
        $path = $this->root . '/' . $name;
        file_put_contents($path, $contents);

        return new SplFileInfo($path);
    }

    /** @return int[] */
    private function size(?string $relative): array
    {
        $this->assertNotNull($relative, 'no variant was made');

        return array_slice(getimagesize($this->root . '/' . $relative), 0, 2);
    }

    private function frames(string $relative): int
    {
        exec(sprintf(
            'ffprobe -v error -count_frames -select_streams v:0 -show_entries stream=nb_read_frames -of csv=p=0 %s',
            escapeshellarg($this->root . '/' . $relative)
        ), $output);

        return (int) ($output[0] ?? 0);
    }
}
