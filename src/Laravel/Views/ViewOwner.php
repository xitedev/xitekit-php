<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Views;

use InvalidArgumentException;

/**
 * Whose views (D246 item 3): the user's type and id and the tenant the user works in. Views of
 * another owner are never found: one bare `404` for them all.
 */
final readonly class ViewOwner
{
    /** @throws InvalidArgumentException for an empty type or id */
    public function __construct(public string $userType, public string $userId, public ?string $tenant = null)
    {
        if ($userType === '' || $userId === '') {
            throw new InvalidArgumentException('a view owner needs the user type and id');
        }
    }

    /** The stored key of the user: a hash, so no collation folds two users into one. */
    public function userKey(): string
    {
        return self::hashOf([$this->userType, $this->userId]);
    }

    /** The stored key of the tenant (`null`, no tenant, is a key of its own). */
    public function tenantKey(): string
    {
        return self::hashOf([$this->tenant]);
    }

    /** @param list<?string> $parts */
    private static function hashOf(array $parts): string
    {
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
