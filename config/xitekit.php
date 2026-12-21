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

    // The idle-session window (D161): a login session ends after `minutes` (1 to 1440) without a
    // request that extends it; `null` keeps it off. Refreshing widget URLs never extend it: list
    // them in `passive_paths` (a path ending in `/` covers its subtree) or put the route behind
    // the `xitekit.passive` middleware. The notifications poll, `GET {prefix}/session` and
    // `channel_auth` (`null` when there is none) are always passive (D244). `warn_seconds` (30 to
    // 600, `null` = the renderer's 120) is how long before the end IdleTimeout::sessionSettings()
    // asks the renderer to warn. Turning the window on signs out every open session at its next
    // background request (no last-activity mark yet).
    'idle' => [
        'minutes' => null,
        'login' => '/login',
        'passive_paths' => [],
        'keep_remember_me' => false,
        'warn_seconds' => null,
        'channel_auth' => '/broadcasting/auth',
    ],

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

    // The MCP server (D243): the path of its endpoint, which McpServer::routes() registers and
    // RefuseMcpTokens lets MCP tokens reach; it must be the path of McpApp::mcpUrl(). `null`
    // (the default) keeps MCP off: every MCP token is refused everywhere.
    'mcp' => [
        'path' => null,
        // The issuer's path, under which /oauth/token and /oauth/revoke live: `null` takes the
        // MCP path without its last `/mcp` segment, as McpAppDefaults::issuer() does.
        'oauth_path' => null,
    ],

    // `php artisan xitekit:columns` (XIT-571): where the column enums go. `null` path:
    // app/Xitekit/Columns.
    'columns' => [
        'path' => null,
        'namespace' => 'App\\Xitekit\\Columns',
    ],
];
