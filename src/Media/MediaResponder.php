<?php
declare(strict_types = 1);

namespace App\Media;

use App\Media\Entity\Media;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Turning a Media row into an HTTP response.
 *
 * Uploads live outside the web root, so a controller has to authorise the
 * request before any bytes move. Doing the sending in PHP as well would be
 * wasteful and - more to the point - <video> seeking is HTTP Range, and a
 * 2 GB file is not something to stream through php-fpm one range at a time.
 *
 * So the normal path hands the file off to nginx: the response carries
 * `X-Accel-Redirect: /_media/<storage path>` and an empty body, nginx throws
 * the body away, and re-serves the named file from the `internal;` location in
 * local/nginx/default.conf.template. That location is unreachable from outside,
 * so the controller stays the only door, and nginx does ranges, conditional
 * requests and sendfile() for us. The headers set here (Content-Type,
 * Content-Disposition, Cache-Control) survive the handoff; Content-Length and
 * the 206/Content-Range are nginx's.
 *
 * Where there is no nginx in front - the test suite, `bin/console`, PHP's
 * built-in server - the handoff would produce an empty body, so the responder
 * falls back to a BinaryFileResponse, which also honours Range correctly, just
 * through PHP. The choice is made per request from SERVER_SOFTWARE rather than
 * from configuration, so neither environment needs to be told which it is.
 */
class MediaResponder
{
    /** @var MediaStorage */
    private $storage;

    /** @var string the internal nginx location, '' to always serve through PHP */
    private $xAccelPrefix;

    public function __construct(MediaStorage $storage, string $mediaXAccelPrefix = '/_media')
    {
        $this->storage = $storage;
        $this->xAccelPrefix = rtrim($mediaXAccelPrefix, '/');
    }

    /**
     * How long a media URL may be cached. The URL names a content hash in the
     * store, so the bytes behind one can never change; a year is the maximum
     * HTTP allows to mean "forever".
     */
    private const MAX_AGE = 31536000;

    /**
     * @param bool $asAttachment true for a download (a podcast enclosure),
     *                           false to stream it in a media element
     * @param string|null $storedPath a file DERIVED from $media to send in its
     *                           place (a resized picture: App\Media\ImageVariants),
     *                           relative to the store like Media::getPath().
     *                           Same type, same name, same caching.
     * @throws NotFoundHttpException if the row's file is missing from the store
     */
    public function serve(Request $request, Media $media, bool $asAttachment = false, ?string $storedPath = null): Response
    {
        $path = $storedPath ?? $media->getPath();

        if (!$this->storage->exists($path)) {
            throw new NotFoundHttpException(sprintf('Media file "%s" is missing from the store', $path));
        }

        $disposition = $asAttachment ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE;
        $filename = $this->downloadFilename($media);

        if ($this->shouldDelegateToWebServer($request)) {
            // Only headers nginx carries across an internal redirect are
            // worth setting here: Content-Type, Cache-Control and
            // Content-Disposition survive, an arbitrary X-* header does not,
            // and Content-Length / Accept-Ranges / ETag are nginx's to set
            // for the body it ends up sending. The nosniff header for this
            // path is therefore in local/nginx/default.conf.template.
            $response = new Response('', 200, [
                'X-Accel-Redirect' => $this->xAccelPrefix . '/' . $path,
                'Content-Type' => $media->getMimeType(),
            ]);
            $response->headers->set(
                'Content-Disposition',
                $response->headers->makeDisposition($disposition, $filename, $this->asciiFallback($filename))
            );
        } else {
            $response = new BinaryFileResponse($this->storage->absolutePath($path));
            $response->headers->set('Content-Type', $media->getMimeType());
            $response->setContentDisposition($disposition, $filename, $this->asciiFallback($filename));
            // Honour Range / If-Range, which is what makes <video> seekable.
            $response->setAutoLastModified();
            $response->setAutoEtag();
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->prepare($request);
        }

        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);

        return $response;
    }

    /**
     * A filename for the Content-Disposition: the name the file was uploaded
     * under, with its extension forced to match what is actually being served.
     */
    public function downloadFilename(Media $media): string
    {
        $extension = $media->getServedExtension();
        $stem = pathinfo($media->getOriginalFilename(), PATHINFO_FILENAME);
        $stem = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $stem) ?: 'download';

        return $stem . '.' . $extension;
    }

    /**
     * nginx passes SERVER_SOFTWARE through in fastcgi_params, so its presence
     * is the signal that an X-Accel-Redirect will be acted on. Anything else -
     * including no web server at all, as in the test suite - gets the PHP
     * path.
     */
    private function shouldDelegateToWebServer(Request $request): bool
    {
        if ($this->xAccelPrefix === '') {
            return false;
        }

        $server = (string) $request->server->get('SERVER_SOFTWARE', '');

        return stripos($server, 'nginx') === 0;
    }

    /**
     * Content-Disposition's `filename` parameter is ASCII-only; the UTF-8 name
     * goes in `filename*`, which makeDisposition()/setContentDisposition()
     * build from the first argument.
     */
    private function asciiFallback(string $filename): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename);

        return $ascii === '' || $ascii === null ? 'download' : $ascii;
    }
}
