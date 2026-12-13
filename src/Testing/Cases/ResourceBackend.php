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
     * Make the running application answer `$case`: a fresh database holding `$case->seed()`,
     * and the case's pages and endpoints.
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

    /** The application's own origin (`http://localhost`), for `Location` and `Origin` checks. */
    public function origin(): string;
}
