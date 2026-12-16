<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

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

    /**
     * Every mail the backend's mail fake recorded since {@see ResourceBackend::start()}, oldest
     * first, for a case that lists `effects.mail` (D158). Run such a case, and any case with
     * `sameAs` pairs, without the D26 submit limits ({@see ResourceCase::liftsSubmitLimits()}).
     *
     * @return list<SentMail>
     */
    public function sentMail(): array;

    /**
     * D172: change `$actor`'s account between browser sessions as the application itself would:
     * `{change: "password", password}` stores a new password, `{change: "other-sessions"}` ends
     * the actor's other sessions ("log out other sessions"). Both end its remembered devices.
     */
    public function changeAccount(ResourceCase $case, CaseActor $actor, stdClass $change): void;

    /**
     * D111: the one-time codes the backend's sender recorded since {@see ResourceBackend::start()},
     * oldest first: the number and the purpose value (`sign_in`, `sign_up`, `reset`, `change`),
     * never the code, and no notices. Return [] when the application has no phone accounts.
     *
     * @return list<array{string, string}>
     */
    public function sentCodes(): array;
}
