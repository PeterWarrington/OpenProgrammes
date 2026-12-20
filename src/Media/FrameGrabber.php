<?php
declare(strict_types = 1);

namespace App\Media;

/**
 * A still picture out of an audio or video file, for a programme that has no
 * picture of its own.
 *
 *   VIDEO  ffmpeg's `thumbnail` filter looks at a run of frames a little way
 *          in and keeps the most representative one, which is what keeps a
 *          fade from black or a title card from becoming the picture.
 *   AUDIO  the cover art embedded in the file (an MP3's APIC frame, an M4A's
 *          covr atom), which ffmpeg exposes as a video stream. Audio with no
 *          artwork has nothing to show, and gets nothing.
 *
 * It is a NICETY, not part of storing the file: every failure - no ffmpeg on
 * the machine, a file ffmpeg cannot read, no artwork - is `null`, never an
 * exception, and the upload goes ahead without a picture.
 *
 * The command is run with an ARGUMENT ARRAY, not a shell string, so nothing in
 * a stored file's path is ever interpreted by a shell.
 */
class FrameGrabber
{
    /** Never wider than this: the image recipes scale down, not up. */
    private const MAX_WIDTH = 1280;

    /** How far in to start looking, at most, in seconds. */
    private const MAX_SEEK = 10;

    /** @var string */
    private $binary;

    /** @var string|null|false false = not looked for yet */
    private $resolved = false;

    public function __construct(string $ffmpegBinary = 'ffmpeg')
    {
        $this->binary = $ffmpegBinary;
    }

    public function isAvailable(): bool
    {
        return $this->resolve() !== null;
    }

    /**
     * Write a JPEG still of $source to a temporary file and return its path,
     * or null. The caller owns the file and deletes it.
     */
    public function grab(string $source, string $kind, ?int $duration = null): ?string
    {
        $ffmpeg = $this->resolve();
        if ($ffmpeg === null || !is_file($source) || !MediaKind::isAudioVisual($kind)) {
            return null;
        }

        $out = sys_get_temp_dir() . '/frame-' . bin2hex(random_bytes(8)) . '.jpg';
        // Square the pixels first. Anamorphic video (a 720x576 PAL frame
        // shown at 16:9, say) stores non-square pixels that a player
        // stretches; a still taken as stored would come out squashed.
        $scale = sprintf("scale='trunc(iw*sar/2)*2':ih,setsar=1,scale='min(%d,iw)':-2", self::MAX_WIDTH);
        $base = [$ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error'];
        $tail = ['-frames:v', '1', '-q:v', '3', '-y', $out];

        if ($kind === MediaKind::VIDEO) {
            $seek = $duration === null || $duration <= 0
                ? 1
                : min(self::MAX_SEEK, intdiv($duration, 10));
            $attempts = [
                array_merge($base, ['-ss', (string) $seek, '-i', $source, '-vf', 'thumbnail,' . $scale], $tail),
                // A clip shorter than the seek: from the start instead.
                array_merge($base, ['-i', $source, '-vf', 'thumbnail,' . $scale], $tail),
            ];
        } else {
            $attempts = [
                array_merge($base, ['-i', $source, '-an', '-map', '0:v:0', '-vf', $scale], $tail),
            ];
        }

        foreach ($attempts as $command) {
            @unlink($out);
            if ($this->run($command) && is_file($out) && filesize($out) > 0) {
                return $out;
            }
        }

        @unlink($out);

        return null;
    }

    /** @param string[] $command */
    private function run(array $command): bool
    {
        $process = @proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes);

        if (!is_resource($process)) {
            return false;
        }

        return proc_close($process) === 0;
    }

    private function resolve(): ?string
    {
        if ($this->resolved !== false) {
            return $this->resolved;
        }

        $this->resolved = null;

        if (strpos($this->binary, '/') !== false) {
            if (is_file($this->binary) && is_executable($this->binary)) {
                $this->resolved = $this->binary;
            }

            return $this->resolved;
        }

        // php-fpm can be configured to clear the environment; the usual
        // places are then still worth a look.
        $path = (string) getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';

        foreach (explode(PATH_SEPARATOR, $path) as $directory) {
            $candidate = rtrim($directory, '/') . '/' . $this->binary;
            if ($directory !== '' && is_file($candidate) && is_executable($candidate)) {
                $this->resolved = $candidate;
                break;
            }
        }

        return $this->resolved;
    }
}
