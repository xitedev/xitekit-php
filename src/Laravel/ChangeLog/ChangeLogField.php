<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\ChangeLog;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use Xite\Xitekit\Core\ChangeLog\ChangeLog;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;

/**
 * One declared field of a change-log subject (D249 item 6): the stored attribute name, its
 * label, who sees it at all (`see`), and whether it is masked: sensitive without the unmask
 * ability, always masked, or secret. A field whose name is secret by the spec's rule, or that
 * an entry lists in `secretChanged`, is masked whatever is declared.
 */
final class ChangeLogField
{
    private ?Closure $see = null;

    private bool $sensitive = false;

    private ?Closure $unmask = null;

    private bool $secret = false;

    private function __construct(public readonly string $name, public readonly string $label) {}

    /**
     * Field `$name` labelled `$label`, shown to every actor who reads the subject.
     *
     * @throws InvalidArgumentException
     */
    public static function make(string|BackedEnum $name, string $label): self
    {
        return new self(Check::name(Name::of($name), 'change-log field'), Check::title($label, 'change-log field label'));
    }

    /**
     * Shown only to actors `$see` lets through.
     *
     * @param  Closure(mixed): bool  $see
     */
    public function see(Closure $see): self
    {
        $this->see = $see;

        return $this;
    }

    /**
     * A sensitive field: masked unless `$unmask` lets the actor through.
     *
     * @param  Closure(mixed): bool  $unmask
     */
    public function sensitive(Closure $unmask): self
    {
        $this->sensitive = true;
        $this->unmask = $unmask;

        return $this;
    }

    /** A sensitive field nobody unmasks. */
    public function alwaysMasked(): self
    {
        $this->sensitive = true;
        $this->unmask = null;

        return $this;
    }

    /** A secret field: always masked (a xitekit writer never stores its value). */
    public function secret(): self
    {
        $this->secret = true;

        return $this;
    }

    /** @internal */
    public function seenBy(mixed $actor): bool
    {
        return $this->see === null || ($this->see)($actor) === true;
    }

    /**
     * @internal
     *
     * @param  list<string>  $secretChanged
     */
    public function maskedFor(mixed $actor, array $secretChanged): bool
    {
        if ($this->secret || ChangeLog::secret($this->name) || in_array($this->name, $secretChanged, true)) {
            return true;
        }
        if (! $this->sensitive) {
            return false;
        }

        return $this->unmask === null || ($this->unmask)($actor) !== true;
    }
}
