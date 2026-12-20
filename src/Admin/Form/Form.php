<?php
declare(strict_types = 1);

namespace App\Admin\Form;

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Admin's forms: bind, validate, report.
 *
 * ========================= WHY THIS IS HAND-WRITTEN ========================
 *
 * `symfony/form`, `symfony/validator` and `symfony/options-resolver` are not
 * installed, and cannot be installed from this container - composer cannot
 * authenticate to github.com, which it has to do to re-resolve the two
 * packages pinned to commit refs. See App\Admin\Security\AdminAuthenticator
 * for the full account.
 *
 * So this is about 200 lines standing in for the Form component, and it
 * deliberately does only what Admin's screens need: a flat list of fields, one
 * round of coercion, one round of validation, errors attached to the field
 * that caused them. No nested forms, no data mappers, no form types, no
 * events. If the component ever arrives, the controllers change shape but the
 * templates and the field list survive almost intact.
 *
 * ========================= WHAT IT GUARANTEES =============================
 *
 *  - NO SILENT DATA LOSS. On a validation failure the submitted values are
 *    put back on the fields, so the editor gets their work back with the
 *    problems marked rather than an empty form. A field absent from the
 *    request keeps the value it was built with, which is what makes a partial
 *    form (a file upload, say) safe to post at a full record.
 *
 *  - MESSAGES THAT SAY WHAT TO FIX. "Title is required" and "Title cannot be
 *    longer than 128 characters; this is 140" rather than "invalid".
 *
 *  - CSRF ON EVERY POST. There is no symfony/security-csrf either, so the
 *    token comes from AdminAuthenticator's session and is compared here. A
 *    stale token is reported as an expired form and the values are preserved,
 *    because the usual cause is a tab left open over lunch rather than an
 *    attack.
 *
 * Datetimes: `datetime-local` inputs submit "Y-m-d\TH:i" with no zone. Every
 * datetime column in this schema is UTC (the vendor package maps them through
 * its own UtcDateTimeType), so what is typed is read as UTC and what is shown
 * is rendered as UTC. One zone everywhere beats a half-applied local one, and
 * schedules are the thing most likely to be edited from another timezone.
 */
class Form
{
    /** The hidden input that says which form was posted. */
    public const NAME_FIELD = '_form';
    public const TOKEN_FIELD = '_token';

    /** @var string */
    private $name;

    /** @var Field[] */
    private $fields = [];

    /** @var string */
    private $csrfToken;

    /** @var string[] Errors that belong to the form rather than to a field. */
    private $formErrors = [];

    /** @var array<string, mixed> */
    private $values = [];

    /** @var bool */
    private $submitted = false;

    /**
     * @param Field[] $fields
     */
    public function __construct(string $name, array $fields, string $csrfToken)
    {
        $this->name = $name;
        $this->csrfToken = $csrfToken;

        foreach ($fields as $field) {
            if (!$field instanceof Field) {
                throw new InvalidArgumentException('A form takes Field objects.');
            }
            $this->fields[$field->name] = $field;
            $this->values[$field->name] = $field->value;
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCsrfToken(): string
    {
        return $this->csrfToken;
    }

    /** @return Field[] */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function has(string $name): bool
    {
        return isset($this->fields[$name]);
    }

    /**
     * The fields grouped into the fieldsets the template renders.
     *
     * A field that declares a section starts a new one; everything after it
     * belongs to that section until the next declaration. Grouping here rather
     * than opening and closing <fieldset> tags inside a Twig loop keeps the
     * markup impossible to unbalance.
     *
     * @return array[] each: ['legend' => string|null, 'fields' => Field[]]
     */
    public function getSections(): array
    {
        $sections = [];
        $current = null;

        foreach ($this->fields as $field) {
            if ($field->type === Field::HIDDEN) {
                continue;
            }
            if ($current === null || ($field->section !== null && $field->section !== $current['legend'])) {
                $sections[] = ['legend' => $field->section, 'fields' => []];
                $current = &$sections[count($sections) - 1];
            }
            $current['fields'][] = $field;
        }
        unset($current);

        return $sections;
    }

    /**
     * Hidden fields are rendered outside the fieldsets, so they never produce
     * an empty field row.
     *
     * @return Field[]
     */
    public function getHiddenFields(): array
    {
        return array_values(array_filter($this->fields, function (Field $field): bool {
            return $field->type === Field::HIDDEN;
        }));
    }

    /**
     * Does any field on this form want a picker mounted over it?
     *
     * templates/admin/_form.html.twig asks, and only then loads the picker
     * bundle. The alternative - loading it from the admin shell on every
     * screen - would put a React bundle on an index page that has no choice
     * field on it at all. The form screens are the fallback path for
     * everything the editing surface cannot do; making them heavier than they
     * need to be is the wrong direction.
     */
    public function hasPickers(): bool
    {
        foreach ($this->fields as $field) {
            // A list field is mounted by the same bundle.
            if ($field->searchFor !== '' || $field->type === Field::LIST) {
                return true;
            }
        }

        return false;
    }

    public function wasSubmitted(): bool
    {
        return $this->submitted;
    }

    /**
     * Bind the request and validate.
     *
     * Returns true only when this form was posted AND came out clean, which is
     * the single condition a controller needs:
     *
     *     if ($form->handle($request)) { ...save...; return redirect; }
     *     return $this->render(..., ['form' => $form]);
     */
    public function handle(Request $request, bool $validateCsrf = true): bool
    {
        if (!$request->isMethod('POST')) {
            return false;
        }
        if ((string) $request->request->get(self::NAME_FIELD, '') !== $this->name) {
            return false;
        }

        $this->submitted = true;

        if ($validateCsrf
            && !hash_equals($this->csrfToken, (string) $request->request->get(self::TOKEN_FIELD, ''))
        ) {
            $this->formErrors[] = 'This form was no longer valid - it was probably left open for a while. '
                . 'Your values are still here; submit it again.';
            $this->bind($request);

            return false;
        }

        $this->bind($request);
        $this->validate();

        return !$this->hasErrors();
    }

    /**
     * Read the submitted values onto the fields.
     *
     * A field the request does not mention keeps the value it already had,
     * EXCEPT a checkbox, which is absent precisely when it is unticked.
     */
    private function bind(Request $request): void
    {
        foreach ($this->fields as $field) {
            if ($field->type === Field::STATIC_TEXT) {
                continue;
            }

            if ($field->type === Field::FILE) {
                $file = $request->files->get($field->name);
                $this->values[$field->name] = $file instanceof UploadedFile ? $file : null;
                continue;
            }

            if ($field->type === Field::CHECKBOX) {
                $this->values[$field->name] = $request->request->has($field->name);
                $field->value = $this->values[$field->name];
                continue;
            }

            if (!$request->request->has($field->name)) {
                continue;
            }

            $raw = $request->request->get($field->name);
            $raw = is_string($raw) ? trim($raw) : '';

            // The field keeps the RAW string so a failed validation re-renders
            // exactly what was typed; $values keeps the coerced version.
            $field->value = $raw;
            $this->values[$field->name] = $this->coerce($field, $raw);
        }
    }

    /**
     * @param string $raw
     * @return mixed
     */
    private function coerce(Field $field, string $raw)
    {
        switch ($field->type) {
            case Field::NUMBER:
                return $raw === '' ? null : (int) $raw;
            case Field::DATETIME:
            case Field::DATE:
                return $raw === '' ? null : $this->parseDate($field->type, $raw);
            default:
                return $raw;
        }
    }

    /**
     * @return DateTime|false false means "that is not a date", which validate()
     *                        turns into a message.
     */
    private function parseDate(string $type, string $raw)
    {
        $utc = new DateTimeZone('UTC');

        $formats = $type === Field::DATE
            ? ['Y-m-d']
            // The first is what <input type="datetime-local"> submits; the
            // others are what a human pastes out of a database or a schedule.
            : ['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'];

        foreach ($formats as $format) {
            $parsed = DateTime::createFromFormat('!' . $format, $raw, $utc);
            if ($parsed instanceof DateTime) {
                return $parsed;
            }
        }

        return false;
    }

    private function validate(): void
    {
        foreach ($this->fields as $field) {
            if ($field->type === Field::STATIC_TEXT || $field->isDisabled) {
                continue;
            }

            $value = $this->values[$field->name] ?? null;

            if ($field->type === Field::DATETIME || $field->type === Field::DATE) {
                if ($value === false) {
                    $this->setError($field, sprintf(
                        '%s is not a %s. Use the picker, or type it as %s.',
                        $field->label,
                        $field->type === Field::DATE ? 'date' : 'date and time',
                        $field->type === Field::DATE ? '2026-03-01' : '2026-03-01 19:30'
                    ));
                    continue;
                }
            }

            if ($this->isEmpty($field, $value)) {
                if ($field->isRequired) {
                    $this->setError($field, $field->type === Field::CHECKBOX
                        ? sprintf('%s has to be ticked.', $field->label)
                        : sprintf('%s is required.', $field->label));
                }
                continue;
            }

            if ($field->type === Field::SELECT && !array_key_exists((string) $value, $field->choices)) {
                $this->setError($field, sprintf('%s is not one of the options.', $field->label));
                continue;
            }

            if ($field->maxLength !== null && is_string($value) && mb_strlen($value) > $field->maxLength) {
                $this->setError($field, sprintf(
                    '%s cannot be longer than %d characters; this is %d.',
                    $field->label,
                    $field->maxLength,
                    mb_strlen($value)
                ));
                continue;
            }

            if ($field->type === Field::NUMBER && is_int($value)) {
                if ($field->min !== null && $value < $field->min) {
                    $this->setError($field, sprintf('%s cannot be less than %d.', $field->label, $field->min));
                    continue;
                }
                if ($field->max !== null && $value > $field->max) {
                    $this->setError($field, sprintf('%s cannot be more than %d.', $field->label, $field->max));
                }
            }
        }
    }

    /**
     * @param mixed $value
     */
    private function isEmpty(Field $field, $value): bool
    {
        if ($field->type === Field::CHECKBOX) {
            return $value !== true;
        }
        if ($field->type === Field::FILE) {
            return !$value instanceof UploadedFile;
        }

        return $value === null || $value === '';
    }

    /**
     * The coerced value: string, ?int, bool, ?DateTime or ?UploadedFile
     * depending on the field type.
     *
     * @return mixed
     */
    public function get(string $name)
    {
        if (!isset($this->fields[$name])) {
            throw new InvalidArgumentException(sprintf('No such field: "%s".', $name));
        }

        $value = $this->values[$name] ?? null;

        // An unparseable date never reaches a caller: validate() has already
        // refused the form.
        return $value === false ? null : $value;
    }

    public function getString(string $name): string
    {
        $value = $this->get($name);

        return is_string($value) ? $value : '';
    }

    /**
     * An integer, or null for "not given".
     *
     * Accepts a numeric STRING as well as an int, because a `select` whose
     * options are database ids coerces to a string - only a `number` field
     * coerces to an int. Returning null for a select would silently drop
     * every relationship on every form: a series saved with no parent, a
     * broadcast with no service, an episode with no image, all without an
     * error. Which is exactly what happened before this accepted strings.
     */
    public function getInt(string $name): ?int
    {
        $value = $this->get($name);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    public function getBool(string $name): bool
    {
        return $this->get($name) === true;
    }

    public function getDate(string $name): ?DateTime
    {
        $value = $this->get($name);

        return $value instanceof DateTime ? $value : null;
    }

    public function getFile(string $name): ?UploadedFile
    {
        $value = $this->get($name);

        return $value instanceof UploadedFile ? $value : null;
    }

    /**
     * Attach a problem the controller found - a duplicate pid, an entity that
     * no longer exists - to the field that caused it, so it is reported in the
     * same place and the same way as a built-in rule.
     */
    public function addError(string $name, string $message): void
    {
        if (isset($this->fields[$name])) {
            $this->setError($this->fields[$name], $message);

            return;
        }

        $this->formErrors[] = $message;
    }

    public function addFormError(string $message): void
    {
        $this->formErrors[] = $message;
    }

    private function setError(Field $field, string $message): void
    {
        if ($field->error === null) {
            $field->error = $message;
        }
    }

    public function hasErrors(): bool
    {
        if ($this->formErrors) {
            return true;
        }

        foreach ($this->fields as $field) {
            if ($field->error !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    public function getFormErrors(): array
    {
        return $this->formErrors;
    }

    /**
     * Every error on the form, for the summary at the top. A long form with a
     * problem in field 14 is otherwise a hunt.
     *
     * @return array<string, string> label => message
     */
    public function getErrorSummary(): array
    {
        $summary = [];
        foreach ($this->fields as $field) {
            if ($field->error !== null) {
                $summary[$field->name] = $field->error;
            }
        }

        return $summary;
    }
}
