<?php
declare(strict_types = 1);

namespace App\Controller\Articles;

use App\Admin\Editorial\DocumentReader;
use App\Admin\Editorial\DocumentStore;
use App\Controller\BaseController;
use App\Ds2013\Presenters\Utilities\Paginator\PaginatorPresenter;

/**
 * EVERY PUBLISHED FEATURE ON THE SITE, NEWEST FIRST: /programmes/articles.
 *
 * Before this, an article was reachable only from its programme's Articles
 * tab - and an article with no parent programme, or whose programme nobody
 * thought to open, from nowhere on the public site at all. This is linked
 * from the site nav and the front page.
 *
 * It reads the editorial store directly (DocumentReader) rather than through
 * ArticleService: that service's contract is the old per-programme feed, and
 * a site-wide listing is not a question the feed ever had. The models are the
 * same summaries the per-programme list gets, rendered with the same partial
 * and the same `ds2013('article')` card.
 *
 * No route collision: `/programmes/articles/{key}/{slug}` needs a key, and
 * `/programmes/{pid}/articles` needs a pid, which "articles" cannot be
 * (pids have no vowels).
 */
class AllController extends BaseController
{
    public const PER_PAGE = 24;

    public function __invoke(DocumentReader $documents)
    {
        $this->setIstatsProgsPageType('article_index');

        $page = $this->getPage();
        $result = $documents->latestPublished(DocumentStore::TYPE_ARTICLE, $page, self::PER_PAGE);
        $total = $result->getTotal();

        if ($page > 1 && !$result->getDomainModels()) {
            throw $this->createNotFoundException('No such page of features.');
        }

        return $this->renderWithChrome('articles/all.html.twig', [
            'articles' => $result->getDomainModels(),
            'paginatorPresenter' => $total > self::PER_PAGE
                ? new PaginatorPresenter($page, self::PER_PAGE, $total)
                : null,
        ]);
    }
}
