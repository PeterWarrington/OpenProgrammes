<?php
declare(strict_types = 1);

namespace Tests\App\Media;

use App\Media\Entity\Media;
use App\Media\MediaKind;
use App\Media\MediaResponder;
use App\Media\MediaStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class MediaResponderTest extends TestCase
{
    /** @var string */
    private $root;

    /** @var MediaStorage */
    private $storage;

    public function setUp()
    {
        $this->root = sys_get_temp_dir() . '/media-responder-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/audio/aa', 0775, true);
        file_put_contents($this->root . '/audio/aa/aa.mp3', str_repeat('A', 4096));
        $this->storage = new MediaStorage($this->root);
    }

    public function tearDown()
    {
        @unlink($this->root . '/audio/aa/aa.mp3');
        @rmdir($this->root . '/audio/aa');
        @rmdir($this->root . '/audio');
        @rmdir($this->root);
    }

    /**
     * Behind nginx the bytes are nginx's job: the response names the file in
     * an X-Accel-Redirect against the `internal;` location and sends no body.
     * That is what gets real ranged delivery for <video> seeking.
     */
    public function testBehindNginxTheFileIsHandedToTheWebServer()
    {
        $responder = new MediaResponder($this->storage, '/_media');

        $response = $responder->serve($this->nginxRequest(), $this->media());

        $this->assertSame('/_media/audio/aa/aa.mp3', $response->headers->get('X-Accel-Redirect'));
        $this->assertSame('', $response->getContent());
        $this->assertSame('audio/mpeg', $response->headers->get('Content-Type'));
        $this->assertContains('inline;', (string) $response->headers->get('Content-Disposition'));
    }

    /**
     * With no web server in front - the test suite, a console command - the
     * handoff would produce an empty body, so the file is sent by PHP instead.
     * BinaryFileResponse honours Range too.
     */
    public function testWithoutNginxTheFileIsSentByPhp()
    {
        $responder = new MediaResponder($this->storage, '/_media');

        $response = $responder->serve(new Request(), $this->media());

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertFalse($response->headers->has('X-Accel-Redirect'));
        $this->assertSame('bytes', $response->headers->get('Accept-Ranges'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testThePhpFallbackAnswersARangeRequestWith206()
    {
        $responder = new MediaResponder($this->storage, '/_media');
        $request = new Request();
        $request->headers->set('Range', 'bytes=0-1023');

        $response = $responder->serve($request, $this->media());

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 0-1023/4096', $response->headers->get('Content-Range'));
        $this->assertEquals(1024, $response->headers->get('Content-Length'));
    }

    /**
     * An empty prefix turns the handoff off everywhere, for a deployment whose
     * web server cannot do it.
     */
    public function testAnEmptyPrefixDisablesTheHandoff()
    {
        $responder = new MediaResponder($this->storage, '');

        $response = $responder->serve($this->nginxRequest(), $this->media());

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
    }

    public function testADownloadIsAnAttachment()
    {
        $responder = new MediaResponder($this->storage, '/_media');

        $response = $responder->serve($this->nginxRequest(), $this->media(), true);

        $this->assertContains('attachment;', (string) $response->headers->get('Content-Disposition'));
    }

    public function testAMissingFileIsANotFound()
    {
        $responder = new MediaResponder($this->storage, '/_media');
        $missing = new Media(MediaKind::AUDIO, 'audio/bb/bb.mp3', 'audio/mpeg', 10, 'gone.mp3');

        $this->expectException(NotFoundHttpException::class);
        $responder->serve($this->nginxRequest(), $missing);
    }

    /**
     * The download filename follows the Content-Type actually being served,
     * so a file stored as audio/mp4 is never offered as `.mp3`.
     */
    public function testDownloadFilenameTakesItsExtensionFromTheStoredType()
    {
        $responder = new MediaResponder($this->storage, '/_media');
        $media = new Media(MediaKind::AUDIO, 'audio/aa/aa.mp3', 'audio/mp4', 10, 'Episode One.mp3');

        $this->assertSame('Episode One.m4a', $responder->downloadFilename($media));
    }

    private function media(): Media
    {
        return new Media(MediaKind::AUDIO, 'audio/aa/aa.mp3', 'audio/mpeg', 4096, 'episode.mp3');
    }

    /**
     * nginx passes SERVER_SOFTWARE through fastcgi_params; its presence is the
     * signal that an X-Accel-Redirect will be acted on.
     */
    private function nginxRequest(): Request
    {
        return new Request([], [], [], [], [], ['SERVER_SOFTWARE' => 'nginx/1.27.5']);
    }
}
