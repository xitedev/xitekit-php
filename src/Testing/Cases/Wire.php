<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use Xite\Xitekit\Core\Http\Unicode;

/**
 * D156 item 2, D159: an answer as a read twin compares it: the status, every header but `Date`
 * and `Set-Cookie` (names lower-case, lines in order) and the body bytes.
 */
final readonly class Wire
{
    /** @param list<array{string, string}> $headers */
    private function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {}

    public static function of(Answer $answer): self
    {
        $headers = [];
        foreach ($answer->headers as [$name, $value]) {
            $name = strtolower($name);
            if ($name !== 'date' && $name !== 'set-cookie') {
                $headers[] = [$name, $value];
            }
        }

        return new self($answer->status, $headers, $answer->body);
    }

    /**
     * What differs between this answer and its twin, or null when they are alike: the status,
     * the header names whose lines differ (names case-insensitive, lines per name in order, the
     * order across names not compared; request ids and CSP nonces as D159 items 2 and 3 allow),
     * or the body.
     */
    public function difference(self $twin): ?string
    {
        if ($this->status !== $twin->status) {
            return "status {$this->status}, its twin {$twin->status}";
        }
        $names = [];
        foreach ([...$this->headers, ...$twin->headers] as [$name]) {
            $names[strtolower($name)] = true;
        }
        $names = array_map(strval(...), array_keys($names));
        usort($names, strcmp(...));
        $differing = [];
        foreach ($names as $name) {
            $mine = $this->lines($name);
            $theirs = $twin->lines($name);
            $alike = match ($name) {
                'x-request-id', 'x-trace-id' => self::requestIdsPass($mine, $theirs),
                'content-security-policy', 'content-security-policy-report-only' => count($mine) === count($theirs)
                    && array_all(array_keys($mine), static fn (int $i): bool => self::cspLinesAlike($mine[$i], $theirs[$i])),
                default => $mine === $theirs,
            };
            if (! $alike) {
                $differing[] = $name;
            }
        }
        if ($differing !== []) {
            return 'header '.implode(', ', $differing);
        }

        return $this->body !== $twin->body ? 'the body' : null;
    }

    /**
     * D159 item 2: a request id is fresh per answer, so a value that two compared answers of a
     * case share fails, wherever they stand in their groups.
     *
     * @param  iterable<array{string, self}>  $answers  each step id with its wire
     * @return list<string>
     */
    public static function repeatedRequestIds(iterable $answers): array
    {
        $seen = [];
        $problems = [];
        foreach ($answers as [$step, $wire]) {
            foreach ($wire->headers as [$name, $value]) {
                $name = strtolower($name);
                if ($name !== 'x-request-id' && $name !== 'x-trace-id') {
                    continue;
                }
                $key = $name."\0".self::trimmed($value);
                $first = $seen[$key] ?? null;
                if ($first === null) {
                    $seen[$key] = $step;
                } elseif ($first !== $step) {
                    $problems[] = "{$step}: {$name} repeats the value of {$first}: a request id is fresh";
                }
            }
        }

        return $problems;
    }

    /**
     * D163 item 3: the distinct `'nonce-…'` values of CSP lines (the prefix in any ASCII case),
     * sorted.
     *
     * @param  iterable<string>  $lines
     * @return list<string>
     */
    public static function noncesIn(iterable $lines): array
    {
        $nonces = [];
        foreach ($lines as $line) {
            foreach (preg_split('/[; ,]/', $line) ?: [] as $source) {
                $source = Unicode::trim($source);
                if (strlen($source) >= 2 && $source[0] === "'" && str_ends_with($source, "'")) {
                    $inner = substr($source, 1, -1);
                    if (strlen($inner) > 6 && strcasecmp(substr($inner, 0, 6), 'nonce-') === 0) {
                        $nonces[substr($inner, 6)] = true;
                    }
                }
            }
        }
        $nonces = array_map(strval(...), array_keys($nonces));
        sort($nonces, SORT_STRING);

        return $nonces;
    }

    /**
     * D159 item 3: the prefix (`'nonce-` as written) and the `=` padding count of a whole
     * `'nonce-…'` source expression, or null for anything else.
     *
     * @return array{string, int}|null
     */
    public static function nonceSource(string $source): ?array
    {
        if (strlen($source) < 2 || $source[0] !== "'" || ! str_ends_with($source, "'")) {
            return null;
        }
        $inner = substr($source, 1, -1);
        if (strlen($inner) < 6 || strcasecmp(substr($inner, 0, 6), 'nonce-') !== 0) {
            return null;
        }
        $value = substr($inner, 6);
        $base = rtrim($value, '=');
        $padding = strlen($value) - strlen($base);
        $ok = $padding <= 2
            && strlen($base) >= 16 && strlen($base) <= 256
            && preg_match('/^[A-Za-z0-9+\/_\-]*$/D', $base) === 1;

        return $ok ? [substr($source, 0, 7), $padding] : null;
    }

    /** @return list<string> the trimmed lines of `$name` */
    private function lines(string $name): array
    {
        $lines = [];
        foreach ($this->headers as [$header, $value]) {
            if (strcasecmp($header, $name) === 0) {
                $lines[] = self::trimmed($value);
            }
        }

        return $lines;
    }

    /** A header value without optional whitespace (SP, HTAB) at either end. */
    private static function trimmed(string $value): string
    {
        return trim($value, " \t");
    }

    /**
     * D159 item 2: none in either, or one each, 1 to 128 characters of `[A-Za-z0-9._:-]`,
     * different values of the same length and skeleton (every alphanumeric read as `x`).
     *
     * @param  list<string>  $mine
     * @param  list<string>  $twin
     */
    private static function requestIdsPass(array $mine, array $twin): bool
    {
        if ($mine === [] && $twin === []) {
            return true;
        }
        if (count($mine) !== 1 || count($twin) !== 1) {
            return false;
        }
        $valid = static fn (string $id): bool => preg_match('/^[A-Za-z0-9._:\-]{1,128}$/D', $id) === 1;
        $skeleton = static fn (string $id): string => (string) preg_replace('/[A-Za-z0-9]/', 'x', $id);

        return $valid($mine[0]) && $valid($twin[0]) && $mine[0] !== $twin[0] && $skeleton($mine[0]) === $skeleton($twin[0]);
    }

    private static function separator(string $byte): bool
    {
        return str_contains(" \t\n\x0C\r;,", $byte);
    }

    /** @return list<string> a CSP line cut into tokens and the separator runs between them */
    private static function cspTokens(string $line): array
    {
        $tokens = [];
        $start = 0;
        $length = strlen($line);
        while ($start < $length) {
            $kind = self::separator($line[$start]);
            $end = $start + 1;
            while ($end < $length && self::separator($line[$end]) === $kind) {
                $end++;
            }
            $tokens[] = substr($line, $start, $end - $start);
            $start = $end;
        }

        return $tokens;
    }

    private static function takesSources(string $name): bool
    {
        $name = strtolower($name);

        return str_ends_with($name, '-src') || str_ends_with($name, '-src-elem') || str_ends_with($name, '-src-attr');
    }

    /**
     * D159 item 3: two CSP lines are alike when they differ only in whole nonce sources of a
     * source-list directive, at the same position, with the same prefix, padding and length.
     */
    private static function cspLinesAlike(string $mine, string $twin): bool
    {
        $mine = self::cspTokens($mine);
        $twin = self::cspTokens($twin);
        if (count($mine) !== count($twin)) {
            return false;
        }
        $directive = null;
        foreach ($mine as $i => $token) {
            $theirs = $twin[$i];
            if (self::separator($token[0])) {
                if (strpbrk($token, ';,') !== false) {
                    $directive = null;
                }
                if ($token !== $theirs) {
                    return false;
                }

                continue;
            }
            if ($directive === null) {
                $directive = $token;
                if ($token !== $theirs) {
                    return false;
                }

                continue;
            }
            $alike = $token === $theirs
                || (self::takesSources($directive)
                    && strlen($token) === strlen($theirs)
                    && self::nonceSource($token) !== null
                    && self::nonceSource($token) === self::nonceSource($theirs));
            if (! $alike) {
                return false;
            }
        }

        return true;
    }
}
