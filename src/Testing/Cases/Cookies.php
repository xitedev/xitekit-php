<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use Xite\Xitekit\Core\Json\CanonicalJson;

/**
 * The cookie rules of the spec's `docs/fixtures.md` over one answer's `Set-Cookie` lines as
 * sent (one cookie each, never joined), at the case time `$now` in Unix seconds.
 */
final class Cookies
{
    private function __construct() {}

    /**
     * The strict rule (D135): `setCookiesStrictProblems` of the spec's `scripts/lib.mjs`, vectors
     * `fixtures/cookies/strict`. Every cookie, cleared ones included, has `Secure`,
     * `SameSite=Lax` or `Strict`, `Path=/`, no `Domain` (every occurrence counts, names in any
     * case) and `HttpOnly` unless its name is exactly `XSRF-TOKEN`; at least one is a live
     * session cookie, which the remember-device cookie `$deviceCookie` never is (D138).
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function strictProblems(array $lines, int $now, ?string $deviceCookie = null): array
    {
        if ($lines === []) {
            return ['no Set-Cookie'];
        }
        $problems = [];
        $live = false;
        foreach ($lines as $index => $line) {
            $cookie = SetCookie::parse($line);
            $name = $cookie->name;
            $at = sprintf('cookie %d (%s)', $index, $name === '' ? 'unnamed' : $name);
            if ($name === '') {
                $problems[] = "{$at}: no name";
            }
            array_push($problems, ...$cookie->secureProblems($at));
            $httpOnly = $cookie->all('httponly') !== [];
            $csrf = $name === 'XSRF-TOKEN';
            if (! $httpOnly && ! $csrf) {
                $problems[] = "{$at}: no HttpOnly";
            }
            // Conservative: an occurrence that clears, or one that does not parse, clears.
            $cleared = array_any($cookie->maxAges(), static fn (?int $age): bool => $age === null || $age <= 0)
                || array_any($cookie->expiries(), static fn (?int $expires): bool => $expires === null || $expires <= $now);
            if ($httpOnly && ! $csrf && $name !== $deviceCookie && $cookie->value !== '' && ! $cleared) {
                $live = true;
            }
        }
        if (! $live) {
            $problems[] = 'no live session cookie (HttpOnly, not XSRF-TOKEN, a value, not cleared)';
        }

        return $problems;
    }

    /**
     * What a `sameAs` pair compares of each answer's `Set-Cookie` lines (D174): one entry per
     * line, its name, followed by `; cleared` when the line unambiguously clears its cookie, in
     * code-unit order, duplicates kept. `twinCookieNames` of the spec's `scripts/lib.mjs`,
     * vectors `fixtures/cookies/twin-names`.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function twinNames(array $lines, int $now): array
    {
        $names = array_map(static function (string $line) use ($now): string {
            $cookie = SetCookie::parse($line);
            $cleared = $cookie->clears($now)
                || array_any($cookie->looseExpiries(), static fn (int $expires): bool => $expires <= $now);

            return $cleared ? $cookie->name.'; cleared' : $cookie->name;
        }, $lines);
        usort($names, CanonicalJson::compareKeys(...));

        return $names;
    }

    /**
     * The remember-device rule (D138): `rememberDeviceProblems` of the spec's `scripts/lib.mjs`,
     * vectors `fixtures/cookies/remember-device`. When `$issued`: exactly one line sets
     * `$cookie` (others of that name only clear it), persistent for at most `$maxDays`
     * (`Expires` with 60 s of slack), a value of 22 or more cookie octets, `Secure`, `HttpOnly`,
     * `SameSite=Lax` or `Strict`, `Path=/`, no `Domain`. Otherwise every line of that name is an
     * unambiguous clear.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function rememberDeviceProblems(array $lines, int $now, string $cookie, int $maxDays, bool $issued): array
    {
        $set = [];
        foreach ($lines as $line) {
            $parsed = SetCookie::parse($line);
            if ($parsed->name === $cookie && ! $parsed->clears($now)) {
                $set[] = $parsed;
            }
        }
        if (! $issued) {
            return $set === [] ? [] : ["{$cookie} is set"];
        }
        if (count($set) !== 1) {
            return [sprintf('%d lines set %s, not one', count($set), $cookie)];
        }
        $c = $set[0];
        $problems = [];
        $ages = $c->maxAges();
        $expiries = $c->expiries();
        if (in_array(null, $ages, true) || in_array(null, $expiries, true)) {
            $problems[] = 'an unparseable Max-Age or Expires';
        }
        if (strlen($c->value) < 22 || preg_match('/^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]*$/D', $c->value) !== 1) {
            $problems[] = 'the value is not 22 or more cookie octets';
        }
        if ($ages === [] && $expiries === []) {
            $problems[] = 'no Max-Age or Expires (a session cookie)';
        }
        $limit = $maxDays * 86_400;
        if (array_any($ages, static fn (?int $age): bool => $age !== null && $age > $limit)) {
            $problems[] = "Max-Age above {$limit}";
        }
        $latest = $now + $limit + 60;
        if (array_any($expiries, static fn (?int $expires): bool => $expires === null || $expires > $latest)) {
            $problems[] = "Expires later than {$maxDays} days";
        }
        if ($c->all('httponly') === []) {
            $problems[] = 'no HttpOnly';
        }
        foreach ($c->secureProblems('the cookie') as $problem) {
            $problems[] = substr($problem, strlen('the cookie: '));
        }

        return $problems;
    }
}
