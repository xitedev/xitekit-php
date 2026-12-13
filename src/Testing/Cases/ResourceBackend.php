<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

/**
 * The test adapter of an application that runs resource cases ({@see ResourceCases::run()}).
 * The runner sends every request through the Laravel HTTP kernel of the running application.
 */
interface ResourceBackend extends CaseChecks
{
    /**
     * Make the running application answer `$case` for the next actor, as a freshly started
     * application would: a fresh database holding `$case->seed()`, empty caches and rate
     * limiters, no session of an earlier actor reachable, and the case's pages and endpoints.
     * The runner calls it once per actor.
     */
    public function start(ResourceCase $case): void;

    /**
     * Sign `$actor` in: the answers in order, whose cookies the runner keeps. The application
     * then answers as `$actor`, with its abilities and attributes. Called again on a `restart`
     * (D126) for a new login session of the same actor: the earlier session stays alive.
     *
     * @return list<Answer>
     */
    public function signIn(ResourceCase $case, CaseActor $actor): array;

    /**
     * D153 `becomes`: give `$actor` (running, signed in) the roles, abilities and attributes of
     * `$profile` through the application's own path for such a change (the call an
     * administrator's change makes), writing the user store only: keep the actor's id, login
     * session, cookies and CSRF token, and never touch sessions, signed-URL or handle stores or
     * caches (a cache goes only where that path drops it in production). An application that
     * ends a user's sessions on such a change has that switched off here.
     */
    public function changeAccess(ResourceCase $case, CaseActor $actor, CaseActor $profile): void;

    /**
     * Every row of `$table` with exactly `$columns` (D104), each an object of text, integer,
     * real or null values, for a case whose expected files list `effects.db`. Called right after
     * {@see start()} (the seeded rows) and after the replay.
     *
     * @param  list<string>  $columns
     * @return list<\stdClass>
     */
    public function tableRows(string $table, array $columns): array;

    /**
     * Every audit entry the application wrote since {@see start()}, oldest first, each as its
     * JSON value (`common.schema.json#/$defs/auditEntry`), for a case whose expected files list
     * `effects.audit` (D139: the complete list, in order).
     *
     * @return list<mixed>
     */
    public function auditEntries(): array;

    /** The application's own origin (`http://localhost`), for `Location` and `Origin` checks. */
    public function origin(): string;
}
