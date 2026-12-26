<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use DateTimeInterface;
use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Access\Gate;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Badge;
use Xite\Xitekit\Core\Breadcrumb;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Dashboard\ChartWidget;
use Xite\Xitekit\Core\Dashboard\StatWidget;
use Xite\Xitekit\Core\Dashboard\TableWidget;
use Xite\Xitekit\Core\Dashboard\Widget;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Spec;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\CommandKind;
use Xite\Xitekit\Core\Table\CommandScope;

/**
 * A detail page payload (`detail.schema.json`, D54, D77): one record with a status, up to six
 * meta facts, and either sections with widgets below them or typed blocks on a grid, never
 * both. Items, sections, blocks, entries, nodes, widgets and commands gated with `can()` /
 * `visibleIf()` are left out for an actor who may not see them; call `authorize()` before
 * serializing a page with `can()` gates. Serializing checks the payload against the spec's
 * rules and fails instead of sending one that breaks a rule.
 */
final class Detail implements JsonSerializable
{
    public const int MAX_META = 6;

    public const int MAX_BLOCKS = 100;

    private ?string $description = null;

    private ?string $updatedAt = null;

    private ?string $back = null;

    /** @var list<Breadcrumb>|null */
    private ?array $breadcrumbs = null;

    private ?Badge $status = null;

    private Gate $statusGate;

    /** @var list<DetailItem> */
    private array $meta = [];

    /** @var list<DetailSection> */
    private array $sections = [];

    /** @var list<DetailBlock|StatWidget|TableWidget|ChartWidget>|null */
    private ?array $blocks = null;

    /** @var list<Command> */
    private array $buttons = [];

    private ?int $cols = null;

    /** @var list<Widget>|null */
    private ?array $widgets = null;

    private function __construct(public readonly string $id, public readonly string $title, public readonly string $endpoint, public readonly Key $key)
    {
        $this->statusGate = new Gate;
    }

    /** @throws InvalidArgumentException */
    public static function make(string $id, string $title, string $endpoint, int|string $key): self
    {
        return new self(Check::identifier($id, 'detail id'), Check::title($title, 'detail title'), Check::endpoint($endpoint), Key::of($key));
    }

    public function description(string $description): self
    {
        $this->description = Check::plainText($description, 'detail description');

        return $this;
    }

    /** The record's last change, sent as `model.updatedAt`. */
    public function updatedAt(string|DateTimeInterface $instant): self
    {
        $this->updatedAt = Check::instant($instant, 'model `updatedAt`');

        return $this;
    }

    /** A same-origin back link. */
    public function back(string $href): self
    {
        $this->back = Check::localHref($href);

        return $this;
    }

    public function breadcrumbs(Breadcrumb ...$breadcrumbs): self
    {
        $this->breadcrumbs = array_values($breadcrumbs);

        return $this;
    }

    public function status(Badge $status): self
    {
        $this->status = $status;

        return $this;
    }

    /** Send the status only when the actor holds `$permission`. */
    public function statusCan(string $permission): self
    {
        $this->statusGate->require($permission);

        return $this;
    }

    /** Send the status only when `$visible` is true. */
    public function statusVisibleIf(bool $visible): self
    {
        $this->statusGate->visibleIf($visible);

        return $this;
    }

    /** Key facts under the title: at most 6 visible, without `span`. */
    public function meta(DetailItem ...$items): self
    {
        foreach ($items as $item) {
            if ($item->hasSpan()) {
                throw new InvalidArgumentException("meta item `{$item->name}` has a `span`");
            }
        }
        array_push($this->meta, ...array_map(static fn (DetailItem $item): DetailItem => clone $item, array_values($items)));

        return $this;
    }

    /** @throws InvalidArgumentException on a page with blocks (D77) */
    public function section(DetailSection ...$sections): self
    {
        $this->sectionsLayout('sections');
        array_push($this->sections, ...array_map(static fn (DetailSection $section): DetailSection => clone $section, array_values($sections)));

        return $this;
    }

    /**
     * Widgets below the sections (D54): stats, tables, charts, lists and progress.
     *
     * @throws InvalidArgumentException on a page with blocks (D77)
     */
    public function widget(Widget ...$widgets): self
    {
        $this->sectionsLayout('widgets');
        $this->widgets = [...$this->widgets ?? [], ...array_map(static fn (Widget $widget): Widget => clone $widget, array_values($widgets))];

        return $this;
    }

    /**
     * Typed blocks of the page (D77); stat, table and chart widgets are blocks too, list and
     * progress widgets are not (D119).
     *
     * @throws InvalidArgumentException on a page with sections or widgets
     */
    public function block(DetailBlock|StatWidget|TableWidget|ChartWidget ...$blocks): self
    {
        if ($this->sections !== [] || $this->widgets !== null) {
            throw new InvalidArgumentException('a detail page has `blocks` or `sections` with `widgets`, never both (D77)');
        }
        $this->blocks ??= [];
        foreach ($blocks as $block) {
            $this->blocks[] = clone $block;
        }

        return $this;
    }

    /**
     * Commands of the record: global `link`, `modal` or `action` commands (D54).
     *
     * @throws InvalidArgumentException for any other command
     */
    public function button(Command ...$commands): self
    {
        foreach ($commands as $command) {
            if ($command->scope !== CommandScope::Global || ! in_array($command->kind, [CommandKind::Link, CommandKind::Modal, CommandKind::Action], true)) {
                throw new InvalidArgumentException("detail command `{$command->key}` is not a global link, modal or action command (D54)");
            }
        }
        array_push($this->buttons, ...array_map(static fn (Command $command): Command => clone $command, array_values($commands)));

        return $this;
    }

    /** Columns of the page grid, 1 to 12 (12 without it). */
    public function grid(int $cols): self
    {
        $this->cols = Check::between($cols, 1, 12, 'grid cols');

        return $this;
    }

    /**
     * The `action` command a call names, when this actor may run it (after `authorize()`).
     */
    public function buttonCall(string $key): ?Command
    {
        foreach ($this->buttons as $command) {
            if ($command->key === $key && $command->kind === CommandKind::Action && $command->isVisible()) {
                return $command;
            }
        }

        return null;
    }

    /**
     * The masked item a reveal call names, when this actor may see it (after `authorize()`):
     * in `meta`, a section or a visible fields block.
     */
    public function revealableItem(string $name): ?DetailItem
    {
        $items = $this->meta;
        foreach ($this->sections as $section) {
            array_push($items, ...$section->items());
        }
        foreach ($this->blocks ?? [] as $block) {
            if ($block instanceof FieldsBlock && $block->isVisible()) {
                array_push($items, ...$block->items());
            }
        }
        foreach ($items as $item) {
            if ($item->name === $name && $item->isVisible() && $item->value->isMasked()) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Resolve every `can()` gate of the page for this actor. Call it again for another actor:
     * each call resolves every gate anew.
     *
     * @param  Permissions|\Closure(string): bool|iterable<string>  $permissions
     */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        $this->statusGate->authorize($permissions);
        foreach ($this->meta as $item) {
            $item->gate()->authorize($permissions);
        }
        foreach ($this->sections as $section) {
            $section->authorize($permissions);
        }
        foreach ([...$this->blocks ?? [], ...$this->widgets ?? []] as $block) {
            $block->authorize($permissions);
        }
        foreach ($this->buttons as $command) {
            $command->authorize($permissions);
        }

        return $this;
    }

    /**
     * The declared parts, sent or not (D248 `describe-page`).
     *
     * @internal
     *
     * @return list<DetailItem>
     */
    public function declaredMeta(): array
    {
        return $this->meta;
    }

    /**
     * @internal
     *
     * @return list<DetailSection>
     */
    public function declaredSections(): array
    {
        return $this->sections;
    }

    /**
     * @internal
     *
     * @return list<DetailBlock|StatWidget|TableWidget|ChartWidget>
     */
    public function declaredBlocks(): array
    {
        return $this->blocks ?? [];
    }

    /**
     * @internal
     *
     * @return list<Command>
     */
    public function declaredButtons(): array
    {
        return $this->buttons;
    }

    /**
     * @internal
     *
     * @return list<Widget>
     */
    public function declaredWidgets(): array
    {
        return $this->widgets ?? [];
    }

    /**
     * The payload this actor is sent.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPayload when the page breaks a rule of the spec
     * @throws UnresolvedPermission when a `can()` gate is unresolved
     */
    public function toArray(): array
    {
        try {
            $payload = $this->wire();
        } catch (InvalidArgumentException $error) {
            throw new InvalidPayload("detail `{$this->id}`: {$error->getMessage()}", 0, $error);
        }
        $problems = Lint::problems('detail', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload("detail `{$this->id}`: {$problems[0]}");
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __clone()
    {
        $this->statusGate = clone $this->statusGate;
        $this->meta = array_map(static fn (DetailItem $item): DetailItem => clone $item, $this->meta);
        $this->sections = array_map(static fn (DetailSection $section): DetailSection => clone $section, $this->sections);
        if ($this->blocks !== null) {
            $this->blocks = array_map(static fn (DetailBlock|StatWidget|TableWidget|ChartWidget $block): DetailBlock|StatWidget|TableWidget|ChartWidget => clone $block, $this->blocks);
        }
        if ($this->widgets !== null) {
            $this->widgets = array_map(static fn (Widget $widget): Widget => clone $widget, $this->widgets);
        }
        $this->buttons = array_map(static fn (Command $command): Command => clone $command, $this->buttons);
    }

    private function sectionsLayout(string $what): void
    {
        if ($this->blocks !== null) {
            throw new InvalidArgumentException("a detail page has `blocks` or `sections` with `widgets`, never both (D77): `{$what}` on a page with blocks");
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function wire(): array
    {
        $meta = [];
        foreach ($this->meta as $item) {
            if ($item->hasSpan()) {
                throw new InvalidArgumentException("meta item `{$item->name}` has a `span`");
            }
            if ($item->gate()->check()) {
                $meta[] = $item->toWire();
            }
        }
        if (count($meta) > self::MAX_META) {
            throw new InvalidArgumentException('`meta` has '.count($meta).' visible items, at most '.self::MAX_META);
        }
        $buttons = [];
        foreach ($this->buttons as $command) {
            $problem = $command->problem();
            if ($problem !== null) {
                throw new InvalidPayload("detail `{$this->id}`: {$problem}");
            }
            if ($command->gate()->check()) {
                $buttons[] = $command->toWire();
            }
        }
        $payload = [
            '$v' => Spec::SCHEMA_VERSION,
            'kind' => 'detail',
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'endpoint' => $this->endpoint,
            'model' => array_filter(['key' => $this->key->value, 'updatedAt' => $this->updatedAt], static fn (mixed $value): bool => $value !== null),
            'back' => $this->back === null ? null : ['href' => $this->back],
            'breadcrumbs' => $this->breadcrumbs === null ? null : array_map(static fn (Breadcrumb $crumb): array => $crumb->toArray(), $this->breadcrumbs),
            'status' => $this->status !== null && $this->statusGate->check() ? $this->status->toArray() : null,
            'meta' => $meta === [] ? null : $meta,
            'sections' => null,
            'blocks' => null,
            'buttons' => $this->buttons === [] ? null : $buttons,
            'grid' => $this->cols === null ? null : ['cols' => $this->cols],
            'widgets' => null,
        ];
        if ($this->blocks !== null) {
            $payload['blocks'] = $this->sentBlocks();
        } else {
            $sections = [];
            foreach ($this->sections as $section) {
                $wire = $section->toWire();
                if ($wire !== null) {
                    $sections[] = $wire;
                }
            }
            $payload['sections'] = $sections;
            if ($this->widgets !== null) {
                $payload['widgets'] = [];
                foreach ($this->widgets as $widget) {
                    if ($widget->gate()->check()) {
                        $payload['widgets'][] = self::widgetWire($widget);
                    }
                }
            }
        }

        return array_filter($payload, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException
     */
    private function sentBlocks(): array
    {
        $sent = [];
        foreach ($this->blocks ?? [] as $block) {
            if (! $block->gate()->check()) {
                continue;
            }
            if ($block instanceof Widget) {
                if (! ($block instanceof ChartWidget && $block->isEmpty())) {
                    $sent[] = self::widgetWire($block);
                }

                continue;
            }
            $wire = $block->toWire();
            if ($wire !== null) {
                $sent[] = $wire;
            }
        }
        if (count($sent) > self::MAX_BLOCKS) {
            throw new InvalidArgumentException('a detail page sends '.count($sent).' blocks, at most '.self::MAX_BLOCKS);
        }

        return $sent;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private static function widgetWire(Widget $widget): array
    {
        try {
            return $widget->toWire();
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("widget `{$widget->id}`: {$error->getMessage()}", 0, $error);
        }
    }
}
