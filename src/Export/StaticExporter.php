<?php
declare(strict_types = 1);

namespace App\Export;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * THE WHOLE PUBLIC SITE, AS FILES.
 *
 * `bin/console app:export:static` writes a directory that can be served by
 * anything that serves files - GitHub Pages, S3, a USB stick - with no PHP, no
 * database and no admin. What it exports is exactly what a visitor sees: the
 * pages this application renders, the assets they reference, the pictures and,
 * unless told otherwise, the media files themselves.
 *
 * ===================== IT ASKS THE APPLICATION, NOT THE WEB ===============
 *
 * Every page is fetched by handing a Request to the kernel, the way
 * App\Admin\Wysiwyg\PageRenderer already does for the editing surface. Not
 * curl: a crawler over HTTP needs the stack running, needs to know its own
 * address, and would export whatever a cache happened to be holding. Through
 * the kernel there is one process, one database connection, and the pages are
 * rendered now.
 *
 * ===================== WHAT IT FOLLOWS ====================================
 *
 * It starts at the front page and follows every in-site link it finds, which
 * is the same definition of "the site" a search engine would use: if nothing
 * links to a page, no reader can reach it either. `/admin` is never followed -
 * there is no admin in a static export, and a link into one would be a dead
 * end at best.
 *
 * A page's own feed (.rss) IS followed, because a podcast's feed is the point
 * of publishing one, and it is a file like any other.
 *
 * ===================== WHERE THINGS LAND ==================================
 *
 *   /programmes              ->  <out>/programmes/index.html
 *   /programmes/b006q2x0     ->  <out>/programmes/b006q2x0/index.html
 *   /…/downloads.rss         ->  <out>/…/downloads.rss
 *   /assets/css/…            ->  copied from web/assets
 *   /images/ic/…/p9000004.jpg->  rendered by the image controller and written
 *   /media/<pid>.mp3         ->  copied out of var/media
 *
 * A directory and an index.html, rather than `programmes/b006q2x0.html`,
 * because that is what makes the exported links work unchanged: a static
 * server resolves `/programmes/b006q2x0` to that directory's index.
 *
 * ===================== A SUBPATH, FOR GITHUB PAGES ========================
 *
 * A project site lives at `https://<user>.github.io/<repo>/`, and every link
 * this application writes starts at `/`. `--base=/<repo>` rewrites the root-
 * absolute ones as the files are written - href, src, srcset, url() in inline
 * styles and the two places the page writes its own address into JavaScript.
 * A user or organisation site (`<user>.github.io`) needs no base at all.
 */
class StaticExporter
{
    /** Never followed, never written. */
    private const SKIP = '#^/(admin|_profiler|_wdt)(/|$)#';

    /**
     * The host the pages are rendered against.
     *
     * `Request::create('/path')` has no host to inherit on the command line,
     * so Symfony uses `localhost`, and every absolute URL the pages write
     * carries it. It is what tells an address on this site from one that
     * leaves it; the exported files never contain it, because the only
     * absolute URLs in them are the ones a reader's client resolves itself.
     */
    private const HOST = 'localhost';

    /** @var HttpKernelInterface */
    private $kernel;

    /** @var string */
    private $projectDir;

    /** @var string */
    private $mediaPath;

    /** @var Connection */
    private $connection;

    public function __construct(
        HttpKernelInterface $kernel,
        Connection $connection,
        string $projectDir,
        string $mediaStoragePath
    ) {
        $this->kernel = $kernel;
        $this->connection = $connection;
        $this->projectDir = rtrim($projectDir, '/');
        $this->mediaPath = rtrim($mediaStoragePath, '/');
    }

    /**
     * @param callable|null $onPage called with (path, status) as each is done
     *
     * @return array{pages: int, assets: int, images: int, media: int, failed: array<string, int>}
     */
    public function export(
        string $outputDir,
        string $base = '',
        bool $withMedia = true,
        ?callable $onPage = null
    ): array {
        $outputDir = rtrim($outputDir, '/');
        $base = $base === '' ? '' : '/' . trim($base, '/');

        $queue = ['/programmes'];
        $seen = [];
        $assets = [];
        $images = [];
        $media = [];
        $failed = [];
        $pages = 0;

        while ($queue) {
            $path = array_shift($queue);
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;

            $response = $this->fetch($path);
            $status = $response->getStatusCode();

            // A redirect is a page in its own right on a static host only if
            // something is written at the old address; a meta refresh is the
            // only way to do that without a server, and it is what a podcast's
            // root page needs (it redirects to its downloads page).
            if ($status >= 300 && $status < 400) {
                $target = (string) $response->headers->get('Location', '');
                $target = $this->localPath($target);
                if ($target !== null) {
                    $this->write($outputDir . $this->fileFor($path), $this->refreshPage($base . $target));
                    $pages++;
                    $queue[] = $target;
                }
                if ($onPage !== null) {
                    $onPage($path, $status);
                }
                continue;
            }

            if ($status !== 200) {
                $failed[$path] = $status;
                if ($onPage !== null) {
                    $onPage($path, $status);
                }
                continue;
            }

            $body = (string) $response->getContent();
            foreach ($this->linksIn($body) as $found) {
                if (preg_match('#^/assets/#', $found)) {
                    $assets[$found] = true;
                } elseif (preg_match('#^/images/#', $found)) {
                    $images[$found] = true;
                } elseif (preg_match('#^/media/#', $found)) {
                    $media[$found] = true;
                } elseif (!isset($seen[$found])) {
                    $queue[] = $found;
                }
            }

            $this->write($outputDir . $this->fileFor($path), $base === '' ? $body : $this->rebase($body, $base));
            $pages++;
            if ($onPage !== null) {
                $onPage($path, $status);
            }
        }

        $assetCount = $this->copyAssets(array_keys($assets), $outputDir);
        $imageCount = $this->renderImages(array_keys($images), $outputDir);
        $mediaCount = $withMedia ? $this->copyMedia(array_keys($media), $outputDir) : 0;

        // A static host needs to be told not to look for Jekyll in here, or it
        // will refuse directories that begin with an underscore and quietly
        // drop them.
        $this->write($outputDir . '/.nojekyll', '');

        return [
            'pages' => $pages,
            'assets' => $assetCount,
            'images' => $imageCount,
            'media' => $mediaCount,
            'failed' => $failed,
        ];
    }

    private function fetch(string $path): Response
    {
        $request = Request::create($path, 'GET');

        // CATCH, so one bad address does not end the export. A site has
        // routes that throw on purpose - a redirect with nothing to redirect
        // to, a styleguide page that needs a pid of a kind this catalogue
        // does not have - and the honest answer for those is to record the
        // status and carry on, which is what a crawler over HTTP would see
        // anyway.
        return $this->kernel->handle($request, HttpKernelInterface::MASTER_REQUEST, true);
    }

    /** Where a path's file goes: a directory with an index, unless it has an extension. */
    private function fileFor(string $path): string
    {
        $path = '/' . trim($path, '/');
        if ($path === '/') {
            return '/index.html';
        }

        return preg_match('/\.[a-z0-9]{2,5}$/i', $path) ? $path : $path . '/index.html';
    }

    /** @return string[] */
    private function linksIn(string $html): array
    {
        $found = [];
        // `~` as the delimiter, because the pattern contains a `#`: an address
        // with a fragment is the same page, and "#" inside a character class
        // closed a `#`-delimited pattern early ("Unknown modifier ']'").
        if (preg_match_all('~(?:href|src|data-src)="((?:https?://[^"/]+)?/[^"#]*)"~i', $html, $matches)) {
            foreach ($matches[1] as $candidate) {
                $local = $this->localPath($candidate);
                if ($local !== null) {
                    $found[$local] = true;
                }
            }
        }
        // A PAGE'S SOCIAL IMAGE is in `content`, not `src`, and nothing else
        // on the page points at it - so without this the one picture a link
        // preview shows is the one picture the export is missing.
        if (preg_match_all('~<meta[^>]+content="((?:https?://[^"/]+)?/[^"]*)"~i', $html, $matches)) {
            foreach ($matches[1] as $candidate) {
                $local = $this->localPath($candidate);
                if ($local !== null) {
                    $found[$local] = true;
                }
            }
        }
        // srcset carries several addresses in one attribute.
        if (preg_match_all('#(?:srcset|data-srcset)="([^"]+)"#i', $html, $matches)) {
            foreach ($matches[1] as $set) {
                foreach (explode(',', $set) as $piece) {
                    $candidate = trim(explode(' ', trim($piece))[0]);
                    $local = $this->localPath($candidate);
                    if ($local !== null) {
                        $found[$local] = true;
                    }
                }
            }
        }

        return array_keys($found);
    }

    /** An in-site path, or null for an address this export has no business following. */
    private function localPath(string $candidate): ?string
    {
        // AN ABSOLUTE URL ON THIS SITE IS STILL THIS SITE. A page writes one
        // wherever a reader might leave the page with it - a podcast feed's
        // address, a social image - and those are exactly the files an export
        // must not miss. Only this site's own host, though: a featured item
        // pointing at YouTube is a link off the site and stays one.
        if (preg_match('~^https?://([^/]+)(/.*)$~', $candidate, $absolute)) {
            if (strtolower(explode(':', $absolute[1])[0]) !== self::HOST) {
                return null;
            }
            $candidate = $absolute[2];
        }

        if ($candidate === '' || $candidate[0] !== '/' || strpos($candidate, '//') === 0) {
            return null;
        }
        $path = (string) parse_url($candidate, PHP_URL_PATH);
        if ($path === '' || preg_match(self::SKIP, $path)) {
            return null;
        }

        return $path;
    }

    /** Root-absolute addresses, moved under a subpath. */
    private function rebase(string $body, string $base): string
    {
        $body = preg_replace('#(href|src|data-src)="/(?!/)#i', '$1="' . $base . '/', $body);
        $body = preg_replace('#(srcset|data-srcset)="/(?!/)#i', '$1="' . $base . '/', $body);
        $body = preg_replace('#(, ?)/(?=[a-z0-9])#i', '$1' . $base . '/', (string) $body);
        $body = preg_replace('#url\((["\']?)/(?!/)#i', 'url($1' . $base . '/', (string) $body);

        return (string) $body;
    }

    private function refreshPage(string $target): string
    {
        $escaped = htmlspecialchars($target, ENT_QUOTES);

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta http-equiv="refresh" content="0;url=' . $escaped . '">'
            . '<link rel="canonical" href="' . $escaped . '">'
            . '<title>Moved</title></head><body>'
            . 'This page is at <a href="' . $escaped . '">' . $escaped . '</a>.'
            . '</body></html>';
    }

    /** @param string[] $paths */
    private function copyAssets(array $paths, string $outputDir): int
    {
        $copied = 0;
        foreach ($paths as $path) {
            $source = $this->projectDir . '/web' . $path;
            if (is_file($source)) {
                $this->write($outputDir . $path, (string) file_get_contents($source));
                $copied++;
            }
        }

        return $copied;
    }

    /**
     * Pictures, rendered by the controller that renders them for a reader.
     *
     * Not copied from storage: `/images/ic/{recipe}/{pid}.jpg` is a RESIZE,
     * and the recipe is in the address. Asking the application for it is the
     * only way to get the file a page actually asks for - including the
     * placeholder it answers with when a picture has no file, which is what
     * keeps an exported page looking like the page it was exported from.
     *
     * @param string[] $paths
     */
    private function renderImages(array $paths, string $outputDir): int
    {
        $written = 0;
        foreach ($paths as $path) {
            $response = $this->fetch($path);
            if ($response->getStatusCode() !== 200) {
                continue;
            }
            $this->write($outputDir . $path, (string) $response->getContent());
            $written++;
        }

        return $written;
    }

    /**
     * Audio and video, copied out of storage.
     *
     * NOT through the kernel: the media controller answers with
     * X-Accel-Redirect and an empty body, because nginx is what sends the
     * bytes. The file on disk is the thing to copy.
     *
     * @param string[] $paths
     */
    private function copyMedia(array $paths, string $outputDir): int
    {
        $copied = 0;
        foreach ($paths as $path) {
            if (!preg_match('#/media/(?:download/)?([^/]+)\.([a-z0-9]+)$#i', $path, $matches)) {
                continue;
            }
            $source = $this->findMediaFile($matches[1], $matches[2]);
            if ($source === null) {
                continue;
            }
            $this->copy($source, $outputDir . $path);
            $copied++;
        }

        return $copied;
    }

    /**
     * THE PID IN THE URL IS A VERSION'S, NOT A FILENAME.
     *
     * `/media/p4000020.mp3` is served by App\Controller\Media, which looks
     * the version up and hands nginx the stored path. Storage is content
     * addressed - `audio/f3/f3515a…029.mp3` - so there is nothing on disk
     * named after the pid and the row is the only way across.
     */
    private function findMediaFile(string $pid, string $extension): ?string
    {
        $path = $this->connection->fetchColumn(
            'SELECT m.path FROM media m'
            . ' INNER JOIN version v ON v.id = m.version_id'
            . ' WHERE v.pid = :pid ORDER BY m.id ASC',
            ['pid' => $pid]
        );

        if (!is_string($path) || $path === '') {
            return null;
        }

        $file = $this->mediaPath . '/' . ltrim($path, '/');

        return is_file($file) ? $file : null;
    }

    private function write(string $file, string $contents): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($file, $contents);
    }

    private function copy(string $source, string $destination): void
    {
        $dir = dirname($destination);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        copy($source, $destination);
    }
}
