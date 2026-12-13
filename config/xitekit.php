<?php

declare(strict_types=1);

// Every default is the safe one (the spec's docs/security.md).
return [
    // The protocol prefix of plain-JSON calls (D24).
    'prefix' => '/_xk',

    // Guest endpoint prefixes outside `{prefix}/auth` that keep CSRF before the session check
    // (D169), such as a public contact form under `/_xk/public`.
    'guest_prefixes' => [],

    // SecurityHeaders (D74, D133). Leave a key out for its default; `null` switches a header
    // off where that is allowed. `allow` adds CSP sources: [['connect-src', 'ws://localhost:5173']].
    'security_headers' => [
        // 'csp' => SecurityHeadersPolicy::DEFAULT_CSP,
        // 'hsts' => SecurityHeadersPolicy::DEFAULT_HSTS,
        // 'cache_control' => 'no-store, private',
        // 'frame_options' => 'DENY',
        // 'referrer_policy' => 'same-origin',
        // 'permissions_policy' => SecurityHeadersPolicy::DEFAULT_PERMISSIONS_POLICY,
        // 'static_paths' => ['/build/assets/', '/vendor/'],
        // 'static_cache_control' => 'public, max-age=31536000, immutable',
        // 'strengthen' => false,
        // 'allow' => [],
    ],
];
