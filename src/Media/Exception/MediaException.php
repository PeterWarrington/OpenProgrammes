<?php
declare(strict_types = 1);

namespace App\Media\Exception;

use RuntimeException;

/**
 * An upload or a store operation that cannot be completed.
 *
 * Thrown by App\Media\MediaUploader and App\Media\MediaStorage. The message is
 * written to be shown to whoever is uploading, so it names the limit or the
 * accepted types rather than describing internals.
 */
class MediaException extends RuntimeException
{
}
