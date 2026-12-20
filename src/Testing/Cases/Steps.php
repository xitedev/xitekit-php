<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use Illuminate\Support\Carbon;
use JsonException;
use stdClass;
use Xite\Xitekit\Core\Http\Csp;

/** How one answer differs from its step's expected entry (`docs/fixtures.md`). */
final class Steps
{
    /** The expected keys this runner checks; a step with any other breaks the case. */
    private const array KNOWN = ['id', 'status', 'location', 'headers', 'schema', 'body', 'bodyFile', 'ignore', 'has',
        'headersLike', 'csp', 'document', 'bodyValues', 'statusIn', 'capture', 'file', 'temporaryLocation', 'setCookies', 'pageTitle', 'rememberDevice', 'export', 'reissue'];

    private function __construct() {}

    /** @return list<string> */
    public static function problems(ResourceBackend $backend, ResourceCase $case, stdClass $step, stdClass $expected, Answer $answer): array
    {
        $id = is_string($expected->id ?? null) ? $expected->id : '?';
        foreach (array_keys(get_object_vars($expected)) as $key) {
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
        if (property_exists($expected, 'pageTitle')) {
            $alone = ($expected->status ?? null) === 200 && $schema === 'page.schema.json' && is_string($expected->pageTitle)
                && array_all(['body', 'bodyFile', 'file', 'document'], static fn (string $key): bool => ! property_exists($expected, $key));
            if (! $alone) {
                throw new MalformedCase("{$id}: `pageTitle` goes on a schema-only `200` page step");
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
        // D135: every `Set-Cookie` line of the answer, at the step's case time.
        if (property_exists($expected, 'setCookies')) {
            if ($expected->setCookies !== 'strict') {
                throw new MalformedCase("{$id}: the runner knows `setCookies: \"strict\"` only");
            }
            // D138: the remember-device cookie never counts as the live session cookie.
            [, $device] = Pointer::get($case->input, '/auth/rememberDevice/cookie');
            foreach (Cookies::strictProblems($answer->header('Set-Cookie'), Carbon::now()->getTimestamp(), is_string($device) ? $device : null) as $problem) {
                $problems[] = "{$id}: setCookies: {$problem}";
            }
        }
        // D138: the remember-device cookie of a challenge submit, issued or not.
        if (property_exists($expected, 'rememberDevice')) {
            [, $remember] = Pointer::get($case->input, '/auth/rememberDevice');
            if (! $remember instanceof stdClass || ! is_string($remember->cookie ?? null) || ! is_int($remember->maxDays ?? null)) {
                throw new MalformedCase("{$id}: `rememberDevice` needs auth.rememberDevice");
            }
            if (! in_array($expected->rememberDevice, ['issued', 'none'], true)) {
                throw new MalformedCase("{$id}: rememberDevice is issued or none");
            }
            foreach (Cookies::rememberDeviceProblems($answer->header('Set-Cookie'), Carbon::now()->getTimestamp(), $remember->cookie, $remember->maxDays, $expected->rememberDevice === 'issued') as $problem) {
                $problems[] = "{$id}: remember-device cookie: {$problem}";
            }
        }
        if (is_string($expected->location ?? null)) {
            $found = $answer->header('Location')[0] ?? null;
            $path = $found === null ? null : self::sameOriginPath($backend->origin(), $found);
            if ($path !== $expected->location) {
                $problems[] = sprintf('%s: location %s, expected %s', $id, JsonValue::show($found), $expected->location);
            }
        }
        // D143: a signed media redirect goes to a short-lived storage URL, not followed.
        if (property_exists($expected, 'temporaryLocation')) {
            if ($want !== 302 || ! in_array($step->method ?? 'GET', ['GET', 'HEAD'], true) || property_exists($expected, 'location')) {
                throw new MalformedCase("{$id}: `temporaryLocation` goes on a GET or HEAD step expecting 302, without `location`");
            }
            if ($status !== 302) {
                $problems[] = "{$id}: status {$status}, expected 302";
            }
            $url = is_string($step->url ?? null) ? $step->url : '';
            $problems = [...$problems, ...TemporaryLocation::problems($id, $expected->temporaryLocation, $answer->header('Location')[0] ?? null, $url, Carbon::now()->getTimestamp())];
            // D143 item 3: the `302` has no body.
            if ($answer->body !== '') {
                $problems[] = "{$id}: the 302 to the storage has a body";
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
        // D245: the export file, read as a spreadsheet would, row by row.
        if (property_exists($expected, 'export')) {
            return [...$problems, ...ExportFiles::problems($case, $id, $expected, $answer)];
        }
        // `file {kind}` (D130): the body is that synthetic file, byte for byte.
        if (property_exists($expected, 'file')) {
            foreach (['body', 'bodyFile', 'schema', 'has', 'capture'] as $other) {
                if (property_exists($expected, $other)) {
                    throw new MalformedCase("{$id}: `file` goes with no `{$other}`");
                }
            }
            if ($expected->file instanceof stdClass && isset($expected->file->range)) {
                throw new MalformedCase("{$id}: `file.range` goes only with `statusIn`");
            }

            return [...$problems, ...Files::wholeProblems($id, Files::kind($id, $expected->file), $answer)];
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
        if (is_string($expected->pageTitle ?? null)) {
            array_push($problems, ...AuthPages::titleProblems($id, $actual, $expected->pageTitle));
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
     * checked on status and headers only, or a served `Range` of a media file (D214, D216,
     * D218, D220), whose body is checked too.
     *
     * @return list<string>
     */
    private static function statusIn(ResourceBackend $backend, string $id, stdClass $step, stdClass $expected, Answer $answer): array
    {
        $method = $step->method ?? 'GET';
        $headers = $step->headers ?? null;
        $headers = $headers instanceof stdClass ? get_object_vars($headers) : [];
        $stepHeader = static function (string $wanted) use ($headers): mixed {
            $name = array_find(array_keys($headers), static fn (string|int $name): bool => strcasecmp((string) $name, $wanted) === 0);

            return $name === null ? null : $headers[$name];
        };
        // D214: `[200, 206]` with `file.range` on a served `Range` of a media file; D216, D218:
        // `[200, 416]` when the range starts past the end of the file or is reversed.
        $range = null;
        $kind = null;
        $size = 0;
        if (property_exists($expected, 'file')) {
            $kind = Files::kind($id, $expected->file);
            $size = strlen(Multipart::file($kind));
            $range = $expected->file instanceof stdClass ? ($expected->file->range ?? null) : null;
            if (! $range instanceof stdClass || ! is_int($range->start ?? null) || ! is_int($range->end ?? null) || $range->start < 0 || $range->end < 0) {
                throw new MalformedCase("{$id}: `file.range` has integer `start` and `end`");
            }
        }
        $bounds = $range === null ? null : [$range->start, $range->end];
        $pastEnd = $bounds !== null && ($bounds[0] > $bounds[1] || $bounds[0] >= $size);
        $rangeHeader = $stepHeader('Range');
        $ranged = $bounds !== null && $method === 'GET' && is_string($rangeHeader);
        if ($bounds !== null && (! $ranged || $stepHeader('If-Range') !== null || Files::askedRange((string) $rangeHeader, $size) !== $bounds)) {
            throw new MalformedCase("{$id}: `file.range` goes on a GET step whose Range header asks for that range");
        }
        $foreignPost = $method === 'POST' && array_any(array_keys($headers), static fn (string|int $name): bool => strcasecmp((string) $name, 'Origin') === 0
            && is_string($headers[$name]) && $headers[$name] !== $backend->origin());
        $url = is_string($step->url ?? null) ? $step->url : '';
        $plainVisit = $method === 'GET' && $headers === ['X-Inertia' => 'true']
            && strpbrk($url, '?#') === false && ! str_starts_with($url, '/_xk/');
        if ($method !== 'OPTIONS' && ! $foreignPost && ! $plainVisit && ! $ranged) {
            throw new MalformedCase("{$id}: `statusIn` goes on OPTIONS steps, foreign-origin POSTs, plain Inertia visits and served ranges");
        }
        foreach (['status', 'body', 'bodyFile', 'schema', 'has', 'capture', 'location', 'file', 'document', 'bodyValues', 'pageTitle', 'setCookies'] as $other) {
            if ($ranged && $other === 'file') {
                continue;
            }
            if (property_exists($expected, $other)) {
                throw new MalformedCase("{$id}: `statusIn` goes with no `{$other}`");
            }
        }
        $allowed = is_array($expected->statusIn) ? $expected->statusIn : [];
        $listed = array_values(array_filter($allowed, is_int(...)));
        sort($listed);
        if (count($listed) < 2 || count($listed) !== count($allowed)
            || ! array_all($listed, static fn (int $want): bool => in_array($want, [200, 204, 206, 302, 303, 400, 403, 404, 405, 416], true))) {
            throw new MalformedCase("{$id}: `statusIn` lists two or more of 200, 204, 206, 302, 303, 400, 403, 404, 405, 416");
        }
        if ($ranged && $pastEnd && $listed !== [200, 416]) {
            throw new MalformedCase("{$id}: `statusIn` on a served range past the end or reversed is exactly [200, 416]");
        }
        if ($ranged && ! $pastEnd && $listed !== [200, 206]) {
            throw new MalformedCase("{$id}: `statusIn` on a served range is exactly [200, 206]");
        }
        if (! $ranged && (in_array(206, $listed, true) || in_array(416, $listed, true))) {
            throw new MalformedCase("{$id}: `statusIn` lists 206 or 416 only on a served range");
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
        if ($kind !== null) {
            // D216: of the step's headers only a pinned-absent `Access-Control-Allow-Origin`
            // applies to a 416.
            if ($pastEnd && $answer->status === 416) {
                return [...$problems, ...Files::unsatisfiableProblems($id, $expected, $size, $answer)];
            }
            if ($answer->status === 200 || ($answer->status === 206 && ! $pastEnd)) {
                $problems = [...$problems, ...Files::rangeProblems($id, $kind, $bounds, $answer)];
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
