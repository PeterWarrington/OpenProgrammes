<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Gallery;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Group;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Membership;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What is IN a gallery or a collection.
 *
 * ========================= WHY THIS IS A SCREEN ============================
 *
 * A Gallery's pictures and a Collection's programmes are NOT its children.
 * Parentage puts a group in the tree - which is how it gets a tleo and how it
 * shows up in its brand's aggregated_galleries_count - but the contents come
 * from the `membership` table, and the read queries go looking there:
 *
 *   ImageRepository::findByGroup()              joins Membership.memberImage
 *   CoreEntityRepository::findByCoreEntityMembership()  joins Membership.memberCoreEntity
 *
 * So without this screen Admin could create a gallery that appears in the
 * programme navigation, has a page, and is empty - which is the worst of the
 * three possible outcomes. One membership row per item, with a position,
 * because `findByGroup` orders by it.
 *
 * A gallery takes IMAGES and a collection takes PROGRAMMES, and the
 * `membership` table has a separate nullable column for each
 * (member_image_id, member_core_entity_id). The form offers whichever is
 * right for the group it is editing rather than both with a warning.
 */
class MembershipController extends AdminController
{
    public function index(Request $request, int $id): Response
    {
        /** @var CoreEntity|null $group */
        $group = $this->em()->find(CoreEntity::class, $id);
        $row = $this->catalogue()->coreEntity($id);

        if (!$group instanceof Group || $row === null) {
            $this->problem('Only a gallery or a collection has members.');

            return $this->redirectToRoute('admin_programmes');
        }

        $takesImages = $group instanceof Gallery;
        $form = $this->buildForm($takesImages, $id);

        if ($form->handle($request)) {
            $member = $this->memberFrom($form, $takesImages);

            if ($member !== null) {
                $membership = new Membership(
                    $this->pids()->generate('membership'),
                    $group,
                    $member
                );
                $membership->setPosition($form->getInt('position'));
                $this->em()->persist($membership);

                // The group's own counters, and its ancestors', do not depend
                // on membership - but the refresh is still the right thing to
                // call after any write, and it is a no-op when nothing moved.
                $report = $this->save([$id]);

                $this->noticeWithDenormalisation('Added to ' . $row['title'] . '.', $report);

                return $this->redirectToRoute('admin_members', ['id' => $id]);
            }
        }

        return $this->renderAdmin('admin/membership/index.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => 'Contents of ' . $row['title'],
            'group' => $row,
            'takesImages' => $takesImages,
            'form' => $form,
            'hasCandidates' => (bool) ($takesImages
                ? $this->catalogue()->imageChoices()
                : $this->catalogue()->containerChoices(array_keys(CatalogueQueries::ENTITY_TYPES))),
            'rows' => $this->members($id),
            'action' => $this->generateUrl('admin_members', ['id' => $id]),
        ], $form->wasSubmitted() && $form->hasErrors()
            ? Response::HTTP_UNPROCESSABLE_ENTITY
            : Response::HTTP_OK);
    }

    public function delete(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was removed.');

            return $this->redirectToRoute('admin_programmes');
        }

        /** @var Membership|null $membership */
        $membership = $this->em()->find(Membership::class, $id);
        if ($membership === null) {
            return $this->redirectToRoute('admin_programmes');
        }

        $groupId = (int) $membership->getGroup()->getId();

        $this->em()->remove($membership);
        $report = $this->save([$groupId]);

        $this->noticeWithDenormalisation('Removed from the group.', $report);

        return $this->redirectToRoute('admin_members', ['id' => $groupId]);
    }

    // =======================================================================

    private function buildForm(bool $takesImages, int $groupId): Form
    {
        $fields = [];

        if ($takesImages) {
            $fields[] = Field::select('image', 'Picture', $this->catalogue()->imageChoices())
                ->searchable('picture')
                ->required()
                ->help('Upload it under Images first if it is not here. The image\'s title is '
                    . 'its alt text, and the gallery shows it.');
        } else {
            $fields[] = Field::select(
                'programme',
                'Programme',
                // Everything, including items: a collection is an editorial
                // grouping and can hold an episode as happily as a brand.
                $this->catalogue()->containerChoices(array_keys(CatalogueQueries::ENTITY_TYPES), $groupId)
            )
                // MEMBERSHIP, NOT PARENTAGE - this writes a `membership` row,
                // and `for=member` is the job name for what can go into a
                // group. The group's own subtree is excluded for the same
                // reason a parent's is: a collection that contains itself is
                // a cycle whichever table records it.
                ->searchable('member', $groupId)
                ->required()
                ->help('Anything in the catalogue. A collection is an editorial grouping, so it '
                    . 'does not have to be a whole brand.');
        }

        $fields[] = Field::number('position', 'Position')
            ->range(0)
            ->narrow()
            ->help('The order things appear in. Blank sorts last.');

        return $this->form('membership', $fields);
    }

    /**
     * @return CoreEntity|Image|null
     */
    private function memberFrom(Form $form, bool $takesImages)
    {
        if ($takesImages) {
            $member = $this->em()->find(Image::class, (int) $form->getInt('image'));
            if (!$member instanceof Image) {
                $form->addError('image', 'That image no longer exists.');

                return null;
            }

            return $member;
        }

        $member = $this->em()->find(CoreEntity::class, (int) $form->getInt('programme'));
        if (!$member instanceof CoreEntity) {
            $form->addError('programme', 'That programme no longer exists.');

            return null;
        }

        return $member;
    }

    /** @return array[] */
    private function members(int $groupId): array
    {
        return $this->em()->getConnection()->fetchAll(
            'SELECT m.id, m.pid, m.position,'
            . ' i.id AS image_id, i.pid AS image_pid, i.title AS image_title, i.extension,'
            . ' c.id AS programme_id, c.pid AS programme_pid, c.title AS programme_title, c.type'
            . ' FROM membership m'
            . ' LEFT JOIN image i ON i.id = m.member_image_id'
            . ' LEFT JOIN core_entity c ON c.id = m.member_core_entity_id'
            . ' WHERE m.group_id = :id'
            . ' ORDER BY m.position, m.id',
            ['id' => $groupId]
        );
    }
}
