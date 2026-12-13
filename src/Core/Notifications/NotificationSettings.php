<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Notifications;

use InvalidArgumentException;

/**
 * `xk.notifications` (`notifications.schema.json#/$defs/settings`): poll every `pollMs`, and/or
 * listen on the actor's private `channel` (D82, D137). Authorize the channel only for its actor
 * and login session, and keep personal data other than the actor's key out of its name.
 */
final class NotificationSettings
{
    public const string CHANGED_EVENT = 'xk.notifications.changed';

    private ?int $pollMs = null;

    private ?string $channel = null;

    public static function make(): self
    {
        return new self;
    }

    public function pollMs(int $milliseconds): self
    {
        if ($milliseconds < 1000) {
            throw new InvalidArgumentException('notifications pollMs is at least 1000');
        }
        $this->pollMs = $milliseconds;

        return $this;
    }

    /** `private-…`, never `private-encrypted-…` or a run channel `private-xk.run.…`. */
    public function channel(string $channel): self
    {
        if (! self::isChannel($channel)) {
            throw new InvalidArgumentException("`{$channel}` is not a private notifications channel");
        }
        $this->channel = $channel;

        return $this;
    }

    public static function isChannel(string $channel): bool
    {
        return preg_match('/^private-(?!encrypted-|xk\.run\.)[a-z0-9_.-]+$/D', $channel) === 1;
    }

    /** The payload of {@see self::CHANGED_EVENT}: always `{}`. */
    public static function changedEvent(): \stdClass
    {
        return new \stdClass;
    }

    /** @return array{pollMs?: int, channel?: string} */
    public function toArray(): array
    {
        return array_filter(['pollMs' => $this->pollMs, 'channel' => $this->channel], static fn (mixed $value): bool => $value !== null);
    }
}
