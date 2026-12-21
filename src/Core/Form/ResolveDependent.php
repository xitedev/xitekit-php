<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use BackedEnum;
use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;

/**
 * How one dependent field changes after a resolve call (D25): shown or hidden by the changed
 * input (`displayIf`), and a value patch.
 */
final class ResolveDependent
{
    /** @var array{string, bool}|null */
    private ?array $displayIf = null;

    /** @var array{mixed}|null */
    private ?array $value = null;

    private function __construct(public readonly string $name) {}

    /** @throws InvalidArgumentException when `$name` is not a field name */
    public static function of(string|BackedEnum $name): self
    {
        return new self(Check::name(Name::of($name), 'dependent name'));
    }

    /** The field is visible when `$visible`, after a change of `$input`. */
    public function displayIf(string|BackedEnum $input, bool $visible): self
    {
        $this->displayIf = [Check::name(Name::of($input), 'displayIf input'), $visible];

        return $this;
    }

    /** The field's new value. */
    public function patch(mixed $value): self
    {
        $this->value = [$value];

        return $this;
    }

    /**
     * @internal
     *
     * @return array{string, bool}|null
     */
    public function displayIfRule(): ?array
    {
        return $this->displayIf;
    }

    /**
     * @internal
     *
     * @return array{mixed}|null
     */
    public function patchValue(): ?array
    {
        return $this->value;
    }
}
