<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Table;

/** Why a `POST {endpoint}/buttons/{key}` call runs no command (D39). */
enum ButtonRefusal
{
    /** No row or global `action` of the key is sent to the actor: `404`. */
    case NotFound;

    /** Only a row command has the key and the body names no row: `422` under `rowKey`. */
    case RowKeyMissing;
}
