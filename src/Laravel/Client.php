<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Request;

/** The client class of a request (D48), read from its headers only, in this order. */
enum Client
{
    /** `X-Inertia: true`: a full Inertia visit or a partial reload. */
    case Inertia;

    /** Otherwise `X-Xitekit: 1` (D24): lazy widgets, actions and every other JSON call. */
    case Json;

    /** Otherwise: a browser navigation, a bookmark, a link opened in a new tab. */
    case Document;

    public static function of(Request $request): self
    {
        if (trim((string) $request->headers->get('X-Inertia'), " \t") === 'true') {
            return self::Inertia;
        }
        if (trim((string) $request->headers->get(Protocol::HEADER), " \t") === '1') {
            return self::Json;
        }

        return self::Document;
    }
}
