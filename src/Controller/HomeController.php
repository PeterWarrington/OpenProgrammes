<?php
declare(strict_types = 1);
namespace App\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Catalogue\ServiceProgrammes;
use BBC\ProgrammesCachingLibrary\CacheInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\ResultSetMapping;

/**
 * THE FRONT OF THE SITE: the channels, and how much is in the catalogue.
 *
 * ===================== IT USED TO BE AN INDEX OF SCHEDULES ================
 *
 * This page was the NETWORKS, grouped into four columns by `network.type` -
 * television, national radio, regional radio, local radio - each entry
 * linking to that network's schedule. Two of those four columns were always
 * empty here, because national/regional/local is a distinction a broadcaster
 * with forty stations needs and this application does not, and the whole page
 * was about transmission rather than about programmes.
 *
 * It is now a list of MASTER BRANDS, which is the thing a programme belongs
 * to: it is what commissions a programme, it is where the page chrome takes
 * its colour from, and it is what somebody adding a programme is asked to
 * choose. "TV", "Radio" and "Podcasts" are master brands, and so is whatever
 * an installation adds.
 *
 * ===================== WHAT AN ENTRY LINKS TO =============================
 *
 * A master brand has no page of its own in this application, so an entry
 * links to the page about its CHANNEL:
 *
 *   * the SCHEDULE of its network's default service, when anything has ever
 *     been broadcast on that service;
 *   * otherwise the A-Z of the programmes on it
 *     (App\Controller\AtozController), because a channel with no schedule
 *     linked to a schedule page is a link to an empty grid - and that is
 *     every channel on a new installation, and a podcast channel for ever.
 *
 * Whether a service has a schedule is decided in ONE place,
 * App\Catalogue\ServiceProgrammes::hasSchedule(), which the schedule page
 * also consults. Two pages answering that question differently would be
 * worse than either answer on its own.
 *
 * A master brand with no network, or a network with no default service, has
 * nowhere to go at all and renders as a plain card rather than a dead link.
 *
 * ===================== WHICH ONES APPEAR ==================================
 *
 * `master_brand.position IS NULL` means "not listed". See
 * App\Admin\Catalogue\CatalogueQueries::homepageMasterBrands(); Admin
 * presents it as "Show on the front of the site". An installation that only
 * publishes a podcast turns TV and Radio off and this page lists one thing,
 * which is a supported configuration rather than a degraded one.
 */
class HomeController extends BaseController
{
    public function __invoke(
        EntityManagerInterface $em,
        CacheInterface $cache,
        CatalogueQueries $catalogue,
        ServiceProgrammes $serviceProgrammes
    ) {
        $this->setIstatsProgsPageType('home_index');

        return $this->renderWithChrome('home/show.html.twig', [
            // CAST, and not incidentally: `getSingleScalarResult()` on a
            // COUNT returns a STRING, and the template pluralises on this
            // value - `tr('programmes', count)` takes the plural branch only
            // for an int, and passes a string through as substitutions, which
            // is a type error out of the vendor translator and a 500 on the
            // front page. It read "1 programmes" before it was pluralised at
            // all, which is how the string got this far unnoticed.
            'programme_count' => (int) $this->countProgrammesAndGroups($em, $cache),
            'master_brands' => $this->withLinks($catalogue->homepageMasterBrands(), $serviceProgrammes),
            // The difference between "no channels have been set up" and
            // "every channel has been hidden" is two different sentences, and
            // the page says the right one.
            'master_brands_total' => $catalogue->masterBrandCount(),
        ]);
    }

    /**
     * Work out where each channel's entry goes, and what it says underneath.
     *
     * `detail` is a TRANSLATION KEY rather than a translated string: the
     * controller has no business choosing the reader's language, and the
     * template already has `tr()`.
     *
     * In the controller rather than in the template because the decision
     * involves a query (has anything ever been broadcast on this service) and
     * a template that queries is a template nobody can read.
     *
     * @param array[] $rows
     * @return array[]
     */
    private function withLinks(array $rows, ServiceProgrammes $serviceProgrammes): array
    {
        foreach ($rows as $index => $row) {
            $servicePid = $row['service_pid'] ?? null;
            if ($servicePid === null) {
                $rows[$index]['href'] = '';
                $rows[$index]['detail'] = '';
                continue;
            }

            if ($serviceProgrammes->hasSchedule((int) $row['service_id'])) {
                $rows[$index]['href'] = $this->generateUrl('schedules_by_day', ['pid' => $servicePid]);
                $rows[$index]['detail'] = 'schedules';
            } else {
                $rows[$index]['href'] = $this->generateUrl('service_atoz', ['pid' => $servicePid]);
                $rows[$index]['detail'] = 'programmes';
            }
        }

        return $rows;
    }

    private function countProgrammesAndGroups(
        EntityManagerInterface $em,
        CacheInterface $cache
    ) {
        $ttl = CacheInterface::NORMAL;
        $key = $cache->keyHelper(__CLASS__, __FUNCTION__, $ttl);

        // This is very naughty, as all Programmes query logic should be in
        // programmes-pages-service. But we'll make an exception here as it
        // really is a one-off.
        // Use a native query here because providing an accurate value by
        // excluding embargoed items takes too long, and it's not worth adding
        // an index to the table for this one query.
        return $cache->getOrSet($key, $ttl, function () use ($em) {
            $qText = "SELECT COUNT(*) as cnt FROM core_entity c";

            $rms = new ResultSetMapping();
            $rms->addScalarResult('cnt', 'cnt');

            return $em->createNativeQuery($qText, $rms)->getSingleScalarResult();
        });
    }
}
