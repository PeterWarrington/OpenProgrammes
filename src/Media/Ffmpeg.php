<?php
declare(strict_types = 1);

namespace App\Media;

/**
 * Running ffmpeg, for the two things that use it: App\Media\FrameGrabber
 * (a still from a video) and App\Media\ImageVariants (a picture at a size).
 *
 * Commands are ARGUMENT ARRAYS, never a shell string, so nothing in a stored
 * file's path is ever interpreted by a shell. Output is discarded and only
 * the exit status is kept: every caller falls back to doing without, so there
 * is nothing to show anybody.
 */
class Ffmpeg
{
    /** @var string */
    private $binary;

    /** @var string|null|false false = not looked for yet */
    private $resolved = false;

    public function __construct(string $binary = 'ffmpeg')
    {
        $this->binary = $binary;
    }

    public function isAvailable(): bool
    {
        return $this->resolve() !== null;
    }

    /**
     * Run ffmpeg with $arguments (everything after the binary and the
     * quietening flags). True when it exited 0.
     *
     * @param string[] $arguments
     */
    public function run(array $arguments): bool
    {
        $ffmpeg = $this->resolve();
        if ($ffmpeg === null) {
            return false;
        }

        $process = @proc_open(
            array_merge([$ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error'], $arguments),
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
            ],
            $pipes
        );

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
