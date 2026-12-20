<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Mcp\McpServer;

/**
 * An MCP token is accepted by the MCP endpoint only, never by another guard (D243 item 2): a
 * request elsewhere that presents one, in any Authorization scheme (bearer, token, basic user
 * or password), in the query or in a top-level token input, answers a bare `401` before
 * routing, so no API guard, session or handler sees it. Custom headers (`X-Api-Key`) and nested
 * inputs are not scanned: an app guard reading those refuses `xkmcp_` itself. Global middleware.
 */
final class RefuseMcpTokens
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! McpServer::isEndpoint($request->getPathInfo()) && self::presents($request)) {
            $refusal = new JsonResponse(['message' => 'Unauthenticated.'], 401);
            ExactHeaderBag::cacheControl($refusal, 'no-store');

            return $refusal;
        }
        $response = $next($request);
        assert($response instanceof Response);

        return $response;
    }

    /** Inputs that token guards read (Laravel's `token` guard, Sanctum-style clients). */
    private const array TOKEN_INPUTS = ['api_token', 'access_token', 'token'];

    private static function presents(Request $request): bool
    {
        foreach ($request->headers->all('authorization') as $value) {
            if (is_string($value) && stripos($value, 'xkmcp_') !== false) {
                return true;
            }
        }
        foreach ([$request->getUser(), $request->getPassword()] as $value) {
            if (is_string($value) && stripos($value, 'xkmcp_') !== false) {
                return true;
            }
        }
        $query = $request->server->get('QUERY_STRING');
        if (is_string($query) && stripos(rawurldecode($query), 'xkmcp_') !== false) {
            return true;
        }
        if (McpServer::isRevocation($request)) {
            return false;
        }
        // all(), never get(): a non-scalar input must not turn every route into a 400.
        $inputs = $request->isJson() ? $request->json()->all() : $request->request->all();
        foreach (self::TOKEN_INPUTS as $name) {
            $value = $inputs[$name] ?? null;
            if (is_string($value) && stripos($value, 'xkmcp_') !== false) {
                return true;
            }
        }

        return false;
    }
}
