<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use JsonException;
use stdClass;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Validate;

/**
 * Reads the JSON body of a form call (`resolve`, `validate`, `generate`): an object with exactly
 * the listed members, `values` an object, named members field names, and an optional `key`.
 *
 * @internal
 */
final readonly class RequestBody
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $names
     */
    private function __construct(public array $values, public array $names, public ?Key $key) {}

    /**
     * @param  list<string>  $names  required members that hold a field name
     * @param  bool  $readKey  false: a `key` member is dropped unread
     */
    public static function read(string $body, array $names, bool $readKey = true): self|ValidateRefusal
    {
        try {
            $object = CanonicalJson::decode($body);
        } catch (JsonException) {
            return ValidateRefusal::Malformed;
        }
        if (! $object instanceof stdClass) {
            return ValidateRefusal::Malformed;
        }
        $members = get_object_vars($object);
        $hasKey = array_key_exists('key', $members);
        $key = $members['key'] ?? null;
        unset($members['key']);
        $allowed = ['values', ...$names];
        foreach (array_keys($members) as $member) {
            if (! in_array((string) $member, $allowed, true)) {
                return ValidateRefusal::Malformed;
            }
        }
        if (! ($members['values'] ?? null) instanceof stdClass) {
            return ValidateRefusal::Malformed;
        }
        $read = [];
        foreach ($names as $name) {
            $value = $members[$name] ?? null;
            if (! is_string($value) || ! Validate::name($value)) {
                return ValidateRefusal::Malformed;
            }
            $read[$name] = $value;
        }
        $values = [];
        foreach (get_object_vars($members['values']) as $name => $value) {
            $values[(string) $name] = $value;
        }
        if (! $hasKey || ! $readKey) {
            return new self($values, $read, null);
        }
        if ((! is_int($key) && ! is_string($key)) || Key::problem($key) !== null) {
            return ValidateRefusal::UnknownRecord;
        }

        return new self($values, $read, Key::of($key));
    }
}
