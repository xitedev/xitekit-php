<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * D160: the checks of a created secret (an API key shown once), captured from `/secret/value`
 * of its create answer. The runner also scans every later answer of the actor for it, headers
 * included, whatever its length.
 *
 * A secret fails when it is not a string, is shorter than {@see MIN_LENGTH} (stricter than
 * D160, which states none), sits in a header of its own answer, comes without `/model/key`,
 * equals an earlier created secret or one holds the other, or holds a submitted value (also
 * with its white space removed) or the created key. Comparisons ignore ASCII case; a value is
 * looked for inside another only from four characters (D160 item 3 as amended), equality at
 * any length.
 */
final class CreatedSecrets
{
    /** The shortest created secret: shorter is guessable, and would match unrelated text in a scan. */
    public const int MIN_LENGTH = 16;

    private function __construct() {}

    /**
     * Why `$secret`, captured from `$answer`, fails D160 item 3.
     *
     * @param  list<string>  $earlier  the secrets created before it in the case
     * @param  list<string>  $submitted  every value the case's steps submit
     * @return list<string>
     */
    public static function problems(mixed $secret, Answer $answer, array $earlier, array $submitted): array
    {
        if (! is_string($secret)) {
            return ['is not a string'];
        }
        $problems = [];
        if (mb_strlen($secret) < self::MIN_LENGTH) {
            $problems[] = 'is shorter than '.self::MIN_LENGTH.' characters';
        }
        foreach ($answer->headers as [$name, $value]) {
            if (str_contains($value, $secret)) {
                $problems[] = "is in the header `{$name}` of its own answer";
            }
        }
        $body = json_decode($answer->body);
        [$found, $key] = json_last_error() === JSON_ERROR_NONE ? Pointer::get($body, '/model/key') : [false, null];
        if (! $found) {
            $problems[] = 'comes without /model/key';
        }

        return [...$problems, ...self::alike($secret, $found ? self::text($key) : null, $earlier, $submitted)];
    }

    /**
     * Whether `$secret` is alike an earlier secret, holds a submitted value or the key it was
     * created under.
     *
     * @param  list<string>  $earlier
     * @param  list<string>  $submitted
     * @return list<string>
     */
    public static function alike(string $secret, ?string $createdKey, array $earlier, array $submitted): array
    {
        $secret = strtolower($secret);
        $holds = static fn (string $outer, string $inner): bool => $outer === $inner || (mb_strlen($inner) >= 4 && str_contains($outer, $inner));
        $problems = [];
        foreach ($earlier as $other) {
            $other = strtolower($other);
            if ($holds($secret, $other) || $holds($other, $secret)) {
                $problems[] = $other === $secret ? 'equals an earlier created secret' : 'and an earlier created secret hold one another';

                break;
            }
        }
        foreach ($submitted as $value) {
            $value = strtolower($value);
            $joined = (string) preg_replace('/\s+/u', '', $value);
            if ($holds($secret, $value) || ($joined !== '' && $holds($secret, $joined))) {
                $problems[] = 'holds a submitted value';

                break;
            }
        }
        if ($createdKey !== null && $holds($secret, strtolower($createdKey))) {
            $problems[] = 'holds the created key';
        }

        return $problems;
    }

    /**
     * The values a step submits: the non-blank strings (trimmed) and the numbers of its `body`
     * and `multipart.fields`, at any depth.
     *
     * @return list<string>
     */
    public static function submitted(stdClass $step): array
    {
        $multipart = $step->multipart ?? null;

        return [...self::strings($step->body ?? null), ...self::strings($multipart instanceof stdClass ? ($multipart->fields ?? null) : null)];
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        if (is_string($value)) {
            // Unicode white space, as the reference runner trims.
            $trimmed = (string) preg_replace('/^\s+|\s+$/u', '', $value);

            return $trimmed === '' ? [] : [$trimmed];
        }
        if (is_int($value) || is_float($value)) {
            return [self::text($value)];
        }
        $out = [];
        foreach (is_array($value) ? $value : ($value instanceof stdClass ? get_object_vars($value) : []) as $item) {
            array_push($out, ...self::strings($item));
        }

        return $out;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            default => (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
        };
    }
}
