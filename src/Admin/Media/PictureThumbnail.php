<?php
declare(strict_types = 1);

namespace App\Admin\Media;

use App\Branding\ImageUrlBuilder;
use Doctrine\DBAL\Connection;

/**
 * The address of a picture's thumbnail - with the extension the picture
 * ACTUALLY has.
 *
 * ===================== THE BUG THIS EXISTS FOR ===========================
 *
 * Three places built a thumbnail address as `'/images/ic/160x90/' . $pid .
 * '.jpg'`. A PNG in the library therefore rendered correctly on a programme
 * page - where the address comes from
 * `App\DsShared\Utilities\ImageEntity\ImageEntityPresenter`, which asks the
 * `Image` entity for its own URL and so knows the extension - and as a flat
 * placeholder in the picture chooser, in a content block and on a featured
 * item, because every one of those paths has only a PID and assumed `.jpg`.
 *
 * `App\DsShared\Utilities\Image\ImagePresenter` has the same hardcode at the
 * bottom of `buildSrcUrl()` and CANNOT be fixed in place: it is constructed
 * with a pid string and no services, is unit-tested that way, and a presenter
 * that queried the database to resolve a filename would be a presenter doing
 * I/O. So the extension has to be resolved by whoever has a connection, and
 * this is that - plus a fallback in
 * `App\Media\MediaRepository::findImageByPid()` for the requests that have
 * already been rendered into pages with `.jpg` in them.
 *
 * ===================== WHY A SERVICE AND NOT A STATIC ====================
 *
 * It reads one row. Making it static would mean either a global connection or
 * passing one in at every call site, and the whole point is that the call
 * sites are the ones that only have a pid.
 *
 * It is cheap: one indexed lookup per pid per request, memoised, and the
 * common case (the chooser) is given the extension it already selected and
 * never asks.
 */
class PictureThumbnail
{
    /** The chooser's thumbnail recipe. 16:9, because every card is. */
    public const RECIPE = '160x90';

    /**
     * What a row with no extension stored is addressed as.
     *
     * Not a guess that matters: `App\Controller\ImageController` falls back
     * to a lookup by pid when the exact filename is not stored, so an
     * address built with the wrong extension still serves the right bytes.
     * This only decides what the URL looks like.
     */
    private const FALLBACK = 'jpg';

    /** @var Connection */
    private $connection;

    /** @var array<string, string> pid => extension */
    private $known = [];

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * `/images/ic/160x90/p9000029.png`
     *
     * Pass `$extension` when the caller already selected it - the chooser
     * does - and nothing is queried.
     */
    public function address(string $pid, string $extension = '', string $recipe = self::RECIPE): string
    {
        $pid = trim($pid);
        if ($pid === '') {
            return '';
        }

        return ImageUrlBuilder::recipe($recipe, $pid . '.' . $this->extensionFor($pid, $extension));
    }

    /**
     * Thumbnail addresses for a set of pids, in ONE query.
     *
     * For a list - the picture chooser, or every image block in a document -
     * where a lookup per row would be a query per row.
     *
     * @param string[] $pids
     * @return array<string, string> pid => address
     */
    public function addresses(array $pids, string $recipe = self::RECIPE): array
    {
        $wanted = [];
        foreach ($pids as $pid) {
            $pid = trim((string) $pid);
            if ($pid !== '' && !isset($this->known[$pid])) {
                $wanted[$pid] = true;
            }
        }

        if ($wanted !== []) {
            $rows = $this->connection->fetchAll(
                'SELECT pid, extension FROM image WHERE pid IN (?)',
                [array_keys($wanted)],
                [Connection::PARAM_STR_ARRAY]
            );
            foreach ($rows as $row) {
                $this->known[(string) $row['pid']] = $this->clean((string) $row['extension']);
            }
            // A pid with no row at all is remembered as the fallback so a
            // missing picture costs one query and not one per call.
            foreach (array_keys($wanted) as $pid) {
                if (!isset($this->known[$pid])) {
                    $this->known[$pid] = self::FALLBACK;
                }
            }
        }

        $addresses = [];
        foreach ($pids as $pid) {
            $pid = trim((string) $pid);
            if ($pid !== '') {
                $addresses[$pid] = ImageUrlBuilder::recipe(
                    $recipe,
                    $pid . '.' . ($this->known[$pid] ?? self::FALLBACK)
                );
            }
        }

        return $addresses;
    }

    private function extensionFor(string $pid, string $given): string
    {
        $given = $this->clean($given);
        if ($given !== '') {
            return $given;
        }

        if (!isset($this->known[$pid])) {
            $stored = $this->connection->fetchColumn(
                'SELECT extension FROM image WHERE pid = :pid',
                ['pid' => $pid]
            );
            $this->known[$pid] = $this->clean(is_string($stored) ? $stored : '');
        }

        return $this->known[$pid] !== '' ? $this->known[$pid] : self::FALLBACK;
    }

    /**
     * An extension goes into a URL, so it is restricted to what an extension
     * can be rather than trusted because it came out of our own table.
     */
    private function clean(string $extension): string
    {
        $extension = strtolower(ltrim(trim($extension), '.'));

        return preg_match('/^[a-z0-9]{1,5}$/', $extension) === 1 ? $extension : '';
    }
}
