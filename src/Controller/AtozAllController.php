<?php
declare(strict_types = 1);

namespace App\Controller;

use App\Catalogue\SiteCatalogue;

/**
 * EVERY TOP-LEVEL PROGRAMME ON THE SITE, A TO Z: /programmes/a-z/all.
 *
 * This URL was a deliberate 404 placeholder (config/routes/3rd_party.yaml)
 * for a page this fork had never served, and the front page went without
 * any catalogue-wide index because of it. With programmes now created
 * through the admin rather than one per channel, "find a programme by name"
 * had no answer on the public site that did not involve knowing its
 * channel; this is that answer, linked from the site nav and the front page.
 *
 * It is the per-channel A-Z (AtozController) without the channel: the same
 * letters partial and the same letter rule. What is listed, and why clips
 * with no parent are not, is App\Catalogue\SiteCatalogue::atozByLetter().
 */
class AtozAllController extends BaseController
{
    public function __invoke(SiteCatalogue $catalogue)
    {
        $this->setIstatsProgsPageType('atoz_all');

        return $this->renderWithChrome('atoz/all.html.twig', [
            'letters' => $catalogue->atozByLetter(),
        ]);
    }
}
