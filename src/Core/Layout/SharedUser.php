<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Key;

/** `xk.user` (`shared-props.schema.json#/$defs/user`): the signed-in actor as the chrome shows it. */
final class SharedUser
{
    private ?string $email = null;

    private ?string $avatar = null;

    private function __construct(private readonly Key $id, private readonly string $name) {}

    public static function make(int|string|Key $id, string $name): self
    {
        return new self($id instanceof Key ? $id : Key::of($id), Check::plainText($name, 'user name'));
    }

    public function email(string $email): self
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('user email is not an email address');
        }
        $this->email = $email;

        return $this;
    }

    /** A same-origin path or the app's own media host; never a third-party origin. */
    public function avatar(string $href): self
    {
        if (! Href::isHref($href)) {
            throw new InvalidArgumentException("avatar `{$href}` is not a safe href");
        }
        $this->avatar = $href;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id->value,
            'name' => $this->name,
            'email' => $this->email,
            'avatar' => $this->avatar,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
