<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use InvalidArgumentException;

/** A stored file (`common.schema.json#/$defs/media`): `{id, url, thumbnail?, name?, mime?, size?}`. */
final readonly class Media
{
    private function __construct(
        public int|string $id,
        public string $url,
        public ?string $thumbnail,
        public ?string $name,
        public ?string $mime,
        public ?int $size,
    ) {}

    public static function of(int|string $id, string $url, ?string $thumbnail = null, ?string $name = null, ?string $mime = null, ?int $size = null): self
    {
        $link = static fn (?string $href): bool => $href === null || Href::isHref($href);
        $ok = Key::problem($id) === null
            && Href::isHref($url) && $link($thumbnail)
            && ($name === null || Validate::plainText($name))
            && ($mime === null || preg_match('/^[a-z]+\/[a-z0-9.+-]+$/D', $mime) === 1)
            && ($size === null || ($size >= 0 && $size <= Number::MAX_SAFE_INTEGER));
        if (! $ok) {
            throw new InvalidArgumentException('a media item breaks common.schema.json#/$defs/media');
        }

        return new self($id, $url, $thumbnail, $name, $mime, $size);
    }

    /** @param array<mixed> $item a media object with only id, url, thumbnail, name, mime and size */
    public static function fromArray(array $item): self
    {
        if (array_diff(array_keys($item), ['id', 'url', 'thumbnail', 'name', 'mime', 'size']) !== []) {
            throw new InvalidArgumentException('a media item has only id, url, thumbnail, name, mime and size');
        }
        $string = static fn (string $key): ?string => match (true) {
            ! array_key_exists($key, $item) => null,
            is_string($item[$key]) => $item[$key],
            default => throw new InvalidArgumentException("a media `{$key}` is a string"),
        };
        $id = $item['id'] ?? null;
        $size = $item['size'] ?? null;
        if (! is_int($id) && ! is_string($id)) {
            throw new InvalidArgumentException('a media `id` is a key');
        }
        if ($size !== null && ! is_int($size)) {
            throw new InvalidArgumentException('a media `size` is a whole number');
        }

        return self::of($id, $string('url') ?? '', $string('thumbnail'), $string('name'), $string('mime'), $size);
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'url' => $this->url,
            'thumbnail' => $this->thumbnail,
            'name' => $this->name,
            'mime' => $this->mime,
            'size' => $this->size,
        ], static fn (int|string|null $value): bool => $value !== null);
    }
}
