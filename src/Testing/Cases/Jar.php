<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use Xite\Xitekit\Core\Http\Unicode;

/** The browser's cookies, as `Set-Cookie` gave them (values sent back as received). */
final class Jar
{
    /** @var list<array{name: string, value: string, persistent: bool}> */
    private array $cookies = [];

    /**
     * Takes an answer's `Set-Cookie` lines. With `$keepCleared` (D161, an `idleSession` case) a
     * line that clears a cookie leaves it in the jar, so it is sent whatever its `Expires` or
     * `Max-Age` says until a new value replaces it: the server must end an idle session itself.
     *
     * @param  list<string>  $lines
     */
    public function take(array $lines, bool $keepCleared = false): void
    {
        foreach ($lines as $line) {
            $parts = array_map(Unicode::trim(...), explode(';', $line));
            $pair = array_shift($parts);
            if (! str_contains($pair, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $pair, 2);
            $persistent = false;
            $removed = false;
            foreach ($parts as $attribute) {
                [$key, $text] = str_contains($attribute, '=') ? explode('=', $attribute, 2) : [$attribute, ''];
                if (strcasecmp($key, 'max-age') === 0) {
                    $persistent = true;
                    $age = Unicode::trim($text);
                    // As Rust's `i64` parse: an integer out of range is no clear.
                    $removed = $removed || self::nonPositive($age);
                } elseif (strcasecmp($key, 'expires') === 0) {
                    $persistent = true;
                    $removed = $removed || str_contains($text, '1970');
                }
            }
            if ($removed && $keepCleared) {
                continue;
            }
            $this->cookies = array_values(array_filter(
                $this->cookies,
                static fn (array $cookie): bool => $cookie['name'] !== $name,
            ));
            if (! $removed) {
                $this->cookies[] = ['name' => $name, 'value' => $value, 'persistent' => $persistent];
            }
        }
    }

    /** Whether `$age` reads as an `i64` (Rust's parse) of 0 or less. */
    private static function nonPositive(string $age): bool
    {
        if (preg_match('/^([+-]?)0*([0-9]*)$/D', $age, $m) !== 1 || $age === '' || $age === '+' || $age === '-') {
            return false;
        }
        if ($m[2] === '') {
            return true;
        }
        $min = '9223372036854775808';

        return $m[1] === '-' && (strlen($m[2]) < strlen($min) || (strlen($m[2]) === strlen($min) && strcmp($m[2], $min) <= 0));
    }

    /**
     * Whether this jar holds a cookie of `$earlier` but `XSRF-TOKEN` under the same name with
     * another value: the session cookie a sign-in replaced (D135).
     */
    public function replaced(self $earlier): bool
    {
        foreach ($earlier->cookies as $old) {
            foreach ($this->cookies as $now) {
                if ($old['name'] !== 'XSRF-TOKEN' && $now['name'] === $old['name'] && $now['value'] !== $old['value']) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Sets one cookie, as a browser holding it would send it. */
    public function put(string $name, string $value, bool $persistent): void
    {
        $this->cookies = array_values(array_filter($this->cookies, static fn (array $cookie): bool => $cookie['name'] !== $name));
        $this->cookies[] = ['name' => $name, 'value' => $value, 'persistent' => $persistent];
    }

    public function isEmpty(): bool
    {
        return $this->cookies === [];
    }

    /** A browser restart (D126): only persistent cookies stay. */
    public function restart(): void
    {
        $this->cookies = array_values(array_filter(
            $this->cookies,
            static fn (array $cookie): bool => $cookie['persistent'],
        ));
    }

    /** The `Cookie` request header, null when the jar is empty. */
    public function header(): ?string
    {
        if ($this->cookies === []) {
            return null;
        }

        return implode('; ', array_map(
            static fn (array $cookie): string => $cookie['name'].'='.$cookie['value'],
            $this->cookies,
        ));
    }
}
