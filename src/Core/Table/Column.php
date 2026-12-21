<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use BackedEnum;
use InvalidArgumentException;
use stdClass;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Mask;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\Target;
use Xite\Xitekit\Core\Validate;

/**
 * A table column (`column.schema.json`): the ten primitives.
 *
 * A masked column needs a mask, is never sortable, filterable or searchable and takes no
 * `copy`, `link` or `quick_filter` decoration; a `revealable` column is masked. A column whose
 * name looks like a secret goes out only masked (XIT-154) or marked `notSecret()`.
 */
final class Column
{
    use Gated;

    private ?string $title = null;

    private ?string $titleIcon = null;

    private bool|string|null $sortable = null;

    private bool|string|null $filterable = null;

    private ?bool $searchable = null;

    private ?int $width = null;

    private ?string $class = null;

    /** @var array<string, bool> */
    private array $flags = [];

    /** @var list<Decoration> */
    private array $decorations = [];

    private ?Mask $mask = null;

    private bool $revealable = false;

    /** @var list<string> */
    private array $dependsOnSensitive = [];

    private bool $sensitive = false;

    private bool $sortNullsFirst = false;

    private ?Mask $sensitiveMask = null;

    private bool $notSecret = false;

    /** @var array<string, mixed> the options of the column's own type, wire names */
    private array $own = [];

    /** @var list<Column>|null */
    private ?array $columns = null;

    private ?FormRef $modal = null;

    private function __construct(public readonly ColumnType $type, public readonly string $name)
    {
        Check::name($name, 'column name');
    }

    public static function of(ColumnType $type, string|BackedEnum $name): self
    {
        return new self($type, Name::of($name));
    }

    public static function text(string|BackedEnum $name, ?TextFormat $format = null): self
    {
        $column = new self(ColumnType::Text, Name::of($name));

        return $format === null ? $column : $column->format($format);
    }

    public static function badge(string|BackedEnum $name): self
    {
        return new self(ColumnType::Badge, Name::of($name));
    }

    public static function link(string|BackedEnum $name): self
    {
        return new self(ColumnType::Link, Name::of($name));
    }

    /** Row commands. */
    public static function actions(string|BackedEnum $name = 'actions'): self
    {
        return new self(ColumnType::Actions, Name::of($name));
    }

    /** Row selection. */
    public static function checkbox(string|BackedEnum $name = 'select'): self
    {
        return new self(ColumnType::Checkbox, Name::of($name));
    }

    /** The handle of row reordering (`sortableRows`, D34). */
    public static function dragHandle(string|BackedEnum $name = 'drag'): self
    {
        return new self(ColumnType::DragHandle, Name::of($name));
    }

    /** One related record: `cell.v` and `cell.href`. */
    public static function relation(string|BackedEnum $name): self
    {
        return new self(ColumnType::Relation, Name::of($name));
    }

    /** Several related records (`cell.items`), at most `$limit` shown. */
    public static function relationMany(string|BackedEnum $name, int $limit): self
    {
        $column = new self(ColumnType::Relation, Name::of($name));
        $column->own['many'] = true;
        $column->own['limit'] = Check::between($limit, 1, PHP_INT_MAX, 'relation limit');

        return $column;
    }

    /**
     * A relation counter (`count: true`, D90): `cell.v` is the number of related records the
     * actor may see. Count inside the actor's scope of the related resource.
     */
    public static function relationCount(string|BackedEnum $name): self
    {
        $column = new self(ColumnType::Relation, Name::of($name));
        $column->own['count'] = true;

        return $column;
    }

    /** A `media` column, shown as `$display` or as the renderer's default when null. */
    public static function media(string|BackedEnum $name, ?Display $display = null): self
    {
        if ($display !== null && ! in_array($display, [Display::Image, Display::Gallery, Display::File], true)) {
            throw new InvalidArgumentException("`display: {$display->value}` does not fit a media column");
        }
        $column = new self(ColumnType::Media, Name::of($name));
        if ($display !== null) {
            $column->own['display'] = $display->value;
        }

        return $column;
    }

    /** Several child columns in one cell; child cells are keyed by child name. */
    public static function stack(string|BackedEnum $name, Column ...$columns): self
    {
        if ($columns === []) {
            throw new InvalidArgumentException('a stack needs child columns');
        }
        foreach ($columns as $child) {
            if (in_array($child->type, [ColumnType::Actions, ColumnType::Checkbox, ColumnType::DragHandle, ColumnType::Stack], true)) {
                throw new InvalidArgumentException("a stack child cannot be a {$child->type->value} column (D90)");
            }
        }
        $column = new self(ColumnType::Stack, Name::of($name));
        $column->columns = array_values($columns);

        return $column;
    }

    /** A registered client component with JSON props (`cell.props`). */
    public static function component(string|BackedEnum $name, string $component): self
    {
        if (! Validate::componentName($component)) {
            throw new InvalidArgumentException("`{$component}` is not a component name (`^[A-Z][A-Za-z0-9]*$`)");
        }
        $column = new self(ColumnType::Component, Name::of($name));
        $column->own['component'] = $component;

        return $column;
    }

    public function title(string $title): self
    {
        $this->title = Check::plainText($title, 'column title');

        return $this;
    }

    public function titleIcon(string $icon): self
    {
        $this->titleIcon = Check::icon($icon);

        return $this;
    }

    /** Sortable by its name, or by `$key`. */
    public function sortable(string|BackedEnum|null $key = null): self
    {
        $this->sortable = $key === null ? true : Check::path(Name::of($key), 'sort key');

        return $this;
    }

    /**
     * {@see self::sensitive()}, with the mask every export file carries for this column (D245
     * item 5): a file leaves the application's access control, so a sensitive value is never in
     * it in clear, also for an actor who sees it unmasked on screen. A table with an export
     * needs it on every sensitive column that is not masked.
     */
    public function sensitiveMask(Mask $mask): self
    {
        $this->sensitive = true;
        $this->sensitiveMask = $mask;

        return $this;
    }

    /** The mask of export files ({@see self::sensitiveMask()}), if any. */
    public function exportMask(): ?Mask
    {
        return $this->sensitiveMask;
    }

    /** `text`: the format, if set. */
    public function textFormat(): ?TextFormat
    {
        $format = $this->own['format'] ?? null;

        return is_string($format) ? TextFormat::tryFrom($format) : null;
    }

    /**
     * D247: rows whose value is NULL sort first in both directions (`sortNulls: "first"`, server
     * only); by default they sort last. See {@see TableQuery::order()}.
     */
    public function sortNullsFirst(): self
    {
        $this->sortNullsFirst = true;

        return $this;
    }

    public function sortsNullsFirst(): bool
    {
        return $this->sortNullsFirst;
    }

    /**
     * Filterable by the table filter of the column's name, or by filter `$filter`. While that
     * filter is not sent, the column goes out without `filterable`.
     */
    public function filterable(string|BackedEnum|null $filter = null): self
    {
        $this->filterable = $filter === null ? true : Check::name(Name::of($filter), 'filter');

        return $this;
    }

    /** Searchable; list the column in the table's search too. */
    public function searchable(): self
    {
        $this->searchable = true;

        return $this;
    }

    public function width(int $width): self
    {
        $this->width = Check::between($width, 1, 12, 'column width');

        return $this;
    }

    public function class(string $class): self
    {
        $this->class = Check::cssClass($class);

        return $this;
    }

    public function center(): self
    {
        return $this->flag('center');
    }

    public function noWrap(): self
    {
        return $this->flag('noWrap');
    }

    public function bold(): self
    {
        return $this->flag('bold');
    }

    public function small(): self
    {
        return $this->flag('small');
    }

    public function decoration(Decoration $decoration): self
    {
        $this->decorations[] = $decoration;

        return $this;
    }

    /**
     * Cells arrive masked with `$mask` (§6a.3): every cell is `{v: null}` or a string of the
     * mask's shape. Not sortable, filterable or searchable.
     */
    public function masked(Mask $mask): self
    {
        $this->mask = $mask;

        return $this;
    }

    /** The actor may reveal cells (`POST {endpoint}/reveal`); only on a masked column. */
    public function revealable(): self
    {
        $this->revealable = true;

        return $this;
    }

    /**
     * The column holds a sensitive value for every actor, also one who may unmask it. Never
     * sent; an engine search refuses the column (D124 item 4).
     */
    public function sensitive(): self
    {
        $this->sensitive = true;

        return $this;
    }

    /** Sensitive columns this one derives from; hidden ones are left out when sent. */
    public function dependsOnSensitive(string|BackedEnum ...$names): self
    {
        $this->dependsOnSensitive = Check::uniqueNames(Name::all($names), 'dependsOnSensitive');

        return $this;
    }

    /** The name only looks like a secret (`token_count`): send the column unmasked. */
    public function notSecret(): self
    {
        $this->notSecret = true;

        return $this;
    }

    /** `text`: the format. */
    public function format(TextFormat $format): self
    {
        return $this->option([ColumnType::Text], 'format', $format->value);
    }

    /** `text`: format options. */
    public function formatOptions(?string $pattern = null, ?int $precision = null, ?bool $hideSymbol = null, ?bool $hideZero = null, ?bool $showSign = null, ?bool $asLink = null): self
    {
        if ($pattern !== null && mb_strlen($pattern, 'UTF-8') > 64) {
            throw new InvalidArgumentException('formatOptions.pattern has at most 64 characters');
        }
        $options = array_filter([
            'pattern' => $pattern,
            'precision' => $precision === null ? null : Check::between($precision, 0, 8, 'formatOptions.precision'),
            'hideSymbol' => $hideSymbol,
            'hideZero' => $hideZero,
            'showSign' => $showSign,
            'asLink' => $asLink,
        ], static fn (mixed $value): bool => $value !== null);

        return $this->option([ColumnType::Text], 'formatOptions', (object) $options);
    }

    /** `badge`: paint the badge over the text. */
    public function paintOverText(): self
    {
        return $this->option([ColumnType::Badge], 'paintOverText', true);
    }

    /** `badge`: hide the text (the color alone never carries meaning: keep a title). */
    public function hideText(): self
    {
        return $this->option([ColumnType::Badge], 'hideText', true);
    }

    /** `badge`, `relation`: how the badge or the chips are drawn (D90). */
    public function variant(BadgeVariant $variant): self
    {
        return $this->option([ColumnType::Badge, ColumnType::Relation], 'variant', $variant->value);
    }

    /** Many `relation`: chips (default) or comma-separated text (D90). */
    public function display(Display $display): self
    {
        if ($this->type === ColumnType::Relation && ! in_array($display, [Display::Chips, Display::Text], true)
            || $this->type === ColumnType::Media && in_array($display, [Display::Chips, Display::Text], true)) {
            throw new InvalidArgumentException("`display: {$display->value}` does not fit a {$this->type->value} column");
        }

        return $this->option([ColumnType::Relation, ColumnType::Media], 'display', $display->value);
    }

    /** `relation`: the icon. */
    public function icon(string $icon): self
    {
        return $this->option([ColumnType::Relation], 'icon', Check::icon($icon));
    }

    /** `link`: where it opens. */
    public function target(Target $target): self
    {
        return $this->option([ColumnType::Link], 'target', $target->value);
    }

    /** `link`: link or button. */
    public function appearance(LinkAppearance $appearance): self
    {
        return $this->option([ColumnType::Link], 'appearance', $appearance->value);
    }

    /** `link`: the color. */
    public function color(string $color): self
    {
        return $this->option([ColumnType::Link], 'color', Check::color($color));
    }

    /** `link`: an outline button. */
    public function outline(): self
    {
        return $this->option([ColumnType::Link], 'outline', true);
    }

    /** `link`, `relation`: open a form. */
    public function modal(FormRef $form): self
    {
        if (! in_array($this->type, [ColumnType::Link, ColumnType::Relation], true)) {
            throw new InvalidArgumentException("`modal` is for link and relation columns, not {$this->type->value}");
        }
        if ($form->isKeyless()) {
            throw new InvalidArgumentException("column `{$this->name}`: keyless is only for the modal ref of a global command (D95)");
        }
        if ($form->isChildRef()) {
            throw new InvalidArgumentException("column `{$this->name}`: fillFrom and parent are only for create / edit refs of an async_select field (D73)");
        }
        $this->modal = $form;

        return $this;
    }

    /** `media`: items shown. */
    public function count(int $count): self
    {
        return $this->option([ColumnType::Media], 'count', Check::between($count, 1, PHP_INT_MAX, 'media count'));
    }

    /** `media`: the collection. */
    public function collection(string $collection): self
    {
        return $this->option([ColumnType::Media], 'collection', Check::name($collection, 'collection'));
    }

    /** `media`: the thumbnail conversion. */
    public function thumbnail(string $thumbnail): self
    {
        return $this->option([ColumnType::Media], 'thumbnail', Check::name($thumbnail, 'thumbnail'));
    }

    /** `media`: CSS classes of each item. */
    public function innerClass(string $class): self
    {
        return $this->option([ColumnType::Media], 'innerClass', Check::cssClass($class));
    }

    /** `stack`: children side by side. */
    public function asRow(): self
    {
        return $this->option([ColumnType::Stack], 'asRow', true);
    }

    /**
     * `component`: props shared by every row. Keys that look like secrets are refused.
     *
     * @param  array<string, mixed>  $props
     */
    public function props(array $props): self
    {
        // The encoder expands JsonSerializable objects: scan what goes on the wire.
        $props = CanonicalJson::decode(CanonicalJson::encode((object) $props));
        $secret = self::nestedSecret($props);
        if ($secret !== null) {
            throw new InvalidArgumentException(SecretName::refused('component prop', $secret));
        }

        return $this->option([ColumnType::Component], 'props', $props);
    }

    public function titleText(): ?string
    {
        return $this->title === '' ? null : $this->title;
    }

    public function isMasked(): bool
    {
        return $this->mask !== null;
    }

    public function isRevealable(): bool
    {
        return $this->revealable;
    }

    public function isSensitive(): bool
    {
        return $this->sensitive;
    }

    /** @return list<string> */
    public function sensitiveSources(): array
    {
        return $this->dependsOnSensitive;
    }

    public function mask(): ?Mask
    {
        return $this->mask;
    }

    /** Whether the name counts as a secret: it looks like one and `notSecret()` was not set. */
    public function isSecretName(): bool
    {
        return ! $this->notSecret && SecretName::looks($this->name);
    }

    public function isNotSecret(): bool
    {
        return $this->notSecret;
    }

    /** The sort key this column names (`sortable: "key"`), if any. */
    public function sortKey(): ?string
    {
        return is_string($this->sortable) ? $this->sortable : null;
    }

    /** The filter this column is filterable by, if any. */
    public function filterName(): ?string
    {
        return $this->filterable === true ? $this->name : (is_string($this->filterable) ? $this->filterable : null);
    }

    /** The relation a `relation` column reads, for D120 eager loading. */
    public function relationName(): ?string
    {
        return $this->type === ColumnType::Relation ? $this->name : null;
    }

    /** @return list<Column> the children of a stack, empty for any other type */
    public function children(): array
    {
        return $this->columns ?? [];
    }

    /** @return list<Decoration> */
    public function decorations(): array
    {
        return $this->decorations;
    }

    /**
     * Every query key of this column: its name, a named sort key, a named filter.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_values(array_unique(array_filter([$this->name, $this->sortKey(), is_string($this->filterable) ? $this->filterable : null], is_string(...))));
    }

    /**
     * The columns whose cells this column sends: the visible children of a stack (deeply), this
     * column for any other type.
     *
     * @return list<Column>
     */
    public function cellColumns(): array
    {
        if ($this->columns === null) {
            return [$this];
        }
        $cells = [];
        foreach ($this->columns as $child) {
            if ($child->isShown()) {
                array_push($cells, ...$child->cellColumns());
            }
        }

        return $cells;
    }

    /**
     * A stack's declared children, sent or not (D248 `describe-page`).
     *
     * @internal
     *
     * @return list<Column>
     */
    public function declaredColumns(): array
    {
        return $this->columns ?? [];
    }

    /** Resolve `can()` gates here and on stack children. */
    public function authorize(Permissions $permissions): void
    {
        $this->gate()->authorize($permissions);
        foreach ($this->columns ?? [] as $child) {
            $child->authorize($permissions);
        }
    }

    /**
     * Whether the column is sent: its gate lets it through and, for a stack, a child is sent
     * (`columns` has minItems 1, so a stack without a visible child is hidden whole).
     *
     * @throws UnresolvedPermission
     */
    public function isSent(): bool
    {
        if (! $this->gate()->check()) {
            return false;
        }
        if ($this->columns === null) {
            return true;
        }
        $any = false;
        foreach ($this->columns as $child) {
            $any = $child->isSent() || $any;
        }

        return $any;
    }

    /** `isVisible()` that also hides a stack without a visible child; never throws. */
    public function isShown(): bool
    {
        if (! $this->isVisible()) {
            return false;
        }
        if ($this->columns === null) {
            return true;
        }
        foreach ($this->columns as $child) {
            if ($child->isShown()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The query keys of this column and its descendants, split by whether the actor is sent
     * the column that names them.
     *
     * @param  array<string, true>  $visible
     * @param  array<string, true>  $hidden
     */
    public function collectKeys(array &$visible, array &$hidden, bool $shown = true): void
    {
        $shown = $shown && $this->isShown();
        foreach ($this->keys() as $key) {
            if ($shown) {
                $visible[$key] = true;
            } else {
                $hidden[$key] = true;
            }
        }
        foreach ($this->columns ?? [] as $child) {
            $child->collectKeys($visible, $hidden, $shown);
        }
    }

    /** Why this column may not be sent, if it may not. */
    public function problem(): ?string
    {
        $name = $this->name;
        if ($this->revealable && ! $this->isMasked()) {
            return "column `{$name}` is revealable but not masked";
        }
        if ($this->type === ColumnType::Component && ! isset($this->own['component'])) {
            return 'a component column needs `component`';
        }
        if ($this->type === ColumnType::Stack && $this->columns === null) {
            return 'a stack needs child `columns`';
        }
        if ($this->columns !== null && $this->isMasked()) {
            return "stack `{$name}` is not masked itself; mask its children";
        }
        if (! $this->isMasked()) {
            return null;
        }
        foreach (['sortable' => $this->sortable !== null && $this->sortable !== false, 'filterable' => $this->filterable !== null && $this->filterable !== false, 'searchable' => $this->searchable === true] as $key => $on) {
            if ($on) {
                return "masked column `{$name}` must not be {$key}";
            }
        }
        foreach ($this->decorations as $decoration) {
            if ($decoration->revealsValue()) {
                return "masked column `{$name}` must not have the `{$decoration->kind}` decoration";
            }
        }

        return null;
    }

    /**
     * The wire form for this actor. `$sentColumns` are the cell names sent (for
     * `dependsOnSensitive`), `$filters` the filters sent (for `filterable`), `$quickFilters`
     * the `name:filter` pairs kept as quick filters.
     *
     * @param  array<string, true>  $sentColumns
     * @param  array<string, true>  $filters
     * @param  array<string, true>  $quickFilters
     * @return array<string, mixed>
     */
    public function toWire(array $sentColumns, array $filters, array $quickFilters): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }
        if ($this->isSecretName() && ! $this->isMasked()) {
            throw new InvalidPayload(SecretName::refused('column', $this->name));
        }
        $filterName = $this->filterName();
        $sources = array_values(array_filter($this->dependsOnSensitive, static fn (string $source): bool => isset($sentColumns[$source])));
        $decorations = [];
        foreach ($this->decorations as $decoration) {
            if ($decoration->kind === 'quick_filter' && ! isset($quickFilters["{$this->name}:{$decoration->data['filter']}"])) {
                continue;
            }
            $decorations[] = $decoration->toArray();
        }
        $children = null;
        if ($this->columns !== null) {
            $children = [];
            foreach ($this->columns as $child) {
                if ($child->isSent()) {
                    $children[] = $child->toWire($sentColumns, $filters, $quickFilters);
                }
            }
        }

        return array_filter([
            'type' => $this->type->value,
            'name' => $this->name,
            'title' => $this->title,
            'titleIcon' => $this->titleIcon,
            'sortable' => $this->sortable,
            'filterable' => $filterName !== null && isset($filters[$filterName]) ? $this->filterable : null,
            'searchable' => $this->searchable,
            'width' => $this->width,
            'class' => $this->class,
            ...$this->flags,
            'decorations' => $decorations === [] ? null : $decorations,
            'masked' => $this->isMasked() ? true : null,
            'mask' => $this->mask?->jsonSerialize(),
            'revealable' => $this->revealable ? true : null,
            'dependsOnSensitive' => $sources === [] ? null : $sources,
            ...$this->own,
            'modal' => $this->modal?->toArray(),
            'columns' => $children,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
        if ($this->columns !== null) {
            $this->columns = array_map(static fn (Column $child): Column => clone $child, $this->columns);
        }
    }

    private function flag(string $key): self
    {
        $this->flags[$key] = true;

        return $this;
    }

    /** @param list<ColumnType> $types */
    private function option(array $types, string $key, mixed $value): self
    {
        if (! in_array($this->type, $types, true)) {
            throw new InvalidArgumentException("`{$key}` does not fit a {$this->type->value} column");
        }
        $this->own[$key] = $value;

        return $this;
    }

    /** The dotted path of the first key that looks like a secret and carries a value. */
    private static function nestedSecret(mixed $value, string $at = ''): ?string
    {
        if (! is_array($value) && ! $value instanceof stdClass) {
            return null;
        }
        foreach ((array) $value as $key => $inner) {
            $key = (string) $key;
            $path = $at === '' ? $key : "{$at}.{$key}";
            if (! array_is_list((array) $value) && SecretName::looks($key) && $inner !== null && $inner !== '' && $inner !== [] && ! ($inner instanceof stdClass && get_object_vars($inner) === [])) {
                return $path;
            }
            $found = self::nestedSecret($inner, $path);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
