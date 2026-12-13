<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Notifications\Toast;

/**
 * The success answer of a row or global `action` command (`command.schema.json#/$defs/buttonResponse`,
 * D40): an optional `redirect` (a `localHref`) and toasts. A JSON client reads it as the body;
 * an Inertia visit lands on `redirect`, else on the table page. Never put a secret in a toast
 * that is not shown once.
 */
final class CommandResponse implements JsonSerializable
{
    private ?string $redirect = null;

    /** @var list<Toast> */
    private array $notify = [];

    public static function make(): self
    {
        return new self;
    }

    /** @throws InvalidArgumentException when `$href` is not a `localHref` */
    public function redirectTo(string $href): self
    {
        if (! Href::isLocal($href)) {
            throw new InvalidArgumentException('a command redirect is a localHref');
        }
        $this->redirect = $href;

        return $this;
    }

    public function notify(Toast ...$toasts): self
    {
        foreach ($toasts as $toast) {
            $this->notify[] = clone $toast;
        }

        return $this;
    }

    public function landsAt(): ?string
    {
        return $this->redirect;
    }

    /** @return list<Toast> */
    public function toasts(): array
    {
        return array_map(static fn (Toast $toast): Toast => clone $toast, $this->notify);
    }

    /** @return array{redirect?: string, notify?: list<array<string, mixed>>} */
    public function toArray(): array
    {
        $wire = [];
        if ($this->redirect !== null) {
            $wire['redirect'] = $this->redirect;
        }
        if ($this->notify !== []) {
            $wire['notify'] = array_map(static fn (Toast $toast): array => $toast->toArray(), $this->notify);
        }

        return $wire;
    }

    /** @return array<string, mixed>|object */
    public function jsonSerialize(): array|object
    {
        $wire = $this->toArray();

        return $wire === [] ? (object) [] : $wire;
    }
}
