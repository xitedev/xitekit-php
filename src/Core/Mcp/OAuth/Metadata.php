<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Uri\WhatWg\Url;

/** The RFC 8414 and RFC 9728 documents of the authorization server and the MCP resource. */
final class Metadata
{
    public const string AUTHORIZE_PATH = '/oauth/authorize';

    public const string TOKEN_PATH = '/oauth/token';

    public const string REVOKE_PATH = '/oauth/revoke';

    private const array AUTH_METHODS = ['none', 'client_secret_basic', 'client_secret_post'];

    private function __construct() {}

    /**
     * The authorization server metadata of `$issuer` (canonical, no trailing slash). Client ID
     * metadata documents are always advertised; dynamic registration never is.
     *
     * @return array<string, mixed>
     */
    public static function authorizationServer(string $issuer): array
    {
        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.self::AUTHORIZE_PATH,
            'token_endpoint' => $issuer.self::TOKEN_PATH,
            'revocation_endpoint' => $issuer.self::REVOKE_PATH,
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => self::AUTH_METHODS,
            'revocation_endpoint_auth_methods_supported' => self::AUTH_METHODS,
            'scopes_supported' => ['mcp:read', 'mcp:write', 'mcp:full', 'offline_access'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    /**
     * The protected resource metadata of `$resource` (canonical), served by `$issuer`.
     *
     * @return array<string, mixed>
     */
    public static function protectedResource(string $resource, string $issuer, string $name): array
    {
        return [
            'resource' => $resource,
            'authorization_servers' => [$issuer],
            'scopes_supported' => ['mcp:read'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => $name,
        ];
    }

    /**
     * The well-known URL `$name` of `$base` with its path inserted after the well-known segment
     * (RFC 8414 §3.1, RFC 9728 §3.1); null when `$base` is not an absolute http(s) URL.
     */
    public static function wellKnown(string $base, string $name): ?string
    {
        $url = Url::parse($base);
        if ($url === null || $url->getQuery() !== null || $url->getFragment() !== null || str_contains($base, '?') || str_contains($base, '#')) {
            return null;
        }
        $origin = Uri::origin($url);

        return $origin === 'null' ? null : $origin.'/.well-known/'.$name.rtrim($url->getPath(), '/');
    }
}
