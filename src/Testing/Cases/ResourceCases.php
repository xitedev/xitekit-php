<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use stdClass;

/**
 * Replays resource cases (every subject but `auth`) against a running Laravel application:
 * once per actor, each in a fresh application state, every step through the HTTP kernel with
 * the actor's cookies, every answer checked against `expected.<actor>.protocol.json` and the
 * case's `leaks`.
 *
 * This runner covers the step and expected keys of the adapter base (PHP-5): `at`, `restart`,
 * `anonymous`, `csrf`, `jarFrom` after a sign-out, `headers`, `body`; `status`, `statusIn`,
 * `location`, `headers`, `headersLike`, `csp`, `document`, `bodyValues`, `schema`, `body`,
 * `bodyFile`, `ignore`, `has`; in a dashboard case the `404`s of one path answer the same bytes.
 * A case using another key breaks with {@see MalformedCase}
 * until the task that needs it ports it from the reference runner.
 */
final class ResourceCases
{
    /** The step keys this runner sends; a step with any other breaks the case. */
    private const array STEP_KEYS = ['id', 'method', 'url', 'headers', 'body', 'at', 'restart', 'anonymous', 'csrf', 'jarFrom'];

    /**
     * Subjects whose own checks (same-bytes refusals, bare refusals) are not ported yet: their
     * cases break instead of passing without them.
     */
    private const array LATER_SUBJECTS = ['detail', 'media', 'notifications'];

    /** Subjects whose `404`s of URLs that differ only in their last segment answer the same bytes. */
    private const array SAME_404_SUBJECTS = ['dashboard'];

    private function __construct() {}

    /**
     * Replays the case in `$dir` against `$backend` and returns every problem, each led by its
     * actor; throws {@see MalformedCase} when the case files are broken.
     *
     * @return list<string>
     */
    public static function problems(ResourceBackend $backend, string $dir): array
    {
        CaseFiles::assertValid($backend, $dir);
        $case = ResourceCase::load($dir);
        if (in_array($case->case->subject ?? null, self::LATER_SUBJECTS, true)) {
            throw new MalformedCase("{$case->id}: this runner does not check `{$case->case->subject}` cases yet");
        }
        $problems = [];
        $before = Carbon::getTestNow();
        try {
            foreach ($case->running() as $actor) {
                $expected = $case->expected($actor->nameInCase);
                $effects = self::effectsOf($case, $actor);
                $backend->start($case);
                $seeded = [];
                foreach ($effects['db'] as $table => [, $columns]) {
                    $seeded[$table] = $backend->tableRows($table, $columns);
                }
                self::travel($case->clock());
                $jar = new Jar;
                if (($case->case->session ?? null) !== 'guest') {
                    foreach ($backend->signIn($case, $actor) as $answer) {
                        $jar->take($answer->header('Set-Cookie'));
                    }
                    self::travel($case->clock());
                }
                $found = self::replay($backend, $case, $actor, $expected, $jar);
                foreach ([...$found, ...self::effectsProblems($backend, $case, $effects, $seeded)] as $problem) {
                    $problems[] = "{$actor->nameInCase}: {$problem}";
                }
            }
        } finally {
            Carbon::setTestNow($before);
            CarbonImmutable::setTestNow($before);
        }

        return $problems;
    }

    /**
     * `effects` of the actor's expected file (D104, D139): the `db` tables with their listed rows
     * and columns, and the `audit` list; null `audit` when the case lists none.
     *
     * @return array{db: array<string, array{list<stdClass>, list<string>}>, audit: ?list<mixed>, other: list<string>}
     */
    private static function effectsOf(ResourceCase $case, CaseActor $actor): array
    {
        $effects = $case->effects($actor->nameInCase);
        $out = ['db' => [], 'audit' => null, 'other' => []];
        if ($effects === null) {
            return $out;
        }
        if (! $effects instanceof stdClass || get_object_vars($effects) === []) {
            throw new MalformedCase("{$case->id}: effects is not an object of effects");
        }
        foreach (get_object_vars($effects) as $kind => $value) {
            $kind = (string) $kind;
            match ($kind) {
                'db' => $out['db'] = self::dbEffects($case, $value),
                'audit' => $out['audit'] = is_array($value) ? array_values($value) : throw new MalformedCase("{$case->id}: effects.audit is not a list"),
                'sms', 'mail' => $out['other'][] = $kind,
                default => throw new MalformedCase("{$case->id}: effects holds a key the case DSL does not define: {$kind}"),
            };
        }

        return $out;
    }

    /** @return array<string, array{list<stdClass>, list<string>}> */
    private static function dbEffects(ResourceCase $case, mixed $db): array
    {
        if (! $db instanceof stdClass) {
            throw new MalformedCase("{$case->id}: effects.db is not an object");
        }
        $tables = [];
        foreach (get_object_vars($db) as $table => $rows) {
            $table = (string) $table;
            if (! is_array($rows)) {
                throw new MalformedCase("{$case->id}: effects.db.{$table} is not a list");
            }
            $want = [];
            $columns = [];
            foreach ($rows as $row) {
                if (! $row instanceof stdClass || ! property_exists($row, 'id')) {
                    throw new MalformedCase("{$case->id}: effects.db.{$table}: a row without id");
                }
                $want[] = $row;
                foreach (array_keys(get_object_vars($row)) as $column) {
                    if (! in_array((string) $column, $columns, true)) {
                        $columns[] = (string) $column;
                    }
                }
            }
            $tables[$table] = [$want, $columns];
        }

        return $tables;
    }

    /**
     * How the application after the replay differs from the listed effects: each `db` table
     * holds the listed rows on the listed columns and its other rows as seeded; the audit log
     * is exactly `audit`, in order.
     *
     * @param  array{db: array<string, array{list<stdClass>, list<string>}>, audit: ?list<mixed>, other: list<string>}  $effects
     * @param  array<string, list<stdClass>>  $seeded
     * @return list<string>
     */
    private static function effectsProblems(ResourceBackend $backend, ResourceCase $case, array $effects, array $seeded): array
    {
        $problems = [];
        foreach ($effects['other'] as $kind) {
            $problems[] = "effects.{$kind}: the resource runner records no ".($kind === 'sms' ? 'messages' : 'mail');
        }
        if ($effects['audit'] !== null) {
            $got = $backend->auditEntries();
            if (! JsonValue::equal($got, $effects['audit'])) {
                $problems[] = sprintf('effects: the audit log holds %s, expected %s', JsonValue::show($got), JsonValue::show($effects['audit']));
            }
        }
        foreach ($effects['db'] as $table => [$want, $columns]) {
            $got = $backend->tableRows($table, $columns);
            array_push($problems, ...Effects::unlistedProblems($table, $want, $seeded[$table] ?? [], $got));
            $listed = array_values(array_filter($got, static function (stdClass $row) use ($want): bool {
                foreach ($want as $listed) {
                    if (Effects::sameValue($listed->id, $row->id ?? null)) {
                        return true;
                    }
                }

                return false;
            }));
            array_push($problems, ...Effects::rowsProblems($table, $want, $listed, self::repeaterColumns($case, $table)));
        }

        return $problems;
    }

    /**
     * D142: the columns of the resource table that hold a top-level repeater of the case form.
     *
     * @return list<string>
     */
    private static function repeaterColumns(ResourceCase $case, string $table): array
    {
        [, $resourceTable] = Pointer::get($case->input, '/resource/table');
        [, $fields] = Pointer::get($case->input, '/form/fields');
        if ($resourceTable !== $table || ! is_array($fields)) {
            return [];
        }
        $columns = [];
        foreach ($fields as $field) {
            if ($field instanceof stdClass && ($field->type ?? null) === 'repeater' && is_string($field->name ?? null)) {
                $columns[] = $field->name;
            }
        }

        return $columns;
    }

    /** Replays the case in `$dir` and throws with the report when anything differs. */
    public static function assertPasses(ResourceBackend $backend, string $dir): void
    {
        $problems = self::problems($backend, $dir);
        if ($problems !== []) {
            $case = ResourceCase::load($dir);

            throw new CaseFailed(CaseFiles::report($case->id, $case->case, $problems));
        }
    }

    /**
     * @param  list<stdClass>  $expected
     * @return list<string>
     */
    private static function replay(ResourceBackend $backend, ResourceCase $case, CaseActor $actor, array $expected, Jar $jar): array
    {
        $always = $actor->secrets();
        $leaks = self::leaks($case, $actor);
        [, $table] = Pointer::get($case->input, '/table/url');
        $tablePage = ($case->case->subject ?? null) === 'table' && is_string($table) ? $table : null;
        $idle = property_exists($case->input, 'idleSession');
        [, $endpoint] = Pointer::get($case->input, '/signOut/endpoint');
        $signOut = is_string($endpoint) ? $endpoint : null;
        $problems = [];
        if ($tablePage !== null) {
            $problems = self::schemaProblems($backend, $case, $actor, $jar, $tablePage, [...$always, ...self::needles($leaks, null)]);
        }
        $placeholders = new Placeholders($case->id, $case->request);
        /** @var array<string, Jar> $jarsBefore */
        $jarsBefore = [];
        /** @var list<string> $seenNonces */
        $seenNonces = [];
        $lastAt = 0;
        $sameNotFound = in_array($case->case->subject ?? null, self::SAME_404_SUBJECTS, true);
        /** @var array<string, list<array{string, Wire}>> $notFound */
        $notFound = [];
        foreach ($case->steps as $index => $declared) {
            $id = is_string($declared->id ?? null) ? $declared->id : '?';
            $want = $expected[$index];
            foreach (array_keys(get_object_vars($declared)) as $key) {
                if (! in_array($key, self::STEP_KEYS, true)) {
                    throw new MalformedCase("{$case->id}: {$id}: this runner does not send `{$key}` steps yet");
                }
            }
            if (isset($declared->at)) {
                if (! is_int($declared->at) || $declared->at < $lastAt) {
                    throw new MalformedCase("{$case->id}: {$id} goes back in time");
                }
                $lastAt = $declared->at;
                self::travel($case->clock()->modify("+{$lastAt} seconds"));
            }
            if (($declared->restart ?? null) === true) {
                $jar = new Jar;
                if (($case->case->session ?? null) === 'guest') {
                    // A guest case has no actor session to start again: a restart drops cookies.
                } else {
                    foreach ($backend->signIn($case, $actor) as $answer) {
                        $jar->take($answer->header('Set-Cookie'));
                    }
                    self::travel($case->clock()->modify("+{$lastAt} seconds"));
                }
            }
            $step = $placeholders->step($declared);
            if (is_string($step)) {
                $problems[] = $step;

                continue;
            }
            self::submittedSecrets($step->body ?? null, $always);
            $jarsBefore[$id] = clone $jar;
            $anonymous = ($step->anonymous ?? null) === true;
            $earlier = null;
            if (is_string($step->jarFrom ?? null)) {
                $from = $step->jarFrom;
                $named = array_find($case->steps, static fn (stdClass $other): bool => ($other->id ?? null) === $from);
                if ($signOut === null || ! $named instanceof stdClass || ($named->method ?? null) !== 'POST' || ($named->url ?? null) !== $signOut) {
                    throw new MalformedCase("{$case->id}: {$id}: `jarFrom` names no sign-out step of a case with `signOut`");
                }
                $earlier = $jarsBefore[$from] ?? throw new MalformedCase("{$case->id}: {$id}: `jarFrom` names no earlier step");
            }
            $needles = [...$always, ...self::needles($leaks, $id)];
            // A `jarFrom` step sends the earlier cookies, also when it is `anonymous` too.
            $answer = Requests::send($step, $earlier ?? $jar, $tablePage, $backend->origin(), $earlier);
            if ($earlier !== null && $answer->status >= 200 && $answer->status < 300) {
                $problems[] = "{$id}: the signed-out session's cookies were served ({$answer->status})";
            }
            // D163 item 3: every answer draws its own CSP nonces.
            foreach (Wire::noncesIn($answer->header('Content-Security-Policy')) as $nonce) {
                if (in_array($nonce, $seenNonces, true)) {
                    $problems[] = "{$id}: CSP nonce repeated from an earlier answer";
                } else {
                    $seenNonces[] = $nonce;
                }
            }
            if (($step->method ?? 'GET') !== 'OPTIONS' && ! $anonymous && $earlier === null) {
                $jar->take($answer->header('Set-Cookie'), $idle);
            }
            $problems = [...$problems, ...Steps::problems($backend, $case, $step, $want, $answer)];
            // D95, D99: out of reach answers like unknown, byte for byte.
            if ($sameNotFound && ($want->status ?? null) === 404 && is_string($step->url ?? null)) {
                $path = substr($step->url, 0, strcspn($step->url, '?#'));
                $slash = strrpos($path, '/');
                if ($slash !== false) {
                    $notFound[substr($path, 0, $slash)][] = [$id, Wire::of($answer)];
                }
            }
            foreach (Leaks::problems($answer, $needles, $needles) as $leak) {
                $problems[] = "{$id}: leak: {$leak}";
            }
        }
        $compared = [];
        foreach ($notFound as $group) {
            array_push($compared, ...$group);
        }
        $problems = [...$problems, ...Wire::repeatedRequestIds($compared)];
        foreach ($notFound as $group) {
            [$first, $wire] = $group[0];
            foreach (array_slice($group, 1) as [$other, $theirs]) {
                $difference = $theirs->difference($wire);
                if ($difference !== null) {
                    $problems[] = "{$other}: answers unlike {$first} ({$difference}): out of reach must answer like unknown";
                }
            }
        }

        return $problems;
    }

    /**
     * `expected.<actor>.schema.json` against the `props.schema` of the table page as the
     * actor's Inertia visit gets it, before the steps (which may change rows).
     *
     * @param  list<string>  $needles
     * @return list<string>
     */
    private static function schemaProblems(ResourceBackend $backend, ResourceCase $case, CaseActor $actor, Jar $jar, string $page, array $needles): array
    {
        $name = "expected.{$actor->nameInCase}.schema.json";
        if (! is_file($case->dir.'/'.$name)) {
            return [];
        }
        $want = $case->file($name);
        $visit = (object) ['id' => 'page', 'method' => 'GET', 'url' => $page, 'headers' => (object) ['X-Inertia' => 'true']];
        $answer = Requests::send($visit, $jar, null, $backend->origin());
        if ($answer->status !== 200) {
            return ["page {$page}: status {$answer->status}"];
        }
        $problems = array_map(static fn (string $leak): string => "page {$page}: leak: {$leak}", Leaks::problems($answer, $needles, $needles));
        $body = json_decode($answer->body);
        if (! $body instanceof stdClass) {
            return [...$problems, "page {$page}: not JSON"];
        }
        $actual = JsonValue::copy(Pointer::get($body, '/props/schema')[1]);
        Bodies::tableDefaults($actual);
        Bodies::tableDefaults($want);
        if (! JsonValue::equal($actual, $want)) {
            $problems[] = sprintf('page %s: schema %s, expected %s', $page, JsonValue::show($actual), JsonValue::show($want));
        }

        return $problems;
    }

    /**
     * The case's `leaks` that hold for `$actor`: each with its steps (null: every step).
     *
     * @return list<array{?list<string>, list<string>}>
     */
    private static function leaks(ResourceCase $case, CaseActor $actor): array
    {
        $leaks = [];
        foreach (is_array($case->case->leaks ?? null) ? $case->case->leaks : [] as $leak) {
            if (! $leak instanceof stdClass) {
                continue;
            }
            if (is_array($leak->actors ?? null) && ! in_array($actor->nameInCase, $leak->actors, true)) {
                continue;
            }
            $strings = static fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, is_string(...))) : [];
            $leaks[] = [is_array($leak->steps ?? null) ? $strings($leak->steps) : null, $strings($leak->values ?? null)];
        }

        return $leaks;
    }

    /**
     * The leak values of step `$id` (null: those of every step).
     *
     * @param  list<array{?list<string>, list<string>}>  $leaks
     * @return list<string>
     */
    private static function needles(array $leaks, ?string $id): array
    {
        $needles = [];
        foreach ($leaks as [$steps, $values]) {
            if ($steps === null || ($id !== null && in_array($id, $steps, true))) {
                array_push($needles, ...$values);
            }
        }

        return $needles;
    }

    private const array SECRET_KEYS = ['password', 'password_confirmation', 'current_password', 'code', 'recovery_code', 'token'];

    /**
     * Submitted secret values of a step body (passwords, codes, tokens) of 4 or more
     * characters: never in a later answer.
     *
     * @param  list<string>  $into
     */
    private static function submittedSecrets(mixed $body, array &$into): void
    {
        if ($body instanceof stdClass) {
            foreach (get_object_vars($body) as $key => $value) {
                if (is_string($value) && in_array((string) $key, self::SECRET_KEYS, true)) {
                    if (strlen($value) >= 4) {
                        $into[] = $value;
                    }
                } else {
                    self::submittedSecrets($value, $into);
                }
            }
        } elseif (is_array($body)) {
            foreach ($body as $item) {
                self::submittedSecrets($item, $into);
            }
        }
    }

    private static function travel(?DateTimeImmutable $time): void
    {
        Carbon::setTestNow($time === null ? null : Carbon::instance($time));
        CarbonImmutable::setTestNow($time === null ? null : CarbonImmutable::instance($time));
    }
}
