<?php
declare(strict_types = 1);

namespace Tests\App\Media;

use App\Admin\Pid\PidGenerator;
use App\Media\Entity\Media;
use App\Media\Exception\MediaException;
use App\Media\FrameGrabber;
use App\Media\MediaKind;
use App\Media\MediaRepository;
use App\Media\MediaStorage;
use App\Media\MediaUploader;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Episode;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Version;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

/**
 * The upload path, including the part that matters most: a stored file is only
 * half of it, and the denormalised flags on the Version and the ProgrammeItem
 * are what every pages-service read query actually selects on.
 */
class MediaUploaderTest extends TestCase
{
    /** @var string */
    private $root;

    /** @var EntityManagerInterface|\PHPUnit_Framework_MockObject_MockObject */
    private $entityManager;

    /** @var Media[] */
    private $persisted = [];

    public function setUp()
    {
        $this->root = sys_get_temp_dir() . '/media-uploader-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);

        $this->persisted = [];
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('persist')->willReturnCallback(function ($entity) {
            $this->persisted[] = $entity;
        });
        $this->entityManager->method('getRepository')->willReturn($this->createMock(MediaRepository::class));
        // readDates() goes round the entities on purpose - the data entities'
        // date getters are typed ?DateTime but hydrate a Chronos - so the
        // connection has to answer.
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssoc')->willReturn(false);
        $this->entityManager->method('getConnection')->willReturn($connection);
    }

    public function tearDown()
    {
        foreach (glob($this->root . '/*/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->root . '/*/*') ?: [] as $dir) {
            @rmdir($dir);
        }
        foreach (glob($this->root . '/*') ?: [] as $dir) {
            is_dir($dir) ? @rmdir($dir) : @unlink($dir);
        }
        @rmdir($this->root);
    }

    public function testAttachingAudioStoresTheFileAndDescribesIt()
    {
        $version = $this->version();

        $media = $this->uploader()->attachToVersion($version, $this->file('episode.mp3'), ['flush' => false]);

        $this->assertSame(MediaKind::AUDIO, $media->getKind());
        $this->assertSame('audio/mpeg', $media->getMimeType());
        $this->assertSame('episode.mp3', $media->getOriginalFilename());
        $this->assertGreaterThan(0, $media->getByteSize());
        $this->assertSame($version, $media->getVersion());
        $this->assertContains($media, $this->persisted);
    }

    /**
     * The whole trick that keeps PodcastsService, VersionsService and
     * ProgrammesAggregationService working untouched.
     */
    public function testAttachingAudioMaintainsTheDenormalisedFlags()
    {
        $version = $this->version();
        $episode = $version->getProgrammeItem();

        $this->uploader()->attachToVersion($version, $this->file('episode.mp3'), [
            'duration' => 1800,
            'flush' => false,
        ]);

        $this->assertTrue($version->getStreamable());
        $this->assertNotNull($version->getStreamableFrom());
        $this->assertSame(1800, $version->getDuration());
        $this->assertTrue($episode->getStreamable());
        $this->assertSame($version, $episode->getStreamableVersion());
        $this->assertSame($version, $episode->getCanonicalVersion());
        $this->assertSame(1800, $episode->getDuration());
        $this->assertSame(MediaTypeEnum::AUDIO, $episode->getMediaType());

        // Audio is a download by default, which is what makes it appear on the
        // downloads page and in the podcast feed.
        $this->assertTrue($version->getDownloadable());
        $this->assertSame(['audio-nondrm-download'], $version->getDownloadableMediaSets());
        $this->assertSame($version, $episode->getDownloadableVersion());
    }

    public function testAttachingVideoSetsTheVideoMediaTypeAndIsNotADownload()
    {
        $version = $this->version();

        $media = $this->uploader()->attachToVersion($version, $this->file('episode.mp4'), ['flush' => false]);

        $this->assertSame(MediaKind::VIDEO, $media->getKind());
        $this->assertSame(MediaTypeEnum::VIDEO, $version->getProgrammeItem()->getMediaType());
        $this->assertFalse($media->isDownloadable());
        $this->assertFalse($version->getDownloadable());
    }

    public function testVideoCanBeOfferedAsADownloadWhenAsked()
    {
        $version = $this->version();

        $media = $this->uploader()->attachToVersion($version, $this->file('episode.mp4'), [
            'downloadable' => true,
            'flush' => false,
        ]);

        $this->assertTrue($media->isDownloadable());
        $this->assertTrue($version->getDownloadable());
    }

    public function testStoringWithoutMakingItStreamableLeavesTheFlagsAlone()
    {
        $version = $this->version();

        $this->uploader()->attachToVersion($version, $this->file('episode.mp3'), [
            'streamable' => false,
            'flush' => false,
        ]);

        $this->assertFalse($version->getStreamable());
        $this->assertFalse($version->getProgrammeItem()->getStreamable());
        $this->assertNull($version->getProgrammeItem()->getStreamableVersion());
    }

    /** @dataProvider refusedFileProvider */
    public function testUnacceptableFilesAreRefused(string $filename, string $contents, string $expectedMessage)
    {
        $this->expectException(MediaException::class);
        $this->expectExceptionMessageRegExp($expectedMessage);

        $this->uploader()->attachToVersion($this->version(), $this->file($filename, $contents), ['flush' => false]);
    }

    public function refusedFileProvider(): array
    {
        return [
            'an executable' => ['payload.php', '<?php echo 1;', '/not accepted/'],
            'no extension' => ['payload', 'whatever', '/not accepted/'],
            'an svg' => ['logo.svg', '<svg/>', '/not accepted/'],
            'an empty file' => ['episode.mp3', '', '/empty/'],
        ];
    }

    /**
     * The extension decides how a file is served, but it still has to be the
     * kind of thing it says it is.
     */
    public function testAnMp3ThatIsActuallyAScriptIsRefused()
    {
        $this->expectException(MediaException::class);
        $this->expectExceptionMessageRegExp('/its contents are/');

        $this->uploader()->attachToVersion(
            $this->version(),
            $this->file('episode.mp3', "<?php echo 'not audio';"),
            ['flush' => false]
        );
    }

    public function testAnImageCannotBeAttachedToAVersion()
    {
        $this->expectException(MediaException::class);
        $this->expectExceptionMessageRegExp('/audio or video is expected/');

        $this->uploader()->attachToVersion($this->version(), $this->file('holding.jpg', $this->jpegBytes()), ['flush' => false]);
    }

    public function testAFileOverTheLimitIsRefusedWithTheLimitInTheMessage()
    {
        $uploader = new MediaUploader($this->entityManager, new MediaStorage($this->root), 10);

        $this->expectException(MediaException::class);
        $this->expectExceptionMessageRegExp('/the limit is 10 bytes/');

        $uploader->attachToVersion($this->version(), $this->file('episode.mp3', str_repeat('A', 64)), ['flush' => false]);
    }

    public function testTheAcceptedTypeListIsWhatTheAllowListSays()
    {
        $accepted = $this->uploader()->acceptedTypes();

        $this->assertArrayHasKey('mp3', $accepted);
        $this->assertArrayHasKey('mp4', $accepted);
        $this->assertArrayHasKey('jpg', $accepted);
        $this->assertArrayNotHasKey('svg', $accepted);
        $this->assertSame(MediaKind::typesFor(MediaKind::AUDIO), $this->uploader()->acceptedTypes(MediaKind::AUDIO));
    }

    public function testAVideoWithNoPictureIsGivenAStillFromItself()
    {
        $version = $this->version();
        $frames = $this->frames($this->file('frame.jpg', $this->jpegBytes())->getPathname());

        $frames->expects($this->once())->method('grab')
            ->with($this->stringContains('/video/'), MediaKind::VIDEO, 104);

        $this->uploaderWithFrames($frames)->attachToVersion(
            $version,
            $this->file('clip.webm'),
            ['duration' => 104, 'flush' => false]
        );

        $image = $version->getProgrammeItem()->getImage();
        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame('p9000001', $image->getPid());
        $this->assertSame('A still from An episode', $image->getTitle());
        $this->assertSame('jpg', $image->getExtension());
        $this->assertContains($image, $this->persisted);
    }

    public function testAnItemThatAlreadyHasAPictureKeepsIt()
    {
        $version = $this->version();
        $mine = new Image('p9000002', 'Chosen by an editor');
        $version->getProgrammeItem()->setImage($mine);
        $frames = $this->frames(null);

        $frames->expects($this->never())->method('grab');

        $this->uploaderWithFrames($frames)->attachToVersion($version, $this->file('clip.mp4'), ['flush' => false]);

        $this->assertSame($mine, $version->getProgrammeItem()->getImage());
    }

    public function testNoFrameMeansNoPictureAndTheUploadStillSucceeds()
    {
        $version = $this->version();

        $media = $this->uploaderWithFrames($this->frames(null))
            ->attachToVersion($version, $this->file('episode.mp3'), ['flush' => false]);

        $this->assertSame(MediaKind::AUDIO, $media->getKind());
        $this->assertNull($version->getProgrammeItem()->getImage());
        foreach ($this->persisted as $entity) {
            $this->assertNotInstanceOf(Image::class, $entity);
        }
    }

    public function testAFrameThatIsNotAPictureIsDroppedAndTheUploadStillSucceeds()
    {
        $version = $this->version();
        // Named .jpg, contents a script: attachToImage refuses it.
        $frame = $this->file('frame.jpg', "<?php echo 'not a picture';\n" . str_repeat('x', 256))->getPathname();
        $this->entityManager->expects($this->once())->method('remove')
            ->with($this->isInstanceOf(Image::class));

        $this->uploaderWithFrames($this->frames($frame))
            ->attachToVersion($version, $this->file('clip.mp4'), ['flush' => false]);

        $this->assertNull($version->getProgrammeItem()->getImage());
    }

    public function testTheFrameFileIsCleanedUp()
    {
        $frame = $this->file('frame.jpg', $this->jpegBytes())->getPathname();

        $this->uploaderWithFrames($this->frames($frame))
            ->attachToVersion($this->version(), $this->file('clip.mp4'), ['flush' => false]);

        $this->assertFileNotExists($frame);
    }

    private function uploader(): MediaUploader
    {
        return new MediaUploader($this->entityManager, new MediaStorage($this->root));
    }

    /** @return FrameGrabber|\PHPUnit_Framework_MockObject_MockObject */
    private function frames(?string $returns)
    {
        $frames = $this->createMock(FrameGrabber::class);
        $frames->method('grab')->willReturn($returns);

        return $frames;
    }

    private function uploaderWithFrames(FrameGrabber $frames): MediaUploader
    {
        $pids = $this->createMock(PidGenerator::class);
        $pids->method('generate')->with('image')->willReturn('p9000001');

        return new MediaUploader(
            $this->entityManager,
            new MediaStorage($this->root),
            MediaUploader::DEFAULT_MAX_BYTES,
            $frames,
            $pids
        );
    }

    private function version(): Version
    {
        $episode = new Episode('p3000001', 'An episode');

        return new Version('p4000001', $episode);
    }

    private function file(string $filename, ?string $contents = null): SplFileInfo
    {
        $directory = $this->root . '/incoming/' . bin2hex(random_bytes(4));
        mkdir($directory, 0775, true);
        $path = $directory . '/' . $filename;
        // Enough bytes that finfo has something to look at, and not anything
        // that sniffs as a document.
        file_put_contents($path, $contents === null ? str_repeat("\x00\xff", 512) : $contents);

        return new SplFileInfo($path);
    }

    private function jpegBytes(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . str_repeat("\x00", 64) . "\xFF\xD9";
    }
}
