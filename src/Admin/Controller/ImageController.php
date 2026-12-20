<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use App\Media\Entity\Media;
use App\Media\Exception\MediaException;
use App\Media\MediaKind;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Images.
 *
 * An Image row is a NAME for a picture, not the picture: it has a pid, a title
 * (which is the alt text) and an extension, and every presenter builds a URL
 * of the shape /images/ic/{recipe}/{pid}.{extension} from it. The bytes are a
 * separate upload, stored outside web/ and served by
 * App\Controller\ImageController, which falls back to a flat placeholder at
 * the requested aspect ratio when there is no file.
 *
 * That split is why one screen does both here. An Image with no upload is a
 * legitimate, useful state - a placeholder with real alt text - but an editor
 * who has to visit two screens to get a picture onto a programme will leave
 * half of them empty.
 *
 * The upload goes to App\Media\MediaUploader::attachToImage(), which also
 * moves the Image's `extension` to match what was actually uploaded. Uploading
 * a .png for a row recorded as .jpg has to change the row, not rename the
 * file, because the extension is in the URL every page has already rendered.
 */
class ImageController extends AdminController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));

        $result = $this->catalogue()->table(
            'SELECT i.id, i.pid, i.title, i.type, i.extension,'
            . ' (SELECT COUNT(*) FROM media m WHERE m.image_filename = CONCAT(i.pid, \'.\', i.extension))'
            . '   AS has_file,'
            . ' (SELECT COUNT(*) FROM core_entity c WHERE c.image_id = i.id) AS used_by'
            . ' FROM image i ORDER BY i.id DESC',
            'SELECT COUNT(*) FROM image',
            [],
            $page
        );

        return $this->renderAdmin('admin/image/index.html.twig', [
            'admin_section' => 'images',
            'admin_title' => 'Images',
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'perPage' => CatalogueQueries::PER_PAGE,
        ]);
    }

    public function new(Request $request): Response
    {
        $form = $this->buildForm(null);

        if ($form->handle($request)) {
            $image = new Image($this->pids()->generate('image'), $form->getString('title'));
            $image->setType($form->getString('type') ?: 'standard');
            $this->em()->persist($image);
            // Flushed before the upload, because MediaUploader names the
            // stored file after the image's pid and extension.
            $this->em()->flush();

            $problem = $this->attach($image, $form);

            $this->em()->flush();

            if ($problem === null) {
                $this->notice(sprintf('Created image "%s" (%s).', $image->getTitle(), $image->getPid()));
            } else {
                $this->problem($problem . ' The image record was created without a file; '
                    . 'you can upload one now.');
            }

            return $this->redirectToRoute('admin_image_edit', ['id' => $image->getId()]);
        }

        return $this->renderAdmin('admin/image/form.html.twig', [
            'admin_section' => 'images',
            'admin_title' => 'New image',
            'form' => $form,
            'image' => null,
            'action' => $this->generateUrl('admin_image_new'),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function edit(Request $request, int $id): Response
    {
        /** @var Image|null $image */
        $image = $this->em()->find(Image::class, $id);
        if ($image === null) {
            $this->problem('That image no longer exists.');

            return $this->redirectToRoute('admin_images');
        }

        $row = $this->imageRow($id);
        $form = $this->buildForm($row);

        if ($form->handle($request)) {
            $image->setTitle($form->getString('title'));
            $image->setType($form->getString('type') ?: 'standard');

            $problem = $this->attach($image, $form);
            $this->em()->flush();
            // A new file has a new extension, and the alt text is in the page.
            $this->resetReadCache();

            if ($problem === null) {
                $this->notice(sprintf('Saved image "%s".', $image->getTitle()));
            } else {
                $this->problem($problem);
            }

            return $this->redirectToRoute('admin_image_edit', ['id' => $id]);
        }

        return $this->renderAdmin('admin/image/form.html.twig', [
            'admin_section' => 'images',
            'admin_title' => (string) ($row['title'] ?? 'Image'),
            'form' => $form,
            'image' => $row,
            'file' => $this->fileFor($image),
            'usedBy' => $this->em()->getConnection()->fetchAll(
                'SELECT id, pid, type, title FROM core_entity WHERE image_id = :id ORDER BY title',
                ['id' => $id]
            ),
            'action' => $this->generateUrl('admin_image_edit', ['id' => $id]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function delete(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_image_edit', ['id' => $id]);
        }

        /** @var Image|null $image */
        $image = $this->em()->find(Image::class, $id);
        if ($image === null) {
            return $this->redirectToRoute('admin_images');
        }

        $title = $image->getTitle();

        // The file goes through the service that owns it, so the bytes are
        // collected rather than orphaned in var/media.
        $file = $this->fileEntityFor($image);
        if ($file !== null) {
            $this->media()->remove($file, false);
        }

        // core_entity.image_id is ON DELETE SET NULL, so anything using this
        // falls back to inheriting its parent's image. Say how many, because
        // that is a visible change to those pages.
        $users = (int) $this->em()->getConnection()->fetchColumn(
            'SELECT COUNT(*) FROM core_entity WHERE image_id = :id',
            ['id' => $id]
        );

        $this->em()->remove($image);
        $this->em()->flush();
        // Cached pages still name the deleted file, and would show a broken
        // picture rather than the inherited one until they expire.
        $this->resetReadCache();

        $this->notice($users === 0
            ? sprintf('Deleted image "%s".', $title)
            : sprintf(
                'Deleted image "%s". %d programme%s will now inherit an image from its parent.',
                $title,
                $users,
                $users === 1 ? '' : 's'
            ));

        return $this->redirectToRoute('admin_images');
    }

    // =======================================================================

    /** @param array<string, mixed>|null $row */
    private function buildForm(?array $row): Form
    {
        $fields = [];

        if ($row !== null) {
            $fields[] = Field::readOnly('pid', 'Pid', $row['pid'])
                ->section('Image')
                ->narrow()
                ->help('In the URL of every rendering of this image.');
            $fields[] = Field::readOnly('extension', 'Extension', $row['extension'])
                ->narrow()
                ->help('Set from whatever file is uploaded.');
        }

        $fields[] = Field::text('title', 'Title')
            ->required()
            ->maxLength(128)
            ->withValue($row['title'] ?? '')
            ->section('Image')
            ->help('This is the alt text. Describe what is in the picture, for someone who '
                . 'cannot see it - not "Doctor Who image".');

        $fields[] = Field::text('type', 'Type')
            ->withValue($row['type'] ?? 'standard')
            ->maxLength(32)
            ->narrow()
            ->help('"standard" unless you have a reason. Carried through to the markup for '
                . 'anything that treats a kind of image differently.');

        $fields[] = Field::file('file', 'Picture')
            ->section('File')
            ->accept($this->acceptAttribute())
            ->help(sprintf(
                'Accepted: %s. Replaces whatever is there now. Leave empty to keep it.',
                implode(', ', array_keys($this->media()->acceptedTypes(MediaKind::IMAGE)))
            ));

        return $this->form('image', $fields);
    }

    /**
     * Store the uploaded file, if there is one.
     *
     * Returns the message to show, or null on success. The image record is
     * kept either way: losing a correctly described image row because the
     * file was the wrong type would be the worse outcome, and the message says
     * exactly what to do next.
     */
    private function attach(Image $image, Form $form): ?string
    {
        $file = $form->getFile('file');
        if ($file === null) {
            return null;
        }

        try {
            $this->media()->attachToImage($image, $file, ['flush' => false]);
        } catch (MediaException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function imageRow(int $id): ?array
    {
        $row = $this->em()->getConnection()->fetchAssoc('SELECT * FROM image WHERE id = :id', ['id' => $id]);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function fileFor(Image $image): ?array
    {
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT * FROM media WHERE image_filename = :name',
            ['name' => $image->getPid() . '.' . $image->getExtension()]
        );

        return is_array($row) ? $row : null;
    }

    private function fileEntityFor(Image $image): ?Media
    {
        /** @var Media|null $media */
        $media = $this->em()->getRepository(Media::class)->findOneBy([
            'imageFilename' => $image->getPid() . '.' . $image->getExtension(),
        ]);

        return $media;
    }

    private function acceptAttribute(): string
    {
        $types = $this->media()->acceptedTypes(MediaKind::IMAGE);
        $extensions = array_map(function (string $extension): string {
            return '.' . $extension;
        }, array_keys($types));

        return implode(',', array_merge($extensions, array_values(array_unique($types))));
    }
}
