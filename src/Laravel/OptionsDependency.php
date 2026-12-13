<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Xite\Xitekit\Core\Form\OptionsRequest;

/**
 * One dependency value of an options call as {@see ModelOptions::dependsOn()} reads it: the
 * field's own dependency, checked by `OptionsRequest::forField()`, and nothing else of the
 * request. Never empty: a missing or blank value never reaches a narrowing rule.
 */
final readonly class OptionsDependency
{
    private function __construct(public string $name, private OptionsRequest $request) {}

    /** @internal built by {@see ModelOptions} */
    public static function of(string $name, OptionsRequest $request): ?self
    {
        $dependency = new self($name, $request);

        return $dependency->value() === null && $dependency->list() === [] ? null : $dependency;
    }

    /** The value, null when it is a list. */
    public function value(): ?string
    {
        return $this->request->value($this->name);
    }

    /** @return list<string> the value as a list without empty items */
    public function list(): array
    {
        return $this->request->list($this->name);
    }

    /** A boolean value (`1` or `0`), else null. */
    public function flag(): ?bool
    {
        return $this->request->flag($this->name);
    }
}
