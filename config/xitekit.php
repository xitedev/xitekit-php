<?php

declare(strict_types=1);

// Every default is the safe one (the spec's docs/security.md).
return [
    // The protocol prefix of plain-JSON calls (D24).
    'prefix' => '/_xk',

    // Guest endpoint prefixes under the protocol prefix, besides `{prefix}/auth`, that keep CSRF before the session check
    // (D169), such as a public contact form under `/_xk/public`.
    'guest_prefixes' => [],

    // The Blade view Inertia renders a first visit into.
    'root_view' => 'app',

    // The auth guard (or list of guards) whose signed-in user lets a plain-JSON call reach its
    // handler before the CSRF check; `null` is the default guard.
    'guard' => null,

    // Refuse to serve requests when XitekitServiceProvider::middleware() was not installed.
    'check_install' => true,

    // SecurityHeaders (D74, D133). Leave a key out for its default; `null` switches a header
    // off where that is allowed. `allow` adds CSP sources: [['connect-src', 'ws://localhost:5173']].
    'security_headers' => [
        // 'csp' => SecurityHeadersPolicy::DEFAULT_CSP,
        // 'hsts' => SecurityHeadersPolicy::DEFAULT_HSTS,
        // 'cache_control' => 'no-store, private',
        // 'frame_options' => 'DENY',
        // 'referrer_policy' => 'same-origin',
        // 'permissions_policy' => SecurityHeadersPolicy::DEFAULT_PERMISSIONS_POLICY,
        // Public, content-hashed files only: they are cached for a year as `immutable`.
        // 'static_paths' => ['/build/assets/'],
        // 'static_cache_control' => 'public, max-age=31536000, immutable',
        // 'strengthen' => false,
        // 'allow' => [],
    ],
];
