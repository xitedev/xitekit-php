<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use JsonSerializable;
use stdClass;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Media;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\Spec;

/**
 * A form (`form.schema.json`, kind `form`): fields, their values and how the client submits
 * them. `toArray()` checks the form as a whole and sends what this actor gets:
 *
 * - fields whose gates fail are absent, with their values, `_confirmation` inputs, rules that
 *   name them, `dependsOn` entries and `fillFrom` sources (D73);
 * - groups and repeaters keep only the children the actor sees (D121, D122);
 * - a password input never carries a value (D20), a masked field only its mask string (D113);
 * - a value whose name looks like a secret fails the render unless its field is masked or
 *   marked `notSecret()` (XIT-154), also inside an object value;
 * - client rules that reveal data fail the render; other non-vocabulary rules are left out (D84);
 * - wizard steps keep only the fields sent, and fall away below two steps (D123).
 */
final class Form implements JsonSerializable
{
    public const int MAX_STEPS = 10;

    private FormMode $mode = FormMode::Page;

    private ?string $title = null;

    private ?string $description = null;

    private ?FormModel $model = null;

    private ?ModalOptions $modal = null;

    private ?FormPage $page = null;

    /** @var array<string, mixed> */
    private array $values = [];

    /** @var list<Field> */
    private array $fields = [];

    /** @var array<string, list<string>>|null */
    private ?array $rulesClient = null;

    /** @var array<string, string>|null */
    private ?array $submit = null;

    /** @var array<string, bool> */
    private array $can = [];

    private ?LockedState $locked = null;

    private ?string $i18n = null;

    /** @var list<FormStep>|null */
    private ?array $steps = null;

    private function __construct(public readonly string $id, public readonly string $endpoint) {}

    /** A page form `$id` that submits to `$endpoint` (`POST`, or `PUT {endpoint}/{key}` with a model). */
    public static function make(string $id, string $endpoint): self
    {
        return new self(Check::identifier($id, 'form id'), Check::endpoint($endpoint));
    }

    public function title(string $title): self
    {
        $this->title = Check::plainText($title, 'form title');

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = Check::plainText($description, 'form description');

        return $this;
    }

    /** Open as a modal or slideover. */
    public function modal(?ModalOptions $options = null): self
    {
        $this->mode = FormMode::Modal;
        $this->modal = $options ?? ModalOptions::make();

        return $this;
    }

    public function model(FormModel $model): self
    {
        $this->model = $model;

        return $this;
    }

    public function page(FormPage $page): self
    {
        $this->page = $page;

        return $this;
    }

    /** Add `$field` with its empty value, unless a value is set already (an upload field starts without one; a masked field with null). */
    public function field(Field $field): self
    {
        if (! $field->isUpload() && ! array_key_exists($field->name, $this->values)) {
            $this->values[$field->name] = $field->isMasked() ? null : $field->emptyValue();
        }
        $this->fields[] = $field;

        return $this;
    }

    /** Add `$field` without a value. */
    public function fieldWithoutValue(Field $field): self
    {
        $this->fields[] = $field;

        return $this;
    }

    /** Remove field `$name` with its value and its `_confirmation` value. */
    public function withoutField(string $name): self
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name && $field->flag('confirmation')) {
                unset($this->values["{$name}_confirmation"]);
            }
        }
        $this->fields = array_values(array_filter($this->fields, static fn (Field $field): bool => $field->name !== $name));
        unset($this->values[$name]);

        return $this;
    }

    /** The value of input `$name`: JSON data (arrays, `stdClass`, scalars, `Money`, `Phone`). */
    public function value(string $name, mixed $value): self
    {
        $this->values[Check::name($name, 'value name')] = $value;

        return $this;
    }

    /**
     * Client rule hints for input `$name` (D84), on top of the fields' own `rules`.
     *
     * @param  array<mixed>  $rules
     */
    public function rulesClient(string $name, array $rules): self
    {
        foreach ($rules as $rule) {
            if (! is_string($rule) || preg_match('/^[a-z_]+(:.+)?$/Ds', $rule) !== 1) {
                throw new InvalidArgumentException('a rule is `name` or `name:parameters`');
            }
        }
        $this->rulesClient[Check::name($name, 'rulesClient key')] = array_values(array_filter($rules, is_string(...)));

        return $this;
    }

    public function submit(?string $label = null, ?SubmitMethod $method = null, ?string $icon = null): self
    {
        $this->submit = array_filter([
            'label' => $label === null ? null : Check::plainText($label, 'submit label'),
            'icon' => $icon === null ? null : Check::icon($icon),
            'method' => $method?->value,
        ], static fn (?string $value): bool => $value !== null);

        return $this;
    }

    /** An ability the client may show or hide UI by; never a security boundary. */
    public function can(string $ability, bool $allowed): self
    {
        if (preg_match('/^[a-z][A-Za-z0-9_-]*$/D', $ability) !== 1) {
            throw new InvalidArgumentException("ability `{$ability}` is not `^[a-z][A-Za-z0-9_-]*$`");
        }
        $this->can[$ability] = $allowed;

        return $this;
    }

    public function locked(LockedState $locked): self
    {
        $this->locked = $locked;

        return $this;
    }

    /** The dictionary namespace of the form's texts. */
    public function i18n(string $namespace): self
    {
        if (preg_match('/^[a-z][a-z0-9_-]*$/D', $namespace) !== 1) {
            throw new InvalidArgumentException('`i18n` is `^[a-z][a-z0-9_-]*$`');
        }
        $this->i18n = $namespace;

        return $this;
    }

    /** D123: a wizard step; a wizard has 2 to 10 steps naming every top-level field once. */
    public function step(FormStep $step): self
    {
        $this->steps[] = $step;

        return $this;
    }

    /**
     * Resolve the `can()` gates of every field.
     *
     * @param  Permissions|\Closure(string): bool|iterable<string>  $permissions
     */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        foreach ($this->fields as $field) {
            $field->authorize($permissions);
        }

        return $this;
    }

    /** @return list<Field> */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * A copy with `$field` in place of the field of the same name. `$field` must derive from
     * the form's own field through `with()` / `without()`, so it keeps that field's gate.
     *
     * @internal
     */
    public function withFieldReplaced(Field $field): self
    {
        $copy = clone $this;
        $copy->fields = array_map(static fn (Field $own): Field => $own->name === $field->name ? $field : $own, $this->fields);

        return $copy;
    }

    /**
     * The visible fields among `$names`, in form order, as the form sends them to this actor:
     * gated children left out (D121, D122), keys naming hidden inputs stripped, `fillFrom`
     * sources hidden by displayIf dropped (D73).
     *
     * @internal
     *
     * @param  list<string>  $names
     * @return list<Field>
     *
     * @throws UnresolvedPermission
     */
    public function sentFieldsNamed(array $names): array
    {
        $hidden = $this->hiddenNames();
        $sends = static fn (string $name): bool => self::sends($hidden, $name);
        $invisible = array_map(
            static fn (Field $field): string => $field->name,
            array_values(array_filter($this->fields, static fn (Field $field): bool => $field->get('visible') === false)),
        );
        $fields = [];
        foreach ($this->fields as $field) {
            if (! in_array($field->name, $names, true) || ! $field->isVisible()) {
                continue;
            }
            $settled = Nested::settle($field);
            if ($settled === null) {
                continue;
            }
            $fields[] = self::dropFillSources(self::strip($settled, $sends), static fn (string $source): bool => in_array($source, $invisible, true));
        }

        return $fields;
    }

    /**
     * The async select whose source is `$options`, when the actor is sent it unmasked and shown:
     * the only field an options call of that name may serve (D42); null answers 404.
     */
    public function optionsField(string $options): ?Field
    {
        foreach ($this->fields as $field) {
            $source = $field->get('source');
            if ($field->type === FieldType::AsyncSelect && is_array($source) && ($source['options'] ?? null) === $options
                && $field->isVisible() && $field->get('visible') !== false && ! $field->isMasked()) {
                return $field;
            }
        }

        return null;
    }

    /** The file or media gallery `$name` when the actor is sent it and it is shown (D69); else null. */
    public function uploadField(string $name): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name && $field->isUpload() && $field->isVisible() && $field->get('visible') !== false) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The parameter fields of a bulk command as it sends them: gated fields left out, keys naming
     * hidden inputs stripped. Refuses a `current_password` input without its autocomplete token
     * (D51) and a field depending on a password, masked, sensitive or secret input (D112).
     *
     * @internal
     *
     * @param  list<Field>  $fields
     * @return list<array<string, mixed>>
     *
     * @throws InvalidPayload
     * @throws UnresolvedPermission
     */
    public static function sentParameters(string $command, array $fields): array
    {
        $form = new self($command, '/');
        $form->fields = $fields;
        foreach ($fields as $field) {
            $field->gate()->check();
        }
        foreach ($fields as $field) {
            if ($field->isPassword() && $field->name === 'current_password' && $field->get('autocomplete') !== 'current-password') {
                throw new InvalidPayload("command `{$command}`: parameter input `current_password` sends `autocomplete: \"current-password\"` (D51, D112)");
            }
            $problem = $field->problem();
            if ($problem !== null) {
                throw new InvalidPayload("command `{$command}`: parameter {$problem}");
            }
        }
        $hidden = $form->hiddenNames();
        $sends = static fn (string $name): bool => self::sends($hidden, $name);
        $secret = $form->secretProblem(new stdClass, $sends);
        if ($secret !== null) {
            throw new InvalidPayload("command `{$command}`: parameter {$secret}");
        }
        $sent = [];
        foreach ($fields as $field) {
            if ($field->isVisible()) {
                $sent[] = self::strip($field, $sends)->wire();
            }
        }

        return $sent;
    }

    public function fieldNamed(string $name): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    public function modelKey(): int|string|null
    {
        return $this->model?->key->value;
    }

    /** @return list<string> the password inputs, `_confirmation` inputs included */
    public function passwordInputs(): array
    {
        $names = [];
        foreach ($this->fields as $field) {
            if ($field->isPassword()) {
                $names[] = $field->name;
                if ($field->flag('confirmation')) {
                    $names[] = "{$field->name}_confirmation";
                }
            }
        }

        return $names;
    }

    /** A copy of the form without the values of its password inputs (show the form again after a failed submit). */
    public function withoutPasswordValues(): self
    {
        $copy = clone $this;
        foreach ($this->passwordInputs() as $name) {
            unset($copy->values[$name]);
        }

        return $copy;
    }

    /** Why this form may not be sent, if it may not (before gates are applied). */
    public function problem(): ?string
    {
        $problem = $this->ownProblem();

        return $problem === null ? null : "form `{$this->id}`: {$problem}";
    }

    /**
     * The form as this actor gets it.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPayload when the form breaks the spec or a secure default
     * @throws UnresolvedPermission when a gate is unresolved
     */
    public function toArray(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }
        $settled = [];
        foreach ($this->fields as $field) {
            $field->gate()->check();
            if ($field->isNested()) {
                $settled[$field->name] = Nested::settle($field);
            }
        }
        $hidden = $this->hiddenNames();
        $sends = static fn (string $name): bool => self::sends($hidden, $name);
        $values = $this->decodedValues();
        $secret = $this->secretProblem($values, $sends);
        if ($secret !== null) {
            throw new InvalidPayload("form `{$this->id}`: {$secret}");
        }

        $sentValues = new stdClass;
        foreach (get_object_vars($values) as $name => $value) {
            $name = (string) $name;
            if (! $sends($name) || ! $this->hasInput($name)) {
                continue;
            }
            if (array_key_exists($name, $settled)) {
                $field = $settled[$name];
                if ($field === null) {
                    continue;
                }
                $value = Nested::sentValue($field, $value);
            }
            $sentValues->{$name} = $value;
        }

        $fields = [];
        foreach ($this->fields as $field) {
            if (! $field->isVisible()) {
                continue;
            }
            $field = array_key_exists($field->name, $settled) ? $settled[$field->name] : $field;
            if ($field !== null) {
                $fields[] = self::strip($field, $sends);
            }
        }
        $invisible = array_map(
            static fn (Field $field): string => $field->name,
            array_values(array_filter($fields, static fn (Field $field): bool => $field->get('visible') === false)),
        );
        if ($invisible !== []) {
            $fields = array_map(static fn (Field $field): Field => self::dropFillSources($field, static fn (string $source): bool => in_array($source, $invisible, true)), $fields);
        }
        $sentNames = array_map(static fn (Field $field): string => $field->name, $fields);

        $payload = array_filter([
            '$v' => Spec::SCHEMA_VERSION,
            'kind' => 'form',
            'id' => $this->id,
            'mode' => $this->mode->value,
            'title' => $this->title,
            'description' => $this->description,
            'endpoint' => $this->endpoint,
            'model' => $this->model?->toArray(),
            'modal' => $this->modal === null ? null : (object) $this->modal->toArray(),
            'page' => $this->page === null ? null : (object) $this->page->toArray(),
            'values' => $sentValues,
            'fields' => array_map(static fn (Field $field): array => $field->wire(), $fields),
            'rulesClient' => $this->sentRulesClient($sends),
            'submit' => $this->submit === null ? null : (object) $this->submit,
            'can' => $this->can === [] ? null : (object) $this->can,
            'locked' => $this->locked?->toArray(),
            'i18n' => $this->i18n,
            'steps' => $this->sentSteps($sentNames),
        ], static fn (mixed $value): bool => $value !== null);

        $problems = Lint::problems('form', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload("form `{$this->id}`: {$problems[0]}");
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        $values = $this->values;
        foreach ($this->passwordInputs() as $name) {
            if (array_key_exists($name, $values)) {
                $values[$name] = '[redacted]';
            }
        }

        return ['id' => $this->id, 'endpoint' => $this->endpoint, 'mode' => $this->mode, 'model' => $this->model, 'values' => $values, 'fields' => $this->fields];
    }

    private function ownProblem(): ?string
    {
        // D28: values, errors and old input are keyed by name; every field counts, sent or not.
        $names = [];
        foreach ($this->fields as $field) {
            $inputs = [$field->name];
            if ($field->type === FieldType::Text && $field->flag('confirmation')) {
                $inputs[] = "{$field->name}_confirmation";
            }
            foreach ($inputs as $name) {
                if (isset($names[$name])) {
                    return "two inputs are named `{$name}` (input names are unique, D28)";
                }
                $names[$name] = true;
            }
        }
        $values = $this->decodedValues();
        foreach ($this->fields as $field) {
            $value = $values->{$field->name} ?? null;
            if (! property_exists($values, $field->name)) {
                continue;
            }
            $upload = $field->isUpload() ? self::uploadValueProblem($field, $value) : null;
            if ($upload !== null) {
                return "the value of upload field `{$field->name}` {$upload} (D69)";
            }
            if ($field->strayNonGeographic($value)) {
                return "phone input `{$field->name}` carries a non-geographic value without `nonGeographic`; send it through sendablePhoneValue() (D114)";
            }
            if ($field->isMasked() && $value !== null && ! (is_string($value) && $field->mask()?->fits($value) === true)) {
                return "the value of masked field `{$field->name}` must be a mask string of its mask (D113)";
            }
            $nested = Nested::valueProblem($field, $value);
            if ($nested !== null) {
                return "{$nested} (D121)";
            }
        }
        foreach ($this->passwordInputs() as $name) {
            $value = $values->{$name} ?? null;
            if ($value !== null && $value !== '') {
                return "password input `{$name}` must not carry a value (D20)";
            }
        }
        foreach ($this->fields as $field) {
            if ($field->isPassword() && $field->name === 'current_password' && $field->get('autocomplete') !== 'current-password') {
                return 'the password input `current_password` sends `autocomplete: "current-password"` (D51, D112)';
            }
            $problem = $field->problem();
            if ($problem !== null) {
                return $problem;
            }
        }
        // D25: the targets the client computes from the endpoint stay same-origin.
        $suffixes = ['validate'];
        if ($this->model !== null) {
            $suffixes[] = Href::encodeUriComponent((string) $this->model->key->value);
        }
        if (array_any($this->fields, static fn (Field $field): bool => $field->has('dependsOn'))) {
            $suffixes[] = 'resolve';
        }
        foreach ($suffixes as $suffix) {
            $problem = Href::targetProblem($this->endpoint, $suffix);
            if ($problem !== null) {
                return $problem;
            }
        }

        return $this->stepsProblem() ?? $this->childRefProblem();
    }

    private function stepsProblem(): ?string
    {
        if ($this->steps === null) {
            return null;
        }
        if (count($this->steps) < 2 || count($this->steps) > self::MAX_STEPS) {
            return sprintf('a wizard has 2 to %d steps, not %d (D123)', self::MAX_STEPS, count($this->steps));
        }
        $ids = array_map(static fn (FormStep $step): string => $step->id, $this->steps);
        if (count(array_unique($ids)) !== count($ids)) {
            return 'two steps share an id (D123)';
        }
        $named = array_merge(...array_map(static fn (FormStep $step): array => $step->fields, $this->steps));
        $counts = array_count_values($named);
        foreach ($this->fields as $field) {
            $times = $counts[$field->name] ?? 0;
            if ($times !== 1) {
                return "the steps name field `{$field->name}` {$times} times, not once (D123)";
            }
        }
        foreach ($named as $name) {
            if ($this->fieldNamed($name) === null) {
                return "a step names `{$name}`, which is no top-level field (D123)";
            }
        }

        return null;
    }

    /** D73: a `fillFrom` source is a key-like field of this form that is not masked or sensitive. */
    private function childRefProblem(): ?string
    {
        foreach ($this->fields as $field) {
            foreach ($field->formRefs() as $which => $ref) {
                foreach ($ref->fillSources() as $child => $source) {
                    $at = "field `{$field->name}` {$which}.fillFrom.{$child}";
                    $target = $this->fieldNamed($source);
                    if ($target === null) {
                        return "{$at}: `{$source}` is not a field of this form";
                    }
                    if (! self::keyLike($target)) {
                        return "{$at}: `{$source}` may not be sent as fill (D73: only key-like fields that are not masked, sensitive or invisible)";
                    }
                }
            }
        }

        return null;
    }

    private static function keyLike(Field $field): bool
    {
        if ($field->isMasked() || $field->flag('sensitive')) {
            return false;
        }

        return match ($field->type) {
            FieldType::Text => $field->inputTypeIs(InputType::Number),
            FieldType::Select, FieldType::AsyncSelect, FieldType::Radio, FieldType::Checkbox,
            FieldType::Boolean, FieldType::Datetime, FieldType::Time => true,
            default => false,
        };
    }

    /** @param \Closure(string): bool $sends */
    private function secretProblem(stdClass $values, \Closure $sends): ?string
    {
        foreach (get_object_vars($values) as $name => $value) {
            $name = (string) $name;
            if (! $sends($name) || self::isEmpty($value)) {
                continue;
            }
            $owner = $this->fieldNamed($name);
            if ($owner !== null && ($owner->isMasked() || $owner->isMarkedNotSecret())) {
                continue;
            }
            if (SecretName::looks($name)) {
                return SecretName::refused('value', $name);
            }
            $path = $owner !== null && $owner->isNested() ? self::nestedSecretOf($owner, $value) : self::nestedSecret($value);
            if ($path !== null) {
                return SecretName::refused('value', "{$name}.{$path}");
            }
        }
        foreach ($this->fields as $field) {
            foreach ($field->formRefs() as $which => $ref) {
                foreach ($ref->fillSources() as $child => $source) {
                    $cleared = $this->fieldNamed($source)?->isMarkedNotSecret() === true;
                    if (SecretName::looks($source) && ! $cleared) {
                        return "field `{$field->name}` {$which}.fillFrom.{$child}: ".SecretName::refused('`fillFrom` source', $source);
                    }
                }
            }
        }
        // D112: a secret value would travel to `/resolve` and options URLs.
        $passwords = $this->passwordInputs();
        foreach ($this->fields as $dependent) {
            if (! $dependent->isVisible()) {
                continue;
            }
            foreach ($dependent->dependencies() as $target) {
                if (! $sends($target)) {
                    continue;
                }
                $field = $this->fieldNamed($target);
                $refused = in_array($target, $passwords, true) || $field?->get('autocomplete') === 'one-time-code' || ($field === null
                    ? SecretName::looks($target)
                    : $field->isMasked() || $field->flag('sensitive') || $field->isSecretName());
                if ($refused) {
                    return "field `{$dependent->name}` depends on `{$target}`, a password, one-time, masked, sensitive or secret field; its value would travel to `/resolve` and options URLs (D112)";
                }
            }
        }

        return null;
    }

    private static function nestedSecret(mixed $value): ?string
    {
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $inner) {
                $key = (string) $key;
                if (SecretName::looks($key) && ! self::isEmpty($inner)) {
                    return $key;
                }
                $path = self::nestedSecret($inner);
                if ($path !== null) {
                    return "{$key}.{$path}";
                }
            }
        } elseif (is_array($value)) {
            foreach ($value as $index => $item) {
                $path = self::nestedSecret($item);
                if ($path !== null) {
                    return "{$index}.{$path}";
                }
            }
        }

        return null;
    }

    /** Like nestedSecret(), but a group or repeater value is walked by its children, so a child marked `notSecret()` is passed. */
    private static function nestedSecretOf(Field $field, mixed $value): ?string
    {
        $walkObject = static function (stdClass $object) use ($field): ?string {
            foreach (get_object_vars($object) as $key => $inner) {
                $key = (string) $key;
                $child = null;
                foreach ($field->children() as $candidate) {
                    if ($candidate->name === $key) {
                        $child = $candidate;
                    }
                }
                if ($child === null) {
                    $path = SecretName::looks($key) && ! self::isEmpty($inner) ? '' : self::nestedSecret($inner);
                } elseif ($child->isNested()) {
                    $path = self::nestedSecretOf($child, $inner);
                } elseif ($child->isMarkedNotSecret()) {
                    $path = null;
                } else {
                    $path = SecretName::looks($key) && ! self::isEmpty($inner) ? '' : self::nestedSecret($inner);
                }
                if ($path !== null) {
                    return $path === '' ? $key : "{$key}.{$path}";
                }
            }

            return null;
        };
        if ($field->type === FieldType::Group && $value instanceof stdClass) {
            return $walkObject($value);
        }
        if ($field->type === FieldType::Repeater && is_array($value)) {
            foreach ($value as $index => $row) {
                $path = $row instanceof stdClass ? $walkObject($row) : self::nestedSecret($row);
                if ($path !== null) {
                    return "{$index}.{$path}";
                }
            }

            return null;
        }

        return self::nestedSecret($value);
    }

    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [] || ($value instanceof stdClass && get_object_vars($value) === []);
    }

    /**
     * D69: null, one item or (for a multiple field) a list of items; an item is exactly `{id}`
     * of one of the field's `existing` media. Upload tokens are single-use and only travel from
     * the client, so a form never sends one back.
     */
    private static function uploadValueProblem(Field $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $list = is_array($value);
        if ($list && ! ($field->flag('multiple') || $field->type === FieldType::MediaGallery)) {
            return 'is a list, but the field takes one file';
        }
        $items = $list ? $value : [$value];
        if (count($items) > 1000) {
            return 'has more than 1000 items';
        }
        $existing = array_map(static fn (Media $media): string => (string) $media->id, $field->existingMedia());
        $seen = [];
        foreach ($items as $item) {
            $members = $item instanceof stdClass ? get_object_vars($item) : null;
            if ($members === null || count($members) !== 1) {
                return 'holds an item that is not exactly `{id}` or `{token}`';
            }
            $id = $members['id'] ?? null;
            if (array_key_exists('id', $members)) {
                if (! (is_int($id) || is_string($id)) || ! in_array((string) $id, $existing, true)) {
                    return 'names an id outside `existing`';
                }
                $text = 'id:'.$id;
            } elseif (array_key_exists('token', $members)) {
                return 'holds an upload token; a form sends kept media `{id}` only, never a token back';
            } else {
                return 'holds an item that is not exactly `{id}` or `{token}`';
            }
            if (isset($seen[$text])) {
                return 'lists an item twice';
            }
            $seen[$text] = true;
        }

        return null;
    }

    private function decodedValues(): stdClass
    {
        $decoded = CanonicalJson::decode(CanonicalJson::encode((object) $this->values));
        assert($decoded instanceof stdClass);

        return $decoded;
    }

    /** @return list<string> names not sent: gated fields and groups or repeaters left with no child */
    private function hiddenNames(): array
    {
        $hidden = [];
        foreach ($this->fields as $field) {
            if (! $field->isVisible() || ! Nested::sentAtAll($field)) {
                $hidden[] = $field->name;
            }
        }

        return $hidden;
    }

    /** @param list<string> $hidden */
    private static function sends(array $hidden, string $name): bool
    {
        if (in_array($name, $hidden, true)) {
            return false;
        }

        return ! (str_ends_with($name, '_confirmation') && in_array(substr($name, 0, -strlen('_confirmation')), $hidden, true));
    }

    private function hasInput(string $name): bool
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name || ($field->flag('confirmation') && $name === "{$field->name}_confirmation")) {
                return true;
            }
        }

        return false;
    }

    /** @param \Closure(string): bool $sends */
    private static function sendsRule(string $rule, \Closure $sends): bool
    {
        if (! str_contains($rule, ':')) {
            return true;
        }

        return array_all(explode(',', explode(':', $rule, 2)[1]), static fn (string $param): bool => $sends(trim($param)));
    }

    /** @param \Closure(string): bool $sends */
    private static function strip(Field $field, \Closure $sends): Field
    {
        $depends = $field->dependencies();
        if ($depends !== []) {
            $kept = array_values(array_filter($depends, $sends));
            $field = $kept === []
                ? $field->without('dependsOn')->without('disableUntilDependenciesSet')
                : $field->with('dependsOn', $kept);
        }
        $rules = $field->get('rules');
        if (is_array($rules) && $rules !== []) {
            $kept = array_values(array_filter($rules, static fn (mixed $rule): bool => is_string($rule) && self::sendsRule($rule, $sends)));
            $field = $kept === [] ? $field->without('rules') : $field->with('rules', $kept);
        }

        return self::dropFillSources($field, static fn (string $source): bool => ! $sends($source));
    }

    /** @param \Closure(string): bool $drop */
    private static function dropFillSources(Field $field, \Closure $drop): Field
    {
        foreach ($field->formRefs() as $which => $ref) {
            $field = $field->with($which, $ref->withoutFillSources($drop));
        }

        return $field;
    }

    /**
     * @param  \Closure(string): bool  $sends
     */
    private function sentRulesClient(\Closure $sends): ?stdClass
    {
        if ($this->rulesClient === null) {
            return null;
        }
        $sent = new stdClass;
        foreach ($this->rulesClient as $name => $rules) {
            foreach ($rules as $rule) {
                $refused = ClientRules::problem($rule);
                if ($refused !== null) {
                    throw new InvalidPayload("form `{$this->id}`: {$refused}");
                }
            }
            if (! $sends($name)) {
                continue;
            }
            $kept = array_values(array_filter($rules, static fn (string $rule): bool => ClientRules::isClientRule($rule) && self::sendsRule($rule, $sends)));
            if ($kept !== []) {
                $sent->{$name} = $kept;
            }
        }

        return $sent;
    }

    /**
     * @param  list<string>  $sentNames
     * @return list<array<string, mixed>>|null
     */
    private function sentSteps(array $sentNames): ?array
    {
        if ($this->steps === null) {
            return null;
        }
        $kept = array_values(array_filter(array_map(static fn (FormStep $step): ?FormStep => $step->narrowed($sentNames), $this->steps)));

        return count($kept) >= 2 ? array_map(static fn (FormStep $step): array => $step->toArray(), $kept) : null;
    }
}
