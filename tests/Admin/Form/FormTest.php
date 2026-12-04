<?php
declare(strict_types = 1);

namespace Tests\App\Admin\Form;

use App\Admin\Form\Field;
use App\Admin\Form\Form;
use DateTime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * App\Admin\Form\Form stands in for symfony/form, which is not installed and
 * cannot be installed from this container. So these tests are the whole of the
 * specification for how Admin's forms behave.
 */
class FormTest extends TestCase
{
    private const TOKEN = 'a-csrf-token';

    public function testAFormIsNotSubmittedByAGet(): void
    {
        $form = $this->form([Field::text('title', 'Title')->required()]);

        $this->assertFalse($form->handle(Request::create('/admin/x', 'GET')));
        $this->assertFalse($form->wasSubmitted());
        $this->assertFalse($form->hasErrors(), 'A GET must not report validation errors');
    }

    /**
     * A POST naming a different form is somebody else's: two forms on one
     * page (an edit form and an upload form) must not bind each other's
     * values.
     */
    public function testAPostForADifferentFormIsIgnored(): void
    {
        $form = $this->form([Field::text('title', 'Title')]);

        $submitted = $form->handle($this->post([
            Form::NAME_FIELD => 'some_other_form',
            Form::TOKEN_FIELD => self::TOKEN,
            'title' => 'Hello',
        ]));

        $this->assertFalse($submitted);
        $this->assertFalse($form->wasSubmitted());
    }

    public function testAValidSubmissionBindsCoercedValues(): void
    {
        $form = $this->form([
            Field::text('title', 'Title')->required(),
            Field::number('duration', 'Duration'),
            Field::checkbox('embargoed', 'Embargoed'),
            Field::datetime('starts', 'Starts'),
            Field::select('parent', 'Parent', ['7' => 'Seven', '9' => 'Nine']),
        ]);

        $this->assertTrue($form->handle($this->post([
            'title' => '  The Towpath  ',
            'duration' => '2700',
            'embargoed' => '1',
            'starts' => '2026-03-01T10:00',
            'parent' => '9',
        ])));

        // Trimmed, because a title with trailing whitespace is a typo and not
        // a decision.
        $this->assertSame('The Towpath', $form->getString('title'));
        $this->assertSame(2700, $form->getInt('duration'));
        $this->assertTrue($form->getBool('embargoed'));
        $this->assertInstanceOf(DateTime::class, $form->getDate('starts'));
        $this->assertSame('2026-03-01 10:00:00', $form->getDate('starts')->format('Y-m-d H:i:s'));
        // Datetimes are UTC throughout, because every datetime column in this
        // schema is.
        $this->assertSame('UTC', $form->getDate('starts')->getTimezone()->getName());
    }

    /**
     * REGRESSION. getInt() used to accept only a real int, and a `select`
     * coerces to a STRING - only a `number` field coerces to an int. So every
     * relationship on every form was silently dropped: a series saved with no
     * parent, a broadcast with no service, an episode with no image, and no
     * error anywhere. It was found by a broadcast refusing to save with "that
     * version no longer exists", which was the one place the null was checked.
     */
    public function testGetIntReadsASelectWhoseOptionsAreDatabaseIds(): void
    {
        $form = $this->form([
            Field::select('service', 'Service', ['15' => 'A service']),
            Field::select('image', 'Image', ['3' => 'An image']),
        ]);

        $this->assertTrue($form->handle($this->post(['service' => '15', 'image' => ''])));

        $this->assertSame(15, $form->getInt('service'));
        $this->assertNull($form->getInt('image'), 'An empty select means "not given", not 0');
    }

    public function testARequiredFieldReportsWhatIsMissingByName(): void
    {
        $form = $this->form([
            Field::text('title', 'Title')->required(),
            Field::text('subtitle', 'Subtitle'),
        ]);

        $this->assertFalse($form->handle($this->post(['title' => '', 'subtitle' => 'x'])));
        $this->assertSame(['title' => 'Title is required.'], $form->getErrorSummary());
        $this->assertSame('Title is required.', $form->getFields()['title']->error);
        $this->assertNull($form->getFields()['subtitle']->error);
    }

    /**
     * The message has to say what to fix, which means saying by how much.
     */
    public function testTooLongSaysHowLongItIsAndHowLongItMayBe(): void
    {
        $form = $this->form([Field::text('title', 'Title')->maxLength(10)]);

        $this->assertFalse($form->handle($this->post(['title' => 'far too long to fit'])));
        $this->assertSame(
            'Title cannot be longer than 10 characters; this is 19.',
            $form->getFields()['title']->error
        );
    }

    public function testAnUnparseableDateIsReportedWithAnExample(): void
    {
        $form = $this->form([Field::datetime('starts', 'Starts at')]);

        $this->assertFalse($form->handle($this->post(['starts' => 'next tuesday'])));
        $this->assertContains('2026-03-01 19:30', (string) $form->getFields()['starts']->error);
        // And it never reaches a caller as a value.
        $this->assertNull($form->getDate('starts'));
    }

    public function testAValueOutsideASelectsOptionsIsRefused(): void
    {
        $form = $this->form([Field::select('parent', 'Parent', ['7' => 'Seven'])]);

        $this->assertFalse($form->handle($this->post(['parent' => '999'])));
        $this->assertSame('Parent is not one of the options.', $form->getFields()['parent']->error);
    }

    public function testNumberRangesAreEnforced(): void
    {
        $form = $this->form([Field::number('weighting', 'Weighting')->range(0, 100)]);

        $this->assertFalse($form->handle($this->post(['weighting' => '500'])));
        $this->assertSame('Weighting cannot be more than 100.', $form->getFields()['weighting']->error);
    }

    /**
     * NO SILENT DATA LOSS. The point of putting the submitted values back on
     * the fields is that an editor who has typed six paragraphs into a
     * synopsis and got the title wrong gets their paragraphs back.
     */
    public function testAFailedSubmissionGivesTheEditorTheirValuesBack(): void
    {
        $form = $this->form([
            Field::text('title', 'Title')->required(),
            Field::textarea('synopsis', 'Synopsis'),
            Field::checkbox('embargoed', 'Embargoed'),
        ]);

        $form->handle($this->post([
            'title' => '',
            'synopsis' => 'Six paragraphs of carefully written prose.',
            'embargoed' => '1',
        ]));

        $this->assertSame(
            'Six paragraphs of carefully written prose.',
            $form->getFields()['synopsis']->value
        );
        $this->assertTrue($form->getFields()['embargoed']->value);
    }

    /**
     * A field the request does not mention keeps the value it was built with,
     * so a partial POST cannot blank a record. A checkbox is the exception -
     * it is absent precisely when it is unticked.
     */
    public function testAnAbsentFieldKeepsItsValueButAnAbsentCheckboxIsUnticked(): void
    {
        $form = $this->form([
            Field::text('title', 'Title')->withValue('Existing title'),
            Field::checkbox('embargoed', 'Embargoed')->withValue(true),
        ]);

        $this->assertTrue($form->handle($this->post([])));

        $this->assertSame('Existing title', $form->getString('title'));
        $this->assertFalse($form->getBool('embargoed'));
    }

    public function testAMissingCsrfTokenIsReportedAsAnExpiredFormAndKeepsTheValues(): void
    {
        $form = $this->form([Field::text('title', 'Title')->required()]);

        $submitted = $form->handle(Request::create('/admin/x', 'POST', [
            Form::NAME_FIELD => 'test_form',
            'title' => 'Worth keeping',
        ]));

        $this->assertFalse($submitted);
        $this->assertTrue($form->wasSubmitted());
        $this->assertCount(1, $form->getFormErrors());
        $this->assertContains('no longer valid', $form->getFormErrors()[0]);
        $this->assertSame('Worth keeping', $form->getFields()['title']->value);
        // Blaming the form for expiring, not the person for forging: that is
        // nearly always what happened.
        $this->assertNotContains('forg', strtolower($form->getFormErrors()[0]));
    }

    public function testCsrfCanBeSkippedWhereTheCallerHasAlreadyCheckedIt(): void
    {
        $form = $this->form([Field::text('title', 'Title')->required()]);

        $this->assertTrue($form->handle(
            Request::create('/admin/x', 'POST', [
                Form::NAME_FIELD => 'test_form',
                'title' => 'Fine',
            ]),
            false
        ));
    }

    public function testAControllerCanAttachItsOwnProblemToTheRightField(): void
    {
        $form = $this->form([Field::text('sid', 'Service id')->required()]);
        $form->handle($this->post(['sid' => 'radio-four']));

        $form->addError('sid', '"radio-four" is already in use.');

        $this->assertTrue($form->hasErrors());
        $this->assertSame(['sid' => '"radio-four" is already in use.'], $form->getErrorSummary());
    }

    public function testAnErrorForAFieldThatDoesNotExistBecomesAFormError(): void
    {
        $form = $this->form([Field::text('title', 'Title')]);
        $form->addError('nonexistent', 'Something went wrong.');

        $this->assertSame(['Something went wrong.'], $form->getFormErrors());
    }

    /**
     * Fieldsets are grouped in PHP rather than by opening and closing tags
     * inside a Twig loop, so the markup cannot be unbalanced.
     */
    public function testFieldsAreGroupedIntoTheSectionsTheyDeclare(): void
    {
        $form = $this->form([
            Field::text('a', 'A')->section('Identity'),
            Field::text('b', 'B'),
            Field::text('c', 'C')->section('Synopses'),
            Field::hidden('d'),
        ]);

        $sections = $form->getSections();

        $this->assertCount(2, $sections);
        $this->assertSame('Identity', $sections[0]['legend']);
        $this->assertCount(2, $sections[0]['fields'], 'B belongs to the section A opened');
        $this->assertSame('Synopses', $sections[1]['legend']);
        $this->assertCount(1, $sections[1]['fields']);
        // Hidden fields are rendered outside the fieldsets, so they never
        // produce an empty field row.
        $this->assertCount(1, $form->getHiddenFields());
    }

    public function testARequiredFileFieldIsOnlySatisfiedByAnUpload(): void
    {
        $form = $this->form([Field::file('file', 'Audio or video file')->required()]);

        $this->assertFalse($form->handle($this->post([])));
        $this->assertSame('Audio or video file is required.', $form->getFields()['file']->error);
        $this->assertNull($form->getFile('file'));
    }

    public function testAnUploadedFileIsBound(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'admin-form-test');
        file_put_contents($path, 'bytes');

        $form = $this->form([Field::file('file', 'File')->required()]);

        $request = Request::create(
            '/admin/x',
            'POST',
            [Form::NAME_FIELD => 'test_form', Form::TOKEN_FIELD => self::TOKEN],
            [],
            ['file' => new UploadedFile($path, 'towpath.mp3', 'audio/mpeg', null, null, true)]
        );

        $this->assertTrue($form->handle($request));
        $this->assertInstanceOf(UploadedFile::class, $form->getFile('file'));
        $this->assertSame('towpath.mp3', $form->getFile('file')->getClientOriginalName());

        unlink($path);
    }

    public function testAskingForAFieldThatDoesNotExistIsAProgrammingError(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->form([Field::text('title', 'Title')])->get('nope');
    }

    // =======================================================================

    /** @param Field[] $fields */
    private function form(array $fields): Form
    {
        return new Form('test_form', $fields, self::TOKEN);
    }

    /** @param array<string, string> $values */
    private function post(array $values): Request
    {
        return Request::create('/admin/x', 'POST', $values + [
            Form::NAME_FIELD => 'test_form',
            Form::TOKEN_FIELD => self::TOKEN,
        ]);
    }
}
