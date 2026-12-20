<?php
declare(strict_types = 1);

namespace Tests\App\Media;

use App\Media\FrameGrabber;
use App\Media\MediaKind;
use PHPUnit\Framework\TestCase;

/**
 * Against the real ffmpeg, when there is one: the arguments are the part most
 * likely to be wrong, and a mock would only repeat them back.
 */
class FrameGrabberTest extends TestCase
{
    /** @var string[] */
    private $made = [];

    public function tearDown()
    {
        foreach ($this->made as $file) {
            @unlink($file);
        }
    }

    public function testNoFfmpegMeansNoFrameRatherThanAnError()
    {
        $grabber = new FrameGrabber('/nonexistent/ffmpeg');

        $this->assertFalse($grabber->isAvailable());
        $this->assertNull($grabber->grab(__FILE__, MediaKind::VIDEO, 10));
    }

    public function testAMissingFileIsNoFrame()
    {
        $this->assertNull((new FrameGrabber())->grab('/nonexistent/clip.mp4', MediaKind::VIDEO, 10));
    }

    public function testAnImageIsNotAudioOrVideo()
    {
        $this->assertNull((new FrameGrabber())->grab(__FILE__, MediaKind::IMAGE, null));
    }

    public function testAStillIsTakenFromAVideo()
    {
        $video = $this->synthesise(['-f', 'lavfi', '-i', 'testsrc=duration=3:size=320x240:rate=10'], 'mp4');

        $frame = $this->track((new FrameGrabber())->grab($video, MediaKind::VIDEO, 3));

        $this->assertNotNull($frame);
        $this->assertSame("\xFF\xD8", substr((string) file_get_contents($frame), 0, 2), 'a JPEG');
        $this->assertSame([320, 240], array_slice(getimagesize($frame), 0, 2));
    }

    public function testAnAnamorphicVideoGivesAStillAtItsDisplayShape()
    {
        // 720x576 stored, 64:45 pixels: shown at 1024x576, which is 16:9.
        $video = $this->synthesise([
            '-f', 'lavfi', '-i', 'testsrc=duration=2:size=720x576:rate=10',
            '-vf', 'setsar=64/45',
        ], 'mp4');

        $frame = $this->track((new FrameGrabber())->grab($video, MediaKind::VIDEO, 2));

        $this->assertNotNull($frame);
        $this->assertSame([1024, 576], array_slice(getimagesize($frame), 0, 2));
    }

    public function testAVideoShorterThanTheSeekStillGivesAFrame()
    {
        $video = $this->synthesise(['-f', 'lavfi', '-i', 'testsrc=duration=1:size=160x120:rate=10'], 'mp4');

        // A claimed duration far longer than the real one puts the seek past the end.
        $this->assertNotNull($this->track((new FrameGrabber())->grab($video, MediaKind::VIDEO, 600)));
    }

    public function testAudioWithoutArtworkGivesNoFrame()
    {
        $audio = $this->synthesise(['-f', 'lavfi', '-i', 'sine=duration=1'], 'm4a');

        $this->assertNull((new FrameGrabber())->grab($audio, MediaKind::AUDIO, 1));
    }

    /** @param string[] $input */
    private function synthesise(array $input, string $extension): string
    {
        if (!(new FrameGrabber())->isAvailable()) {
            $this->markTestSkipped('ffmpeg is not installed here.');
        }

        $out = sys_get_temp_dir() . '/frame-grabber-test-' . bin2hex(random_bytes(6)) . '.' . $extension;
        $this->made[] = $out;
        $process = proc_open(
            array_merge(['ffmpeg', '-nostdin', '-loglevel', 'error'], $input, ['-y', $out]),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        $this->assertSame(0, proc_close($process), 'could not make a test file');

        return $out;
    }

    private function track(?string $file): ?string
    {
        if ($file !== null) {
            $this->made[] = $file;
        }

        return $file;
    }
}
