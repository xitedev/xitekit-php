<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Mcp\TokenKind;
use Xite\Xitekit\Core\Secret;

/**
 * A token request: `authorization_code` (code, redirect URI, well-formed PKCE verifier) or
 * `refresh_token` (the token, and the level `scope` names, if any: what the client asked, not
 * yet capped; the application refuses one above the grant's level with `invalid_scope`). The code, the
 * verifier and the refresh token live in {@see Secret}s.
 */
final readonly class TokenRequest
{
    /** The longest code, refresh token or revoked token accepted. */
    public const int MAX_TOKEN_BYTES = 256;

    /**
     * @param  Secret<string>  $token  the code or the refresh token
     * @param  Secret<string>|null  $codeVerifier
     */
    private function __construct(
        public bool $refresh,
        public Secret $token,
        public ?string $redirectUri,
        public ?Secret $codeVerifier,
        public ?McpLevel $requestedLevel,
    ) {}

    /**
     * @throws OAuthError `unsupported_grant_type`, `invalid_request`, `invalid_grant` (a token
     *                    too long) or `invalid_target` (a `resource` that is not ours)
     */
    public static function parse(Params $params, string $resource, bool $allowHttp = false): self
    {
        $presented = $params->one('resource');
        if ($presented !== null && ! Uri::sameResource($resource, $presented, $allowHttp)) {
            throw new OAuthError(OAuthErrorCode::InvalidTarget, 'the resource is not served here');
        }
        $token = static function (string $name, string $missing) use ($params): Secret {
            $value = $params->one($name) ?? throw OAuthError::invalidRequest($missing);
            if (strlen($value) > self::MAX_TOKEN_BYTES) {
                throw OAuthError::invalidGrant('the grant is invalid');
            }

            return new Secret($value);
        };
        $grant = $params->one('grant_type');

        return match ($grant) {
            'authorization_code' => self::code($params, $token('code', 'code is required')),
            'refresh_token' => new self(true, $token('refresh_token', 'refresh_token is required'), null, null, ($scope = $params->one('scope')) === null ? null : McpLevel::fromScopes($scope)),
            null => throw OAuthError::invalidRequest('grant_type is required'),
            default => throw new OAuthError(OAuthErrorCode::UnsupportedGrantType, 'only authorization_code and refresh_token are supported'),
        };
    }

    /**
     * What a revocation request names (RFC 7009): an access or refresh token whose grant to end
     * when it belongs to the client, or null for anything we did not issue there (answer `200`
     * and do nothing). The hint is ignored: a token's prefix says what it is.
     *
     * @return Secret<string>|null
     *
     * @throws OAuthError `invalid_request` (missing or repeated `token`); `unsupported_token_type`
     *                    for a personal token (revoked in the profile only)
     */
    public static function revoked(Params $params): ?Secret
    {
        $params->one('token_type_hint');
        $token = $params->one('token') ?? throw OAuthError::invalidRequest('token is required');
        $kind = TokenKind::ofSecret($token);
        if ($kind === TokenKind::Personal) {
            throw new OAuthError(OAuthErrorCode::UnsupportedTokenType, 'personal tokens are revoked in the profile');
        }

        return $kind !== null && strlen($token) <= self::MAX_TOKEN_BYTES ? new Secret($token) : null;
    }

    /** @param Secret<string> $code */
    private static function code(Params $params, Secret $code): self
    {
        $redirect = $params->one('redirect_uri') ?? throw OAuthError::invalidRequest('redirect_uri is required');
        $verifier = $params->one('code_verifier');
        if ($verifier === null || ! Pkce::isWellFormed($verifier)) {
            throw OAuthError::invalidRequest('code_verifier is missing or malformed');
        }

        return new self(false, $code, $redirect, new Secret($verifier), null);
    }
}
