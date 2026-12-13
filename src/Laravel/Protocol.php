<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Xite\Xitekit\Core\Validate;

/** The protocol prefix (`/_xk` by default) and the paths under it. */
final class Protocol
{
    /** The header every plain-JSON call under the prefix carries: `X-Xitekit: 1` (D24). */
    public const string HEADER = 'X-Xitekit';

    /** The header a child form's call carries (D73). */
    public const string PARENT_HEADER = 'X-Xitekit-Parent';

    private function __construct() {}

    /** The configured prefix without a trailing `/`, checked as an endpoint path. */
    public static function prefix(): string
    {
        $prefix = config('xitekit.prefix', '/_xk');

        return self::base(is_string($prefix) ? $prefix : '', 'xitekit.prefix');
    }

    /** `$prefix` without its trailing `/`; throws when it is not an endpoint path. */
    public static function base(string $prefix, string $what): string
    {
        $base = str_ends_with($prefix, '/') ? substr($prefix, 0, -1) : $prefix;
        if (! Validate::endpoint($base)) {
            throw new InvalidArgumentException("{$what}: `{$prefix}` is not an endpoint path");
        }

        return $base;
    }

    /** Whether `$path` is `$base` or lies under it. */
    public static function under(string $base, string $path): bool
    {
        return $path === $base || str_starts_with($path, $base.'/');
    }

    /**
     * Whether `$request` is under `$base` as sent or as the router reads it (percent-decoded):
     * `/%5Fxk/table/x` routes to `/_xk/table/x`, so it is guarded too.
     */
    public static function requestUnder(string $base, Request $request): bool
    {
        $path = $request->getPathInfo();

        return self::under($base, $path) || self::under($base, rawurldecode($path));
    }
}
