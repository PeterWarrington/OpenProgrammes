<?php
declare(strict_types = 1);

namespace App\Admin\Controller;

use App\Admin\Catalogue\PodcastQuickAdd;
use App\Admin\Form\Field;
use App\Admin\Form\Form;
use App\Media\Exception\MediaException;
use App\Media\MediaKind;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\ProgrammeItem;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "ADD A PODCAST EPISODE" - the headline journey, as one screen.
 *
 * ===================== WHY THIS IS NOT PART OF THE CATALOGUE SCREENS ======
 *
 * Principle 8. Somebody hosting a podcast has one show and a file, and until
 * this existed the admin asked them for an episode, then a version, then an
 * upload, on three screens, having first asked them to create a brand and
 * choose a channel - and if they stopped after the first of those (which is
 * the natural place to stop, because the episode exists and has a page) the
 * result was an episode with no audio, correctly absent from the downloads
 * page and from the feed. That is not a missing feature in five places; it is
 * one missing action.
 *
 * So: three fields, one button, and no mention of a version, a position, a
 * pid, a media type, an availability window or a channel anywhere on it.
 * App\Admin\Catalogue\PodcastQuickAdd does the work, THROUGH the services
 * that already own each row - see its docblock. This controller is a form and
 * two pages.
 *
 * ===================== THE FEED URL IS THE POINT =========================
 *
 * The one thing a podcaster needs out of a publishing system and cannot
 * derive is the address they paste into Apple Podcasts. It is
 * /programmes/{pid}/episodes/downloads.rss, on the SHOW, and it is the whole
 * subject of the page this lands on. Everything else there is a link.
 *
 * ===================== WHAT IT ASKS ABOUT THE SHOW =======================
 *
 *   no podcast yet     one text field, for its name, defaulted to the site's
 *                      own name. Renameable in place afterwards, like any
 *                      other title.
 *   exactly one        nothing. It is assumed, and the screen says which one
 *                      so that it is a statement rather than a silence.
 *   more than one      the existing picker, on the `podcast-show` job, whose
 *                      scope is decided server-side like every other.
 */
class PodcastController extends AdminController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            PodcastQuickAdd::class,
        ]);
    }

    /**
     * GET: the form. POST: publish, then redirect to the feed URL page.
     */
    public function add(Request $request): Response
    {
        $quickAdd = $this->quickAdd();

        try {
            $shows = $quickAdd->shows();
        } catch (RuntimeException $e) {
            // Only reachable with no channels at all, which DefaultChannel
            // says out loud rather than failing obscurely.
            $this->problem($e->getMessage());

            return $this->redirectToRoute('admin_dashboard');
        }

        $sole = count($shows) === 1 ? $shows[0] : null;
        $form = $this->buildForm($shows, $quickAdd->suggestedShowName());

        if ($form->handle($request)) {
            $file = $form->getFile('file');
            if ($file === null) {
                $this->problem('Choose an audio file. An episode without one is not published.');

                return $this->redirectToRoute('admin_podcast_add');
            }

            try {
                $result = $quickAdd->publish(
                    $form->getString('title'),
                    $file,
                    $form->getString('description'),
                    $form->has('show') ? ($form->getInt('show') ?: null) : null,
                    $form->has('show_name') ? $form->getString('show_name') : ''
                );
            } catch (InvalidArgumentException $e) {
                $this->problem($e->getMessage());

                return $this->redirectToRoute('admin_podcast_add');
            } catch (MediaException $e) {
                // Every MediaException message is written to be shown to the
                // person uploading.
                $this->problem($e->getMessage());

                return $this->redirectToRoute('admin_podcast_add');
            } catch (RuntimeException $e) {
                $this->problem($e->getMessage());

                return $this->redirectToRoute('admin_podcast_add');
            }

            $this->noticeWithDenormalisation(
                sprintf(
                    'Published "%s"%s.',
                    $result['episode']->getTitle(),
                    $result['createdShow']
                        ? ' and created "' . $result['show']->getTitle() . '"'
                        : ''
                ),
                $result['report']
            );

            return $this->redirectToRoute('admin_podcast_published', [
                'id' => (int) $result['episode']->getId(),
            ]);
        }

        return $this->renderAdmin('admin/podcast/add.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => 'Add a podcast episode',
            'form' => $form,
            'action' => $this->generateUrl('admin_podcast_add'),
            'shows' => $shows,
            'sole_show' => $sole,
            'sole_show_feed' => $sole === null ? null : $this->feedUrl((string) $sole['pid']),
            'sole_show_edit' => $sole === null ? null : $this->editUrlFor((string) $sole['pid']),
            'max_upload' => $this->media()->getMaxUploadBytes(),
        ], $form->wasSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * Where a published episode lands: the feed URL, and the three places
     * worth looking at to check it worked.
     *
     * A page of its own rather than a flash message, because the feed address
     * is the thing being handed over and a flash message disappears on the
     * next click. Addressed by the episode's id so that a reload shows it
     * again.
     */
    public function published(int $id): Response
    {
        $episode = $this->em()->find(CoreEntity::class, $id);
        $row = $this->catalogue()->coreEntity($id);
        if (!$episode instanceof ProgrammeItem || $row === null) {
            $this->problem('That episode is no longer in the catalogue.');

            return $this->redirectToRoute('admin_podcast_add');
        }

        // The feed belongs to the top-level programme; PodcastRssController
        // redirects anything below one up to it, so the address shown here is
        // the one it would redirect TO rather than a URL that works by
        // bouncing.
        //
        // `tleo_id` and not getTleo(): the DATA entity has no such getter -
        // only the domain entity does - and `tleo_id` is a denormalised
        // column this application maintains on every write, which is exactly
        // what it is for. The parent is the fallback for the moment before a
        // refresh has run.
        $show = $this->showAbove($episode);
        $showRow = $this->catalogue()->coreEntity((int) $show->getId());

        return $this->renderAdmin('admin/podcast/published.html.twig', [
            'admin_section' => 'programmes',
            'admin_title' => 'Published',
            'episode' => $row,
            'show' => $showRow,
            'feed_url' => $this->feedUrl((string) $show->getPid()),
            'downloads_url' => $this->generateUrl(
                'programme_podcast_episodes_download',
                ['pid' => (string) $show->getPid()]
            ),
            'episode_url' => $this->generateUrl('find_by_pid', ['pid' => (string) $episode->getPid()]),
            'show_edit_url' => $this->editUrlFor((string) $show->getPid()),
            'episode_edit_url' => $this->editUrlFor((string) $episode->getPid()),
        ]);
    }

    // =======================================================================

    private function quickAdd(): PodcastQuickAdd
    {
        return $this->get(PodcastQuickAdd::class);
    }

    /** The top-level programme an episode belongs to - the show. */
    private function showAbove(ProgrammeItem $episode): CoreEntity
    {
        $tleoId = $episode->getTleoId();
        if ($tleoId !== null) {
            $tleo = $this->em()->find(CoreEntity::class, $tleoId);
            if ($tleo instanceof CoreEntity) {
                return $tleo;
            }
        }

        return $episode->getParent() ?? $episode;
    }

    /**
     * @param array[] $shows
     */
    private function buildForm(array $shows, string $suggestedName): Form
    {
        $fields = [];

        // -- The show -------------------------------------------------------
        //
        // Asked about FIRST when there is a question, and not present at all
        // when there is not. See the class docblock.
        if ($shows === []) {
            $fields[] = Field::text('show_name', 'What is the podcast called?')
                ->section('Your podcast')
                ->withValue($suggestedName)
                ->maxLength(255)
                ->help('The name of the show, not of this episode. You can change it later by '
                    . 'editing its page.');
        } elseif (count($shows) > 1) {
            $choices = [];
            foreach ($shows as $show) {
                $choices[(string) $show['id']] = sprintf(
                    '%s (%s)',
                    $show['title'],
                    (int) $show['episodes'] === 1 ? '1 episode' : ((int) $show['episodes']) . ' episodes'
                );
            }

            // DELIBERATELY NOT PRE-SELECTED. A required select with no
            // value renders "- choose -" first, so the author has to answer;
            // defaulting to whichever show sorts first would let somebody
            // publish into the wrong feed by not reading the field, and
            // undoing that means moving an episode between shows.
            $fields[] = Field::select('show', 'Which podcast?', $choices)
                ->section('Your podcast')
                ->required()
                ->searchable('podcast-show')
                ->help('There is more than one podcast on this site, so say which one this '
                    . 'episode belongs to.');
        }

        // -- The episode ----------------------------------------------------

        $fields[] = Field::text('title', 'Episode title')
            ->section('This episode')
            ->required()
            ->maxLength(255)
            ->placeholder('What this episode is called');

        $fields[] = Field::file('file', 'Audio file')
            ->required()
            ->accept($this->audioAccept())
            ->help(sprintf(
                'Accepted: %s. Up to %s.',
                implode(', ', array_keys($this->media()->acceptedTypes(MediaKind::AUDIO))),
                $this->formatBytes($this->media()->getMaxUploadBytes())
            ));

        $fields[] = Field::textarea('description', 'Description')
            ->rows(6)
            ->help('What a listener reads in their podcast app and on the episode\'s page.');

        return $this->form('podcast_quick_add', $fields);
    }

    /**
     * The `accept` attribute for audio: extensions and media types both,
     * because browsers filter on different ones.
     */
    private function audioAccept(): string
    {
        $types = $this->media()->acceptedTypes(MediaKind::AUDIO);
        $extensions = array_map(function (string $extension): string {
            return '.' . $extension;
        }, array_keys($types));

        return implode(',', array_merge($extensions, array_values(array_unique($types))));
    }

    /**
     * The feed address, ABSOLUTE, because it is going to be pasted into a
     * podcast directory and a path alone is of no use there.
     */
    private function feedUrl(string $pid): string
    {
        return $this->generateUrl(
            'programme_episode_downloads_rss',
            ['pid' => $pid],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    /** The editing surface for a pid: the public page with editing on. */
    private function editUrlFor(string $pid): string
    {
        if ($pid === '') {
            return '';
        }

        $base = rtrim($this->generateUrl('admin_wysiwyg', ['path' => '']), '/');

        return $base . $this->generateUrl('find_by_pid', ['pid' => $pid]);
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;
        $size = (float) $bytes;
        while ($size >= 1024 && $index < count($units) - 1) {
            $size /= 1024;
            $index++;
        }

        return ($size >= 10 || $index === 0 ? number_format($size, 0) : number_format($size, 1))
            . ' ' . $units[$index];
    }
}
