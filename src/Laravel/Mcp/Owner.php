<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;

/** The actor an MCP token or grant belongs to: the application's name for its user model and the user's id. */
final readonly class Owner
{
    private function __construct(public string $userType, public string $userId) {}

    /**
     * The owner `$user` of the model named `$userType`; null for an id that is not a non-empty
     * string or integer of at most 64 bytes without surrounding spaces or control characters,
     * so two users never share an owner.
     */
    public static function of(string $userType, Authenticatable $user): ?self
    {
        $id = $user->getAuthIdentifier();

        return is_int($id) || is_string($id) ? self::fromParts($userType, (string) $id) : null;
    }

    /** The owner named by stored parts; null when either part is malformed. */
    public static function fromParts(string $userType, string $userId): ?self
    {
        return self::fits($userType) && self::fits($userId) ? new self($userType, $userId) : null;
    }

    /** The SHA-256 key the tables match owners by, whatever the collation. */
    public function key(): string
    {
        return hash('sha256', "xkmcp-owner\0{$this->userType}\0{$this->userId}");
    }

    private static function fits(string $text): bool
    {
        return $text !== '' && strlen($text) <= 64 && trim($text) === $text
            && mb_check_encoding($text, 'UTF-8') && preg_match('/\p{Cc}/u', $text) !== 1;
    }
}
