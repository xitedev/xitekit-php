<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

/** The Content-Security-Policy rules of the spec's `docs/fixtures.md`. */
final class Csp
{
    private const array UNSAFE_KEYWORDS = ["'unsafe-inline'", "'unsafe-eval'", "'unsafe-hashes'", "'wasm-unsafe-eval'"];

    private function __construct() {}

    /**
     * The strict rule (D133): comma-joined policies pass when one does; `cspStrictProblems` of
     * the spec's `scripts/lib.mjs`, vectors `fixtures/csp/strict`.
     *
     * @return list<string>
     */
    public static function strictProblems(string $value): array
    {
        $policies = array_values(array_filter(
            array_map(Unicode::trim(...), explode(',', $value)),
            static fn (string $policy): bool => $policy !== '',
        ));
        if ($policies === []) {
            return ['no policy'];
        }
        $results = array_map(self::policyProblems(...), $policies);
        foreach ($results as $problems) {
            if ($problems === []) {
                return [];
            }
        }

        return $results[0];
    }

    /** @return list<string> */
    private static function policyProblems(string $policy): array
    {
        /** @var array<string, list<string>> $directives */
        $directives = [];
        // Directive tokens split on ASCII whitespace, as browsers parse them; the first
        // occurrence of a directive wins.
        foreach (explode(';', $policy) as $part) {
            $tokens = preg_split('/[\t\n\f\r ]+/', $part, -1, PREG_SPLIT_NO_EMPTY);
            if ($tokens === false || $tokens === []) {
                continue;
            }
            $tokens = array_map(strtolower(...), $tokens);
            $name = array_shift($tokens);
            if (! array_key_exists($name, $directives)) {
                $directives[$name] = $tokens;
            }
        }
        $get = static fn (string $name): ?array => $directives[$name] ?? null;
        $problems = [];
        $only = static function (string $name, string ...$allowed) use ($get, &$problems): void {
            $sources = $get($name);
            if ($sources === null || count($sources) !== 1 || ! in_array($sources[0], $allowed, true)) {
                $problems[] = $name.' is '.implode(' or ', $allowed);
            }
        };
        $isScheme = static fn (string $token): bool => preg_match('/^[a-z][a-z0-9+.\-]*:$/D', $token) === 1;
        $unsafeScript = static fn (string $token): bool => str_contains($token, '*')
            || $isScheme($token)
            || in_array($token, self::UNSAFE_KEYWORDS, true);

        $default = $get('default-src');
        $defaultNone = $default !== null && count($default) === 1 && $default[0] === "'none'";
        if ($default === null) {
            $problems[] = 'default-src is present';
        } elseif (! in_array("'self'", $default, true) && ! $defaultNone) {
            $problems[] = "default-src holds 'self' (or is 'none')";
        } elseif (array_any($default, $unsafeScript)) {
            $problems[] = 'default-src has no wildcard, scheme source or unsafe keyword';
        }
        foreach (['script-src', 'script-src-elem', 'script-src-attr'] as $name) {
            $sources = $get($name);
            if ($sources !== null && array_any($sources, $unsafeScript)) {
                $problems[] = "{$name} has no wildcard, scheme source or unsafe keyword";
            }
        }
        if ($get('object-src') !== null) {
            $only('object-src', "'none'");
        } elseif (! $defaultNone) {
            $problems[] = "object-src is 'none'";
        }
        $only('base-uri', "'self'", "'none'");
        $form = $get('form-action');
        $formOk = $form !== null
            && in_array("'self'", $form, true)
            && ! array_any($form, static fn (string $token): bool => str_contains($token, '*') || $isScheme($token));
        if (! $formOk) {
            $problems[] = "form-action holds 'self' and no wildcard or scheme source";
        }
        $only('frame-ancestors', "'none'", "'self'");

        return $problems;
    }
}
