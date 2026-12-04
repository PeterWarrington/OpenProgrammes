<?php
declare(strict_types = 1);

namespace App\Controller\Media;

use App\Media\MediaLibrary;
use App\Media\MediaResponder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves an uploaded audio or video file.
 *
 * Routes `media_file` (stream, played in an <audio>/<video> element) and
 * `media_download` (attachment, what a podcast <enclosure> points at), both of
 * which address a file by the pid of the Version it belongs to.
 *
 * This action exists so that there is somewhere to authorise from: the files
 * are outside the web root and nginx will not serve them directly. Right now
 * the only rule is that the media row exists, that the request's extension is
 * the one the file is actually served as (so a URL identifies exactly one
 * representation and cannot be cached under a type it is not), and - for
 * downloads - that the file was marked downloadable. Availability windows and
 * any per-user rules belong here too, in front of the handoff.
 *
 * App\Media\MediaResponder does the sending; see its docblock for the
 * X-Accel-Redirect handoff and the Range behaviour that depends on it.
 */
class MediaController
{
    public function __invoke(
        Request $request,
        MediaLibrary $mediaLibrary,
        MediaResponder $responder,
        string $pid,
        string $extension,
        bool $download = false
    ): Response {
        $media = $download
            ? $mediaLibrary->repository()->findDownloadableByVersionPid($pid)
            : $mediaLibrary->repository()->findOneByVersionPid($pid);

        if ($media === null) {
            throw new NotFoundHttpException(sprintf('No media file for version "%s"', $pid));
        }

        if ($media->getServedExtension() !== strtolower($extension)) {
            throw new NotFoundHttpException(sprintf(
                'Media file for version "%s" is not served as ".%s"',
                $pid,
                $extension
            ));
        }

        return $responder->serve($request, $media, $download);
    }
}
