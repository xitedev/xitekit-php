<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Notifications;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;

/** One entry of the notifications inbox (`notifications.schema.json#/$defs/notification`). */
final class Notification
{
    private ?string $message = null;

    private bool $sendsUrl = false;

    private ?string $url = null;

    private bool $read = false;

    private function __construct(private readonly string $id, private readonly string $title, private readonly string $createdAt) {}

    public static function make(string $id, string $title, string|\DateTimeInterface $createdAt): self
    {
        if (! mb_check_encoding($id, 'UTF-8') || mb_strlen($id) < 1 || mb_strlen($id) > 64) {
            throw new InvalidArgumentException('a notification id has 1 to 64 characters');
        }

        return new self($id, Check::plainText($title, 'notification title'), Check::instant($createdAt, 'notification createdAt'));
    }

    public function message(string $message): self
    {
        $this->message = Check::plainText($message, 'notification message');

        return $this;
    }

    /** Where a click leads (same-origin); null sends an explicit "nowhere". */
    public function linkTo(?string $href): self
    {
        $this->sendsUrl = true;
        $this->url = $href === null ? null : Check::localHref($href);

        return $this;
    }

    public function read(bool $read = true): self
    {
        $this->read = $read;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $wire = ['id' => $this->id, 'title' => $this->title];
        if ($this->message !== null) {
            $wire['message'] = $this->message;
        }
        if ($this->sendsUrl) {
            $wire['url'] = $this->url;
        }
        $wire['read'] = $this->read;
        $wire['createdAt'] = $this->createdAt;

        return $wire;
    }
}
