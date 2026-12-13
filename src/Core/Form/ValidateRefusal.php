<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

/** Why a form endpoint refuses a request body before reading any record. */
enum ValidateRefusal
{
    /** Not the shape of the request: answer 400. */
    case Malformed;

    /** The shape is right but `key` names no record: answer 404, as for an unknown record. */
    case UnknownRecord;
}
