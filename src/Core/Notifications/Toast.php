<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Notifications;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/**
 * A flash toast in `xk.notify[]` (`notifications.schema.json#/$defs/toast`). A value shown once
 * (a created secret) goes only here, never into props, URLs or logs. `timeout` is milliseconds;
 * {@see self::sticky()} keeps the toast until dismissed.
 */
final class Toast
{
    private ?string $description = null;

    private bool $sendsTimeout = false;

    private ?int $timeout = null;

    private function __construct(private readonly string $id, private readonly ToastType $type, private readonly string $message) {}

    public static function make(string $id, ToastType $type, string $message): self
    {
        if (! mb_check_encoding($id, 'UTF-8') || mb_strlen($id) < 1 || mb_strlen($id) > 64) {
            throw new InvalidArgumentException('a toast id has 1 to 64 characters');
        }

        return new self($id, $type, Check::plainText($message, 'toast message'));
    }

    public function description(string $description): self
    {
        $this->description = Check::plainText($description, 'toast description');

        return $this;
    }

    public function timeout(int $milliseconds): self
    {
        if ($milliseconds < 0) {
            throw new InvalidArgumentException('a toast timeout is not negative');
        }
        $this->sendsTimeout = true;
        $this->timeout = $milliseconds;

        return $this;
    }

    public function sticky(): self
    {
        $this->sendsTimeout = true;
        $this->timeout = null;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $wire = ['id' => $this->id, 'type' => $this->type->value, 'message' => $this->message];
        if ($this->description !== null) {
            $wire['description'] = $this->description;
        }
        if ($this->sendsTimeout) {
            $wire['timeout'] = $this->timeout;
        }

        return $wire;
    }
}
