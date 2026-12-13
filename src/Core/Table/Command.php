<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Gated;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Confirm;
use Xite\Xitekit\Core\FormRef;
use Xite\Xitekit\Core\Target;
use Xite\Xitekit\Core\Validate;

/**
 * A table command (`command.schema.json`): a toolbar button, a row button or a bulk action.
 * Its endpoint is `POST {table endpoint}/buttons/{key}` or `/actions/{key}`; authorize every
 * call there, the button's presence is only a hint.
 */
final class Command
{
    use Gated;

    private ?string $icon = null;

    private ?string $description = null;

    private ?string $color = null;

    private ?string $class = null;

    private ?string $href = null;

    private ?Target $target = null;

    private ?FormRef $modal = null;

    private ?Confirm $confirm = null;

    private ?int $size = null;

    private ?bool $backgroundOnly = null;

    private ?bool $realtime = null;

    private function __construct(
        public readonly string $key,
        public readonly CommandScope $scope,
        public readonly CommandKind $kind,
        private string $title,
    ) {
        if (! Validate::commandKey($key)) {
            throw new InvalidArgumentException("command key `{$key}` is not a command key (`^[a-z][a-zA-Z0-9_-]*$`, at most 64)");
        }
        Check::title($title, 'command title');
        if ($scope === CommandScope::Bulk && $kind !== CommandKind::Action) {
            throw new InvalidArgumentException("bulk command `{$key}` is an action");
        }
    }

    /** A toolbar link to `$href`. */
    public static function link(string $key, string $title, string $href): self
    {
        $command = new self($key, CommandScope::Global, CommandKind::Link, $title);
        $command->href = Check::localHref($href);

        return $command;
    }

    /** A toolbar button that opens `$form` (D95: `keyless` refs only here). */
    public static function globalModal(string $key, string $title, FormRef $form): self
    {
        return (new self($key, CommandScope::Global, CommandKind::Modal, $title))->withModal($form);
    }

    /** A toolbar button that runs `POST {endpoint}/buttons/{key}`. */
    public static function globalAction(string $key, string $title): self
    {
        return new self($key, CommandScope::Global, CommandKind::Action, $title);
    }

    /** A row button that runs `POST {endpoint}/buttons/{key}` with the row key. */
    public static function rowAction(string $key, string $title): self
    {
        return new self($key, CommandScope::Row, CommandKind::Action, $title);
    }

    /** A row link; each row carries its own href in `links`. */
    public static function rowLink(string $key, string $title): self
    {
        return new self($key, CommandScope::Row, CommandKind::Link, $title);
    }

    /** A row button that opens `$form` for the row. */
    public static function rowModal(string $key, string $title, FormRef $form): self
    {
        return (new self($key, CommandScope::Row, CommandKind::Modal, $title))->withModal($form);
    }

    /** A bulk action over the selection: `POST {endpoint}/actions/{key}`. */
    public static function bulk(string $key, string $title): self
    {
        return new self($key, CommandScope::Bulk, CommandKind::Action, $title);
    }

    public function icon(string $icon): self
    {
        $this->icon = Check::icon($icon);

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = Check::plainText($description, 'command description');

        return $this;
    }

    public function color(string $color): self
    {
        $this->color = Check::color($color);

        return $this;
    }

    public function class(string $class): self
    {
        $this->class = Check::cssClass($class);

        return $this;
    }

    /** A row or global link's target. */
    public function target(Target $target): self
    {
        $this->target = $target;

        return $this;
    }

    public function confirm(Confirm|string $confirm): self
    {
        $this->confirm = is_string($confirm) ? Confirm::text($confirm) : $confirm;

        return $this;
    }

    /** Whether it shows a confirmation: its own `confirm` other than `false`, or D87's default for an action. */
    public function confirms(): bool
    {
        return $this->confirm === null ? $this->kind === CommandKind::Action : ! $this->confirm->isOff();
    }

    /** No confirmation, also for an action the renderer would confirm by default (D87). */
    public function noConfirm(): self
    {
        $this->confirm = Confirm::off();

        return $this;
    }

    /** The modal size in grid columns. */
    public function size(int $size): self
    {
        $this->size = Check::between($size, 1, 12, 'command size');

        return $this;
    }

    /** Bulk: always run in the background. */
    public function backgroundOnly(): self
    {
        return $this->bulkOnly('backgroundOnly');
    }

    /** Bulk: report progress over the run channel. */
    public function realtime(): self
    {
        return $this->bulkOnly('realtime');
    }

    public function title(): string
    {
        return $this->title;
    }

    public function modalRef(): ?FormRef
    {
        return $this->modal;
    }

    /** @return array<string, mixed> */
    public function toWire(): array
    {
        return array_filter([
            'key' => $this->key,
            'scope' => $this->scope->value,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'icon' => $this->icon,
            'description' => $this->description,
            'color' => $this->color,
            'class' => $this->class,
            'href' => $this->href,
            'target' => $this->target?->value,
            'modal' => $this->modal?->toArray(),
            'confirm' => $this->confirm?->toWire(),
            'size' => $this->size,
            'backgroundOnly' => $this->backgroundOnly,
            'realtime' => $this->realtime,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function __clone()
    {
        if ($this->gate !== null) {
            $this->gate = clone $this->gate;
        }
    }

    private function withModal(FormRef $form): self
    {
        if ($form->isKeyless() && ! ($this->scope === CommandScope::Global && $this->kind === CommandKind::Modal)) {
            throw new InvalidArgumentException("command `{$this->key}`: keyless is only for the modal ref of a global command (D95)");
        }
        if ($form->isChildRef()) {
            throw new InvalidArgumentException("command `{$this->key}`: fillFrom and parent are only for create / edit refs of an async_select field (D73)");
        }
        $this->modal = $form;

        return $this;
    }

    private function bulkOnly(string $key): self
    {
        if ($this->scope !== CommandScope::Bulk) {
            throw new InvalidArgumentException("command `{$this->key}`: {$key} is for bulk actions");
        }
        $this->{$key} = true;

        return $this;
    }
}
