<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

/**
 * Replays `auth` cases against a running Laravel application, as {@see ResourceCases} replays
 * resource cases: once per actor, in a fresh application state with the actor provisioned
 * ({@see AuthBackend::provision()}), from a guest session unless the case starts signed in.
 *
 * Beyond the resource runner: `restart` is a browser restart (only persistent cookies stay),
 * `setCookies: "strict"` checks every `Set-Cookie` line of the answer (D135), and `effects.db`
 * compares only the rows it lists, `headAs` (D196) and `pageTitle` (D177) check the challenge
 * page, and a `factor` step sends the code the case wrote for its clock, or with `factor.uri`
 * the code of a setup it captured (D155). Text messages, `account`, `deviceOf` and
 * `rememberDevice` break the case with
 * {@see MalformedCase} until the task that needs them ports them from the reference runner.
 */
final class AuthCases
{
    private function __construct() {}

    /**
     * Replays the case in `$dir` and returns every problem, each led by its actor; throws
     * {@see MalformedCase} when the case files are broken.
     *
     * @return list<string>
     */
    public static function problems(AuthBackend $backend, string $dir): array
    {
        CaseFiles::assertValid($backend, $dir);

        return ResourceCases::run($backend, ResourceCase::loadAuth($dir));
    }

    /** Replays the case in `$dir` and throws with the report when anything differs. */
    public static function assertPasses(AuthBackend $backend, string $dir): void
    {
        $problems = self::problems($backend, $dir);
        if ($problems !== []) {
            $case = ResourceCase::loadAuth($dir);

            throw new CaseFailed(CaseFiles::report($case->id, $case->case, $problems));
        }
    }
}
