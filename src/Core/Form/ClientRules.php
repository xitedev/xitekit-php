<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use Brick\Math\BigDecimal;
use Xite\Xitekit\Core\Number;

/**
 * Client rule hints (D84): the vocabulary of a form's `rulesClient` and a field's `rules`.
 *
 * Client rules ship to the browser, so a rule that reveals data is refused: value allowlists
 * (`in:`, `not_in:`), patterns (`regex:`, `not_regex:`) and existence checks (`unique`,
 * `exists`, an enumeration oracle), whatever their case or surrounding space. A vocabulary rule
 * with a malformed parameter is refused too. Every other rule (`same:`, `required_if:`, ...)
 * is left out when sent. Send only rules the server's own validation enforces, never stricter.
 */
final class ClientRules
{
    public const array REVEALING = ['in', 'not_in', 'regex', 'not_regex', 'unique', 'exists'];

    private const array VOCABULARY = ['required', 'min', 'max', 'between', 'email', 'url', 'integer', 'numeric'];

    private const array FLAGS = ['required', 'email', 'url', 'integer', 'numeric'];

    private function __construct() {}

    /** Why `$rule` may never be sent, if it may not. */
    public static function problem(string $rule): ?string
    {
        $parts = explode(':', $rule, 2);
        $name = $parts[0];
        $parameter = $parts[1] ?? null;
        if (in_array(strtolower(trim($name)), self::REVEALING, true)) {
            return "client rule `{$name}` reveals data and is never sent (D84)";
        }
        $malformed = match (true) {
            in_array($name, self::FLAGS, true) => $parameter !== null,
            $name === 'min', $name === 'max' => $parameter === null || self::bound($parameter) === null,
            $name === 'between' => $parameter === null || self::badRange($parameter),
            default => false,
        };

        return $malformed ? "client rule `{$rule}` has a malformed parameter (D84)" : null;
    }

    /** Whether `$rule` is a well-formed rule of the D84 vocabulary. */
    public static function isClientRule(string $rule): bool
    {
        $name = explode(':', $rule, 2)[0];

        return in_array($name, self::VOCABULARY, true) && self::problem($rule) === null;
    }

    /**
     * The rules sent to the browser: null when a non-empty list keeps none (the key is left
     * out); an empty list stays as written.
     *
     * @param  list<string>  $rules
     * @return list<string>|null
     */
    public static function sendable(array $rules): ?array
    {
        if ($rules === []) {
            return [];
        }
        $kept = array_values(array_filter($rules, self::isClientRule(...)));

        return $kept === [] ? null : $kept;
    }

    private static function badRange(string $parameter): bool
    {
        $parts = explode(',', $parameter);
        if (count($parts) !== 2) {
            return true;
        }
        $low = self::bound($parts[0]);
        $high = self::bound($parts[1]);

        return $low === null || $high === null || $low->isGreaterThan($high);
    }

    private static function bound(string $text): ?BigDecimal
    {
        if (preg_match('/^-?(0|[1-9][0-9]*)$/D', $text) === 1 && $text !== '-0') {
            $value = BigDecimal::of($text);

            return $value->abs()->isGreaterThan(Number::MAX_SAFE_INTEGER) ? null : $value;
        }

        return Number::isCanonicalDecimal($text) ? BigDecimal::of($text) : null;
    }
}
