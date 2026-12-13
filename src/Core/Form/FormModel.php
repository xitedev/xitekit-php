<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Validate;

/**
 * The record a form edits (`form.schema.json#/$defs/model`), also the `model` of a save answer
 * (`label` required there). `updatedAt` and `version` are the optimistic lock the client sends
 * back on save.
 */
final class FormModel
{
    private ?string $label = null;

    private ?string $updatedAt = null;

    private ?string $version = null;

    private function __construct(public readonly Key $key) {}

    public static function of(int|string $key): self
    {
        return new self(Key::of($key));
    }

    public function label(string $label): self
    {
        $this->label = Check::plainText($label, 'model label');

        return $this;
    }

    /** A UTC instant `YYYY-MM-DDTHH:MM:SSZ`. */
    public function updatedAt(string $instant): self
    {
        if (! Validate::instant($instant)) {
            throw new InvalidArgumentException("model `updatedAt` `{$instant}` is not a UTC instant (YYYY-MM-DDTHH:MM:SSZ)");
        }
        $this->updatedAt = $instant;

        return $this;
    }

    /** A lock version: 1 to 128 characters of `[A-Za-z0-9._~-]`. */
    public function version(string $version): self
    {
        if (! Validate::lockVersion($version)) {
            throw new InvalidArgumentException('a model `version` is 1 to 128 characters of [A-Za-z0-9._~-]');
        }
        $this->version = $version;

        return $this;
    }

    public function labelText(): ?string
    {
        return $this->label;
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return array_filter([
            'key' => $this->key->value,
            'label' => $this->label,
            'updatedAt' => $this->updatedAt,
            'version' => $this->version,
        ], static fn (int|string|null $value): bool => $value !== null);
    }
}
