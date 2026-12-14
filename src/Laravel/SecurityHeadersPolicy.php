<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use InvalidArgumentException;
use Xite\Xitekit\Core\Http\Csp;

/**
 * The headers {@see Http\Middleware\SecurityHeaders} sends (XIT-154, D74, D133), secure by
 * default. Every value is checked when it is set: an invalid value throws at start-up, not on a
 * request. Build it from `config('xitekit.security_headers')` with {@see fromConfig()}.
 */
final readonly class SecurityHeadersPolicy
{
    /**
     * The default Content Security Policy; `{nonce}` is replaced by the request's nonce. Scripts
     * run only with the nonce (`'strict-dynamic'` lets them load their chunks); styles allow
     * `'unsafe-inline'` (Inertia's progress bar and component libraries inject `<style>`, which
     * cannot run code); images from any HTTPS origin; no plugins, no `<base>`, no framing, forms
     * post only to this origin.
     */
    public const string DEFAULT_CSP = "default-src 'self'; "
        ."script-src 'self' 'nonce-{nonce}' 'strict-dynamic'; "
        ."style-src 'self' 'unsafe-inline'; "
        ."img-src 'self' data: blob: https:; "
        ."font-src 'self' data:; "
        ."connect-src 'self'; "
        ."object-src 'none'; "
        ."base-uri 'none'; "
        ."form-action 'self'; "
        ."frame-ancestors 'none'";

    /** Two years, subdomains included, no preload. */
    public const string DEFAULT_HSTS = 'max-age=63072000; includeSubDomains';

    public const string DEFAULT_PERMISSIONS_POLICY = 'camera=(), microphone=(), geolocation=(), payment=(), usb=()';

    /**
     * Vite's content-hashed build files. Every listed path must hold only public files whose
     * name changes with their content: they are cached for a year as `immutable`.
     */
    public const array DEFAULT_STATIC_PATHS = ['/build/assets/'];

    public const string DEFAULT_STATIC_CACHE_CONTROL = 'public, max-age=31536000, immutable';

    public const string DEFAULT_CACHE_CONTROL = 'no-store, private';

    private const array CONFIG_KEYS = ['csp', 'hsts', 'cache_control', 'frame_options', 'referrer_policy',
        'permissions_policy', 'static_paths', 'static_cache_control', 'strengthen', 'allow'];

    private const array REFERRER_POLICIES = ['no-referrer', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin'];

    /** @param list<string> $staticPaths */
    public function __construct(
        public ?string $csp = self::DEFAULT_CSP,
        public ?string $hsts = self::DEFAULT_HSTS,
        public string $cacheControl = self::DEFAULT_CACHE_CONTROL,
        public ?string $frameOptions = 'DENY',
        public string $referrerPolicy = 'same-origin',
        public ?string $permissionsPolicy = self::DEFAULT_PERMISSIONS_POLICY,
        public array $staticPaths = self::DEFAULT_STATIC_PATHS,
        public ?string $staticCacheControl = self::DEFAULT_STATIC_CACHE_CONTROL,
        public bool $strengthen = false,
    ) {
        foreach ([$csp, $hsts, $cacheControl, $frameOptions, $permissionsPolicy, $staticCacheControl] as $value) {
            if ($value !== null) {
                self::checked($value);
            }
        }
        if ($csp !== null) {
            if (! str_contains($csp, '{nonce}')) {
                throw new InvalidArgumentException('SecurityHeaders: the CSP has no `{nonce}` source');
            }
            $problems = Csp::strictProblems(str_replace('{nonce}', 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', $csp));
            if ($problems !== []) {
                throw new InvalidArgumentException('SecurityHeaders: the CSP is not strict: '.implode('; ', $problems));
            }
        }
        if ($frameOptions !== null && ! in_array($frameOptions, ['DENY', 'SAMEORIGIN'], true)) {
            throw new InvalidArgumentException("SecurityHeaders: X-Frame-Options `{$frameOptions}` is not DENY or SAMEORIGIN");
        }
        if (! self::hasDirective(self::directives($cacheControl, ','), 'no-store')) {
            throw new InvalidArgumentException("SecurityHeaders: Cache-Control `{$cacheControl}` has no `no-store`");
        }
        if (! in_array($referrerPolicy, self::REFERRER_POLICIES, true)) {
            throw new InvalidArgumentException("SecurityHeaders: Referrer-Policy `{$referrerPolicy}` is weaker than strict-origin-when-cross-origin");
        }
        foreach ($staticPaths as $prefix) {
            if (! str_starts_with($prefix, '/') || $prefix === '/' || ! self::plainPath($prefix)) {
                throw new InvalidArgumentException("SecurityHeaders: static path `{$prefix}` must start with `/`, not be `/`, and contain no `..`, `//`, `\\` or `%`");
            }
        }
    }

    /**
     * The policy of `config('xitekit.security_headers')`: each key overrides its default, `null`
     * switches a header off where that is allowed; `allow` is a list of `[directive, source]`
     * pairs added to the CSP.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        foreach (array_keys($config) as $key) {
            if (! in_array($key, self::CONFIG_KEYS, true)) {
                throw new InvalidArgumentException("xitekit.security_headers.{$key} is not a setting");
            }
        }
        $strengthen = $config['strengthen'] ?? false;
        if (! is_bool($strengthen)) {
            throw new InvalidArgumentException('xitekit.security_headers.strengthen must be true or false');
        }
        $string = static function (string $key, ?string $default, bool $nullable = true) use ($config): ?string {
            if (! array_key_exists($key, $config)) {
                return $default;
            }
            $value = $config[$key];
            if ($value === null && $nullable) {
                return null;
            }
            if (! is_string($value)) {
                throw new InvalidArgumentException("xitekit.security_headers.{$key} must be a string".($nullable ? ' or null' : ''));
            }

            return $value;
        };
        $paths = $config['static_paths'] ?? self::DEFAULT_STATIC_PATHS;
        if (! is_array($paths) || ! array_is_list($paths)) {
            throw new InvalidArgumentException('xitekit.security_headers.static_paths must be a list of strings');
        }
        $paths = array_map(static fn (mixed $path): string => is_string($path)
            ? $path
            : throw new InvalidArgumentException('xitekit.security_headers.static_paths must be a list of strings'), $paths);
        $policy = new self(
            csp: $string('csp', self::DEFAULT_CSP),
            hsts: $string('hsts', self::DEFAULT_HSTS),
            cacheControl: (string) $string('cache_control', self::DEFAULT_CACHE_CONTROL, false),
            frameOptions: $string('frame_options', 'DENY'),
            referrerPolicy: (string) $string('referrer_policy', 'same-origin', false),
            permissionsPolicy: $string('permissions_policy', self::DEFAULT_PERMISSIONS_POLICY),
            staticPaths: $paths,
            staticCacheControl: $string('static_cache_control', self::DEFAULT_STATIC_CACHE_CONTROL),
            strengthen: $strengthen,
        );
        $allow = $config['allow'] ?? [];
        if (! is_array($allow)) {
            throw new InvalidArgumentException('xitekit.security_headers.allow must be a list of [directive, source] pairs');
        }
        foreach ($allow as $pair) {
            if (! is_array($pair) || count($pair) !== 2 || ! is_string($pair[0] ?? null) || ! is_string($pair[1] ?? null)) {
                throw new InvalidArgumentException('xitekit.security_headers.allow must be a list of [directive, source] pairs');
            }
            $policy = $policy->allow($pair[0], $pair[1]);
        }

        return $policy;
    }

    /**
     * `$source` added to the CSP directive `$directive` (`img-src`, `connect-src`, ...), the
     * directive added when the policy has none.
     */
    public function allow(string $directive, string $source): self
    {
        if ($this->csp === null) {
            throw new InvalidArgumentException('SecurityHeaders::allow needs a CSP');
        }
        if (preg_match('/^[a-z-]+$/D', $directive) !== 1 || preg_match('/^[\x21-\x2B\x2D-\x3A\x3C-\x7E]+$/D', $source) !== 1) {
            throw new InvalidArgumentException("SecurityHeaders::allow: `{$directive} {$source}` is not a directive and one source");
        }
        $found = false;
        $parts = [];
        foreach (explode(';', $this->csp) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if ((preg_split('/\s+/', $part) ?: [''])[0] === $directive) {
                $found = true;
                $part .= ' '.$source;
            }
            $parts[] = $part;
        }
        if (! $found) {
            $parts[] = $directive.' '.$source;
        }

        return new self(implode('; ', $parts), $this->hsts, $this->cacheControl, $this->frameOptions, $this->referrerPolicy,
            $this->permissionsPolicy, $this->staticPaths, $this->staticCacheControl, $this->strengthen);
    }

    /**
     * The headers to send, the nonce put into the CSP.
     *
     * @return list<array{string, string}>
     */
    public function headers(?string $nonce): array
    {
        $csp = $this->csp !== null && $nonce !== null ? str_replace('{nonce}', $nonce, $this->csp) : null;
        $headers = [];
        foreach ([
            'content-security-policy' => $csp,
            'cache-control' => $this->cacheControl,
            'x-frame-options' => $this->frameOptions,
            'x-content-type-options' => 'nosniff',
            'referrer-policy' => $this->referrerPolicy,
            'cross-origin-opener-policy' => 'same-origin',
            'permissions-policy' => $this->permissionsPolicy,
            'strict-transport-security' => $this->hsts,
        ] as $name => $value) {
            if ($value !== null) {
                $headers[] = [$name, $value];
            }
        }

        return $headers;
    }

    /** Whether `$path` (as sent) asks for a static file under one of the static prefixes. */
    public function isStaticPath(string $path): bool
    {
        if (! self::plainPath($path)) {
            return false;
        }
        foreach ($this->staticPaths as $prefix) {
            if (str_ends_with($prefix, '/') ? str_starts_with($path, $prefix) : $path === $prefix) {
                return true;
            }
        }

        return false;
    }

    /**
     * What strengthen mode does with the values already set for `$name` (in order), given this
     * policy's value `$ours`: `keep`, `replace` or `add`.
     *
     * @param  non-empty-list<string>  $existing
     */
    public static function strengthen(string $name, array $existing, string $ours): string
    {
        $joined = implode(', ', $existing);
        $replaceIf = static fn (bool $weaker): string => $weaker ? 'replace' : 'keep';

        return match ($name) {
            // A served upload's sandbox policy allows nothing: a page policy beside it adds nothing.
            'content-security-policy' => in_array($ours, $existing, true) || $existing === [Untrusted::FILE_CSP] ? 'keep' : 'add',
            'cache-control' => (static function () use ($joined, $replaceIf): string {
                $set = self::directives($joined, ',');

                return $replaceIf(! self::hasDirective($set, 'no-store')
                    && ! (self::hasDirective($set, 'private') && self::hasDirective($set, 'max-age') && ! self::hasDirective($set, 'public')));
            })(),
            'x-frame-options' => $replaceIf(count($existing) > 1 || self::rank($ours, ['deny', 'sameorigin']) < self::rank($joined, ['deny', 'sameorigin'])),
            'referrer-policy' => $replaceIf(self::rank($ours, self::REFERRER_POLICIES) < self::rank($joined, self::REFERRER_POLICIES)),
            'cross-origin-opener-policy' => $replaceIf(count($existing) > 1
                || self::rank($ours, ['same-origin', 'same-origin-allow-popups']) < self::rank($joined, ['same-origin', 'same-origin-allow-popups'])),
            // A browser honours only the first HSTS header.
            'strict-transport-security' => (static function () use ($existing, $ours, $replaceIf): string {
                $set = self::directives($existing[0], ';');
                $wanted = self::directives($ours, ';');

                return $replaceIf(count($existing) > 1
                    || self::maxAge($set) < self::maxAge($wanted)
                    || (self::hasDirective($wanted, 'includesubdomains') && ! self::hasDirective($set, 'includesubdomains')));
            })(),
            'permissions-policy' => $replaceIf(! array_all(self::permissions($ours), static fn (string $pair): bool => in_array($pair, self::permissions($joined), true))),
            default => 'replace',
        };
    }

    /**
     * @param  non-empty-string  $separator
     * @return list<string> the directives of a header value, lowercased, split on `$separator`
     */
    public static function directives(string $value, string $separator): array
    {
        $out = [];
        foreach (explode($separator, $value) as $directive) {
            $directive = strtolower(trim($directive));
            if ($directive !== '') {
                $out[] = $directive;
            }
        }

        return $out;
    }

    /** @param list<string> $directives */
    public static function hasDirective(array $directives, string $name): bool
    {
        foreach ($directives as $directive) {
            if (trim(explode('=', $directive, 2)[0]) === $name) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $directives */
    private static function maxAge(array $directives): int
    {
        foreach ($directives as $directive) {
            if (str_contains($directive, '=')) {
                [$name, $value] = explode('=', $directive, 2);
                if (trim($name) === 'max-age') {
                    $value = trim(trim($value), '"');

                    return preg_match('/^[0-9]{1,18}$/D', $value) === 1 ? (int) $value : 0;
                }
            }
        }

        return 0;
    }

    /**
     * Rank of a value from the strongest down; anything unknown is the weakest. A comma-separated
     * fallback list counts by its last known token; parameters after `;` are ignored.
     *
     * @param  list<string>  $strongestFirst
     */
    private static function rank(string $value, array $strongestFirst): int
    {
        foreach (array_reverse(explode(',', $value)) as $token) {
            $token = strtolower(trim(explode(';', $token, 2)[0]));
            $position = array_search($token, $strongestFirst, true);
            if ($position !== false) {
                return $position;
            }
        }

        return count($strongestFirst);
    }

    /** @return list<string> `name=allowlist` pairs of a `Permissions-Policy`, whitespace removed */
    private static function permissions(string $value): array
    {
        $out = [];
        foreach (explode(',', $value) as $pair) {
            $pair = strtolower((string) preg_replace('/\s+/', '', $pair));
            if ($pair !== '') {
                $out[] = $pair;
            }
        }

        return $out;
    }

    private static function plainPath(string $path): bool
    {
        return ! str_contains($path, '..') && ! str_contains($path, '//') && ! str_contains($path, '\\') && ! str_contains($path, '%');
    }

    /** A header value: visible ASCII, SP and HTAB only (no line break can split the header). */
    private static function checked(string $value): void
    {
        if (preg_match('/^[\x20-\x7E\t]*$/D', $value) !== 1) {
            throw new InvalidArgumentException("SecurityHeaders: `{$value}` is not a valid header value");
        }
    }
}
