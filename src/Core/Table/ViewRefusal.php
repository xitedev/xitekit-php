<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

use RuntimeException;
use Xite\Xitekit\Core\ValidationError;

/**
 * A refused view body: a body that is not an object or a `default` that is not a boolean
 * (`400`, {@see self::$errors} null), else the `422` messages under `name` and `state`.
 */
final class ViewRefusal extends RuntimeException
{
    private function __construct(public readonly ?ValidationError $errors)
    {
        parent::__construct($errors === null ? 'a malformed view body' : 'an invalid view body');
    }

    public static function malformed(): self
    {
        return new self(null);
    }

    public static function invalid(ValidationError $errors): self
    {
        return new self($errors);
    }
}
