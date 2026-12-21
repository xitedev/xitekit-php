<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

use BackedEnum;
use InvalidArgumentException;

/**
 * A reference to a form (`common.schema.json#/$defs/formRef`): a modal, slideover or page form
 * the client loads from `endpoint` (D59), else `/_xk/form/{form}`.
 */
final class FormRef
{
    private ?string $endpoint = null;

    private ?FormRefMode $mode = null;

    /** @var array<string, string|bool|int|null> */
    private array $fill = [];

    /** @var array<string, string> */
    private array $fillFrom = [];

    private ?string $parent = null;

    private bool $keyless = false;

    private function __construct(public readonly string $form) {}

    public static function to(string $form): self
    {
        return new self(Check::identifier($form, 'form'));
    }

    /** Load the form from `$endpoint` (D59: servers should send it). */
    public function endpoint(string $endpoint): self
    {
        $this->endpoint = Check::endpoint($endpoint);

        return $this;
    }

    public function mode(FormRefMode $mode): self
    {
        $this->mode = $mode;

        return $this;
    }

    /** Prefill input `$name` of a create form. A name that looks like a secret is refused. */
    public function fill(string|BackedEnum $name, string|bool|int|null $value): self
    {
        $name = Name::of($name);
        Check::name($name, 'fill key');
        if (SecretName::looks($name)) {
            throw new InvalidArgumentException(SecretName::refused('form fill key', $name));
        }
        $this->fill[$name] = $value === null ? null : Check::scalar($value, "fill value of `{$name}`");

        return $this;
    }

    /** D73: send the opening form's current value of field `$source` as `fill[$child]`. */
    public function fillFrom(string|BackedEnum $child, string|BackedEnum $source): self
    {
        [$child, $source] = [Name::of($child), Name::of($source)];
        Check::name($child, 'fillFrom key');
        if (SecretName::looks($child)) {
            throw new InvalidArgumentException(SecretName::refused('form fillFrom key', $child));
        }
        $this->fillFrom[$child] = Check::name($source, 'fillFrom source');

        return $this;
    }

    /** D73: the handle of the child form opened from this ref. */
    public function parent(string $handle): self
    {
        if (! Validate::parentHandle($handle)) {
            throw new InvalidArgumentException('a parent handle is 22 to 256 characters of [A-Za-z0-9._~-] (D73)');
        }
        $this->parent = $handle;

        return $this;
    }

    /**
     * D95: the client loads this form without the page's key, so it creates. Only for the modal
     * ref of a global command; serve it from a create-only endpoint that re-authorizes the owner.
     */
    public function keyless(): self
    {
        $this->keyless = true;

        return $this;
    }

    public function isKeyless(): bool
    {
        return $this->keyless;
    }

    /** Whether this ref carries `fillFrom` or `parent`, which only child refs may (D73). */
    public function isChildRef(): bool
    {
        return $this->fillFrom !== [] || $this->parent !== null;
    }

    /**
     * D73: the `fillFrom` sources, child input name to field name of the opening form.
     *
     * @return array<string, string>
     */
    public function fillSources(): array
    {
        return $this->fillFrom;
    }

    /** A copy without the `fillFrom` entries whose source `$drop` returns true for. */
    public function withoutFillSources(\Closure $drop): self
    {
        $copy = clone $this;
        $copy->fillFrom = array_filter($this->fillFrom, static fn (string $source): bool => ! $drop($source));

        return $copy;
    }

    /** The path the client loads the form from. */
    public function loadEndpoint(): string
    {
        return $this->endpoint ?? '/_xk/form/'.Href::encodeUriComponent($this->form);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'form' => $this->form,
            'endpoint' => $this->endpoint,
            'mode' => $this->mode?->value,
            'fill' => $this->fill === [] ? null : (object) $this->fill,
            'fillFrom' => $this->fillFrom === [] ? null : (object) $this->fillFrom,
            'parent' => $this->parent,
            'keyless' => $this->keyless ? true : null,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
