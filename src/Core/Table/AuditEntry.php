<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use InvalidArgumentException;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Validate;

/**
 * A server-side audit record of a reveal (`common.schema.json#/$defs/auditEntry`): never sent
 * to the client, written to the application's audit log before the value goes out.
 */
final readonly class AuditEntry
{
    private function __construct(public Key $actor, public string $resource, public Key $key, public string $column, public string $at) {}

    /**
     * The entry of revealing `$request` to `$actor` in `$resource` (an identifier such as the
     * table id) at `$at` (`YYYY-MM-DDTHH:MM:SSZ`).
     *
     * @throws InvalidArgumentException when the entry breaks the schema: the value must then not go out
     */
    public static function reveal(int|string|Key $actor, string $resource, RevealRequest $request, string $at): self
    {
        if (! Validate::identifier($resource)) {
            throw new InvalidArgumentException('audit: the resource is not an identifier');
        }
        if (! Validate::instant($at)) {
            throw new InvalidArgumentException('audit: `at` is not a UTC instant');
        }

        return new self($actor instanceof Key ? $actor : Key::of($actor), $resource, $request->key, $request->column, $at);
    }

    /** @return array{action: 'reveal', actor: int|string, resource: string, key: int|string, column: string, at: string} */
    public function toArray(): array
    {
        return ['action' => 'reveal', 'actor' => $this->actor->value, 'resource' => $this->resource, 'key' => $this->key->value, 'column' => $this->column, 'at' => $this->at];
    }
}
