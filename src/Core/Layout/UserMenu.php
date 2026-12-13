<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use JsonSerializable;
use Xite\Xitekit\Core\Access\HeldPermissions;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;

/**
 * The user menu (`menu.schema.json#/$defs/userMenu`, D86): up to 20 same-origin links and
 * dividers, unique ids, at most one active. Gated entries are left out.
 */
final class UserMenu implements JsonSerializable
{
    public const int MAX_ENTRIES = 20;

    /** @var list<UserMenuItem|MenuDivider> */
    private array $entries = [];

    public static function make(): self
    {
        return new self;
    }

    public function item(UserMenuItem ...$items): self
    {
        foreach ($items as $item) {
            $this->entries[] = clone $item;
        }

        return $this;
    }

    public function divider(MenuDivider $divider): self
    {
        $this->entries[] = clone $divider;

        return $this;
    }

    /** @param  Permissions|\Closure(string): bool|iterable<string>  $permissions */
    public function authorize(Permissions|\Closure|iterable $permissions): self
    {
        $permissions = HeldPermissions::of($permissions);
        foreach ($this->entries as $entry) {
            $entry->gate()->authorize($permissions);
        }

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws InvalidPayload
     * @throws UnresolvedPermission
     */
    public function toArray(): array
    {
        $sent = [];
        $ids = [];
        $active = 0;
        foreach ($this->entries as $entry) {
            if (! $entry->gate()->check()) {
                continue;
            }
            if (isset($ids[$entry->id])) {
                throw new InvalidPayload("user menu: duplicate id `{$entry->id}`");
            }
            $ids[$entry->id] = true;
            $active += $entry instanceof UserMenuItem && $entry->isActive() ? 1 : 0;
            $sent[] = $entry->toWire();
        }
        if (count($sent) > self::MAX_ENTRIES) {
            throw new InvalidPayload('user menu: '.count($sent).' entries, at most '.self::MAX_ENTRIES.' (D86)');
        }
        if ($active > 1) {
            throw new InvalidPayload('user menu: more than one entry is `active`');
        }
        $problems = Lint::problems('menu#/$defs/userMenu', CanonicalJson::decode(CanonicalJson::encode($sent)));
        if ($problems !== []) {
            throw new InvalidPayload("user menu: {$problems[0]}");
        }

        return $sent;
    }

    /** @return list<array<string, mixed>> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __clone()
    {
        $this->entries = array_map(static fn (UserMenuItem|MenuDivider $entry): UserMenuItem|MenuDivider => clone $entry, $this->entries);
    }
}
