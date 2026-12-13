<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use JsonException;
use stdClass;
use Xite\Xitekit\Core\Http\Csp;

/** How one answer differs from its step's expected entry (`docs/fixtures.md`). */
final class Steps
{
    /** The expected keys this runner checks; a step with any other breaks the case. */
    private const array KNOWN = ['id', 'status', 'location', 'headers', 'schema', 'body', 'bodyFile', 'ignore', 'has',
        'headersLike', 'csp', 'document', 'bodyValues', 'statusIn'];

    /** Expected keys the reference runner knows that this one does not check yet. */
    private const array LATER = ['capture', 'file', 'pageTitle', 'setCookies', 'rememberDevice', 'temporaryLocation'];

    private function __construct() {}

    /** @return list<string> */
    public static function problems(ResourceBackend $backend, ResourceCase $case, stdClass $step, stdClass $expected, Answer $answer): array
    {
        $id = is_string($expected->id ?? null) ? $expected->id : '?';
        foreach (array_keys(get_object_vars($expected)) as $key) {
            if (in_array($key, self::LATER, true)) {
                throw new MalformedCase("{$id}: this runner does not check `{$key}` yet");
            }
            if (! in_array($key, self::KNOWN, true)) {
                throw new MalformedCase("{$id}: the runner does not support `{$key}`");
            }
        }
        if (property_exists($expected, 'body') && property_exists($expected, 'bodyFile')) {
            throw new MalformedCase("{$id}: `body` and `bodyFile` go apart");
        }
        $expectedBody = property_exists($expected, 'body') ? $expected->body : null;
        $hasBody = property_exists($expected, 'body');
        if (is_string($expected->bodyFile ?? null)) {
            $expectedBody = $case->file($expected->bodyFile);
            $hasBody = true;
        }
        $schema = is_string($expected->schema ?? null) ? $expected->schema : null;
        if (property_exists($expected, 'bodyValues')) {
            $alone = ($expected->status ?? null) === 200 && $schema !== null
                && array_all(['body', 'bodyFile', 'file', 'document'], static fn (string $key): bool => ! property_exists($expected, $key));
            if (! $alone) {
                throw new MalformedCase("{$id}: `bodyValues` goes on a schema-only `200` step");
            }
        }
        $problems = [];
        $status = $answer->status;
        if (property_exists($expected, 'statusIn')) {
            return self::statusIn($backend, $id, $step, $expected, $answer);
        }
        $want = is_int($expected->status ?? null) ? $expected->status : 0;
        $redirectGet = $want === 302 && ($step->method ?? 'GET') === 'GET' && $status === 303;
        if ($status !== $want && ! $redirectGet) {
            return ["{$id}: status {$status}, expected {$want}: ".mb_substr($answer->body, 0, 300)];
        }
        if (is_string($expected->location ?? null)) {
            $found = $answer->header('Location')[0] ?? null;
            $path = $found === null ? null : self::sameOriginPath($backend->origin(), $found);
            if ($path !== $expected->location) {
                $problems[] = sprintf('%s: location %s, expected %s', $id, JsonValue::show($found), $expected->location);
            }
        }
        $problems = [...$problems, ...self::headerProblems($id, $expected, $answer)];
        if (($expected->document ?? null) === true) {
            if (($step->method ?? 'GET') !== 'GET') {
                throw new MalformedCase("{$id}: `document` goes on GET steps");
            }
            foreach (['body', 'bodyFile', 'schema', 'has', 'capture', 'file'] as $other) {
                if (property_exists($expected, $other)) {
                    throw new MalformedCase("{$id}: `document` goes with no `{$other}`");
                }
            }
            $type = $answer->header('Content-Type')[0] ?? '';
            if (strcasecmp(trim(explode(';', $type, 2)[0]), 'text/html') !== 0) {
                $problems[] = "{$id}: not an HTML document ({$type})";
            }

            return $problems;
        }
        $has = is_array($expected->has ?? null) ? array_values(array_filter($expected->has, is_string(...))) : null;
        if ($schema === null && ! $hasBody && $has === null) {
            $bare = self::bareBodyProblem($id, $status, $answer->body);

            return $bare === null ? $problems : [...$problems, $bare];
        }
        try {
            $actual = json_decode($answer->body, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [...$problems, "{$id}: the answer is not JSON"];
        }
        foreach (isset($expected->bodyValues) && $expected->bodyValues instanceof stdClass ? get_object_vars($expected->bodyValues) : [] as $pointer => $value) {
            [$found, $at] = Pointer::get($actual, (string) $pointer);
            if (! $found || ! JsonValue::equal($at, $value)) {
                $problems[] = sprintf('%s: %s is %s, expected %s', $id, $pointer, $found ? JsonValue::show($at) : 'missing', JsonValue::show($value));
            }
        }
        if (Bodies::comparesPayload($step, $schema)) {
            if (! $actual instanceof stdClass || ($actual->component ?? null) !== 'Xitekit') {
                return [...$problems, "{$id}: not a xitekit page"];
            }
            $invalid = $backend->validate('page.schema.json', $actual);
            if ($invalid !== null) {
                $problems[] = "{$id}: not valid against page.schema.json: {$invalid}";
            }
            $actual = Bodies::pagePayload($step, $schema, $actual);
        }
        if ($schema !== null) {
            if ($schema === 'page.schema.json' && (! $actual instanceof stdClass || ($actual->component ?? null) !== 'Xitekit')) {
                $problems[] = "{$id}: not a xitekit page";
            }
            $invalid = $backend->validate($schema, $actual);
            if ($invalid !== null) {
                $problems[] = "{$id}: not valid against {$schema}: {$invalid}";
            }
        }
        foreach ($has ?? [] as $pointer) {
            if (! Pointer::get($actual, $pointer)[0]) {
                $problems[] = "{$id}: {$pointer} is missing";
            }
        }
        if ($hasBody) {
            $ignore = is_array($expected->ignore ?? null) ? array_values(array_filter($expected->ignore, is_string(...))) : [];
            foreach (Bodies::problems($schema, $expectedBody, $actual, $ignore, Bodies::strictMessage($step)) as $problem) {
                $problems[] = "{$id}: {$problem}";
            }
        }

        return $problems;
    }

    /**
     * `statusIn` (D133, D163, D199): an `OPTIONS` step, a credentialed `POST` from a foreign
     * `Origin` (exactly `[200, 403]`) or a plain Inertia visit (exactly `[200, 302, 303]`),
     * checked on status and headers only. Served ranges come with the media task.
     *
     * @return list<string>
     */
    private static function statusIn(ResourceBackend $backend, string $id, stdClass $step, stdClass $expected, Answer $answer): array
    {
        if (isset($expected->file)) {
            throw new MalformedCase("{$id}: this runner does not check served ranges yet");
        }
        $method = $step->method ?? 'GET';
        $headers = $step->headers ?? null;
        $headers = $headers instanceof stdClass ? get_object_vars($headers) : [];
        $foreignPost = $method === 'POST' && array_any(array_keys($headers), static fn (string|int $name): bool => strcasecmp((string) $name, 'Origin') === 0
            && is_string($headers[$name]) && $headers[$name] !== $backend->origin());
        $url = is_string($step->url ?? null) ? $step->url : '';
        $plainVisit = $method === 'GET' && $headers === ['X-Inertia' => 'true']
            && strpbrk($url, '?#') === false && ! str_starts_with($url, '/_xk/');
        if ($method !== 'OPTIONS' && ! $foreignPost && ! $plainVisit) {
            throw new MalformedCase("{$id}: `statusIn` goes on OPTIONS steps, foreign-origin POSTs, plain Inertia visits and served ranges");
        }
        foreach (['status', 'body', 'bodyFile', 'schema', 'has', 'capture', 'location', 'document', 'bodyValues', 'pageTitle'] as $other) {
            if (property_exists($expected, $other)) {
                throw new MalformedCase("{$id}: `statusIn` goes with no `{$other}`");
            }
        }
        $allowed = is_array($expected->statusIn) ? $expected->statusIn : [];
        $listed = array_values(array_filter($allowed, is_int(...)));
        sort($listed);
        if (count($listed) < 2 || count($listed) !== count($allowed)
            || ! array_all($listed, static fn (int $want): bool => in_array($want, [200, 204, 302, 303, 400, 403, 404, 405], true))) {
            throw new MalformedCase("{$id}: `statusIn` lists two or more of 200, 204, 302, 303, 400, 403, 404, 405");
        }
        if ($foreignPost && $listed !== [200, 403]) {
            throw new MalformedCase("{$id}: `statusIn` on a foreign-origin POST is exactly [200, 403]");
        }
        if ($plainVisit && $listed !== [200, 302, 303]) {
            throw new MalformedCase("{$id}: `statusIn` on a plain Inertia visit is exactly [200, 302, 303]");
        }
        $problems = [];
        if (! in_array($answer->status, $listed, true)) {
            $problems[] = sprintf('%s: status %d, expected one of %s', $id, $answer->status, json_encode($listed));
        }
        if ($plainVisit && in_array($answer->status, [302, 303], true)) {
            $bare = self::bareBodyProblem($id, $answer->status, $answer->body);
            if ($bare !== null) {
                $problems[] = $bare;
            }
        }

        return [...$problems, ...self::headerProblems($id, $expected, $answer)];
    }

    /**
     * The expected `headers` (exact, repeated lines joined with `, `; `null` for absent),
     * `headersLike` (D133: a case-insensitive pattern over the whole ASCII value, a missing
     * header fails) and `csp: "strict"`.
     *
     * @return list<string>
     */
    public static function headerProblems(string $id, stdClass $expected, Answer $answer): array
    {
        $joined = static function (string $name) use ($answer): ?string {
            $values = $answer->header($name);

            return $values === [] ? null : implode(', ', $values);
        };
        $problems = [];
        foreach (($expected->headers ?? null) instanceof stdClass ? get_object_vars($expected->headers) : [] as $name => $value) {
            $found = $joined((string) $name);
            if ($found !== $value) {
                $problems[] = sprintf('%s: header %s %s, expected %s', $id, $name, JsonValue::show($found), JsonValue::show($value));
            }
        }
        foreach (($expected->headersLike ?? null) instanceof stdClass ? get_object_vars($expected->headersLike) : [] as $name => $pattern) {
            if (! is_string($pattern)) {
                throw new MalformedCase("{$id}: headersLike {$name} is not a pattern");
            }
            $regex = '~^(?:'.str_replace('~', '\~', $pattern).')$~iD';
            if (@preg_match($regex, '') === false) {
                throw new MalformedCase("{$id}: headersLike {$name} is not a valid pattern");
            }
            $found = $joined((string) $name);
            // ASCII only: a look-alike such as `no-ſtore` would match case-insensitively.
            if ($found === null || preg_match('/[^\x00-\x7F]/', $found) === 1 || preg_match($regex, $found) !== 1) {
                $problems[] = sprintf('%s: header %s %s, expected to match %s', $id, $name, JsonValue::show($found), $pattern);
            }
        }
        if (property_exists($expected, 'csp')) {
            if ($expected->csp !== 'strict') {
                throw new MalformedCase("{$id}: the runner knows `csp: \"strict\"` only");
            }
            foreach (Csp::strictProblems($joined('Content-Security-Policy') ?? '') as $problem) {
                $problems[] = "{$id}: the CSP is not strict: {$problem}";
            }
        }

        return $problems;
    }

    /**
     * The body rules of a step without a body (`docs/fixtures.md`): a redirect or `204` has
     * none; a `400`, `401`, `403`, `404`, `405`, `413`, `415` or `419` has none or exactly
     * `{message}`; a `429` exactly `{message}`.
     */
    public static function bareBodyProblem(string $id, int $status, string $text): ?string
    {
        $messageOnly = static function () use ($text): bool {
            $body = json_decode($text);

            return $body instanceof stdClass && count(get_object_vars($body)) === 1 && is_string($body->message ?? null);
        };
        $fine = match (true) {
            in_array($status, [204, 301, 302, 303, 307, 308], true) => $text === '',
            in_array($status, [400, 401, 403, 404, 405, 413, 415, 419], true) => $text === '' || $messageOnly(),
            $status === 429 => $messageOnly(),
            default => true,
        };

        return $fine ? null : "{$id}: a {$status} answers {$text}";
    }

    /** The path of a same-origin `Location`, else the `Location` as sent. */
    public static function sameOriginPath(string $origin, string $location): string
    {
        if (str_starts_with($location, $origin)) {
            $path = substr($location, strlen($origin));
            if (str_starts_with($path, '/')) {
                return $path;
            }
        }

        return $location;
    }
}
