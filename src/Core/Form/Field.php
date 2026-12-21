<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use BackedEnum;
use Brick\Math\BigDecimal;
use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\Money\Currency;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\SelectOption;
use Xite\Xitekit\Core\Table\Search;
use Xite\Xitekit\Core\Text;
use Xite\Xitekit\Core\Validate;
use Xite\Xitekit\Core\ValidationError;

/**
 * One form field (`field.schema.json`, §8.15). Setters check their argument and refuse a key
 * the field's type does not have; rules that span keys (a masked field stays readonly, a
 * password input is never trimmed or pre-filled, group and repeater rules of D121 and D122) are
 * checked when the field is serialized.
 *
 * `visibleIf()` and `can()` gate the whole field: a gated field is absent, never sent
 * disabled. `visible(false)` instead sends a field the client keeps out of view.
 */
final class Field
{
    use Gated;

    /** Most items of a `tags` or `text_list` value (D60). */
    public const int MAX_STRING_LIST_ITEMS = 1000;

    /** Most characters of one `tags` or `text_list` item (D60). */
    public const int MAX_STRING_LIST_ITEM = 255;

    private const array BASE = ['label', 'help', 'placeholder', 'required', 'disabled', 'readonly', 'visible', 'size', 'class', 'attrs', 'rules', 'dependsOn', 'disableUntilDependenciesSet', 'can', 'sensitive', 'masked', 'mask', 'revealable', 'translatable', 'prepend', 'append', 'autocomplete'];

    /** D121, D122: keys a group or repeater does not hold. */
    private const array CONTAINER_REFUSED = ['placeholder', 'rules', 'dependsOn', 'disableUntilDependenciesSet', 'sensitive', 'masked', 'mask', 'revealable', 'translatable', 'prepend', 'append', 'autocomplete', 'attrs'];

    private const array TYPE_KEYS = [
        'text' => ['inputType', 'min', 'max', 'step', 'minLength', 'maxLength', 'generator', 'trim', 'confirmation', 'currentPassword'],
        'textarea' => ['rows', 'maxLength', 'trim'],
        'boolean' => ['variant'],
        'select' => ['options', 'multiple', 'searchable', 'nullable'],
        'async_select' => ['source', 'multiple', 'tree', 'searchable', 'nullable', 'minInputLength', 'limit', 'selected', 'search', 'create', 'edit'],
        'datetime' => ['time', 'format', 'timeFormat', 'mode', 'allowClear', 'min', 'max'],
        'time' => ['allowClear', 'seconds'],
        'money' => ['currency', 'currencies', 'precision', 'min', 'max', 'step', 'lazy'],
        'phone' => ['country', 'countries', 'nonGeographic'],
        'checkbox' => ['options', 'multiple'],
        'radio' => ['options', 'inline'],
        'rich_text' => ['toolbar', 'minHeight'],
        'markdown' => ['initialEditType', 'previewStyle', 'height', 'toolbarItems'],
        'key_value' => ['keyLabel', 'valueLabel', 'keyPlaceholder', 'valuePlaceholder', 'addLabel'],
        'file' => ['multiple', 'accept', 'maxSize', 'existing', 'maxFiles'],
        'media_gallery' => ['collection', 'sortable', 'maxFiles', 'existing'],
        'tags' => ['suggestions', 'allowCreate', 'maxItems'],
        'text_list' => ['addLabel', 'maxItems'],
        'component' => ['component', 'props'],
        'group' => ['fields'],
        'repeater' => ['fields', 'min', 'max', 'sortable', 'addLabel'],
    ];

    /** @var array<string, mixed> wire members other than `type` and `name`, set ones only */
    private array $wire = [];

    /** @var list<self>|null */
    private ?array $children = null;

    private bool $notSecret = false;

    private function __construct(public readonly FieldType $type, public readonly string $name)
    {
        Check::name($name, 'field name');
    }

    public static function of(FieldType $type, string|BackedEnum $name): self
    {
        return new self($type, Name::of($name));
    }

    public static function text(string|BackedEnum $name): self
    {
        return new self(FieldType::Text, Name::of($name));
    }

    public static function input(InputType $inputType, string|BackedEnum $name): self
    {
        return self::text($name)->inputType($inputType);
    }

    public static function email(string|BackedEnum $name): self
    {
        return self::input(InputType::Email, $name);
    }

    /** A password input: never trimmed, never pre-filled (D20); `current_password` gets its autocomplete (D51). */
    public static function password(string|BackedEnum $name): self
    {
        $field = self::input(InputType::Password, $name)->trim(false);

        return $field->name === 'current_password' ? $field->autocomplete('current-password') : $field;
    }

    public static function hidden(string|BackedEnum $name): self
    {
        return self::input(InputType::Hidden, $name);
    }

    public static function number(string|BackedEnum $name): self
    {
        return self::input(InputType::Number, $name);
    }

    public static function textarea(string|BackedEnum $name): self
    {
        return new self(FieldType::Textarea, Name::of($name));
    }

    public static function boolean(string|BackedEnum $name): self
    {
        return new self(FieldType::Boolean, Name::of($name));
    }

    /** A single checkbox (a `boolean` with `variant: checkbox`). */
    public static function checkbox(string|BackedEnum $name): self
    {
        return self::boolean($name)->variant(BooleanVariant::Checkbox);
    }

    /** @param list<SelectOption> $options */
    public static function checkboxGroup(string|BackedEnum $name, array $options): self
    {
        return (new self(FieldType::Checkbox, Name::of($name)))->options($options);
    }

    /** @param list<SelectOption> $options */
    public static function select(string|BackedEnum $name, array $options): self
    {
        return (new self(FieldType::Select, Name::of($name)))->options($options);
    }

    /**
     * A select over the cases of a backed enum: the value is the case's value, the label its
     * `label()` when the enum has one, else its name.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    public static function selectEnum(string|BackedEnum $name, string $enum): self
    {
        $options = [];
        foreach ($enum::cases() as $case) {
            $label = method_exists($case, 'label') ? $case->label() : $case->name;
            $options[] = SelectOption::of($case->value, is_string($label) ? $label : $case->name);
        }
        if ($options === []) {
            throw new InvalidArgumentException(sprintf('Field::selectEnum: `%s` has no cases', Name::of($name)));
        }

        return self::select($name, $options);
    }

    /** @param list<SelectOption> $options at least one */
    public static function radio(string|BackedEnum $name, array $options): self
    {
        if ($options === []) {
            throw new InvalidArgumentException('a radio field has at least one option');
        }

        return (new self(FieldType::Radio, Name::of($name)))->options($options);
    }

    /** A select whose options load from `GET {endpoint}/options/{options}`. */
    public static function asyncSelect(string|BackedEnum $name, string $options): self
    {
        $field = new self(FieldType::AsyncSelect, Name::of($name));

        return $field->set('source', ['options' => Check::name($options, 'options name')]);
    }

    /** A date picker; `withTime()` for an instant, `range()` for `{from, to}`. */
    public static function date(string|BackedEnum $name): self
    {
        return new self(FieldType::Datetime, Name::of($name));
    }

    public static function time(string|BackedEnum $name): self
    {
        return new self(FieldType::Time, Name::of($name));
    }

    public static function money(string|BackedEnum $name, Currency|string $currency): self
    {
        $currency = $currency instanceof Currency ? $currency : Currency::of($currency);

        return (new self(FieldType::Money, Name::of($name)))->set('currency', $currency->code);
    }

    public static function phone(string|BackedEnum $name): self
    {
        return new self(FieldType::Phone, Name::of($name));
    }

    /** Rich text; the server sanitizes the stored value. */
    public static function richText(string|BackedEnum $name): self
    {
        return new self(FieldType::RichText, Name::of($name));
    }

    public static function markdown(string|BackedEnum $name): self
    {
        return new self(FieldType::Markdown, Name::of($name));
    }

    /** An object of string keys to string values. */
    public static function keyValue(string|BackedEnum $name): self
    {
        return new self(FieldType::KeyValue, Name::of($name));
    }

    /**
     * An upload via `POST {endpoint}/upload/{name}` (D69).
     *
     * @param  list<string>  $accept  MIME types (`image/*`) or extensions (`.pdf`)
     */
    public static function file(string|BackedEnum $name, array $accept = []): self
    {
        $field = new self(FieldType::File, Name::of($name));

        return $accept === [] ? $field : $field->accept($accept);
    }

    /** A list of stored media (D69); `$collection` names the media library collection, when there is one. */
    public static function mediaGallery(string|BackedEnum $name, ?string $collection = null): self
    {
        $field = new self(FieldType::MediaGallery, Name::of($name));

        return $collection === null ? $field : $field->set('collection', Check::name($collection, 'collection'));
    }

    /** A registered client component with JSON props. */
    public static function component(string|BackedEnum $name, string $component): self
    {
        if (! Validate::componentName($component)) {
            throw new InvalidArgumentException("`{$component}` is not a component name (`^[A-Z][A-Za-z0-9]*$`)");
        }

        return (new self(FieldType::Component, Name::of($name)))->set('component', $component);
    }

    /** Labels: unique strings (D60). */
    public static function tags(string|BackedEnum $name): self
    {
        return new self(FieldType::Tags, Name::of($name));
    }

    /** Ordered short texts (D60). */
    public static function textList(string|BackedEnum $name): self
    {
        return new self(FieldType::TextList, Name::of($name));
    }

    /**
     * D121: a named group; the value is an object keyed by the child names.
     *
     * @param  list<self>  $fields  1 to 50
     */
    public static function group(string|BackedEnum $name, array $fields): self
    {
        return (new self(FieldType::Group, Name::of($name)))->withChildren($fields);
    }

    /**
     * D122: a list of rows built from the template fields; the value is a list of objects.
     *
     * @param  list<self>  $fields  1 to 50
     */
    public static function repeater(string|BackedEnum $name, array $fields): self
    {
        return (new self(FieldType::Repeater, Name::of($name)))->withChildren($fields);
    }

    // ---- common keys ---------------------------------------------------------------------

    public function label(string $label): self
    {
        return $this->set('label', Check::plainText($label, 'field label'));
    }

    /** Help text: plain text or the server-sanitized inline set `<b>`, `<i>`, `<a href>`. */
    public function help(string $help): self
    {
        return $this->set('help', Check::plainText($help, 'field help'));
    }

    public function placeholder(?string $placeholder): self
    {
        return $this->set('placeholder', $placeholder === null ? null : Check::plainText($placeholder, 'placeholder'));
    }

    public function required(bool $required = true): self
    {
        return $this->set('required', $required);
    }

    public function disabled(bool $disabled = true): self
    {
        return $this->set('disabled', $disabled);
    }

    /** Disabled unless `$enabled`. */
    public function disabledUnless(bool $enabled): self
    {
        return $enabled ? $this : $this->disabled();
    }

    public function readonly(bool $readonly = true): self
    {
        return $this->set('readonly', $readonly);
    }

    /** Readonly unless `$editable`. */
    public function readonlyUnless(bool $editable): self
    {
        return $editable ? $this : $this->readonly();
    }

    /**
     * `visible: false`: the field is sent but kept out of view by the client. To leave a field
     * out, use `visibleIf()` or `can()`.
     */
    public function visible(bool $visible): self
    {
        return $this->set('visible', $visible);
    }

    /** The width in grid columns, 1 to 12. */
    public function size(int $size): self
    {
        return $this->set('size', Check::between($size, 1, 12, 'field size'));
    }

    public function class(string $class): self
    {
        return $this->set('class', Check::cssClass($class));
    }

    /** An HTML attribute of the input: no `on*` handler, no `style`; a string, boolean or safe integer. */
    public function attr(string $name, string|bool|int $value): self
    {
        if (! Validate::attrName($name)) {
            throw new InvalidArgumentException("attribute `{$name}` is not allowed (no `on*` event handler, no `style`)");
        }
        $attrs = $this->wire['attrs'] ?? [];
        assert(is_array($attrs));
        $attrs[$name] = Check::scalar($value, "attribute `{$name}`");

        return $this->set('attrs', $attrs);
    }

    /**
     * Every HTML attribute of the input at once (an empty array sends `attrs: {}`).
     *
     * @param  array<mixed>  $attrs
     */
    public function attrs(array $attrs): self
    {
        $this->wire['attrs'] = [];
        foreach ($attrs as $name => $value) {
            if (! is_string($name) || ! (is_string($value) || is_bool($value) || is_int($value))) {
                throw new InvalidArgumentException('attrs map attribute names to strings, booleans or safe integers');
            }
            $this->attr($name, $value);
        }

        return $this->set('attrs', $this->wire['attrs']);
    }

    /**
     * Validation rules (`required`, `max:255`, ...). Only the D84 client vocabulary is sent;
     * a rule that reveals data (`in:`, `regex:`, `unique`, `exists`) fails the render.
     *
     * @param  array<mixed>  $rules
     */
    public function rules(array $rules): self
    {
        foreach ($rules as $rule) {
            if (! is_string($rule) || preg_match('/^[a-z_]+(:.+)?$/Ds', $rule) !== 1 || ! Text::isUtf8($rule)) {
                throw new InvalidArgumentException('a rule is `name` or `name:parameters` (`^[a-z_]+(:.+)?$`)');
            }
        }

        return $this->set('rules', array_values($rules));
    }

    /**
     * Fields whose values this field's options or state depend on (`/resolve`, options URLs).
     *
     * @param  list<string|BackedEnum>  $names
     */
    public function dependsOn(array $names): self
    {
        return $this->set('dependsOn', Check::uniqueNames(Name::all($names), '`dependsOn`'));
    }

    public function disableUntilDependenciesSet(bool $disable = true): self
    {
        return $this->set('disableUntilDependenciesSet', $disable);
    }

    /** An ability the client may show or hide UI by; never a security boundary. */
    public function ability(string $ability, bool $allowed): self
    {
        if (preg_match('/^[a-z][A-Za-z0-9_-]*$/D', $ability) !== 1) {
            throw new InvalidArgumentException("ability `{$ability}` is not `^[a-z][A-Za-z0-9_-]*$`");
        }
        $can = $this->wire['can'] ?? [];
        assert(is_array($can));
        $can[$ability] = $allowed;

        return $this->set('can', $can);
    }

    /** A sensitive value: never a `dependsOn` source and never logged. */
    public function sensitive(bool $sensitive = true): self
    {
        return $this->set('sensitive', $sensitive);
    }

    /**
     * Show the value masked and readonly (§6a.6, D113); the form value is the mask string or
     * null, and any submitted value is ignored.
     */
    public function masked(Mask $mask): self
    {
        $problem = $mask->problem();
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return $this->set('masked', true)->set('mask', $mask)->set('readonly', true);
    }

    public function revealable(bool $revealable = true): self
    {
        return $this->set('revealable', $revealable);
    }

    /**
     * D71: a value per locale. `null` sends `translatable: null` (no locale).
     *
     * @param  array<mixed>|null  $locales  at least one, unique
     */
    public function translatable(?array $locales): self
    {
        if ($locales !== null) {
            foreach ($locales as $locale) {
                if (! is_string($locale) || ! Validate::locale($locale)) {
                    throw new InvalidArgumentException('a translatable locale is `^[a-z]{2,3}(-[A-Z]{2})?$`');
                }
            }
            if ($locales === [] || count(array_unique($locales)) !== count($locales)) {
                throw new InvalidArgumentException('`translatable` lists one or more locales, each once');
            }
            $locales = array_values($locales);
        }

        return $this->set('translatable', $locales);
    }

    public function prepend(?string $text): self
    {
        return $this->set('prepend', $text === null ? null : Check::plainText($text, 'prepend'));
    }

    public function append(?string $text): self
    {
        return $this->set('append', $text === null ? null : Check::plainText($text, 'append'));
    }

    public function autocomplete(string $autocomplete): self
    {
        if (preg_match('/^[a-z0-9 -]+$/D', $autocomplete) !== 1) {
            throw new InvalidArgumentException('`autocomplete` is `^[a-z0-9 -]+$`');
        }

        return $this->set('autocomplete', $autocomplete);
    }

    /**
     * The name only looks like a secret (`token_count`): send the entry as it is. Without this,
     * a value whose name looks like a secret fails the render unless it is masked (XIT-154).
     */
    public function notSecret(): self
    {
        $this->notSecret = true;

        return $this;
    }

    // ---- type keys -----------------------------------------------------------------------

    public function inputType(InputType $inputType): self
    {
        return $this->set('inputType', $inputType->value);
    }

    /** `text`: a safe integer or a decimal (D68); `money`: an amount; `datetime`: a date `YYYY-MM-DD`. */
    public function min(Money|BigDecimal|int|string $min): self
    {
        return $this->set('min', $this->bound('min', $min));
    }

    /** `text`: a safe integer or a decimal (D68); `money`: an amount; `datetime`: a date `YYYY-MM-DD`. */
    public function max(Money|BigDecimal|int|string $max): self
    {
        return $this->set('max', $this->bound('max', $max));
    }

    /** `text` or `money`: a positive step. */
    public function step(Money|BigDecimal|int|string $step): self
    {
        return $this->set('step', $this->bound('step', $step));
    }

    public function minLength(int $length): self
    {
        return $this->set('minLength', Check::between($length, 0, Number::MAX_SAFE_INTEGER, 'minLength'));
    }

    public function maxLength(int $length): self
    {
        return $this->set('maxLength', Check::between($length, 1, Number::MAX_SAFE_INTEGER, 'maxLength'));
    }

    /** D81: a server generator (`slug`, ...) the client may call through `generate`. */
    public function generator(string $generator): self
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $generator) !== 1) {
            throw new InvalidArgumentException('`generator` is a name (`^[a-z][a-z0-9_]*$`) (D81)');
        }

        return $this->set('generator', $generator);
    }

    public function trim(bool $trim = true): self
    {
        return $this->set('trim', $trim);
    }

    /** Also send a `{name}_confirmation` input. */
    public function confirmation(bool $confirmation = true): self
    {
        return $this->set('confirmation', $confirmation);
    }

    public function currentPassword(bool $current = true): self
    {
        return $this->set('currentPassword', $current);
    }

    public function rows(int $rows): self
    {
        return $this->set('rows', Check::between($rows, 1, Number::MAX_SAFE_INTEGER, 'rows'));
    }

    public function variant(BooleanVariant $variant): self
    {
        return $this->set('variant', $variant->value);
    }

    /** @param array<mixed> $options SelectOption values */
    public function options(array $options): self
    {
        foreach ($options as $option) {
            if (! $option instanceof SelectOption) {
                throw new InvalidArgumentException('options are SelectOption values');
            }
        }
        if ($this->type === FieldType::Radio && $options === []) {
            throw new InvalidArgumentException('a radio field has at least one option');
        }

        return $this->set('options', array_values($options));
    }

    public function multiple(bool $multiple = true): self
    {
        return $this->set('multiple', $multiple);
    }

    public function searchable(bool $searchable = true): self
    {
        return $this->set('searchable', $searchable);
    }

    public function nullable(bool $nullable = true): self
    {
        return $this->set('nullable', $nullable);
    }

    public function inline(bool $inline = true): self
    {
        return $this->set('inline', $inline);
    }

    public function tree(bool $tree = true): self
    {
        return $this->set('tree', $tree);
    }

    public function minInputLength(int $length): self
    {
        return $this->set('minInputLength', Check::between($length, 0, Number::MAX_SAFE_INTEGER, 'minInputLength'));
    }

    /** Options per page, 1 to 100. */
    public function limit(int $limit): self
    {
        return $this->set('limit', Check::between($limit, 1, 100, 'limit'));
    }

    /**
     * The labels of the current value, so the client shows them before any options call.
     *
     * @param  array<mixed>  $selected  SelectOption values
     */
    public function selected(array $selected): self
    {
        foreach ($selected as $option) {
            if (! $option instanceof SelectOption) {
                throw new InvalidArgumentException('selected options are SelectOption values');
            }
        }

        return $this->set('selected', array_values($selected));
    }

    public function search(Search $search): self
    {
        return $this->set('search', $search);
    }

    /** A form that creates an option (`null` sends `create: null`). A keyless ref is refused (D95). */
    public function create(?FormRef $form): self
    {
        return $this->set('create', self::childRef($form));
    }

    /** A form that edits the selected option (`null` sends `edit: null`). */
    public function edit(?FormRef $form): self
    {
        return $this->set('edit', self::childRef($form));
    }

    public function withTime(bool $time = true): self
    {
        return $this->set('time', $time);
    }

    /** A display pattern, at most 64 characters. */
    public function format(string $format): self
    {
        return $this->set('format', self::pattern($format));
    }

    public function timeFormat(string $format): self
    {
        return $this->set('timeFormat', self::pattern($format));
    }

    /** `{from, to}`. */
    public function range(): self
    {
        return $this->set('mode', DateMode::Range->value);
    }

    public function mode(DateMode $mode): self
    {
        return $this->set('mode', $mode->value);
    }

    public function allowClear(bool $allow = true): self
    {
        return $this->set('allowClear', $allow);
    }

    public function seconds(bool $seconds = true): self
    {
        return $this->set('seconds', $seconds);
    }

    /** @param list<Currency|string> $currencies at least one, unique */
    public function currencies(array $currencies): self
    {
        $codes = array_map(static fn (Currency|string $currency): string => ($currency instanceof Currency ? $currency : Currency::of($currency))->code, $currencies);
        if ($codes === [] || count(array_unique($codes)) !== count($codes)) {
            throw new InvalidArgumentException('`currencies` lists one or more currencies, each once');
        }

        return $this->set('currencies', $codes);
    }

    public function precision(int $precision): self
    {
        return $this->set('precision', Check::between($precision, 0, 8, 'precision'));
    }

    public function lazy(bool $lazy = true): self
    {
        return $this->set('lazy', $lazy);
    }

    /** The default region (`UA`). */
    public function country(string $country): self
    {
        return $this->set('country', self::region($country));
    }

    /** @param list<string> $countries region codes, at least one, unique */
    public function countries(array $countries): self
    {
        if ($countries === [] || count(array_unique($countries)) !== count($countries)) {
            throw new InvalidArgumentException('`countries` lists region codes (`UA`), at least one, each once');
        }

        return $this->set('countries', array_map(self::region(...), $countries));
    }

    /** D114: also accept non-geographic numbers (`+800`), never on `auth.*` or `profile.*` forms. */
    public function nonGeographic(bool $accept = true): self
    {
        return $this->set('nonGeographic', $accept);
    }

    /** @param array<mixed> $items toolbar items `^[a-z][a-zA-Z0-9_-]*$` */
    public function toolbar(array $items): self
    {
        return $this->set('toolbar', self::toolbarNames($items));
    }

    public function minHeight(int $height): self
    {
        return $this->set('minHeight', Check::between($height, 0, Number::MAX_SAFE_INTEGER, 'minHeight'));
    }

    public function initialEditType(MarkdownEditType $type): self
    {
        return $this->set('initialEditType', $type->value);
    }

    public function previewStyle(MarkdownPreview $style): self
    {
        return $this->set('previewStyle', $style->value);
    }

    public function height(int $height): self
    {
        return $this->set('height', Check::between($height, 0, Number::MAX_SAFE_INTEGER, 'height'));
    }

    /** @param array<mixed> $groups lists of toolbar item names */
    public function toolbarItems(array $groups): self
    {
        $names = [];
        foreach ($groups as $group) {
            $names[] = is_array($group) ? self::toolbarNames($group) : throw new InvalidArgumentException('toolbar items are groups of names');
        }

        return $this->set('toolbarItems', $names);
    }

    public function keyLabel(string $label): self
    {
        return $this->set('keyLabel', Check::plainText($label, 'keyLabel'));
    }

    public function valueLabel(string $label): self
    {
        return $this->set('valueLabel', Check::plainText($label, 'valueLabel'));
    }

    public function keyPlaceholder(string $text): self
    {
        return $this->set('keyPlaceholder', Check::plainText($text, 'keyPlaceholder'));
    }

    public function valuePlaceholder(string $text): self
    {
        return $this->set('valuePlaceholder', Check::plainText($text, 'valuePlaceholder'));
    }

    /** The add button of a `key_value`, `text_list` or `repeater` (1 to 64 characters on a repeater). */
    public function addLabel(string $label): self
    {
        if ($this->type === FieldType::Repeater && ! in_array(Text::length($label), range(1, 64), true)) {
            throw new InvalidArgumentException("a repeater's `addLabel` has 1 to 64 characters (D122)");
        }

        return $this->set('addLabel', Check::plainText($label, 'addLabel'));
    }

    /** @param array<mixed> $accept MIME types (`image/*`) or extensions (`.pdf`) */
    public function accept(array $accept): self
    {
        foreach ($accept as $item) {
            if (! is_string($item) || preg_match('/^([a-z]+\/[a-z0-9.+*-]+|\.[a-z0-9]+)$/D', $item) !== 1) {
                throw new InvalidArgumentException('an `accept` entry is a MIME type or an extension');
            }
        }

        return $this->set('accept', array_values($accept));
    }

    public function maxSize(int $bytes): self
    {
        return $this->set('maxSize', Check::between($bytes, 1, Number::MAX_SAFE_INTEGER, 'maxSize'));
    }

    /**
     * Stored media the field keeps (D69); a value names them by `{id}`.
     *
     * @param  array<mixed>  $media  Media values
     */
    public function existing(array $media): self
    {
        foreach ($media as $item) {
            if (! $item instanceof Media) {
                throw new InvalidArgumentException('existing media are Media values');
            }
        }

        return $this->set('existing', array_values($media));
    }

    public function maxFiles(int $files): self
    {
        return $this->set('maxFiles', Check::between($files, 1, Number::MAX_SAFE_INTEGER, 'maxFiles'));
    }

    public function sortable(bool $sortable = true): self
    {
        return $this->set('sortable', $sortable);
    }

    /** @param array<mixed> $suggestions 1 to 255 characters each, unique */
    public function suggestions(array $suggestions): self
    {
        foreach ($suggestions as $label) {
            if (! is_string($label) || $label === '' || ! Text::isUtf8($label) || Text::length($label) > 255) {
                throw new InvalidArgumentException('a tag suggestion has 1 to 255 characters (D112)');
            }
        }
        if (count(array_unique($suggestions)) !== count($suggestions)) {
            throw new InvalidArgumentException('a tag suggestion is listed twice (D112)');
        }

        return $this->set('suggestions', array_values($suggestions));
    }

    /** Only the suggestions may be picked (`allowCreate: false`). */
    public function onlySuggestions(): self
    {
        return $this->set('allowCreate', false);
    }

    public function allowCreate(bool $allow = true): self
    {
        return $this->set('allowCreate', $allow);
    }

    public function maxItems(int $items): self
    {
        return $this->set('maxItems', Check::between($items, 1, Number::MAX_SAFE_INTEGER, 'maxItems'));
    }

    /** @param array<mixed> $props an object of JSON values */
    public function props(array $props): self
    {
        if ($props !== [] && array_is_list($props)) {
            throw new InvalidArgumentException('component props are an object');
        }
        Number::checkJson($props);

        return $this->set('props', $props);
    }

    /** D122: at least `$rows` rows, 0 to 100. */
    public function minRows(int $rows): self
    {
        $this->repeaterOnly('minRows');

        return $this->set('min', Check::between($rows, 0, Nested::MAX_REPEATER_ROWS, 'repeater min'));
    }

    /** D122: at most `$rows` rows, 1 to 100. */
    public function maxRows(int $rows): self
    {
        $this->repeaterOnly('maxRows');

        return $this->set('max', Check::between($rows, 1, Nested::MAX_REPEATER_ROWS, 'repeater max'));
    }

    // ---- reads ---------------------------------------------------------------------------

    /** A wire member as set, or null. */
    public function get(string $key): mixed
    {
        return $this->wire[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->wire);
    }

    public function flag(string $key): bool
    {
        return ($this->wire[$key] ?? null) === true;
    }

    public function inputTypeIs(InputType $type): bool
    {
        return $this->type === FieldType::Text && ($this->wire['inputType'] ?? null) === $type->value;
    }

    /**
     * A key as declared, before checks and serialization (D248 `describe-page` flags).
     *
     * @internal
     */
    public function declared(string $key): mixed
    {
        return $this->wire[$key] ?? null;
    }

    public function isPassword(): bool
    {
        return $this->inputTypeIs(InputType::Password);
    }

    public function isMasked(): bool
    {
        return $this->flag('masked');
    }

    public function mask(): ?Mask
    {
        $mask = $this->wire['mask'] ?? null;

        return $mask instanceof Mask ? $mask : null;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        $names = $this->wire['dependsOn'] ?? [];
        assert(is_array($names));

        return array_values(array_filter($names, is_string(...)));
    }

    /**
     * The `create` and `edit` refs that are set.
     *
     * @return array<'create'|'edit', FormRef>
     */
    public function formRefs(): array
    {
        $refs = [];
        foreach (['create', 'edit'] as $which) {
            $ref = $this->wire[$which] ?? null;
            if ($ref instanceof FormRef) {
                $refs[$which] = $ref;
            }
        }

        return $refs;
    }

    /** @return list<Media> */
    public function existingMedia(): array
    {
        $existing = $this->wire['existing'] ?? [];
        assert(is_array($existing));

        return array_values(array_filter($existing, static fn (mixed $item): bool => $item instanceof Media));
    }

    /** @return list<SelectOption> */
    public function optionList(): array
    {
        $options = $this->wire['options'] ?? [];
        assert(is_array($options));

        return array_values(array_filter($options, static fn (mixed $item): bool => $item instanceof SelectOption));
    }

    /** The label, else the name. */
    public function labelText(): string
    {
        $label = $this->wire['label'] ?? null;

        return is_string($label) ? $label : $this->name;
    }

    /** Whether the name counts as a secret: it looks like one and `notSecret()` was not set. */
    public function isSecretName(): bool
    {
        return ! $this->notSecret && SecretName::looks($this->name);
    }

    public function isMarkedNotSecret(): bool
    {
        return $this->notSecret;
    }

    public function isNested(): bool
    {
        return $this->type === FieldType::Group || $this->type === FieldType::Repeater;
    }

    public function isUpload(): bool
    {
        return $this->type === FieldType::File || $this->type === FieldType::MediaGallery;
    }

    /**
     * D60: a submitted `tags` or `text_list` value cleaned for saving: items trimmed, empty ones
     * dropped, tags without repeats; errors under `name.index` for an item that is no text,
     * holds a control character, is longer than 255 characters or (closed tags) is not offered,
     * and under the name for a list that is no list or is too long. Null or absent is `[]`.
     *
     * @return list<string>
     *
     * @throws ValidationError
     */
    public function stringList(mixed $value, ?string $key = null): array
    {
        $name = $key ?? $this->name;
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || ! array_is_list($value)) {
            throw ValidationError::of($name, 'Must be a list of texts.');
        }
        if (count($value) > self::MAX_STRING_LIST_ITEMS) {
            throw ValidationError::of($name, 'At most '.self::MAX_STRING_LIST_ITEMS.' items.');
        }
        $tags = $this->type === FieldType::Tags;
        $closed = $tags && ($this->wire['allowCreate'] ?? null) === false;
        $suggestions = $this->wire['suggestions'] ?? [];
        assert(is_array($suggestions));
        $errors = new ValidationError;
        $cleaned = [];
        foreach ($value as $index => $item) {
            $itemKey = "{$name}.{$index}";
            if (! is_string($item) || ! Text::isUtf8($item)) {
                $errors->error($itemKey, 'Must be a text.');

                continue;
            }
            $text = Text::trim($item);
            if (Text::hasControl($text)) {
                $errors->error($itemKey, 'Must not hold control characters.');
            } elseif (Text::length($text) > self::MAX_STRING_LIST_ITEM) {
                $errors->error($itemKey, 'At most '.self::MAX_STRING_LIST_ITEM.' characters.');
            } elseif ($text === '') {
                continue;
            } elseif ($closed && ! in_array($text, $suggestions, true)) {
                $errors->error($itemKey, 'Is not one of the offered labels.');
            } elseif (! $tags || ! in_array($text, $cleaned, true)) {
                $cleaned[] = $text;
            }
        }
        $max = $this->wire['maxItems'] ?? null;
        if (is_int($max) && count($cleaned) > $max) {
            $errors->error($name, $max === 1 ? 'At most 1 item.' : "At most {$max} items.");
        }
        if (! $errors->isEmpty()) {
            throw $errors;
        }

        return $cleaned;
    }

    /** @return list<self> the children of a group or repeater */
    public function children(): array
    {
        return $this->children ?? [];
    }

    /**
     * D122: the row bounds of a repeater: `[min, max]`.
     *
     * @return array{int, int}
     */
    public function rowBounds(): array
    {
        $min = $this->wire['min'] ?? 0;
        $max = $this->wire['max'] ?? Nested::MAX_REPEATER_ROWS;

        return [is_int($min) ? $min : 0, is_int($max) ? $max : Nested::MAX_REPEATER_ROWS];
    }

    /** D71: whether this type has a translatable value. */
    public function translates(): bool
    {
        return match ($this->type) {
            FieldType::Text => ! in_array($this->wire['inputType'] ?? null, ['password', 'hidden', 'number'], true) && ! $this->flag('confirmation'),
            FieldType::Textarea, FieldType::RichText, FieldType::Markdown, FieldType::Tags, FieldType::TextList,
            FieldType::Select, FieldType::Radio, FieldType::Checkbox, FieldType::KeyValue => true,
            default => false,
        };
    }

    /** @return list<string> the translatable locales, empty when not translatable */
    public function locales(): array
    {
        $locales = $this->wire['translatable'] ?? null;

        return is_array($locales) ? array_values(array_filter($locales, is_string(...))) : [];
    }

    /**
     * Whether a save writes this field: sent to the actor (its gates resolved and held),
     * visible, and neither readonly, disabled nor masked.
     */
    public function isWritten(): bool
    {
        return $this->isVisible()
            && ($this->wire['visible'] ?? null) !== false
            && ! $this->flag('readonly')
            && ! $this->flag('disabled')
            && ! $this->flag('masked')
            && Nested::editableAsSent($this);
    }

    /** The value of an empty form. */
    public function emptyValue(): mixed
    {
        $multiple = $this->flag('multiple');

        return match ($this->type) {
            FieldType::Boolean => false,
            FieldType::Checkbox, FieldType::MediaGallery, FieldType::Tags, FieldType::TextList, FieldType::Repeater => [],
            FieldType::Select, FieldType::AsyncSelect, FieldType::File => $multiple ? [] : null,
            FieldType::KeyValue => new \stdClass,
            FieldType::Group => (object) array_combine(
                array_map(static fn (self $child): string => $child->name, $this->children()),
                array_map(static fn (self $child): mixed => $child->emptyValue(), $this->children()),
            ),
            FieldType::Radio, FieldType::Datetime, FieldType::Time, FieldType::Money, FieldType::Phone, FieldType::Component => null,
            FieldType::Text, FieldType::Textarea, FieldType::RichText, FieldType::Markdown => '',
        };
    }

    /** D114: whether this phone field accepts non-geographic numbers. */
    public function acceptsNonGeographic(): bool
    {
        return $this->type === FieldType::Phone && $this->flag('nonGeographic');
    }

    /**
     * D114 item 2: a stored phone value this field no longer accepts (non-geographic) becomes
     * null; any other value is returned as it is.
     */
    public function sendablePhoneValue(mixed $value): mixed
    {
        if ($this->isNested()) {
            return $this->mapRows($value, static fn (self $child, mixed $inner): mixed => $child->sendablePhoneValue($inner));
        }

        return $this->strayNonGeographic($value) ? null : $value;
    }

    /**
     * D114: a non-geographic phone value in a field that does not accept one; on a group or
     * repeater, such a child value at any depth (keys that name no child are left to D121).
     */
    public function strayNonGeographic(mixed $value): bool
    {
        if ($this->isNested()) {
            $stray = false;
            $this->mapRows($value, static function (self $child, mixed $inner) use (&$stray): mixed {
                $stray = $stray || $child->strayNonGeographic($inner);

                return $inner;
            });

            return $stray;
        }
        if ($this->type !== FieldType::Phone || $this->acceptsNonGeographic()) {
            return false;
        }
        $stray = static function (mixed $phone): bool {
            if ($phone instanceof Phone) {
                return $phone->country === null || Phone::isNonGeographicNumber($phone->number);
            }
            $phone = $phone instanceof \stdClass ? get_object_vars($phone) : $phone;
            if (! is_array($phone) || array_is_list($phone) && $phone !== []) {
                return false;
            }

            return (array_key_exists('country', $phone) && $phone['country'] === null)
                || (is_string($phone['number'] ?? null) && Phone::isNonGeographicNumber($phone['number']));
        };

        return is_array($value) && array_is_list($value) && $value !== [] ? array_any($value, $stray) : $stray($value);
    }

    /**
     * `$value` of this group or repeater with each child value passed through `$map`; rows keep
     * their shape (array or `stdClass`), and anything that is no row is returned as it is.
     *
     * @param  \Closure(self, mixed): mixed  $map
     */
    private function mapRows(mixed $value, \Closure $map): mixed
    {
        $row = function (mixed $row) use ($map): mixed {
            $object = $row instanceof \stdClass;
            $members = $object ? get_object_vars($row) : $row;
            if (! is_array($members) || ($members !== [] && array_is_list($members))) {
                return $row;
            }
            foreach ($members as $name => $inner) {
                foreach ($this->children() as $child) {
                    if ($child->name === (string) $name) {
                        $members[$name] = $map($child, $inner);
                        break;
                    }
                }
            }

            return $object ? (object) $members : $members;
        };
        if ($this->type === FieldType::Group) {
            return $row($value);
        }

        return is_array($value) && array_is_list($value) ? array_map($row, $value) : $value;
    }

    /**
     * Resolve the `can()` gates of this field and its children.
     *
     * @param  Permissions|\Closure(string): bool|iterable<string>  $permissions
     */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        $this->gate()->authorize($permissions);
        foreach ($this->children() as $child) {
            $child->authorize($permissions);
        }

        return $this;
    }

    // ---- serialization -------------------------------------------------------------------

    /** Why this field may not be sent, if it may not. */
    public function problem(): ?string
    {
        $problem = $this->ownProblem() ?? Nested::fieldProblem($this);

        return $problem === null ? null : "field `{$this->name}`: {$problem}";
    }

    /**
     * The field as this actor gets it, also when sent outside a form (command fields): children
     * the actor may not see are left out, a partly locked repeater goes out readonly (D122).
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPayload when the field breaks the spec, or a group keeps no child
     */
    public function toArray(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }
        if (! $this->gate()->check()) {
            throw new InvalidPayload("field `{$this->name}` is hidden from this actor; leave it out");
        }
        $settled = Nested::settle($this) ?? throw new InvalidPayload("{$this->type->value} `{$this->name}` has no child left to send; leave it out (D121)");

        return $settled->wire();
    }

    /**
     * The wire members of a settled field. Children are filtered by their gates.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function wire(): array
    {
        $wire = ['type' => $this->type->value, 'name' => $this->name];
        foreach ($this->wire as $key => $value) {
            if ($key === 'rules') {
                assert(is_array($value));
                foreach ($value as $rule) {
                    assert(is_string($rule));
                    $refused = ClientRules::problem($rule);
                    if ($refused !== null) {
                        throw new InvalidPayload("field `{$this->name}`: {$refused}");
                    }
                }
                $value = ClientRules::sendable(array_values(array_filter($value, is_string(...))));
                if ($value === null) {
                    continue;
                }
            }
            $wire[$key] = match (true) {
                $value instanceof Mask => $value->jsonSerialize(),
                $value instanceof FormRef => $value->toArray(),
                $value instanceof Search => $value->toWire(static fn (string $key): bool => false),
                in_array($key, ['options', 'selected'], true) && is_array($value) => array_map(static fn (mixed $option): mixed => $option instanceof SelectOption ? $option->toArray() : $option, $value),
                $key === 'existing' && is_array($value) => array_map(static fn (mixed $media): mixed => $media instanceof Media ? $media->toArray() : $media, $value),
                in_array($key, ['attrs', 'can', 'props'], true) && is_array($value) => (object) $value,
                default => $value,
            };
        }
        if ($this->children !== null) {
            $wire['fields'] = array_values(array_map(
                static fn (self $child): array => $child->wire(),
                array_filter($this->children, static fn (self $child): bool => $child->gate()->check()),
            ));
        }

        return $wire;
    }

    /**
     * A copy with `$key` set to `$value`.
     *
     * @internal
     */
    public function with(string $key, mixed $value): self
    {
        $copy = clone $this;
        $copy->wire[$key] = $value;

        return $copy;
    }

    /**
     * A copy without `$key`.
     *
     * @internal
     */
    public function without(string $key): self
    {
        $copy = clone $this;
        unset($copy->wire[$key]);

        return $copy;
    }

    /** A copy owns its gate and its children, so authorizing one copy never resolves another. */
    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
        if ($this->children !== null) {
            $this->children = array_map(static fn (self $child): self => clone $child, $this->children);
        }
    }

    /**
     * A copy holding `$children` (settled children of a group or repeater).
     *
     * @internal
     *
     * @param  list<self>  $children
     */
    public function withSettledChildren(array $children): self
    {
        $copy = clone $this;
        $copy->children = $children;

        return $copy;
    }

    private function ownProblem(): ?string
    {
        $required = match ($this->type) {
            FieldType::Select, FieldType::Radio => 'options',
            FieldType::AsyncSelect => 'source',
            FieldType::Component => 'component',
            default => null,
        };
        if ($required !== null && ! array_key_exists($required, $this->wire)) {
            return "a {$this->type->value} field needs `{$required}`";
        }
        foreach ($this->arrayOf('rules') as $rule) {
            $refused = is_string($rule) ? ClientRules::problem($rule) : null;
            if ($refused !== null) {
                return $refused;
            }
        }
        if ($this->flag('masked') && $this->flag('confirmation')) {
            return 'a masked field has no `_confirmation` input (D113)';
        }
        $ids = array_map(static fn (Media $media): string => (string) $media->id, $this->existingMedia());
        if (count(array_unique($ids)) !== count($ids)) {
            return 'two `existing` media share an id (D69)';
        }
        $password = $this->isPassword();
        if (! $this->translates() && is_array($this->wire['translatable'] ?? null)) {
            return 'this type has no translatable value (D71)';
        }
        if ($password && $this->flag('trim')) {
            return 'a password input must not be trimmed (trim must be false or absent)';
        }
        if ($this->flag('masked') && ($this->mask() === null || ! $this->flag('readonly'))) {
            return 'a masked field needs a `mask` and `readonly: true`';
        }
        if (($password || $this->flag('masked')) && array_any(array_keys($this->arrayOf('attrs')), static fn (int|string $key): bool => strcasecmp((string) $key, 'value') === 0)) {
            return 'a password or masked input must not carry a value, also not in `attrs` (D20, D113)';
        }
        if ($this->type === FieldType::File && ! $this->flag('multiple') && count($this->existingMedia()) > 1) {
            return 'a `file` without `multiple` has at most one `existing` media (D69)';
        }

        return null;
    }

    /** @return array<mixed> */
    private function arrayOf(string $key): array
    {
        $value = $this->wire[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    private function set(string $key, mixed $value): self
    {
        $keys = self::TYPE_KEYS[$this->type->value];
        $base = $this->isNested() ? array_diff(self::BASE, self::CONTAINER_REFUSED) : self::BASE;
        if ($this->isUpload()) {
            $base = array_diff($base, ['masked', 'mask']);
        }
        if (! in_array($key, $keys, true) && ! in_array($key, $base, true)) {
            throw new InvalidArgumentException("`{$key}` is not a key of a {$this->type->value} field");
        }
        $this->wire[$key] = $value;

        return $this;
    }

    /** @param array<mixed> $fields */
    private function withChildren(array $fields): self
    {
        foreach ($fields as $field) {
            if (! $field instanceof self) {
                throw new InvalidArgumentException('the children of a group or repeater are fields');
            }
        }
        $this->children = array_values($fields);

        return $this;
    }

    private function repeaterOnly(string $what): void
    {
        if ($this->type !== FieldType::Repeater) {
            throw new InvalidArgumentException("`{$what}` belongs to a repeater");
        }
    }

    private function bound(string $key, Money|BigDecimal|int|string $bound): int|string
    {
        if ($this->type === FieldType::Repeater) {
            throw new InvalidArgumentException('a repeater bounds its rows with minRows() and maxRows() (D122)');
        }

        return match ($this->type) {
            FieldType::Text => self::numberBound($key, $bound),
            FieldType::Money => self::moneyBound($key, $bound),
            FieldType::Datetime => $key !== 'step' && is_string($bound) && Validate::date($bound)
                ? $bound
                : throw new InvalidArgumentException("a datetime `{$key}` is a date `YYYY-MM-DD`"),
            default => throw new InvalidArgumentException("`{$key}` is only on `text`, `money` and `datetime` fields"),
        };
    }

    private static function numberBound(string $key, Money|BigDecimal|int|string $bound): int|string
    {
        if ($bound instanceof Money) {
            throw new InvalidArgumentException("a text `{$key}` is a number");
        }
        if (is_string($bound) && ! Number::isCanonicalDecimal($bound)) {
            throw new InvalidArgumentException("`{$key}` `{$bound}` is not a safe integer or a canonical decimal string (D68)");
        }
        $figure = Number::figure($bound);
        if ($key === 'step' && BigDecimal::of($figure)->isNegativeOrZero()) {
            throw new InvalidArgumentException('a `step` must be greater than zero');
        }

        return $figure;
    }

    private static function moneyBound(string $key, Money|BigDecimal|int|string $bound): string
    {
        $amount = match (true) {
            $bound instanceof Money => $bound->amountString(),
            is_string($bound) && strlen($bound) <= 40 && preg_match('/^(?!-0(\.0+)?$)-?(0|[1-9][0-9]*)(\.[0-9]+)?$/D', $bound) === 1 => $bound,
            default => throw new InvalidArgumentException("a money `{$key}` is an amount string (\"0.00\")"),
        };
        if ($key === 'step' && BigDecimal::of($amount)->isNegativeOrZero()) {
            throw new InvalidArgumentException('a `step` must be greater than zero');
        }

        return $amount;
    }

    private static function childRef(?FormRef $form): ?FormRef
    {
        if ($form?->isKeyless() === true) {
            throw new InvalidArgumentException('`keyless` is only for the modal ref of a global command (D95)');
        }

        return $form;
    }

    private static function pattern(string $format): string
    {
        if (! Text::isUtf8($format) || Text::length($format) > 64) {
            throw new InvalidArgumentException('a display pattern has at most 64 characters');
        }

        return $format;
    }

    private static function region(mixed $code): string
    {
        if (! is_string($code) || preg_match('/^[A-Z]{2}$/D', $code) !== 1) {
            throw new InvalidArgumentException('a region code is two capital letters (`UA`)');
        }

        return $code;
    }

    /**
     * @param  array<mixed>  $items
     * @return list<string>
     */
    private static function toolbarNames(array $items): array
    {
        foreach ($items as $item) {
            if (! is_string($item) || preg_match('/^[a-z][a-zA-Z0-9_-]*$/D', $item) !== 1) {
                throw new InvalidArgumentException('a toolbar item is `^[a-z][a-zA-Z0-9_-]*$`');
            }
        }

        return array_values($items);
    }
}
