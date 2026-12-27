<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core;

/**
 * The xitekit-spec version this package conforms to (spec.lock).
 */
final class Spec
{
    public const string VERSION = '1.11.0';

    /** The contract generation marker `$v` of the payloads (D98). */
    public const int SCHEMA_VERSION = 1;

    private function __construct() {}
}
