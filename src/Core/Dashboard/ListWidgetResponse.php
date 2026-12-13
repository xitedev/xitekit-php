<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;

/**
 * The answer of a lazy list's URL (`$defs/listWidgetResponse`, D119): exactly `{items}`, the
 * rows this actor may see. Send it with `Cache-Control: no-store` when the list refreshes.
 */
final class ListWidgetResponse implements JsonSerializable
{
    /** @param  list<ListItem>  $items */
    private function __construct(private array $items) {}

    /** @param  iterable<ListItem>  $items */
    public static function of(iterable $items): self
    {
        $list = [];
        foreach ($items as $item) {
            $list[] = $item;
        }

        return new self($list);
    }

    /**
     * Resolve the rows' `can()` gates for this actor.
     *
     * @param  Permissions|\Closure(string): bool|iterable<string>  $permissions
     */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        foreach ($this->items as $item) {
            $item->gate()->authorize($permissions);
        }

        return $this;
    }

    /**
     * @return array{items: list<array<string, mixed>>}
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        try {
            $payload = ['items' => ListWidget::sentItems($this->items)];
        } catch (InvalidArgumentException $error) {
            throw new InvalidPayload("lazy list: {$error->getMessage()}", 0, $error);
        }
        $problems = Lint::problems('dashboard#/$defs/listWidgetResponse', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload($problems[0]);
        }

        return $payload;
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
