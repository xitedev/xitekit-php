<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

/**
 * The test adapter of an application that runs `auth` cases ({@see AuthCases}): a
 * {@see ResourceBackend} whose {@see ResourceBackend::start()} builds the case's sign-in pages and
 * endpoints from `input.auth` (`login`, `home`, `loginThrottle` ...), with session cookies that
 * are `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/` and end with the browser (D135).
 */
interface AuthBackend extends ResourceBackend
{
    /**
     * Store `$actor` as the application keeps it (D76 item 1): the password hash and, where the
     * case's flows need them, the reset token, the two-factor secret and recovery codes. Runs
     * after {@see ResourceBackend::start()}, at the case clock.
     */
    public function provision(ResourceCase $case, CaseActor $actor): void;
}
