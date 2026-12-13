<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\Secret;

/**
 * The answer of an upload (`upload.schema.json`, D69, D128): the token the form sends back on
 * save, and the stored file's name, type and size. Send it with `Cache-Control: no-store`; the
 * token is redacted from dumps.
 */
final class UploadResponse implements JsonSerializable
{
    /** @var Secret<string> */
    private readonly Secret $token;

    private ?string $name = null;

    private ?string $mime = null;

    private ?int $size = null;

    private function __construct(string $token)
    {
        $this->token = new Secret($token);
    }

    /** @throws InvalidArgumentException for a token that breaks the token rule */
    public static function of(#[\SensitiveParameter] string $token): self
    {
        if (! Upload::isToken($token)) {
            throw new InvalidArgumentException('an upload token has 22 to 256 characters of [A-Za-z0-9._~-]');
        }

        return new self($token);
    }

    public function name(string $name): self
    {
        if (! Upload::isFileName($name)) {
            throw new InvalidArgumentException('upload `name` is not a base name');
        }
        $this->name = $name;

        return $this;
    }

    public function mime(string $mime): self
    {
        if (! Upload::isMime($mime)) {
            throw new InvalidArgumentException('upload `mime` is not a lowercase type/subtype');
        }
        $this->mime = $mime;

        return $this;
    }

    public function size(int $size): self
    {
        if ($size < 0 || ! Number::isSafe($size)) {
            throw new InvalidArgumentException('upload `size` is 0 to 2^53 - 1');
        }
        $this->size = $size;

        return $this;
    }

    /** @return array<string, string|int> */
    public function toArray(): array
    {
        return array_filter([
            'token' => $this->token->expose(),
            'name' => $this->name,
            'mime' => $this->mime,
            'size' => $this->size,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, string|int> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['token' => '<redacted>', 'name' => $this->name, 'mime' => $this->mime, 'size' => $this->size];
    }
}
