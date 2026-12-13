<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

/** D76 recovery codes: 8 to 16 per set, each strong, unique after normalization. */
final class RecoveryCodes
{
    public const int MIN = 8;

    public const int MAX = 16;

    private function __construct() {}

    /** The form a submitted code is compared in: white space and hyphens dropped, lower case. */
    public static function normalize(#[\SensitiveParameter] string $code): string
    {
        $bare = preg_replace('/[\s\x{FEFF}-]+/u', '', $code);

        // Invalid UTF-8 never normalizes to a comparable (empty) code.
        return $bare === null ? $code : mb_strtolower($bare, 'UTF-8');
    }

    /**
     * What is wrong with a new set, if anything (the codes are never quoted).
     *
     * @param  array<mixed>  $codes
     */
    public static function problem(#[\SensitiveParameter] array $codes): ?string
    {
        if (! array_is_list($codes) || ! array_all($codes, static fn (mixed $code): bool => is_string($code))) {
            return 'recovery codes are a list of strings (D76)';
        }
        if (count($codes) < self::MIN || count($codes) > self::MAX) {
            return sprintf('a set has %d recovery codes, not %d to %d (D76)', count($codes), self::MIN, self::MAX);
        }
        $seen = [];
        foreach ($codes as $code) {
            assert(is_string($code));
            if (strlen($code) < 10 || strlen($code) > 64 || preg_match('/^[A-Za-z0-9]{4,}(-[A-Za-z0-9]{4,})*$/D', $code) !== 1) {
                return 'a recovery code is not 10 to 64 characters in hyphen-separated groups of at least 4 letters or digits (D76)';
            }
            $bare = self::normalize($code);
            if (strlen($bare) < 10 || preg_match('/[a-z]/', $bare) !== 1 || preg_match('/[0-9]/', $bare) !== 1 || preg_match('/^(.)\1*$/D', $bare) === 1) {
                return 'a recovery code needs at least 10 letters or digits, both kinds, and not one repeated character (D76)';
            }
            if (isset($seen[$bare])) {
                return 'a recovery code repeats another after normalization (D76)';
            }
            $seen[$bare] = true;
        }

        return null;
    }
}
