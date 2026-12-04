<?php
namespace Tests\App\Ds2013\Presenters\Utilities\Download;

use App\Builders\ClipBuilder;
use App\Builders\VersionBuilder;
use App\Ds2013\Presenters\Utilities\Download\DownloadPresenter;
use App\Media\Entity\Media;
use App\Media\MediaKind;
use App\Media\MediaUrlGenerator;
use BBC\ProgrammesPagesService\Domain\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Domain\Entity\Episode;
use BBC\ProgrammesPagesService\Domain\Entity\Podcast;
use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use PHPStan\Testing\TestCase;

class DownloadPresenterTest extends TestCase
{
    public function testConfiguration()
    {
        $thenPresenter = $this->presenter(ClipBuilder::any()->build(), null, $this->media());

        $this->assertEquals('@Ds2013/Presenters/Utilities/Download/download.html.twig', $thenPresenter->getTemplatePath());
        $this->assertEquals('download', $thenPresenter->getTemplateVariableName());
    }

    /**
     * A download now exists when there is an uploaded file to download, and
     * the URL is this application's own - it used to be two external
     * media-selector redirects named by the version's media sets.
     */
    public function testDownloadUrlComesFromTheUploadedFile()
    {
        $presenter = $this->presenter(ClipBuilder::any()->build(), null, $this->media());

        $this->assertTrue($presenter->hasDownload());
        $this->assertEquals('stubbed/url/from/router', $presenter->getDownloadUrl());
        $this->assertEquals(['downloads' => 'stubbed/url/from/router'], $presenter->getPodcastUrls());
    }

    public function testThereIsNoDownloadWithoutAnUploadedFile()
    {
        $presenter = $this->presenter(ClipBuilder::any()->build(), null, null);

        $this->assertFalse($presenter->hasDownload());
        $this->assertNull($presenter->getDownloadUrl());
        $this->assertEquals([], $presenter->getPodcastUrls());
    }

    /**
     * Podcast is only uk?
     */
    public function testIsNotUkOnlyByDefault()
    {
        $thenClipDetailsPresenter = $this->presenter(ClipBuilder::any()->build(), null, $this->media());

        $this->assertFalse($thenClipDetailsPresenter->isUkOnlyPodcast());
    }

    /**
     * @todo: This test is migrated from DetailsPresenterTest (in episode). clean this tests.
     */
    public function testPodcastFileName()
    {
        $ancestors = [];
        for ($i = 'a'; $i <= 'e'; $i++) {
            $ancestor = $this->createMock(CoreEntity::class);
            $ancestor->method('getTitle')->willReturn($i);
            $ancestors[] = $ancestor;
        }

        $episode = $this->createMock(Episode::class);
        $episode->method('getAncestry')->willReturn($ancestors);
        $episode->method('getPid')->willReturn(new Pid('b000c111'));

        $presenter = $this->presenter($episode, null, $this->media());

        $this->assertEquals('e, d, c, b, a - b000c111.mp3', $presenter->getPodcastFileName());
    }

    /**
     * The extension follows the stored file, not a guess: an .m4a download is
     * not offered as `.mp3`.
     */
    public function testPodcastFileNameUsesTheStoredFilesExtension()
    {
        $episode = $this->createMock(Episode::class);
        $episode->method('getAncestry')->willReturn([]);
        $episode->method('getPid')->willReturn(new Pid('b000c111'));

        $presenter = $this->presenter($episode, null, $this->media('audio/mp4'));

        $this->assertEquals(' - b000c111.m4a', $presenter->getPodcastFileName());
    }

    /**
     * helpers
     */
    private function media(string $mimeType = 'audio/mpeg'): Media
    {
        $media = new Media(MediaKind::AUDIO, 'audio/aa/aa.mp3', $mimeType, 1024, 'episode.mp3');
        $media->setIsDownloadable(true);

        return $media;
    }

    private function presenter(ProgrammeItem $programmeItem, ?Podcast $podcast, ?Media $media): DownloadPresenter
    {
        $urlGenerator = $this->createConfiguredMock(MediaUrlGenerator::class, [
            'downloadUrl' => 'stubbed/url/from/router',
        ]);

        $version = VersionBuilder::any()->with(['isDownloadable' => true])->build();

        return new DownloadPresenter($programmeItem, $version, $podcast, $media, $urlGenerator, []);
    }
}
