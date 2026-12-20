<?php
declare(strict_types = 1);

namespace App\Admin\Form;

use InvalidArgumentException;

/**
 * One control on an Admin form.
 *
 * A value object, not a service: a controller builds a list of these, hands
 * them to App\Admin\Form\Form, and templates/admin/_form.html.twig renders
 * them. See Form for why this exists at all rather than symfony/form.
 *
 * The fluent setters are there so a field reads as a sentence at the call
 * site, which is what makes a 15-field programme form reviewable:
 *
 *     Field::text('title', 'Title')->required()->maxLength(128)
 *         ->help('Shown everywhere this programme is listed.'),
 */
class Field
{
    public const TEXT = 'text';
    public const TEXTAREA = 'textarea';
    public const NUMBER = 'number';
    public const SELECT = 'select';
    public const CHECKBOX = 'checkbox';
    public const DATETIME = 'datetime';
    public const DATE = 'date';
    public const FILE = 'file';
    public const HIDDEN = 'hidden';
    public const PASSWORD = 'password';
    /** Not a control: a read-only fact shown in the flow of the form. */
    public const STATIC_TEXT = 'static';
    /**
     * A textarea holding HTML, upgraded in the browser to a formatting
     * toolbar by the editor bundle. It degrades to a plain textarea with no
     * JavaScript, and what it submits is sanitised server-side either way -
     * see App\Admin\Editorial\HtmlSanitiser.
     */
    public const RICHTEXT = 'richtext';

    /**
     * An ordered, editable list, held as JSON in one hidden input and edited
     * by assets/js-admin/forms/ListField.jsx: the homepage's shelves, the site
     * navigation, the footer links. `$listConfig` is what the widget is told
     * (its kind and the things it can offer); the server validates the JSON
     * it posts back, so the widget is a convenience and never the rule.
     */
    public const LIST = 'list';

    /** @var string */
    public $name;

    /** @var string */
    public $label;

    /** @var string */
    public $type;

    /** @var mixed */
    public $value;

    /** @var array<string, string> value => label */
    public $choices = [];

    /** @var bool */
    public $isRequired = false;

    /** @var string */
    public $help = '';

    /** @var string|null */
    public $error;

    /** @var string */
    public $placeholder = '';

    /** @var int|null */
    public $maxLength;

    /** @var int|null */
    public $min;

    /** @var int|null */
    public $max;

    /** @var int */
    public $rows = 4;

    /** @var string */
    public $accept = '';

    /** @var bool */
    public $isDisabled = false;

    /** @var string|null A fieldset legend. A field starting a new section names it. */
    public $section;

    /** @var bool Lay the control out at half width, to pair with its neighbour. */
    public $isNarrow = false;

    /**
     * ===================== THE SEARCHABLE SELECT =========================
     *
     * The complaint this exists for: "to add an episode I shouldn't have to
     * scroll a massive list of parent programmes unsearchable". A `<select>`
     * of every container in the catalogue asks a person to find one row in a
     * list the computer could have searched.
     *
     * `searchable('parent')` names the picker JOB this control is doing, and
     * nothing else changes: the field is still a SELECT, still carries every
     * valid option, and is still validated against those options by
     * Form::handle(). The job name goes out as `data-admin-picker` on the
     * wrapper, assets/js-admin/forms mounts the SAME
     * assets/js-admin/editor/Picker.jsx the editing surface uses over it, and
     * the plain control is what is left if that never happens.
     *
     * THE SCOPE IS NOT SENT. `for=<job>` is resolved to a type list by
     * App\Admin\Controller\Api\CatalogueApiController::search(), server-side,
     * so a client cannot ask for a scope it should not have - which is how
     * cycle safety on `parent` stays something the UI is not trusted with.
     * `$searchExclude` is the one number the client does pass, and it is only
     * ever "and not this one's own subtree".
     *
     * @var string one of self::PICKER_JOBS, or '' for a plain select
     */
    public $searchFor = '';

    /** @var int|null The entity whose own subtree the picker must exclude. */
    public $searchExclude;

    /** @var array<string, mixed> for a LIST: what the widget is given */
    public $listConfig = [];

    /**
     * The picker jobs the server will answer, which is the switch in
     * CatalogueApiController::search(). Named here so that a typo in a
     * controller is an exception at build time rather than a picker that
     * silently searches the whole catalogue - `search()` falls back to
     * `programme` for anything it does not recognise, which is the right
     * thing for it to do and the wrong thing to find out about in a browser.
     */
    public const PICKER_JOBS = [
        'parent',
        'podcast-show',
        'promotion-target',
        'picture',
        'clip',
        'gallery',
        'member',
        'person',
        'service',
        'version',
        'programme',
        'article',
    ];

    private function __construct(string $name, string $label, string $type)
    {
        $this->name = $name;
        $this->label = $label;
        $this->type = $type;
    }

    public static function text(string $name, string $label): self
    {
        return new self($name, $label, self::TEXT);
    }

    public static function textarea(string $name, string $label): self
    {
        return new self($name, $label, self::TEXTAREA);
    }

    /**
     * Rich text: the only field type whose value is stored and rendered as
     * HTML rather than escaped. Everything it submits goes through
     * App\Admin\Editorial\HtmlSanitiser's allow-list before it is stored.
     */
    public static function richtext(string $name, string $label): self
    {
        $field = new self($name, $label, self::RICHTEXT);
        $field->rows = 10;

        return $field;
    }

    public static function number(string $name, string $label): self
    {
        return new self($name, $label, self::NUMBER);
    }

    /** @param array<string, string> $choices value => label */
    public static function select(string $name, string $label, array $choices): self
    {
        $field = new self($name, $label, self::SELECT);
        $field->choices = $choices;

        return $field;
    }

    public static function checkbox(string $name, string $label): self
    {
        return new self($name, $label, self::CHECKBOX);
    }

    public static function datetime(string $name, string $label): self
    {
        return new self($name, $label, self::DATETIME);
    }

    public static function date(string $name, string $label): self
    {
        return new self($name, $label, self::DATE);
    }

    public static function file(string $name, string $label): self
    {
        return new self($name, $label, self::FILE);
    }

    /**
     * @param mixed $value the list, JSON-encoded into the hidden input
     * @param array<string, mixed> $config `kind` plus whatever that kind offers
     */
    public static function orderedList(string $name, string $label, $value, array $config): self
    {
        $field = new self($name, $label, self::LIST);
        $field->value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $field->listConfig = $config;

        return $field;
    }

    public static function hidden(string $name): self
    {
        return new self($name, '', self::HIDDEN);
    }

    public static function password(string $name, string $label): self
    {
        return new self($name, $label, self::PASSWORD);
    }

    /** @param mixed $value */
    public static function readOnly(string $name, string $label, $value): self
    {
        $field = new self($name, $label, self::STATIC_TEXT);
        $field->value = $value;

        return $field;
    }

    public function required(bool $required = true): self
    {
        $this->isRequired = $required;

        return $this;
    }

    /** @param mixed $value */
    public function withValue($value): self
    {
        $this->value = $value;

        return $this;
    }

    public function help(string $help): self
    {
        $this->help = $help;

        return $this;
    }

    public function placeholder(string $placeholder): self
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function maxLength(int $maxLength): self
    {
        $this->maxLength = $maxLength;

        return $this;
    }

    public function range(?int $min, ?int $max = null): self
    {
        $this->min = $min;
        $this->max = $max;

        return $this;
    }

    public function rows(int $rows): self
    {
        $this->rows = $rows;

        return $this;
    }

    public function accept(string $accept): self
    {
        $this->accept = $accept;

        return $this;
    }

    public function disabled(bool $disabled = true): self
    {
        $this->isDisabled = $disabled;

        return $this;
    }

    public function section(string $section): self
    {
        $this->section = $section;

        return $this;
    }

    public function narrow(bool $narrow = true): self
    {
        $this->isNarrow = $narrow;

        return $this;
    }

    /**
     * Search this select instead of scrolling it.
     *
     * Only meaningful on a SELECT, because the options are the allow-list the
     * picker is choosing within and the control it degrades to.
     *
     * @param string   $forWhat         a picker job: see self::PICKER_JOBS
     * @param int|null $excludeSubtreeOf the thing being edited, when choosing
     *                                   its parent would otherwise be able to
     *                                   put it inside itself
     */
    public function searchable(string $forWhat, ?int $excludeSubtreeOf = null): self
    {
        if (!in_array($forWhat, self::PICKER_JOBS, true)) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not a picker job. The server answers these: %s.',
                $forWhat,
                implode(', ', self::PICKER_JOBS)
            ));
        }

        if ($this->type !== self::SELECT) {
            throw new InvalidArgumentException(sprintf(
                'Only a select can be made searchable; "%s" is a %s. The options are both '
                . 'the picker\'s allow-list and what it degrades to.',
                $this->name,
                $this->type
            ));
        }

        $this->searchFor = $forWhat;
        $this->searchExclude = $excludeSubtreeOf;

        return $this;
    }
}
