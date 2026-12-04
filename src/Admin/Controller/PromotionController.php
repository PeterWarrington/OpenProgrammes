<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Promotion;
use DateTime;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Promotions: an editorially placed link on a programme page.
 *
 * Two different things, and the form says so because mixing them up is the
 * usual mistake:
 *
 *   CONTEXT       the page the promotion appears ON. `core_entity.
 *                 promotions_count` counts promotions by context, and that
 *                 counter is what the programme page checks before it renders
 *                 the panel at all - so a promotion whose count has not been
 *                 maintained is invisible even though the row is perfect.
 *                 That is why every save here runs the refresh.
 *
 *   PROMOTION OF  what it points AT: another programme, or an image (with a
 *                 free-text title and URI, for promoting something outside
 *                 the catalogue).
 *
 * `cascades_to_descendants` makes a promotion set on a brand appear on every
 * episode of it, which is how a "listen to the whole series" panel is done
 * once rather than per episode.
 */
class PromotionController extends AdminController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));

        $result = $this->catalogue()->table(
            'SELECT p.id, p.pid, p.title, p.uri, p.weighting, p.is_active, p.start_date, p.end_date,'
            . ' p.cascades_to_descendants, p.promoted_for,'
            . ' ctx.title AS context_title, ctx.pid AS context_pid, ctx.id AS context_id,'
            . ' target.title AS target_title, target.pid AS target_pid,'
            . ' img.title AS image_title'
            . ' FROM promotion p'
            . ' LEFT JOIN core_entity ctx ON ctx.id = p.context_id'
            . ' LEFT JOIN core_entity target ON target.id = p.promotion_of_core_entity_id'
            . ' LEFT JOIN image img ON img.id = p.promotion_of_image_id'
            . ' ORDER BY p.id DESC',
            'SELECT COUNT(*) FROM promotion',
            [],
            $page
        );

        return $this->renderAdmin('admin/promotion/index.html.twig', [
            'admin_section' => 'promotions',
            'admin_title' => 'Promotions',
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'perPage' => CatalogueQueries::PER_PAGE,
        ]);
    }

    public function new(Request $request): Response
    {
        $form = $this->buildForm(null, (int) $request->query->get('context', 0) ?: null);

        if ($form->handle($request)) {
            $target = $this->targetFrom($form);
            $context = $this->contextFrom($form);

            if ($target !== null && $context !== null) {
                $promotion = new Promotion(
                    $this->pids()->generate('promotion'),
                    $target,
                    $form->getDate('start_date') ?? new DateTime(),
                    $form->getDate('end_date') ?? new DateTime('+10 years'),
                    $form->getInt('weighting') ?? 100
                );
                $promotion->setContext($context);
                $this->apply($promotion, $form);
                $this->em()->persist($promotion);

                $report = $this->save([(int) $context->getId()]);

                $this->noticeWithDenormalisation(
                    sprintf('Created promotion "%s".', $promotion->getTitle()),
                    $report
                );

                return $this->redirectToRoute('admin_promotion_edit', ['id' => $promotion->getId()]);
            }
        }

        return $this->renderAdmin('admin/promotion/form.html.twig', [
            'admin_section' => 'promotions',
            'admin_title' => 'New promotion',
            'form' => $form,
            'promotion' => null,
            'action' => $this->generateUrl('admin_promotion_new'),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function edit(Request $request, int $id): Response
    {
        /** @var Promotion|null $promotion */
        $promotion = $this->em()->find(Promotion::class, $id);
        $row = $this->promotionRow($id);
        if ($promotion === null || $row === null) {
            $this->problem('That promotion no longer exists.');

            return $this->redirectToRoute('admin_promotions');
        }

        $form = $this->buildForm($row, null);

        if ($form->handle($request)) {
            $target = $this->targetFrom($form);
            $context = $this->contextFrom($form);

            if ($target !== null && $context !== null) {
                $formerContext = (int) ($row['context_id'] ?? 0);

                $promotion->setPromotionOf($target);
                $promotion->setContext($context);
                $promotion->setStartDate($form->getDate('start_date') ?? new DateTime());
                $promotion->setEndDate($form->getDate('end_date') ?? new DateTime('+10 years'));
                $promotion->setWeighting($form->getInt('weighting') ?? 100);
                $this->apply($promotion, $form);

                $report = $this->save(array_filter([$formerContext, (int) $context->getId()]));

                $this->noticeWithDenormalisation(
                    sprintf('Saved promotion "%s".', $promotion->getTitle()),
                    $report
                );

                return $this->redirectToRoute('admin_promotion_edit', ['id' => $id]);
            }
        }

        return $this->renderAdmin('admin/promotion/form.html.twig', [
            'admin_section' => 'promotions',
            'admin_title' => (string) ($row['title'] ?: 'Promotion'),
            'form' => $form,
            'promotion' => $row,
            'action' => $this->generateUrl('admin_promotion_edit', ['id' => $id]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function delete(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_promotion_edit', ['id' => $id]);
        }

        /** @var Promotion|null $promotion */
        $promotion = $this->em()->find(Promotion::class, $id);
        $row = $this->promotionRow($id);
        if ($promotion === null || $row === null) {
            return $this->redirectToRoute('admin_promotions');
        }

        $contextId = (int) ($row['context_id'] ?? 0);
        $title = (string) $row['title'];

        $this->em()->remove($promotion);
        $report = $this->save(array_filter([$contextId]));

        $this->noticeWithDenormalisation(sprintf('Deleted promotion "%s".', $title), $report);

        return $this->redirectToRoute('admin_promotions');
    }

    // =======================================================================

    /** @param array<string, mixed>|null $row */
    private function buildForm(?array $row, ?int $defaultContext): Form
    {
        $programmes = $this->catalogue()->containerChoices(array_keys(CatalogueQueries::ENTITY_TYPES));

        $fields = [];

        if ($row !== null) {
            $fields[] = Field::readOnly('pid', 'Pid', $row['pid'])->section('Placement')->narrow();
        }

        $fields[] = Field::select('context', 'Appears on', $programmes)
            ->searchable('programme')
            ->required()
            ->withValue((string) ($row['context_id'] ?? $defaultContext ?? ''))
            ->section('Placement')
            ->help('The programme whose page shows this promotion. Not what it points at.');

        $fields[] = Field::checkbox('cascades_to_descendants', 'Also show on everything beneath it')
            ->withValue((bool) ($row['cascades_to_descendants'] ?? false))
            ->help('Set on a brand, this appears on every series, episode and clip under it too.');

        $fields[] = Field::number('weighting', 'Weighting')
            ->withValue($row['weighting'] ?? 100)
            ->range(0, 10000)
            ->narrow()
            // LOWER sorts first. PromotionRepository::findActivePromotionsBy
            // Context() orders by `promotion.weighting ASC`, and this help
            // text said the opposite for as long as it existed - which was
            // harmless while nothing read the order back and is not now that
            // dragging a card on the page is how it is set.
            ->help('LOWER sorts first - 10 comes before 20. Dragging a card on the programme '
                . 'page rewrites these in tens.');

        $fields[] = Field::checkbox('is_active', 'Active')
            ->withValue($row === null ? true : (bool) $row['is_active'])
            ->help('Off hides it without deleting it or losing the dates.');

        // -- Target ---------------------------------------------------------
        $fields[] = Field::select('promotion_of_programme', 'Promotes a programme', $programmes)
            ->searchable('promotion-target')
            ->withValue((string) ($row['promotion_of_core_entity_id'] ?? ''))
            ->section('What it points at')
            ->help('Pick this OR an image below. A promotion points at exactly one thing.');

        $fields[] = Field::select('promotion_of_image', 'or an image', $this->catalogue()->imageChoices())
            ->searchable('picture')
            ->withValue((string) ($row['promotion_of_image_id'] ?? ''))
            ->help('Use an image with a title and a URI below to promote something that is not '
                . 'in the catalogue.');

        $fields[] = Field::text('title', 'Title')
            ->maxLength(255)
            ->withValue($row['title'] ?? '')
            ->help('Overrides the promoted thing\'s own title. Required when promoting an image, '
                . 'because an image has no title of its own to show.');

        $fields[] = Field::text('uri', 'Link')
            ->maxLength(255)
            ->withValue($row['uri'] ?? '')
            ->help('Where it goes. Defaults to the promoted programme\'s own page when blank.');

        $fields[] = Field::text('promoted_for', 'Promoted for')
            ->maxLength(255)
            ->withValue($row['promoted_for'] ?? '')
            ->narrow()
            ->help('A free-text slot name, if the design has more than one place for a promotion.');

        $fields[] = Field::textarea('short_synopsis', 'Short synopsis')
            ->rows(2)
            ->maxLength(255)
            ->withValue($row['short_synopsis'] ?? '')
            ->section('Text')
            ->help('The line shown under the title.');

        $fields[] = Field::textarea('medium_synopsis', 'Medium synopsis')
            ->rows(3)
            ->withValue($row['medium_synopsis'] ?? '');

        $fields[] = Field::textarea('long_synopsis', 'Long synopsis')
            ->rows(4)
            ->withValue($row['long_synopsis'] ?? '');

        $fields[] = Field::datetime('start_date', 'From')
            ->withValue($this->dateInput($row['start_date'] ?? null))
            ->narrow()
            ->section('When')
            ->help('Blank means now.');

        $fields[] = Field::datetime('end_date', 'Until')
            ->withValue($this->dateInput($row['end_date'] ?? null))
            ->narrow()
            ->help('Blank means ten years from now, which is this schema\'s way of saying '
                . 'indefinitely: both dates are NOT NULL.');

        return $this->form('promotion', $fields);
    }

    private function apply(Promotion $promotion, Form $form): void
    {
        $promotion->setTitle($form->getString('title'));
        $promotion->setUri($form->getString('uri'));
        $promotedFor = $form->getString('promoted_for');
        $promotion->setPromotedFor($promotedFor === '' ? null : $promotedFor);
        $promotion->setIsActive($form->getBool('is_active'));
        $promotion->setCascadesToDescendants($form->getBool('cascades_to_descendants'));
        $promotion->setShortSynopsis($form->getString('short_synopsis'));
        $promotion->setMediumSynopsis($form->getString('medium_synopsis'));
        $promotion->setLongSynopsis($form->getString('long_synopsis'));
    }

    /**
     * What the promotion points at: a core entity or an image, and exactly
     * one of the two.
     *
     * @return CoreEntity|Image|null
     */
    private function targetFrom(Form $form)
    {
        $programmeId = $form->getInt('promotion_of_programme');
        $imageId = $form->getInt('promotion_of_image');

        if ($programmeId && $imageId) {
            $form->addError(
                'promotion_of_programme',
                'A promotion points at one thing. Clear either the programme or the image.'
            );

            return null;
        }

        if (!$programmeId && !$imageId) {
            $form->addError(
                'promotion_of_programme',
                'Choose what this promotes - a programme, or an image.'
            );

            return null;
        }

        if ($programmeId) {
            $target = $this->em()->find(CoreEntity::class, $programmeId);
            if (!$target instanceof CoreEntity) {
                $form->addError('promotion_of_programme', 'That programme no longer exists.');

                return null;
            }

            return $target;
        }

        $target = $this->em()->find(Image::class, $imageId);
        if (!$target instanceof Image) {
            $form->addError('promotion_of_image', 'That image no longer exists.');

            return null;
        }

        if ($form->getString('title') === '') {
            $form->addError('title', 'An image has no title of its own, so this promotion needs one.');

            return null;
        }

        return $target;
    }

    private function contextFrom(Form $form): ?CoreEntity
    {
        $id = $form->getInt('context');
        $context = $id ? $this->em()->find(CoreEntity::class, $id) : null;

        if (!$context instanceof CoreEntity) {
            $form->addError('context', 'That programme no longer exists. Pick another.');

            return null;
        }

        return $context;
    }

    /** @return array<string, mixed>|null */
    private function promotionRow(int $id): ?array
    {
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT * FROM promotion WHERE id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : null;
    }
}
