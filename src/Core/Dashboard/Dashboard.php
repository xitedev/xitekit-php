<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Spec;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\CommandKind;
use Xite\Xitekit\Core\Table\CommandScope;

/**
 * A dashboard page payload (`dashboard.schema.json`): widgets on a grid and page commands in
 * the header (D100). Widgets and commands gated with `can()` / `visibleIf()` are left out for
 * an actor who may not use them; call `authorize()` before serializing a dashboard with `can()`
 * gates. Serializing checks the payload against the spec's rules and fails instead of sending
 * one that breaks a rule.
 */
final class Dashboard implements JsonSerializable
{
    public const int DEFAULT_GRID_COLS = 12;

    /** Most page commands a dashboard has. */
    public const int MAX_BUTTONS = 50;

    private ?string $title = null;

    private ?string $description = null;

    private ?int $cols = null;

    /** @var list<Widget> */
    private array $widgets = [];

    /** @var list<Command> */
    private array $buttons = [];

    private function __construct(public readonly string $id) {}

    /** @throws InvalidArgumentException */
    public static function make(string $id): self
    {
        return new self(Check::identifier($id, 'dashboard id'));
    }

    public function title(string $title): self
    {
        $this->title = Check::title($title, 'dashboard title');

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = Check::plainText($description, 'dashboard description');

        return $this;
    }

    /** Columns of the page grid, 1 to 12 (12 without it). */
    public function grid(int $cols): self
    {
        $this->cols = Check::between($cols, 1, 12, 'grid cols');

        return $this;
    }

    public function widget(Widget ...$widgets): self
    {
        array_push($this->widgets, ...array_map(static fn (Widget $widget): Widget => clone $widget, array_values($widgets)));

        return $this;
    }

    /**
     * Page commands in the header: global `link` or `modal` commands only (D100); a modal
     * without a record key uses a keyless form ref (D95).
     *
     * @throws InvalidArgumentException for any other command
     */
    public function button(Command ...$commands): self
    {
        foreach ($commands as $command) {
            self::checkButton($command);
        }
        if (count($this->buttons) + count($commands) > self::MAX_BUTTONS) {
            throw new InvalidArgumentException('a dashboard has at most '.self::MAX_BUTTONS.' commands');
        }
        array_push($this->buttons, ...array_map(static fn (Command $command): Command => clone $command, array_values($commands)));

        return $this;
    }

    /**
     * Resolve every `can()` gate of the widgets, their tables and rows, and the commands for
     * this actor. Call it again for another actor: each call resolves every gate anew.
     *
     * @param  Permissions|\Closure(string): bool|iterable<string>  $permissions
     */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        foreach ($this->widgets as $widget) {
            $widget->authorize($permissions);
        }
        foreach ($this->buttons as $command) {
            $command->authorize($permissions);
        }

        return $this;
    }

    /** @return list<Widget> */
    public function widgets(): array
    {
        return $this->widgets;
    }

    /**
     * @internal D248 `describe-page`
     *
     * @return list<Command> the declared page commands, sent or not
     */
    public function declaredButtons(): array
    {
        return $this->buttons;
    }

    /**
     * The payload this actor is sent.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidPayload when the dashboard breaks a rule of the spec
     * @throws UnresolvedPermission when a `can()` gate is unresolved
     */
    public function toArray(): array
    {
        $widgets = [];
        foreach ($this->widgets as $widget) {
            if (! $widget->gate()->check()) {
                continue;
            }
            try {
                $widgets[] = $widget->toWire();
            } catch (InvalidArgumentException $error) {
                throw new InvalidPayload("dashboard `{$this->id}`: widget `{$widget->id}`: {$error->getMessage()}", 0, $error);
            }
        }
        $buttons = [];
        foreach ($this->buttons as $command) {
            $problem = $command->problem();
            if ($problem !== null) {
                throw new InvalidPayload("dashboard `{$this->id}`: {$problem}");
            }
            if ($command->gate()->check()) {
                $buttons[] = $command->toWire();
            }
        }
        $payload = array_filter([
            '$v' => Spec::SCHEMA_VERSION,
            'kind' => 'dashboard',
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'grid' => $this->cols === null ? null : ['cols' => $this->cols],
            'widgets' => $widgets,
            'buttons' => $buttons === [] ? null : $buttons,
        ], static fn (mixed $value): bool => $value !== null);

        $problems = Lint::problems('dashboard', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload("dashboard `{$this->id}`: {$problems[0]}");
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
        $this->widgets = array_map(static fn (Widget $widget): Widget => clone $widget, $this->widgets);
        $this->buttons = array_map(static fn (Command $command): Command => clone $command, $this->buttons);
    }

    private static function checkButton(Command $command): void
    {
        // `fields`, `backgroundOnly` and `realtime` are bulk-only, so a global command has none.
        if ($command->scope !== CommandScope::Global || ! in_array($command->kind, [CommandKind::Link, CommandKind::Modal], true)) {
            throw new InvalidArgumentException("dashboard command `{$command->key}` is not a global link or modal command; a dashboard takes only those (D100)");
        }
    }
}
