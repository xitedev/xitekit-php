<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

/**
 * What the runner needs from the backend's test setup: a validator for the spec's schemas. It
 * must keep the case schemas' objects closed, so an unknown key fails instead of being ignored
 * (D139); {@see CaseFiles::validatorProblems()} refuses one that does not.
 */
interface CaseChecks
{
    /**
     * Why `$document` (decoded JSON, objects as `stdClass`) is not valid against the spec schema
     * file `$schema` (such as `case.schema.json`), or null when it is.
     */
    public function validate(string $schema, mixed $document): ?string;
}
