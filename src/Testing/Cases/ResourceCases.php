<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use stdClass;
use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;

/**
 * Replays resource cases (every subject but `auth`) against a running Laravel application:
 * once per actor, each in a fresh application state, every step through the HTTP kernel with
 * the actor's cookies, every answer checked against `expected.<actor>.protocol.json` and the
 * case's `leaks`.
 *
 * This runner covers the step and expected keys of the adapter base (PHP-5): `at`, `restart`,
 * `anonymous`, `csrf`, `jarFrom` after a sign-out, `headers`, `body`, `as` (D151: another actor
 * of `actor.json` in a login session of its own, signed in before its first `as` step, its
 * answers never scanned for the running actor's leaks), `becomes` (D153: the running actor
 * takes another profile's access through {@see ResourceBackend::changeAccess()}, its login
 * session kept); `capture` (D126: values of 4 or more
 * characters are leak values of later answers); `status`, `statusIn`,
 * `location`, `headers`, `headersLike`, `csp`, `document`, `bodyValues`, `schema`, `body`,
 * `bodyFile`, `ignore`, `has`; in a dashboard case the `404`s of one path answer the same bytes.
 * A case using another key breaks with {@see MalformedCase}
 * until the task that needs it ports it from the reference runner.
 */
final class ResourceCases
{
    /** The step keys this runner sends; a step with any other breaks the case. */
    private const array STEP_KEYS = ['id', 'method', 'url', 'headers', 'body', 'multipart', 'at', 'restart', 'anonymous', 'csrf', 'jarFrom', 'as', 'becomes', 'sameAs', 'tamper', 'queryFrom', 'factor', 'headAs', 'deviceOf', 'account'];

    /** D151 item 1: the step keys an `as` step never carries. */
    private const array NOT_WITH_AS = ['restart', 'at', 'jarFrom', 'tamper', 'queryFrom', 'anonymous', 'factor', 'sameAs'];

    /** D153 item 2: the keys no step after the first `becomes` carries. */
    private const array NOT_AFTER_BECOMES = ['as', 'restart', 'at', 'jarFrom'];

    /** Step keys refused on either step of a `sameAs` pair (the twin may carry `becomes`): the twins differ only in their block. */
    private const array PAIR_REFUSED_KEYS = ['at', 'restart', 'as', 'becomes', 'anonymous', 'csrf', 'jarFrom', 'body', 'multipart'];

    /**
     * D95, D99: subjects whose `404`s of URLs that differ only in their last segment (an owner,
     * a record) answer the same bytes.
     */
    private const array SAME_404_SUBJECTS = ['dashboard', 'detail', 'media'];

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

        return self::run($backend, ResourceCase::load($dir));
    }

    /**
     * Replays a loaded case: a resource case, or an `auth` case ({@see AuthCases}) whose actor
     * the backend provisions before anything runs.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function run(ResourceBackend $backend, ResourceCase $case): array
    {
        if ($case->isAuth()) {
            if (! $backend instanceof AuthBackend) {
                throw new MalformedCase("{$case->id}: an auth case needs an AuthBackend");
            }
            self::authPorted($case);
        }
        $problems = [];
        $before = Carbon::getTestNow();
        try {
            foreach ($case->running() as $actor) {
                $expected = $case->expected($actor->nameInCase);
                $effects = self::effectsOf($case, $actor);
                // D104: a notifications case lists exactly its inbox table, read stamps included.
                [, $inbox] = Pointer::get($case->input, '/notifications/table');
                if (is_string($inbox) && array_keys($effects['db']) !== [$inbox]) {
                    throw new MalformedCase("{$case->id}: expected.{$actor->nameInCase}.protocol.json must list exactly effects.db.{$inbox} (D104)");
                }
                $backend->start($case);
                if ($backend instanceof AuthBackend && $case->isAuth()) {
                    self::travel($case->clock());
                    $backend->provision($case, $actor);
                    // D172: the actors whose device cookies `deviceOf` steps earn.
                    foreach (array_unique(array_filter(array_map(static fn (stdClass $step): mixed => $step->deviceOf ?? null, $case->steps), is_string(...))) as $name) {
                        $backend->provision($case, $case->actor($name));
                    }
                }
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
                $mail = $backend instanceof AuthBackend && $effects['mail'] !== null ? MailRecord::of($backend, $case, $effects['mail']) : null;
                $found = self::replay($backend, $case, $actor, $expected, $jar, $mail);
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
     * Breaks an auth case with steps of resource cases or a malformed `factor`, `deviceOf` or
     * `account` step.
     */
    private static function authPorted(ResourceCase $case): void
    {
        $auth = $case->input->auth ?? null;
        if (! $auth instanceof stdClass) {
            throw new MalformedCase("{$case->id}: an auth case without input.auth");
        }
        if (property_exists($auth, 'identifier') && ! in_array($auth->identifier, ['email', 'phone'], true)) {
            throw new MalformedCase("{$case->id}: auth.identifier is email or phone");
        }
        foreach ($case->steps as $step) {
            self::factorChecked($case, $step);
            self::deviceChecked($case, $step);
            foreach (['as', 'becomes', 'tamper', 'queryFrom'] as $key) {
                if (property_exists($step, $key)) {
                    throw new MalformedCase("{$case->id}: `{$key}` goes in resource cases");
                }
            }
        }
    }

    /**
     * A step's `factor` (D76, D155) only describes the code the case wrote into its body for the
     * case clock, or with `factor.uri` the code of a setup the case enabled (D155). `headAs`
     * (D196) names an earlier step.
     */
    private static function factorChecked(ResourceCase $case, stdClass $step): void
    {
        $id = is_string($step->id ?? null) ? $step->id : '?';
        if (property_exists($step, 'headAs')) {
            $at = array_search($step, $case->steps, true);
            $named = is_string($step->headAs) && $step->headAs !== '' ? array_search($step->headAs, array_map(static fn (stdClass $other): mixed => $other->id ?? null, $case->steps), true) : false;
            if (! is_int($at) || ! is_int($named) || $named >= $at) {
                throw new MalformedCase("{$case->id}: {$id}: headAs names no earlier step");
            }
        }
        if (! property_exists($step, 'factor')) {
            return;
        }
        $factor = $step->factor;
        if (! $factor instanceof stdClass || ! in_array($factor->type ?? null, ['totp', 'recovery', 'wrong'], true)) {
            throw new MalformedCase("{$case->id}: {$id}: factor is not a totp, recovery or wrong code");
        }
        foreach (get_object_vars($factor) as $key => $value) {
            if (! in_array($key, ['type', 'offset', 'index', 'uri'], true) || (in_array($key, ['offset', 'index'], true) && ! is_int($value))) {
                throw new MalformedCase("{$case->id}: {$id}: factor.{$key} is not a key the case DSL defines, or not an integer");
            }
        }
        if (property_exists($factor, 'uri') && (! is_string($factor->uri) || $factor->type !== 'totp' || ! is_string($case->request->vars->{$factor->uri} ?? null))) {
            throw new MalformedCase("{$case->id}: {$id}: factor.uri names no var of a totp code");
        }
        if (! property_exists($step, 'body')) {
            throw new MalformedCase("{$case->id}: {$id}: a `factor` step sends a code");
        }
    }

    /**
     * D172: `$other`'s remember-device cookie, earned in a jar of its own at the step's time (its
     * password, then its TOTP code with `remember_device`), and shown skipping its owner's
     * challenge from a fresh jar holding only that cookie; or why it could not be.
     *
     * @return array{string, string}|string
     */
    private static function earnDevice(ResourceBackend $backend, ResourceCase $case, string $id, CaseActor $other): array|string
    {
        [, $login] = Pointer::get($case->input, '/auth/login/endpoint');
        [, $challenge] = Pointer::get($case->input, '/auth/challenge');
        [, $home] = Pointer::get($case->input, '/auth/home');
        [, $cookie] = Pointer::get($case->input, '/auth/rememberDevice/cookie');
        [, $text] = Pointer::get($other->raw, '/twoFactor/secret');
        $secret = is_string($text) ? TotpSecret::anyLength($text) : null;
        if (! is_string($login) || ! $challenge instanceof stdClass || ! is_string($home) || ! is_string($cookie) || $secret === null) {
            throw new MalformedCase("{$case->id}: {$id}: `deviceOf` needs the login, the challenge, auth.rememberDevice and {$other->nameInCase}'s base32 secret");
        }
        $submit = static fn (string $url, array $values): stdClass => (object) ['method' => 'POST', 'url' => $url, 'body' => (object) ['values' => (object) $values]];
        $password = $submit($login, ['email' => $other->email, 'password' => (string) $other->password, 'remember' => false]);
        $jar = new Jar;
        $answer = Requests::send($password, $jar, null, $backend->origin());
        if (self::redirectOf($answer) !== $challenge->url) {
            return "{$id}: deviceOf {$other->nameInCase}: its password answered {$answer->status}, not the challenge";
        }
        $jar->take($answer->header('Set-Cookie'));
        $now = Carbon::now()->getTimestamp();
        $code = Totp::make()->code($secret, Totp::stepAt($now));
        $endpoint = is_string($challenge->endpoint ?? null) ? $challenge->endpoint : '';
        $answer = Requests::send($submit($endpoint, ['code' => $code, 'recovery_code' => '', 'remember_device' => true]), $jar, null, $backend->origin());
        if (self::redirectOf($answer) !== $home) {
            return "{$id}: deviceOf {$other->nameInCase}: its code answered {$answer->status}, not the sign-in";
        }
        $value = null;
        foreach ($answer->header('Set-Cookie') as $line) {
            $set = SetCookie::parse($line);
            if ($set->name === $cookie && ! $set->clears($now)) {
                $value = $set->value;
            }
        }
        if ($value === null) {
            return "{$id}: deviceOf {$other->nameInCase}: its code issued no device cookie";
        }
        $fresh = new Jar;
        $fresh->put($cookie, $value, true);
        $answer = Requests::send($password, $fresh, null, $backend->origin());
        if (self::redirectOf($answer) !== $home) {
            return "{$id}: deviceOf {$other->nameInCase}: the cookie does not skip its owner's challenge ({$answer->status})";
        }

        return [$cookie, $value];
    }

    /** The `redirect` of a plain-JSON auth answer, or null. */
    private static function redirectOf(Answer $answer): ?string
    {
        $body = json_decode($answer->body);

        return $answer->status === 200 && $body instanceof stdClass && is_string($body->redirect ?? null) ? $body->redirect : null;
    }

    /**
     * D172: a `deviceOf` step is a plain login submit of a case with `auth.rememberDevice` and a
     * challenge, naming another actor; an `account` step restarts and names a password change
     * or the end of the other sessions.
     */
    private static function deviceChecked(ResourceCase $case, stdClass $step): void
    {
        $id = is_string($step->id ?? null) ? $step->id : '?';
        [, $login] = Pointer::get($case->input, '/auth/login/endpoint');
        if (property_exists($step, 'deviceOf')) {
            [, $remember] = Pointer::get($case->input, '/auth/rememberDevice');
            [, $challenge] = Pointer::get($case->input, '/auth/challenge');
            if (! $remember instanceof stdClass || ! $challenge instanceof stdClass || ($step->method ?? null) !== 'POST' || ($step->url ?? null) !== $login) {
                throw new MalformedCase("{$case->id}: {$id}: `deviceOf` goes on a login submit of a case with auth.rememberDevice");
            }
            foreach (['sameAs', 'account', 'jarFrom', 'anonymous', 'as', 'tamper'] as $key) {
                if (property_exists($step, $key)) {
                    throw new MalformedCase("{$case->id}: {$id}: a `deviceOf` step with `{$key}`");
                }
            }
            $other = is_string($step->deviceOf) ? $case->actor($step->deviceOf) : throw new MalformedCase("{$case->id}: {$id}: `deviceOf` names no actor");
            if (in_array($other, $case->running(), true)) {
                throw new MalformedCase("{$case->id}: {$id}: `deviceOf` names a running actor");
            }
        }
        if (property_exists($step, 'account')) {
            $account = $step->account;
            $valid = $account instanceof stdClass && (
                (($account->change ?? null) === 'password' && is_string($account->password ?? null) && $account->password !== '' && self::sortedKeys($account) === ['change', 'password'])
                || (($account->change ?? null) === 'other-sessions' && self::sortedKeys($account) === ['change']));
            if (! $valid || ($step->restart ?? null) !== true) {
                throw new MalformedCase("{$case->id}: {$id}: `account` restarts and changes the password or ends the other sessions");
            }
        }
    }

    /**
     * `effects` of the actor's expected file (D104, D139): the `db` tables with their listed rows
     * and columns, and the `audit` list; null `audit` when the case lists none.
     *
     * @return array{db: array<string, array{list<stdClass>, list<string>}>, audit: ?list<mixed>, mail: mixed, sms: ?list<mixed>, other: list<string>}
     */
    private static function effectsOf(ResourceCase $case, CaseActor $actor): array
    {
        $effects = $case->effects($actor->nameInCase);
        $out = ['db' => [], 'audit' => null, 'mail' => null, 'sms' => null, 'other' => []];
        // D107, D158: a sign-up case shows what the sign-ups did: the mails, or the rows.
        $signUp = $case->isAuth() && ($case->input->auth ?? null) instanceof stdClass && property_exists($case->input->auth, 'register');
        if ($effects === null) {
            if ($signUp) {
                throw new MalformedCase("{$case->id}: a sign-up case lists effects.mail or effects.db (D107)");
            }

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
                'mail' => ! $case->isAuth() ? ($out['other'][] = $kind)
                    : ($out['mail'] = is_array($value) ? $value : throw new MalformedCase("{$case->id}: effects.mail is not a list")),
                'sms' => ! $case->isAuth() ? ($out['other'][] = $kind)
                    : ($out['sms'] = is_array($value) ? array_values($value) : throw new MalformedCase("{$case->id}: effects.sms is not a list")),
                default => throw new MalformedCase("{$case->id}: effects holds a key the case DSL does not define: {$kind}"),
            };
        }
        if ($signUp && $out['mail'] === null && $out['db'] === []) {
            throw new MalformedCase("{$case->id}: a sign-up case lists effects.mail or effects.db (D107)");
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
            // Every row has an `id`: an expected empty table still reads it, so a stray row shows.
            $columns = ['id'];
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
     * @param  array{db: array<string, array{list<stdClass>, list<string>}>, audit: ?list<mixed>, mail: mixed, sms: ?list<mixed>, other: list<string>}  $effects
     * @param  array<string, list<stdClass>>  $seeded
     * @return list<string>
     */
    private static function effectsProblems(ResourceBackend $backend, ResourceCase $case, array $effects, array $seeded): array
    {
        $problems = [];
        foreach ($effects['other'] as $kind) {
            if ($case->isAuth()) {
                throw new MalformedCase("{$case->id}: this runner does not check effects.{$kind} yet");
            }
            $problems[] = "effects.{$kind}: the resource runner records no ".($kind === 'sms' ? 'messages' : 'mail');
        }
        if ($effects['audit'] !== null) {
            if ($case->isAuth()) {
                throw new MalformedCase("{$case->id}: effects.audit: the auth runner records no audit entries");
            }
            $got = $backend->auditEntries();
            if (! JsonValue::equal($got, $effects['audit'])) {
                $problems[] = sprintf('effects: the audit log holds %s, expected %s', JsonValue::show($got), JsonValue::show($effects['audit']));
            }
        }
        // D111: a phone case without `effects.sms` expects no code at all.
        $sms = $effects['sms'] ?? ($case->isPhone() ? [] : null);
        if ($sms !== null) {
            if (! $backend instanceof AuthBackend) {
                throw new MalformedCase("{$case->id}: effects.sms needs an auth backend");
            }
            $sent = array_map(static fn (array $code): stdClass => (object) ['number' => $code[0], 'purpose' => str_replace('_', '-', $code[1])], $backend->sentCodes());
            if (! JsonValue::equal($sent, JsonValue::copy($sms))) {
                $problems[] = sprintf('effects.sms: the sender recorded %s, expected %s', JsonValue::show($sent), JsonValue::show($sms));
            }
        }
        foreach ($effects['db'] as $table => [$want, $columns]) {
            $got = $backend->tableRows($table, $columns);
            // An auth case compares only the rows it lists: other accounts and pending sign-ups
            // are the backend's own (D107).
            if (! $case->isAuth()) {
                array_push($problems, ...Effects::unlistedProblems($table, $want, $seeded[$table] ?? [], $got));
            }
            // D111: a pending phone sign-up is session state only, so a row with a number the
            // case submitted is compared too (and fails as unlisted).
            $numbers = self::submittedNumbers($case);
            $listed = array_values(array_filter($got, static function (stdClass $row) use ($want, $numbers): bool {
                foreach ($want as $listed) {
                    if (Effects::sameValue($listed->id, $row->id ?? null)) {
                        return true;
                    }
                }

                return is_string($row->phone ?? null) && in_array($row->phone, $numbers, true);
            }));
            array_push($problems, ...Effects::rowsProblems($table, $want, $listed, self::repeaterColumns($case, $table)));
        }

        return $problems;
    }

    /** @return list<string> the numbers the steps of a phone case submit */
    private static function submittedNumbers(ResourceCase $case): array
    {
        $numbers = [];
        if ($case->isPhone()) {
            foreach ($case->steps as $step) {
                [, $number] = Pointer::get($step, '/body/values/phone/number');
                if (is_string($number)) {
                    $numbers[] = $number;
                }
            }
        }

        return $numbers;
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
    private static function replay(ResourceBackend $backend, ResourceCase $case, CaseActor $actor, array $expected, Jar $jar, ?MailRecord $mail): array
    {
        $always = $actor->secrets();
        $leaks = self::leaks($case, $actor);
        // D249: the change log's list URL answers the plain-JSON data call too.
        $subject = $case->case->subject ?? null;
        [, $table] = Pointer::get($case->input, $subject === 'changeLog' ? '/changeLog/url' : '/table/url');
        $tablePage = in_array($subject, ['table', 'changeLog'], true) && is_string($table) ? $table : null;
        $idle = property_exists($case->input, 'idleSession');
        [, $endpoint] = Pointer::get($case->input, '/signOut/endpoint');
        $signOut = is_string($endpoint) ? $endpoint : null;
        $problems = [];
        if ($tablePage !== null && $subject === 'table') {
            $problems = self::schemaProblems($backend, $case, $actor, $jar, $tablePage, [...$always, ...self::needles($leaks, null)]);
        }
        [, $device] = Pointer::get($case->input, '/auth/rememberDevice/cookie');
        $deviceCookie = $case->isAuth() && is_string($device) ? $device : null;
        $keptDevice = null;
        $placeholders = new Placeholders($case->id, $case->request);
        foreach (self::capturedByOthers($case, $expected) as $name) {
            $placeholders->capturedByOthers($name);
        }
        /** @var array<string, Jar> $otherJars D151: each other actor's own login session */
        $otherJars = [];
        /** @var list<string> $capturedLeaks */
        $capturedLeaks = [];
        // D160: the secrets created so far, and every value the case's steps submit.
        $secrets = [];
        $submitted = [];
        foreach ($case->steps as $declaredStep) {
            array_push($submitted, ...CreatedSecrets::submitted($declaredStep));
        }
        /** @var array<string, Jar> $jarsBefore */
        $jarsBefore = [];
        /** @var list<string> $seenNonces */
        $seenNonces = [];
        $lastAt = 0;
        $sameNotFound = in_array($case->case->subject ?? null, self::SAME_404_SUBJECTS, true);
        // D157: refusals of a detail case with a page ability are bare.
        [, $pageAbility] = Pointer::get($case->input, '/detail/ability');
        $bareRefusals = ($case->case->subject ?? null) === 'detail' && is_string($pageAbility);
        // D175: the steps of `sameAs` pairs, their wire answers and their cookie names.
        $auth = $case->isAuth();
        if ($auth) {
            AuthPairs::check($case);
        }
        $paired = $auth ? [] : self::pairedSteps($case);
        // D106: an auth case's answers as its pairs compare them, and the account last named.
        /** @var array<string, AuthAnswer> $authAnswers */
        $authAnswers = [];
        /** @var array<string, Answer> $rawAnswers */
        $rawAnswers = [];
        $lastNamed = null;
        /** @var array<string, array{Wire, list<string>}> $pairWires */
        $pairWires = [];
        /** @var array<string, list<array{string, Wire}>> $notFound */
        $notFound = [];
        /** @var list<array{string, Wire}> $inboxWires */
        $inboxWires = [];
        $subject = $case->case->subject ?? null;
        [, $signedSpec] = Pointer::get($case->input, '/media/signed');
        $signedCase = $signedSpec instanceof stdClass;
        /** @var list<array{string, Answer}> $signedRefusals D134 item 3: the refused signed media requests */
        $signedRefusals = [];
        foreach ($case->steps as $index => $declared) {
            $id = is_string($declared->id ?? null) ? $declared->id : '?';
            $want = $expected[$index];
            foreach (array_keys(get_object_vars($declared)) as $key) {
                if (! in_array($key, self::STEP_KEYS, true)) {
                    throw new MalformedCase("{$case->id}: {$id}: this runner does not send `{$key}` steps yet");
                }
                if (! $auth && in_array($key, ['factor', 'headAs', 'deviceOf', 'account'], true)) {
                    throw new MalformedCase("{$case->id}: {$id}: `{$key}` goes in auth cases");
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
                if ($case->isAuth()) {
                    // A browser restart: the persistent cookies stay (D126, D138).
                    $jar->restart();
                } elseif (($case->case->session ?? null) === 'guest') {
                    $jar = new Jar;
                    // A guest case has no actor session to start again: a restart drops cookies.
                } else {
                    $jar = new Jar;
                    foreach ($backend->signIn($case, $actor) as $answer) {
                        $jar->take($answer->header('Set-Cookie'));
                    }
                    self::travel($case->clock()->modify("+{$lastAt} seconds"));
                }
            }
            // D172: the account changes after the step's restart, before its request.
            if (($declared->account ?? null) instanceof stdClass) {
                assert($backend instanceof AuthBackend);
                if (is_string($declared->account->password ?? null)) {
                    $always[] = $declared->account->password;
                }
                $backend->changeAccount($case, $actor, $declared->account);
                self::travel($case->clock()->modify("+{$lastAt} seconds"));
            }
            // D153: the access changes before the step; the session, cookies and CSRF token stay.
            if (is_string($declared->becomes ?? null)) {
                $backend->changeAccess($case, $actor, $case->actor($declared->becomes));
            }
            $step = $placeholders->step($declared);
            if (! is_string($step)) {
                $step = $placeholders->totp($step, Carbon::now()->getTimestamp());
            }
            if (is_string($step)) {
                $problems[] = $step;

                continue;
            }
            array_push($submitted, ...CreatedSecrets::submitted($step));
            self::submittedSecrets($step->body ?? null, $always);
            self::submittedSecrets(($step->multipart ?? null) instanceof stdClass ? ($step->multipart->fields ?? null) : null, $always);
            $jarsBefore[$id] = clone $jar;
            $anonymous = ($step->anonymous ?? null) === true;
            $earlier = null;
            if (is_string($step->jarFrom ?? null)) {
                $from = $step->jarFrom;
                $named = array_find($case->steps, static fn (stdClass $other): bool => ($other->id ?? null) === $from);
                // D173: a challenge submit may name an earlier submit, a replayed client-side session.
                [, $challengeEndpoint] = Pointer::get($case->input, '/auth/challenge/endpoint');
                $replayed = $auth && ($step->method ?? 'GET') === 'POST' && is_string($challengeEndpoint) && ($step->url ?? null) === $challengeEndpoint;
                if ($replayed && (! $named instanceof stdClass || ($named->method ?? null) !== 'POST' || ($named->url ?? null) !== $challengeEndpoint)) {
                    throw new MalformedCase("{$case->id}: {$id}: a replayed challenge submit names an earlier challenge submit (D173)");
                }
                if ($auth) {
                    // D135: the cookies from before a sign-in.
                    if (($step->method ?? 'GET') !== 'GET' && ! $replayed) {
                        throw new MalformedCase("{$case->id}: {$id}: a `jarFrom` submit goes only to the two-factor challenge (D173)");
                    }
                } elseif ($signOut === null || ! $named instanceof stdClass || ($named->method ?? null) !== 'POST' || ($named->url ?? null) !== $signOut) {
                    throw new MalformedCase("{$case->id}: {$id}: `jarFrom` names no sign-out step of a case with `signOut`");
                }
                $earlier = $jarsBefore[$from] ?? throw new MalformedCase("{$case->id}: {$id}: `jarFrom` names no earlier step");
                if ($replayed && $earlier->isEmpty()) {
                    $problems[] = "{$id}: the `jarFrom` snapshot is empty";
                } elseif ($auth && ! $replayed && ! $jar->replaced($earlier)) {
                    $problems[] = "{$id}: the `jarFrom` snapshot holds no session cookie the sign-in replaced";
                }
            }
            $digitNeedles = [...$always, ...self::needles($leaks, $id)];
            // Captured values are matched whole: a re-issued URL or token shares digit runs
            // (a timestamp) with the earlier one.
            $needles = [...$digitNeedles, ...$capturedLeaks];
            $other = is_string($step->as ?? null) ? $step->as : null;
            if ($other !== null && ! isset($otherJars[$other])) {
                $otherJar = new Jar;
                foreach ($backend->signIn($case, $case->actor($other)) as $signedIn) {
                    $otherJar->take($signedIn->header('Set-Cookie'));
                }
                if (! self::hasOwnSession($otherJar, $jar)) {
                    $problems[] = "{$id}: signing `{$other}` in gave no session cookie of its own";
                }
                // The sign-in may move the clock: the step runs at the case time.
                self::travel($case->clock()->modify("+{$lastAt} seconds"));
                $otherJars[$other] = $otherJar;
            }
            $sending = $other !== null ? $otherJars[$other] : ($earlier ?? $jar);
            // D172: another actor's remember-device cookie in place of the running actor's,
            // earned and shown skipping its owner's challenge just before the step.
            if (is_string($declared->deviceOf ?? null)) {
                $earned = self::earnDevice($backend, $case, $id, $case->actor($declared->deviceOf));
                if (is_string($earned)) {
                    $problems[] = $earned;

                    continue;
                }
                $sending = clone $jar;
                $sending->put($earned[0], $earned[1], true);
            }
            // D134: a signed media request (its url one placeholder) of a case with `media.signed`.
            $signedRequest = $signedCase && is_string($declared->url ?? null) && Placeholders::whole($declared->url) !== null;
            // D134: every altered form of the URL gets the expected answer; the last form is the step.
            if (property_exists($step, 'tamper')) {
                $forms = Tamper::forms($case->id, $id, is_string($step->url ?? null) ? $step->url : '', $step->tamper);
                $last = array_pop($forms);
                foreach ($forms as $at => $url) {
                    $variant = clone $step;
                    $variant->url = $url;
                    $altered = Requests::send($variant, $sending, $tablePage, $backend->origin(), $earlier);
                    $found = [...Steps::problems($backend, $case, $variant, $want, $altered), ...array_map(static fn (string $leak): string => "leak: {$leak}", Leaks::problems($altered, $needles, $digitNeedles))];
                    if ($signedRequest) {
                        $found = [...$found, ...self::signedRefusalProblems($want, $altered)];
                        $signedRefusals[] = [sprintf('%s #%d', $id, $at + 1), $altered];
                    }
                    foreach ($found as $problem) {
                        $problems[] = sprintf('%s: %s (altered form %d)', $id, self::withoutId($id, $problem), $at + 1);
                    }
                }
                $step->url = $last;
            }
            // A `jarFrom` step sends the earlier cookies, also when it is `anonymous` too.
            $codesBefore = $case->isPhone() && property_exists($declared, 'csrf') && $backend instanceof AuthBackend ? count($backend->sentCodes()) : null;
            $answer = Requests::send($step, $sending, $tablePage, $backend->origin(), $earlier);
            if ($codesBefore !== null && count($backend->sentCodes()) !== $codesBefore) {
                $problems[] = "{$id}: the sender recorded a code for a refused csrf step (D227)";
            }
            if ($earlier !== null && $answer->status >= 200 && $answer->status < 300) {
                $problems[] = $auth
                    ? "{$id}: the cookies from before the sign-in were served ({$answer->status})"
                    : "{$id}: the signed-out session's cookies were served ({$answer->status})";
            }
            // D163 item 3: every answer draws its own CSP nonces.
            foreach (Wire::noncesIn($answer->header('Content-Security-Policy')) as $nonce) {
                if (in_array($nonce, $seenNonces, true)) {
                    $problems[] = "{$id}: CSP nonce repeated from an earlier answer";
                } else {
                    $seenNonces[] = $nonce;
                }
            }
            if ($other !== null) {
                if (($step->method ?? 'GET') !== 'OPTIONS') {
                    $otherJars[$other]->take($answer->header('Set-Cookie'), $idle);
                }
            } elseif (($step->method ?? 'GET') !== 'OPTIONS' && ! $anonymous && $earlier === null) {
                $jar->take($answer->header('Set-Cookie'), $idle);
                // D138: the jar keeps the last issued device cookie as a stolen copy would,
                // past its expiry and every line that clears it: the server must refuse it.
                if ($deviceCookie !== null) {
                    foreach ($answer->header('Set-Cookie') as $line) {
                        $set = SetCookie::parse($line);
                        if ($set->name === $deviceCookie && ! $set->clears(Carbon::now()->getTimestamp())) {
                            if (property_exists($declared, 'deviceOf')) {
                                // D172: an answer to another actor's token issues nothing here.
                                $problems[] = "{$id}: the answer to another actor's remember-device token sets {$deviceCookie}";

                                continue;
                            }
                            $keptDevice = $set->value;
                        }
                    }
                    if ($keptDevice !== null) {
                        $jar->put($deviceCookie, $keptDevice, true);
                    }
                }
            }
            $stepProblems = Steps::problems($backend, $case, $step, $want, $answer);
            $problems = [...$problems, ...$stepProblems];
            // D246: a `reissue` value (the actor's own view id) is answered again, so it is no
            // leak value of the actor's later answers.
            $reissued = [];
            if (property_exists($want, 'reissue')) {
                $captures = $want->capture ?? null;
                if (! is_array($want->reissue) || property_exists($step, 'as') || ! $captures instanceof stdClass
                    || array_any($want->reissue, static fn (mixed $name): bool => ! is_string($name) || ($captures->{$name} ?? null) !== '/view/id')) {
                    throw new MalformedCase("{$case->id}: {$id}: `reissue` lists names the running actor's step captures from /view/id");
                }
                $reissued = $want->reissue;
            }
            if (isset($want->capture)) {
                if ($stepProblems !== []) {
                    $problems[] = "{$id}: nothing captured from a failed step";
                } else {
                    foreach (self::capture($placeholders, $id, $step, $want, $answer) as $kept) {
                        if (is_string($kept)) {
                            $problems[] = $kept;

                            continue;
                        }
                        [$value, $pointer, $name] = $kept;
                        if ($pointer === '/secret/value') {
                            // D160: a created secret is a leak value whatever its length.
                            foreach (CreatedSecrets::problems($value, $answer, $secrets, $submitted) as $problem) {
                                $problems[] = "{$id}: created secret {$problem}";
                            }
                            $secrets[] = (string) $value;
                            if ((is_string($value) || mb_strlen((string) $value) >= 4) && ! in_array((string) $value, $capturedLeaks, true)) {
                                $capturedLeaks[] = (string) $value;
                            }
                        } elseif (! in_array($name, $reissued, true) && mb_strlen((string) $value) >= 4 && ! in_array((string) $value, $capturedLeaks, true)) {
                            $capturedLeaks[] = (string) $value;
                        }
                    }
                }
            }
            if ($auth) {
                $named = AuthPairs::identifier($step->body ?? null);
                if ($named !== null) {
                    $lastNamed = $named;
                }
                $mine = AuthAnswer::of($answer, Cookies::twinNames($answer->header('Set-Cookie'), Carbon::now()->getTimestamp()), $lastNamed);
                $authAnswers[$id] = $mine;
                if (is_string($declared->headAs ?? null)) {
                    array_push($problems, ...AuthPages::headAsProblems($id, $declared->headAs, $answer, $rawAnswers[$declared->headAs] ?? null));
                }
                $rawAnswers[$id] = $answer;
                $pairStep = property_exists($declared, 'sameAs') || array_any($case->steps, static fn (stdClass $other): bool => ($other->sameAs ?? null) === $id);
                if (is_string($declared->sameAs ?? null)) {
                    $twin = $declared->sameAs;
                    $known = $authAnswers[$twin] ?? null;
                    if ($known === null) {
                        $problems[] = "{$id}: its twin {$twin} was not answered";
                    } else {
                        array_push($problems, ...AuthPairs::problems($id, $twin, property_exists($declared, 'body'), $known, $mine, $case->steps, $expected, $case->steps[$index - 1] ?? null));
                    }
                }
                // D106 item 3, D158: on pair steps, and on the sign-up and reset-link requests of a
                // mail case, an auth response is compared whole, `message` included.
                if (($pairStep || ($mail?->comparesWhole($step) ?? false)) && ($want->schema ?? null) === 'auth.schema.json#/$defs/response'
                    && property_exists($want, 'body') && ! JsonValue::equal($mine->body, $want->body)) {
                    $problems[] = sprintf('%s: body %s, expected exactly %s', $id, JsonValue::show($mine->body), JsonValue::show($want->body));
                }
                if ($mail !== null) {
                    array_push($problems, ...$mail->afterStep($id, $declared, $want, $answer, $placeholders));
                }
            }
            // D175: a detail pair answers like its twin: status, headers, cookie names, body.
            if (in_array($id, $paired, true)) {
                if (($want->status ?? null) !== 404) {
                    $problems[] = sprintf('%s: a %s pair step expects a 404 (D156, D175)', $id, $subject === 'detail' ? 'detail' : 'notifications');
                }
                $mine = [Wire::of($answer), Cookies::twinNames($answer->header('Set-Cookie'), Carbon::now()->getTimestamp())];
                if (is_string($step->sameAs ?? null)) {
                    $twin = $step->sameAs;
                    if (! isset($pairWires[$twin])) {
                        $problems[] = "{$id}: its twin {$twin} was not answered";
                    } else {
                        $difference = $mine[0]->difference($pairWires[$twin][0]);
                        if ($difference !== null) {
                            $problems[] = "{$id}: answers unlike its twin {$twin}: {$difference}";
                        }
                        if ($mine[1] !== $pairWires[$twin][1]) {
                            $problems[] = sprintf('%s: sets cookies %s, unlike its twin %s (%s)', $id, JsonValue::show($mine[1]), $twin, JsonValue::show($pairWires[$twin][1]));
                        }
                    }
                }
                $pairWires[$id] = $mine;
            }
            // D157: in a detail case with a page ability, a refusal of the page or an activity
            // call is bare: no body, no type, `Cache-Control: no-store`.
            if ($bareRefusals && in_array($want->status ?? null, [403, 404], true)) {
                foreach (self::bareRefusalProblems($answer) as $problem) {
                    $problems[] = "{$id}: a refusal is not bare: {$problem}";
                }
            }
            // D130: a media refusal is bare: no body and no type, whatever the cause.
            if ($subject === 'media' && ($want->status ?? null) === 404 && ($answer->body !== '' || $answer->header('Content-Type') !== [])) {
                $problems[] = sprintf('%s: a media 404 answers %s %s, not a bare 404', $id, JsonValue::show($answer->header('Content-Type')[0] ?? null), JsonValue::show(mb_substr($answer->body, 0, 120)));
            }
            if ($signedRequest) {
                foreach (self::signedRefusalProblems($want, $answer) as $problem) {
                    $problems[] = "{$id}: {$problem}";
                }
                if (($want->status ?? null) === 404 && $other === null) {
                    $signedRefusals[] = [$id, $answer];
                }
            }
            // D151: another actor's answer joins none of the running actor's groups and is
            // never scanned for the running actor's leaks.
            if ($other !== null) {
                continue;
            }
            // D104, D156: every refused read of the running actor answers the same bytes; every
            // notifications answer joins the D159 fresh request id check.
            if ($subject === 'notifications') {
                $inboxWires[] = [$id, Wire::of($answer)];
                if (($want->status ?? null) === 404 && self::readOf($declared) !== null) {
                    $notFound['notifications reads'][] = [$id, Wire::of($answer)];
                }
            }
            // D95, D99: out of reach answers like unknown, byte for byte.
            if ($sameNotFound && ($want->status ?? null) === 404 && is_string($step->url ?? null)) {
                $path = substr($step->url, 0, strcspn($step->url, '?#'));
                $slash = strrpos($path, '/');
                if ($slash !== false) {
                    $notFound[substr($path, 0, $slash)][] = [$id, Wire::of($answer)];
                }
            }
            foreach ([...Leaks::problems($answer, $needles, $digitNeedles), ...ExportFiles::leakProblems($case, $id, $want, $answer, $needles, $digitNeedles)] as $leak) {
                $problems[] = "{$id}: leak: {$leak}";
            }
        }
        $compared = $inboxWires;
        foreach ($pairWires as $pairId => [$wire]) {
            if (! in_array($pairId, array_column($inboxWires, 0), true)) {
                $compared[] = [$pairId, $wire];
            }
        }
        foreach ($notFound as $group) {
            array_push($compared, ...$group);
        }
        $problems = [...$problems, ...Wire::repeatedRequestIds($compared), ...($mail?->echoProblems($case->steps) ?? [])];
        // D134 item 3: every refused signed media URL answers the same bare 404.
        if ($signedRefusals !== []) {
            [$first, $answer] = $signedRefusals[0];
            foreach (array_slice($signedRefusals, 1) as [$other, $theirs]) {
                if (self::refusedRead($theirs) !== self::refusedRead($answer)) {
                    $problems[] = sprintf('%s: a refused signed media URL answers %s, unlike %s (%s)', $other, JsonValue::show(self::refusedRead($theirs)), $first, JsonValue::show(self::refusedRead($answer)));
                }
            }
        }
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
     * D175: the ids of the steps of `sameAs` pairs, after checking each pair: only in `detail`
     * cases (notifications pairs come with their runner), on a `GET` of an unknown activity
     * block whose twin is an earlier `GET` of another block of the same record with the same
     * query and headers (with `X-Xitekit: 1`), neither with `at`, `restart` or `as`, the unknown
     * call without `becomes`, the twin no twin itself and twinned once.
     *
     * @return list<string>
     */
    private static function pairedSteps(ResourceCase $case): array
    {
        $paired = [];
        $ids = array_map(static fn (stdClass $step): mixed => $step->id ?? null, $case->steps);
        foreach ($case->steps as $at => $step) {
            if (! property_exists($step, 'sameAs')) {
                continue;
            }
            $id = is_string($step->id ?? null) ? $step->id : '?';
            $subject = $case->case->subject ?? null;
            if ($subject !== 'detail' && $subject !== 'notifications') {
                throw new MalformedCase("{$case->id}: {$id}: this runner pairs `sameAs` steps in detail and notifications cases only");
            }
            $twinId = $step->sameAs;
            if (count(array_keys($ids, $step->id ?? null, true)) !== 1 || count(array_keys($ids, $twinId, true)) !== 1) {
                throw new MalformedCase("{$case->id}: {$id}: a pair step shares its id with another step");
            }
            if (! is_string($twinId)) {
                throw new MalformedCase("{$case->id}: {$id}: sameAs names no earlier step");
            }
            $twin = array_find(array_slice($case->steps, 0, $at), static fn (stdClass $earlier): bool => ($earlier->id ?? null) === $twinId);
            if (! $twin instanceof stdClass) {
                throw new MalformedCase("{$case->id}: {$id}: sameAs names no earlier step");
            }
            if (property_exists($twin, 'sameAs') || in_array($twinId, $paired, true)) {
                throw new MalformedCase("{$case->id}: {$id}: sameAs names a twin, or one that already has a twin");
            }
            if ($subject === 'notifications') {
                // D156 item 2: reads of two ids, `POST /_xk/notifications/{id}/read`.
                $read = self::readOf($step);
                $twinRead = self::readOf($twin);
                if ($read === null || $twinRead === null || $read === $twinRead) {
                    throw new MalformedCase("{$case->id}: {$id}: sameAs in a notifications case pairs reads of two ids");
                }
                foreach ([$step, $twin] as $pair) {
                    foreach (self::PAIR_REFUSED_KEYS as $key) {
                        if (property_exists($pair, $key)) {
                            throw new MalformedCase(sprintf('%s: %s: a pair step with `%s`', $case->id, is_string($pair->id ?? null) ? $pair->id : '?', $key));
                        }
                    }
                }
                if (! is_string($step->id ?? null)) {
                    throw new MalformedCase("{$case->id}: a pair step without an id");
                }
                array_push($paired, $twinId, $step->id);

                continue;
            }
            $split = static function (stdClass $step): array {
                $url = is_string($step->url ?? null) ? $step->url : '';
                $cut = strcspn($url, '?#');
                $path = substr($url, 0, $cut);
                $slash = strrpos($path, '/');

                return $slash === false ? ['', '', substr($url, $cut)] : [substr($path, 0, $slash), substr($path, $slash + 1), substr($url, $cut)];
            };
            [$parent, $block, $query] = $split($step);
            [$twinParent, $twinBlock, $twinQuery] = $split($twin);
            $activity = str_starts_with($parent, '/_xk/detail/') && str_ends_with($parent, '/activity') && substr_count(substr($parent, strlen('/_xk/detail/')), '/') === 2;
            $headers = static fn (stdClass $step): mixed => isset($step->headers) ? JsonValue::copy($step->headers) : null;
            if (($step->method ?? 'GET') !== 'GET' || ($twin->method ?? 'GET') !== 'GET' || ! $activity || $parent !== $twinParent
                || $block === '' || $twinBlock === '' || $block === $twinBlock || $query !== $twinQuery
                || ! JsonValue::equal($headers($step), $headers($twin)) || ! ($step->headers ?? null) instanceof stdClass || ($step->headers->{'X-Xitekit'} ?? null) !== '1') {
                throw new MalformedCase("{$case->id}: {$id}: sameAs in a detail case pairs calls of two blocks of one record with one query");
            }
            foreach ([[$step, self::PAIR_REFUSED_KEYS], [$twin, array_diff(self::PAIR_REFUSED_KEYS, ['becomes'])]] as [$pair, $keys]) {
                foreach ($keys as $key) {
                    if (property_exists($pair, $key)) {
                        throw new MalformedCase(sprintf('%s: %s: a pair step with `%s`', $case->id, is_string($pair->id ?? null) ? $pair->id : '?', $key));
                    }
                }
            }
            if (! is_string($step->id ?? null)) {
                throw new MalformedCase("{$case->id}: a pair step without an id");
            }
            array_push($paired, $twinId, $step->id);
        }

        return $paired;
    }

    /** D156: the id a step reads (`POST /_xk/notifications/{id}/read`, any query), else null. */
    private static function readOf(stdClass $step): ?string
    {
        if (! is_string($step->method ?? null) || strtoupper($step->method) !== 'POST' || ! is_string($step->url ?? null)) {
            return null;
        }
        $path = substr($step->url, 0, strcspn($step->url, '?#'));

        return preg_match('#^/_xk/notifications/(.+)/read$#Ds', $path, $match) === 1 && $match[1] !== 'read-all' ? $match[1] : null;
    }

    /**
     * D134 item 3: a refused signed media request is a bare `404` (no body, no type).
     *
     * @return list<string>
     */
    private static function signedRefusalProblems(stdClass $want, Answer $answer): array
    {
        if (($want->status ?? null) !== 404 || ($answer->body === '' && $answer->header('Content-Type') === [])) {
            return [];
        }

        return [sprintf('a refused signed media URL answers %s %s, not a bare 404', JsonValue::show($answer->header('Content-Type')[0] ?? null), JsonValue::show(mb_substr($answer->body, 0, 120)))];
    }

    /**
     * What a refused signed media request is compared by: status, type and body.
     *
     * @return array{int, ?string, string}
     */
    private static function refusedRead(Answer $answer): array
    {
        return [$answer->status, $answer->header('Content-Type')[0] ?? null, $answer->body];
    }

    /** A step problem without its leading `<id>: `, for an altered form that names the step once. */
    private static function withoutId(string $id, string $problem): string
    {
        return str_starts_with($problem, "{$id}: ") ? substr($problem, strlen($id) + 2) : $problem;
    }

    /**
     * D157: what keeps a refusal from being bare: a body, a `Content-Type`, or a
     * `Cache-Control` other than exactly `no-store`.
     *
     * @return list<string>
     */
    private static function bareRefusalProblems(Answer $answer): array
    {
        $problems = [];
        if ($answer->body !== '') {
            $problems[] = sprintf('body %s', JsonValue::show(mb_substr($answer->body, 0, 120)));
        }
        foreach ($answer->header('Content-Type') as $type) {
            $problems[] = "Content-Type {$type}";
        }
        $cache = $answer->header('Cache-Control');
        if ($cache !== ['no-store']) {
            $problems[] = sprintf('Cache-Control %s, expected exactly no-store', JsonValue::show($cache));
        }

        return $problems;
    }

    /**
     * Keeps what `capture` names from `$answer` (D126): each value with the pointer it came
     * from, or why nothing could be captured. Of a created secret only `/secret/value` (D160).
     *
     * @return list<array{string|int, string, string}|string>
     */
    private static function capture(Placeholders $placeholders, string $id, stdClass $step, stdClass $want, Answer $answer): array
    {
        if (! $want->capture instanceof stdClass) {
            throw new MalformedCase("{$id}: capture is not an object");
        }
        $decoded = json_decode($answer->body);
        $hasBody = json_last_error() === JSON_ERROR_NONE;
        $body = $hasBody ? Bodies::pagePayload($step, is_string($want->schema ?? null) ? $want->schema : null, $decoded) : null;
        $kept = [];
        foreach (get_object_vars($want->capture) as $name => $from) {
            $from = is_string($from) ? $from : '';
            if (($from === '/secret' || str_starts_with($from, '/secret/')) && $from !== '/secret/value') {
                throw new MalformedCase("{$id}: of a created secret only /secret/value is captured (D160)");
            }
            $headers = str_starts_with($from, 'header:') ? $answer->header(substr($from, 7)) : [];
            $value = Placeholders::capturedValue($from, $body, $hasBody, $headers);
            if ($value === null) {
                $kept[] = "{$id}: nothing to capture as {$name} at {$from}";

                continue;
            }
            $placeholders->keep((string) $name, $value);
            $secret = $from === '/setup/otpauthUri' && $body instanceof stdClass && ($body->setup ?? null) instanceof stdClass && is_string($body->setup->secret ?? null) ? $body->setup->secret : null;
            $placeholders->keepSetup((string) $name, $secret, $from === '/setup/otpauthUri');
            $kept[] = [$value, $from, (string) $name];
        }

        return $kept;
    }

    /**
     * Whether `$other` holds a session cookie of its own (D151): one not named `XSRF-TOKEN`
     * whose name and value are not in `$running`.
     */
    private static function hasOwnSession(Jar $other, Jar $running): bool
    {
        $pairs = static fn (Jar $jar): array => $jar->header() === null ? [] : explode('; ', $jar->header());
        $theirs = $pairs($running);
        foreach ($pairs($other) as $pair) {
            if (! str_starts_with($pair, 'XSRF-TOKEN=') && ! in_array($pair, $theirs, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * D153 item 1: `becomes` names an actor the case neither runs nor sends `as` steps as,
     * outside `auth` cases, on a step without `as` or the keys of {@see NOT_WITH_AS}; item 2:
     * after the first change only re-checked calls follow, so a refusal has one cause.
     */
    private static function checkBecomes(ResourceCase $case): void
    {
        $changed = false;
        $running = $case->case->actors ?? null;
        if (! is_array($running)) {
            throw new MalformedCase("{$case->id}: `actors` is not a list");
        }
        $others = array_filter(array_map(static fn (stdClass $step): mixed => $step->as ?? null, $case->steps), is_string(...));
        foreach ($case->steps as $step) {
            $id = is_string($step->id ?? null) ? $step->id : '?';
            if ($changed) {
                foreach (self::NOT_AFTER_BECOMES as $key) {
                    if (property_exists($step, $key)) {
                        throw new MalformedCase("{$case->id}: {$id}: no `{$key}` after a `becomes`");
                    }
                }
            }
            if (! property_exists($step, 'becomes')) {
                continue;
            }
            $profile = $step->becomes;
            if (! is_string($profile)) {
                throw new MalformedCase("{$case->id}: {$id}: `becomes` is not an actor name");
            }
            if (($case->case->subject ?? null) === 'auth') {
                throw new MalformedCase("{$case->id}: {$id}: `becomes` goes in resource cases");
            }
            if (in_array($profile, $running, true) || in_array($profile, $others, true)) {
                throw new MalformedCase("{$case->id}: {$id}: `becomes` names an actor the case runs or sends `as` steps as");
            }
            foreach (['as', ...self::NOT_WITH_AS] as $key) {
                if (property_exists($step, $key)) {
                    throw new MalformedCase("{$case->id}: {$id}: `becomes` goes without `{$key}`");
                }
            }
            $case->actor($profile);
            $changed = true;
        }
    }

    /**
     * The names `as` steps capture (D151), after checking each `as` step: another actor than
     * the running ones, outside `auth` cases, without the keys of {@see NOT_WITH_AS}, and no
     * step using a name before the `as` step that captures it, nor the running actor capturing
     * it too.
     *
     * @param  list<stdClass>  $expected
     * @return list<string>
     */
    private static function capturedByOthers(ResourceCase $case, array $expected): array
    {
        self::checkBecomes($case);
        $names = [];
        $used = [];
        $own = [];
        foreach ($case->steps as $index => $step) {
            $id = is_string($step->id ?? null) ? $step->id : '?';
            array_push($used, ...Placeholders::names($step));
            $captures = ($expected[$index]->capture ?? null) instanceof stdClass ? array_map(strval(...), array_keys(get_object_vars($expected[$index]->capture))) : [];
            if (! property_exists($step, 'as')) {
                array_push($own, ...$captures);

                continue;
            }
            if (! is_string($step->as)) {
                throw new MalformedCase("{$case->id}: {$id}: `as` is not an actor name");
            }
            if (($case->case->subject ?? null) === 'auth' || in_array($step->as, is_array($case->case->actors ?? null) ? $case->case->actors : [], true)) {
                throw new MalformedCase("{$case->id}: {$id}: `as` names an actor the case runs, or goes in an auth case");
            }
            foreach (self::NOT_WITH_AS as $key) {
                if (property_exists($step, $key)) {
                    throw new MalformedCase("{$case->id}: {$id}: `as` goes without `{$key}`");
                }
            }
            foreach ($captures as $name) {
                if (in_array($name, $used, true)) {
                    throw new MalformedCase("{$case->id}: {$id}: {$name} is used before the `as` step that captures it");
                }
                $names[] = $name;
            }
        }
        foreach ($names as $name) {
            if (in_array($name, $own, true)) {
                throw new MalformedCase("{$case->id}: {$name} is captured both by an `as` step and by the running actor");
            }
        }

        return array_values(array_unique($names));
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

    /** @return list<string> */
    private static function sortedKeys(stdClass $object): array
    {
        $keys = array_map(strval(...), array_keys(get_object_vars($object)));
        sort($keys);

        return $keys;
    }
}
