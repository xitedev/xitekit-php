<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The route actions of {@see McpServer::routes()} and {@see McpServer::oauthRoutes()}: a
 * controller without dependencies (route caching works), serving the `McpServer` the
 * application bound, or a bare `404` when it bound none.
 */
final class McpRoutes
{
    public function serve(Request $request): Response
    {
        return self::server()->handle($request);
    }

    public function methodNotAllowed(): Response
    {
        return McpServer::methodNotAllowed();
    }

    public function authorizationServerMetadata(): Response
    {
        return self::server()->oauth()->authorizationServerMetadata();
    }

    public function protectedResourceMetadata(): Response
    {
        return self::server()->oauth()->protectedResourceMetadata();
    }

    public function oauthToken(Request $request): Response
    {
        return self::server()->oauth()->token($request);
    }

    public function oauthRevoke(Request $request): Response
    {
        return self::server()->oauth()->revoke($request);
    }

    private static function server(): McpServer
    {
        if (! app()->bound(McpServer::class)) {
            abort(404);
        }

        return app(McpServer::class);
    }
}
