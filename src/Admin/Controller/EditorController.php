<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Editorial\DocumentFactory;
use App\Admin\Editorial\DocumentStore;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/admin/pages/{id}/editor` - kept, and now a signpost.
 *
 * This used to be a screen of its own: three columns, the page's blocks, the
 * block being edited, and an iframe of the real page beside them. That shape
 * was the bug. The editing surface is now the page itself, at
 * `/admin/edit/<the public path>`, so this route redirects there and there is
 * only one editor.
 *
 * It is kept rather than removed because it is a bookmarked address, and
 * because it is the one place that knows how to turn a document id into the
 * public address of the thing - which is what the redirect needs.
 *
 * App\Admin\Controller\DocumentController - the form screens - stays as it
 * is. It is not a fallback to be deleted: it is the editor that works with no
 * JavaScript, it is the reference for what a block's fields are, and it is
 * where the handful of settings that are not visible on the page live. Both
 * write through App\Admin\Editorial\BlockPayload, so neither can store
 * something the other cannot read.
 */
class EditorController extends AdminController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            DocumentStore::class,
            DocumentFactory::class,
        ]);
    }

    public function index(int $id): Response
    {
        /** @var DocumentStore $store */
        $store = $this->get(DocumentStore::class);
        $document = $store->find($id);

        if ($document === null) {
            $this->problem('That page no longer exists.');

            return $this->redirectToRoute('admin_documents');
        }

        $model = $this->get(DocumentFactory::class)->summary($document);

        $publicPath = $this->generateUrl(
            $document['type'] === DocumentStore::TYPE_ARTICLE ? 'programme_article' : 'programme_profile',
            ['key' => $model->getKey(), 'slug' => $model->getSlug()]
        );

        return $this->redirectToRoute('admin_wysiwyg', ['path' => ltrim($publicPath, '/')]);
    }
}
