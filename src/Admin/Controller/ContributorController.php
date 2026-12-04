<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Contribution;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Contributor;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CreditRole;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Contributors, and the contributions that attach them to programmes.
 *
 * Two entities, one subject, so one controller:
 *
 *   Contributor    a person or a group. Exists once, however many programmes
 *                  they are in.
 *   Contribution   "<contributor> was <credit role> in <programme>", with an
 *                  optional character name. A row per appearance.
 *
 * `core_entity.contributions_count` is what the programme page checks before
 * it renders a credits section, so adding a contribution and not refreshing
 * the count produces credits that exist and are not shown. Every save here
 * goes through AdminController::save().
 *
 * CREDIT ROLES are reference data (`credit_role`) and are NOT editable here:
 * they are a controlled vocabulary shared across the catalogue, and letting
 * each editor invent "Presenter", "presenter" and "Host" would make the
 * credits unusable for anything that groups by role. A catalogue with no
 * credit roles yet gets a message saying so rather than an empty select.
 */
class ContributorController extends AdminController
{
    /**
     * The `contributor.type` discriminator. Not a Doctrine discriminator - a
     * plain column the read side uses to decide whether to render a person's
     * name or a group's.
     */
    private const TYPES = [
        'person' => 'Person',
        'group' => 'Group or ensemble',
        'unknown' => 'Unknown',
    ];

    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $search = trim((string) $request->query->get('q', ''));

        $where = $search === '' ? '' : ' WHERE c.name LIKE :search OR c.pid = :pid';
        $params = $search === ''
            ? []
            : ['search' => '%' . $search . '%', 'pid' => $search];

        $result = $this->catalogue()->table(
            'SELECT c.id, c.pid, c.type, c.name, c.presentation_name, c.disambiguation,'
            . ' (SELECT COUNT(*) FROM contribution x WHERE x.contributor_id = c.id) AS contributions'
            . ' FROM contributor c' . $where . ' ORDER BY c.name',
            'SELECT COUNT(*) FROM contributor c' . $where,
            $params,
            $page
        );

        return $this->renderAdmin('admin/contributor/index.html.twig', [
            'admin_section' => 'contributors',
            'admin_title' => 'Contributors',
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'search' => $search,
            'perPage' => CatalogueQueries::PER_PAGE,
        ]);
    }

    public function new(Request $request): Response
    {
        $form = $this->buildForm(null);

        if ($form->handle($request)) {
            $contributor = new Contributor(
                $this->pids()->generate('contributor'),
                $form->getString('type') ?: 'person'
            );
            $this->apply($contributor, $form);
            $this->em()->persist($contributor);
            $this->em()->flush();

            $this->notice(sprintf('Created contributor "%s".', $contributor->getName()));

            return $this->redirectToRoute('admin_contributor_edit', ['id' => $contributor->getId()]);
        }

        return $this->renderAdmin('admin/contributor/form.html.twig', [
            'admin_section' => 'contributors',
            'admin_title' => 'New contributor',
            'form' => $form,
            'contributor' => null,
            'action' => $this->generateUrl('admin_contributor_new'),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function edit(Request $request, int $id): Response
    {
        /** @var Contributor|null $contributor */
        $contributor = $this->em()->find(Contributor::class, $id);
        $row = $this->contributorRow($id);
        if ($contributor === null || $row === null) {
            $this->problem('That contributor no longer exists.');

            return $this->redirectToRoute('admin_contributors');
        }

        $form = $this->buildForm($row);

        if ($form->handle($request)) {
            $contributor->setType($form->getString('type') ?: 'person');
            $this->apply($contributor, $form);
            $this->em()->flush();

            $this->notice(sprintf('Saved "%s".', $contributor->getName()));

            return $this->redirectToRoute('admin_contributor_edit', ['id' => $id]);
        }

        return $this->renderAdmin('admin/contributor/form.html.twig', [
            'admin_section' => 'contributors',
            'admin_title' => (string) $row['name'],
            'form' => $form,
            'contributor' => $row,
            'contributions' => $this->em()->getConnection()->fetchAll(
                'SELECT x.id, x.character_name, x.position, r.name AS role,'
                . ' c.id AS programme_id, c.title AS programme_title, c.pid AS programme_pid, c.type'
                . ' FROM contribution x'
                . ' INNER JOIN credit_role r ON r.id = x.credit_role_id'
                . ' LEFT JOIN core_entity c ON c.id = x.contribution_to_core_entity_id'
                . ' WHERE x.contributor_id = :id ORDER BY c.title',
                ['id' => $id]
            ),
            'action' => $this->generateUrl('admin_contributor_edit', ['id' => $id]),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    public function delete(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was deleted.');

            return $this->redirectToRoute('admin_contributor_edit', ['id' => $id]);
        }

        /** @var Contributor|null $contributor */
        $contributor = $this->em()->find(Contributor::class, $id);
        if ($contributor === null) {
            return $this->redirectToRoute('admin_contributors');
        }

        // contribution.contributor_id is NOT NULL, so this would be a database
        // error rather than a cascade. Say what to do instead of letting it
        // 500.
        $contributions = $this->em()->getConnection()->fetchAll(
            'SELECT x.id, c.id AS programme_id FROM contribution x'
            . ' LEFT JOIN core_entity c ON c.id = x.contribution_to_core_entity_id'
            . ' WHERE x.contributor_id = :id',
            ['id' => $id]
        );

        if ($contributions) {
            $this->problem(sprintf(
                '"%s" is credited on %d thing%s. Remove those credits first.',
                $contributor->getName(),
                count($contributions),
                count($contributions) === 1 ? '' : 's'
            ));

            return $this->redirectToRoute('admin_contributor_edit', ['id' => $id]);
        }

        $name = $contributor->getName();
        $this->em()->remove($contributor);
        $this->em()->flush();

        $this->notice(sprintf('Deleted contributor "%s".', $name));

        return $this->redirectToRoute('admin_contributors');
    }

    /**
     * The credits on one programme: the list, and the form that adds one.
     */
    public function contributions(Request $request, int $id): Response
    {
        $programme = $this->catalogue()->coreEntity($id);
        /** @var CoreEntity|null $entity */
        $entity = $this->em()->find(CoreEntity::class, $id);
        if ($programme === null || $entity === null) {
            $this->problem('That programme no longer exists.');

            return $this->redirectToRoute('admin_programmes');
        }

        $roles = $this->catalogue()->creditRoleChoices();
        $contributors = $this->catalogue()->contributorChoices();
        $form = $this->contributionForm($roles, $contributors);

        if ($roles && $contributors && $form->handle($request)) {
            $contributor = $this->em()->find(Contributor::class, (int) $form->getInt('contributor'));
            $role = $this->em()->find(CreditRole::class, (int) $form->getInt('credit_role'));

            if (!$contributor instanceof Contributor) {
                $form->addError('contributor', 'That contributor no longer exists.');
            } elseif (!$role instanceof CreditRole) {
                $form->addError('credit_role', 'That credit role no longer exists.');
            } else {
                $contribution = new Contribution(
                    $this->pids()->generate('contribution'),
                    $contributor,
                    $role,
                    $entity
                );
                $contribution->setPosition($form->getInt('position'));
                $character = $form->getString('character_name');
                $contribution->setCharacterName($character === '' ? null : $character);
                $this->em()->persist($contribution);

                $report = $this->save([$id]);

                $this->noticeWithDenormalisation(sprintf(
                    'Credited %s as %s.',
                    $contributor->getPresentationName() ?: $contributor->getName(),
                    $role->getName()
                ), $report);

                return $this->redirectToRoute('admin_contributions', ['id' => $id]);
            }
        }

        return $this->renderAdmin('admin/contributor/contributions.html.twig', [
            'admin_section' => 'contributors',
            'admin_title' => 'Credits for ' . $programme['title'],
            'programme' => $programme,
            'form' => $form,
            'hasRoles' => (bool) $roles,
            'hasContributors' => (bool) $contributors,
            'rows' => $this->em()->getConnection()->fetchAll(
                'SELECT x.id, x.position, x.character_name, r.name AS role,'
                . ' c.id AS contributor_id, c.name, c.presentation_name, c.pid'
                . ' FROM contribution x'
                . ' INNER JOIN credit_role r ON r.id = x.credit_role_id'
                . ' INNER JOIN contributor c ON c.id = x.contributor_id'
                . ' WHERE x.contribution_to_core_entity_id = :id'
                . ' ORDER BY x.position, r.name, c.name',
                ['id' => $id]
            ),
            'action' => $this->generateUrl('admin_contributions', ['id' => $id]),
        ], $form->wasSubmitted() && $form->hasErrors()
            ? Response::HTTP_UNPROCESSABLE_ENTITY
            : Response::HTTP_OK);
    }

    public function deleteContribution(Request $request, int $id): Response
    {
        if (!$this->auth()->isCsrfTokenValid((string) $request->request->get('_token', ''))) {
            $this->problem('That form had expired. Nothing was removed.');

            return $this->redirectToRoute('admin_contributors');
        }

        /** @var Contribution|null $contribution */
        $contribution = $this->em()->find(Contribution::class, $id);
        if ($contribution === null) {
            return $this->redirectToRoute('admin_contributors');
        }

        $programme = $contribution->getContributionToCoreEntity();
        $programmeId = $programme === null ? null : (int) $programme->getId();

        $this->em()->remove($contribution);
        $report = $this->save(array_filter([$programmeId]));

        $this->noticeWithDenormalisation('Credit removed.', $report);

        return $programmeId === null
            ? $this->redirectToRoute('admin_contributors')
            : $this->redirectToRoute('admin_contributions', ['id' => $programmeId]);
    }

    // =======================================================================

    /** @param array<string, mixed>|null $row */
    private function buildForm(?array $row): Form
    {
        $fields = [];

        if ($row !== null) {
            $fields[] = Field::readOnly('pid', 'Pid', $row['pid'])->section('Contributor')->narrow();
        }

        $fields[] = Field::select('type', 'Kind', self::TYPES)
            ->required()
            ->withValue((string) ($row['type'] ?? 'person'))
            ->section('Contributor')
            ->narrow()
            ->help('Decides whether the read side renders a person\'s name or a group\'s.');

        $fields[] = Field::text('name', 'Name')
            ->required()
            ->maxLength(255)
            ->withValue($row['name'] ?? '')
            ->help('The canonical name. Used for sorting and matching, not necessarily for display.');

        $fields[] = Field::text('presentation_name', 'Presentation name')
            ->maxLength(255)
            ->withValue($row['presentation_name'] ?? '')
            ->help('What is actually shown, if it differs - "Sir David Attenborough" against a '
                . 'canonical "David Attenborough". Blank uses the name above.');

        $fields[] = Field::text('sort_name', 'Sort name')
            ->maxLength(255)
            ->withValue($row['sort_name'] ?? '')
            ->narrow()
            ->help('"Attenborough, David", for alphabetical lists.');

        $fields[] = Field::text('given_name', 'Given name')
            ->maxLength(255)
            ->withValue($row['given_name'] ?? '')
            ->narrow()
            ->section('Person details');

        $fields[] = Field::text('family_name', 'Family name')
            ->maxLength(255)
            ->withValue($row['family_name'] ?? '')
            ->narrow();

        $fields[] = Field::text('disambiguation', 'Disambiguation')
            ->maxLength(255)
            ->withValue($row['disambiguation'] ?? '')
            ->help('Shown in brackets after the name where two contributors share one - '
                . '"(the actor)".');

        $fields[] = Field::text('name_language', 'Name language')
            ->maxLength(8)
            ->withValue($row['name_language'] ?? '')
            ->narrow()
            ->help('An ISO code, where the name is not in the site language.');

        $fields[] = Field::text('music_brainz_id', 'MusicBrainz id')
            ->maxLength(255)
            ->withValue($row['music_brainz_id'] ?? '')
            ->section('External')
            ->help('Links this contributor to a MusicBrainz artist. Nothing in this deployment '
                . 'calls MusicBrainz; the column is kept because the read side exposes it.');

        return $this->form('contributor', $fields);
    }

    private function apply(Contributor $contributor, Form $form): void
    {
        $contributor->setName($form->getString('name'));
        $contributor->setPresentationName($this->orNull($form->getString('presentation_name')));
        $contributor->setSortName($this->orNull($form->getString('sort_name')));
        $contributor->setGivenName($this->orNull($form->getString('given_name')));
        $contributor->setFamilyName($this->orNull($form->getString('family_name')));
        $contributor->setDisambiguation($form->getString('disambiguation'));
        $contributor->setNameLanguage($this->orNull($form->getString('name_language')));
        $contributor->setMusicBrainzId($this->orNull($form->getString('music_brainz_id')));
    }

    /**
     * @param array<string, string> $roles
     * @param array<string, string> $contributors
     */
    private function contributionForm(array $roles, array $contributors): Form
    {
        return $this->form('contribution', [
            Field::select('contributor', 'Contributor', $contributors)
                ->searchable('person')
                ->required()
                ->help('Add the person or group under Contributors first if they are not here.'),
            Field::select('credit_role', 'Credited as', $roles)
                ->required()
                ->help('From the shared vocabulary in `credit_role`; not editable here, '
                    . 'deliberately.'),
            Field::text('character_name', 'Character')
                ->maxLength(255)
                ->help('For a dramatis personae credit. Blank for a presenter or a producer.'),
            Field::number('position', 'Position')
                ->range(0)
                ->narrow()
                ->help('Orders the credits. Blank sorts by role then name.'),
        ]);
    }

    private function orNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /** @return array<string, mixed>|null */
    private function contributorRow(int $id): ?array
    {
        $row = $this->em()->getConnection()->fetchAssoc(
            'SELECT * FROM contributor WHERE id = :id',
            ['id' => $id]
        );

        return is_array($row) ? $row : null;
    }
}
