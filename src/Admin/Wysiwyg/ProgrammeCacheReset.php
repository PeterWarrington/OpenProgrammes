<?php
declare(strict_types = 1);

namespace App\Admin\Wysiwyg;

use Psr\Cache\CacheItemPoolInterface;

/**
 * "Forget what you knew about the programmes."
 *
 * ===================== WHY THIS IS NEEDED =================================
 *
 * `cache.programmes` (config/packages/framework.yaml) keeps mapped domain
 * objects for 120 seconds, and `BBC\ProgrammesCachingLibrary\Cache` is what
 * reads and writes it. That is the right behaviour for a public page and the
 * wrong behaviour immediately after an author has changed something: rename a
 * programme in place, look at its public page, and for up to two minutes you
 * see the old name. "What you see is what a reader gets" is the entire claim
 * the editing surface makes, so a two-minute lie in it is not a detail.
 *
 * So every write from the editing surface ends here.
 *
 * ===================== WHY THE WHOLE POOL =================================
 *
 * The cache is keyed by QUERY, not by entity: a programme's title is in the
 * answer to the page, the listings, the chrome, the schedule and the
 * search. Working out which keys a given write touched would be a map of
 * every query in the pages service, maintained by hand, wrong the first time
 * somebody adds a query - which is the same argument that made
 * App\Admin\Denormalisation\Denormaliser walk the tree rather than guess.
 * Clearing a cache that expires in 120 seconds anyway, on a site with one
 * administrator, costs a cold cache for a moment.
 *
 * ===================== WHY A CLASS FOR ONE LINE ===========================
 *
 * Because `cache.programmes` is a private, non-autowirable service id, and
 * the only way to hold it is an explicit `arguments:` entry in
 * config/services.yaml. Doing that on a controller would make the controller
 * the thing with a hand-wired dependency; doing it here keeps the wiring in
 * one line next to the other cache wiring and leaves the controllers
 * autowired like everything else.
 */
class ProgrammeCacheReset
{
    /** @var CacheItemPoolInterface */
    private $pool;

    public function __construct(CacheItemPoolInterface $pool)
    {
        $this->pool = $pool;
    }

    public function clear(): void
    {
        $this->pool->clear();
    }
}
