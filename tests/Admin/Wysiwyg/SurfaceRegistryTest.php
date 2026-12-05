<?php
declare(strict_types = 1);

namespace Tests\App\Admin\Wysiwyg;

use App\Admin\Wysiwyg\SurfaceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * SurfaceRegistry makes a CLAIM, and this is the test that it is true.
 *
 * `hasProgrammeSurface('collection')` saying yes is what sends an author to
 * `/admin/edit/programmes/<pid>` instead of to the settings form. If the
 * template behind that page has not actually been marked up, they get an
 * editing toolbar with nothing under it - which is the exact failure the
 * registry exists to prevent, and which looks like a broken editor rather
 * than like an unfinished one.
 *
 * So the claim is not taken on trust. The map below is this test's own, and
 * it holds the ONE fact the registry cannot check for itself: which template
 * each kind of programme page renders (the dispatch lives in
 * App\EventSubscriber\FindByPidRouterSubscriber, which turns `find_by_pid`
 * into one of the App\Controller\FindByPid\* controllers on the strength of
 * the row's type). Whether that template has been marked up is then read off
 * the template itself.
 *
 * This test fails if somebody adds a type to PROGRAMME_SURFACES before
 * marking its template up, and it fails if somebody marks a template up and
 * forgets to add the type - which is the half that would otherwise go
 * unnoticed, because its only symptom is an author being sent to a form when
 * there was a page all along.
 */
class SurfaceRegistryTest extends TestCase
{
    /**
     * core_entity.type => the template its page renders.
     *
     * `franchise` is absent because nothing routes it: the dispatcher has no
     * branch for one, so a franchise pid has no page at all, not even the
     * placeholder. It must therefore claim no surface, which is asserted
     * separately below.
     *
     * @var array<string, string>
     */
    private const TEMPLATES = [
        'brand' => 'find_by_pid/tlec.html.twig',
        'series' => 'find_by_pid/series.html.twig',
        'episode' => 'find_by_pid/episode.html.twig',
        'clip' => 'find_by_pid/clip.html.twig',
        'gallery' => 'find_by_pid/gallery.html.twig',
        // ONE TEMPLATE FOR TWO TYPES, which this map is able to say and the
        // registry is not. A collection and a season are the same page - a
        // group, where it sits, and what is in it - so both are marked up
        // once; see templates/find_by_pid/group.html.twig.
        'collection' => 'find_by_pid/group.html.twig',
        'season' => 'find_by_pid/group.html.twig',
    ];

    /**
     * @dataProvider programmeTypes
     */
    public function testAClaimedSurfaceIsOneWhoseTemplateIsMarkedUp(string $type, string $template): void
    {
        $path = dirname(__DIR__, 3) . '/templates/' . $template;
        $this->assertFileExists($path, sprintf('%s renders %s', $type, $template));

        $markup = (string) file_get_contents($path);
        $markedUp = strpos($markup, 'edit_region(') !== false
            || strpos($markup, 'edit_field(') !== false;

        $this->assertSame(
            $markedUp,
            SurfaceRegistry::hasProgrammeSurface($type),
            $markedUp
                ? sprintf(
                    '%s is marked up in %s, so SurfaceRegistry should send an author to the page '
                    . 'rather than to the settings form.',
                    $type,
                    $template
                )
                : sprintf(
                    '%s claims an editing surface but %s has no edit_field() or edit_region() in '
                    . 'it, so the author would get an editing toolbar with nothing under it.',
                    $type,
                    $template
                )
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public function programmeTypes(): array
    {
        $cases = [];
        foreach (self::TEMPLATES as $type => $template) {
            $cases[$type] = [$type, $template];
        }

        return $cases;
    }

    public function testAFranchiseHasNoPageAndThereforeNoSurface(): void
    {
        $this->assertFalse(SurfaceRegistry::hasProgrammeSurface('franchise'));
    }

    public function testAnUnknownTypeAnswersNoRatherThanThrowing(): void
    {
        // The safe answer: it sends the author to the form, which edits every
        // type there is. An exception here would take the programme list down
        // for one imported row, which is what Admin is for.
        $this->assertFalse(SurfaceRegistry::hasProgrammeSurface(''));
        $this->assertFalse(SurfaceRegistry::hasProgrammeSurface('sketch'));
    }
}
