<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use BackedEnum;
use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Name;
use Xite\Xitekit\Core\Text;

/** One step of a wizard form (D123, `form.schema.json#/$defs/step`). */
final class FormStep
{
    private ?string $description = null;

    /** @param list<string> $fields */
    private function __construct(public readonly string $id, public readonly string $title, public readonly array $fields) {}

    /** @param list<string|BackedEnum> $fields the top-level fields of the step, at least one */
    public static function of(string $id, string $title, array $fields): self
    {
        Check::identifier($id, 'step id');
        if (! Text::isUtf8($title) || Text::length($title) < 1 || Text::length($title) > 100) {
            throw new InvalidArgumentException("step `{$id}`: the title has 1 to 100 characters");
        }
        if ($fields === []) {
            throw new InvalidArgumentException("step `{$id}` lists no field");
        }

        return new self($id, $title, Check::uniqueNames(Name::all($fields), "step `{$id}` fields"));
    }

    public function description(string $description): self
    {
        if (! Text::isUtf8($description) || Text::length($description) < 1 || Text::length($description) > 300) {
            throw new InvalidArgumentException("step `{$this->id}`: the description has 1 to 300 characters");
        }
        $this->description = $description;

        return $this;
    }

    /**
     * A copy listing only `$fields` (the names sent to this actor), null when none is left.
     *
     * @param  list<string>  $sent
     */
    public function narrowed(array $sent): ?self
    {
        $kept = array_values(array_intersect($this->fields, $sent));
        if ($kept === []) {
            return null;
        }
        $copy = new self($this->id, $this->title, $kept);
        $copy->description = $this->description;

        return $copy;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $wire = ['id' => $this->id, 'title' => $this->title];
        if ($this->description !== null) {
            $wire['description'] = $this->description;
        }
        $wire['fields'] = $this->fields;

        return $wire;
    }
}
