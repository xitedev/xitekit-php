<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Views;

/**
 * Where saved views live (D246 item 7): on the server, per owner and table id. Every method is
 * bound to the owner and the table: a view of another owner or table is never found.
 */
interface ViewStore
{
    /** @return list<StoredView> the owner's views of the table, oldest first, at most one default */
    public function all(ViewOwner $owner, string $table): array;

    public function find(ViewOwner $owner, string $table, string $id): ?StoredView;

    /** Stores `$view`; with `default` it clears the owner's previous default of the table. */
    public function create(ViewOwner $owner, string $table, StoredView $view, int $max): ?ViewConflict;

    /**
     * Changes the given keys of a live view of the owner (null keeps a key).
     *
     * @param  list<array{string, string}>|null  $state
     */
    public function update(ViewOwner $owner, string $table, string $id, ?string $name, ?array $state, ?bool $default): StoredView|ViewConflict|null;

    /** Whether a live view of the owner was deleted. */
    public function delete(ViewOwner $owner, string $table, string $id): bool;
}
