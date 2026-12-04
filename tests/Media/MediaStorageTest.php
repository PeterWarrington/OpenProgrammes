<?php
declare(strict_types = 1);

namespace Tests\App\Media;

use App\Media\Entity\Media;
use App\Media\Exception\MediaException;
use App\Media\MediaKind;
use App\Media\MediaStorage;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

class MediaStorageTest extends TestCase
{
    /** @var string */
    private $root;

    public function setUp()
    {
        $this->root = sys_get_temp_dir() . '/media-storage-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    public function tearDown()
    {
        $this->removeRecursively($this->root);
    }

    public function testStoringAFileContentAddressesIt()
    {
        $storage = new MediaStorage($this->root);
        $source = $this->sourceFile('some audio bytes');

        $path = $storage->store($source, MediaKind::AUDIO, 'mp3');

        $hash = hash('sha256', 'some audio bytes');
        $this->assertSame(sprintf('audio/%s/%s.mp3', substr($hash, 0, 2), $hash), $path);
        $this->assertTrue($storage->exists($path));
        $this->assertSame('some audio bytes', file_get_contents($storage->absolutePath($path)));
    }

    /**
     * Content addressing means an identical upload costs nothing and keeps the
     * same URL.
     */
    public function testStoringTheSameBytesTwiceIsOneFile()
    {
        $storage = new MediaStorage($this->root);

        $first = $storage->store($this->sourceFile('identical'), MediaKind::VIDEO, 'mp4');
        $second = $storage->store($this->sourceFile('identical'), MediaKind::VIDEO, 'mp4');

        $this->assertSame($first, $second);
    }

    /**
     * Whoever uploads a file never gets to choose a byte of its stored name,
     * so a traversal or a `.php` cannot be smuggled through the filename.
     */
    public function testStoredNameIgnoresTheUploadedFilename()
    {
        $storage = new MediaStorage($this->root);
        $source = $this->sourceFile('bytes', '../../evil.php');

        $path = $storage->store($source, MediaKind::AUDIO, 'mp3');

        $this->assertStringStartsWith('audio/', $path);
        $this->assertStringEndsWith('.mp3', $path);
        $this->assertNotContains('..', $path);
        $this->assertNotContains('evil', $path);
    }

    public function testNoPathEscapesTheStorageRoot()
    {
        $storage = new MediaStorage($this->root);

        $this->expectException(MediaException::class);
        $storage->absolutePath('audio/../../../../etc/passwd');
    }

    public function testAbsolutePathRejectsAnAbsolutePath()
    {
        $storage = new MediaStorage($this->root);

        $this->expectException(MediaException::class);
        $storage->absolutePath('/etc/passwd');
    }

    public function testDeletingRemovesTheFile()
    {
        $storage = new MediaStorage($this->root);
        $path = $storage->store($this->sourceFile('bytes'), MediaKind::AUDIO, 'mp3');

        $media = new Media(MediaKind::AUDIO, $path, 'audio/mpeg', 5, 'x.mp3');
        $storage->delete($media);

        $this->assertFalse($storage->exists($media));
        // Deleting what is already gone is not an error.
        $storage->delete($media);
    }

    public function testStoringAnUnreadableFileIsRefused()
    {
        $storage = new MediaStorage($this->root);

        $this->expectException(MediaException::class);
        $storage->store(new SplFileInfo($this->root . '/not-here.mp3'), MediaKind::AUDIO, 'mp3');
    }

    private function sourceFile(string $contents, string $name = 'source.mp3'): SplFileInfo
    {
        $directory = $this->root . '/incoming/' . bin2hex(random_bytes(4));
        mkdir($directory, 0775, true);
        $path = $directory . '/' . basename($name);
        file_put_contents($path, $contents);

        return new SplFileInfo($path);
    }

    private function removeRecursively(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path)) {
            unlink($path);
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $child) {
            $this->removeRecursively($path . '/' . $child);
        }
        rmdir($path);
    }
}
