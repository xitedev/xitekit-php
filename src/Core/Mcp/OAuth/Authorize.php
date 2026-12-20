<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

use Xite\Xitekit\Core\Auth\McpLevel;

/** The authorization request in two stages (D243 item 3). */
final class Authorize
{
    public const int MAX_CLIENT_ID_BYTES = 512;

    public const int MAX_REDIRECT_BYTES = 1024;

    public const int MAX_STATE_BYTES = 1024;

    private function __construct() {}

    /**
     * Stage 1: the client id and the redirect URI (required: every MCP client sends it, and a
     * default would hide a mismatch). A refusal (a {@see PageError}, or a
     * {@see RedirectRefusal} for a redirect URI that breaks the profile) is an error page, never
     * a redirect.
     */
    public static function clientAndRedirect(Params $params): ClientAndRedirect|PageError|RedirectRefusal
    {
        try {
            $clientId = $params->one('client_id');
            $redirectUri = $params->one('redirect_uri');
        } catch (OAuthError) {
            return PageError::Malformed;
        }
        if ($clientId === null || strlen($clientId) > self::MAX_CLIENT_ID_BYTES) {
            return PageError::Client;
        }
        if ($redirectUri === null || strlen($redirectUri) > self::MAX_REDIRECT_BYTES) {
            return PageError::MissingRedirect;
        }
        $redirect = Uri::checkRedirect($redirectUri);

        return $redirect instanceof Redirect ? new ClientAndRedirect($clientId, $redirect) : $redirect;
    }

    /**
     * Whether the stage-1 redirect URI is one of `$registered`, the redirect URIs of the client
     * the application found for the client id ({@see Uri::redirectMatches()}). A refusal is an
     * error page, never a redirect.
     *
     * @param  list<string>  $registered
     */
    public static function match(ClientAndRedirect $request, array $registered): MatchedRedirect|PageError
    {
        return MatchedRedirect::match($request, $registered);
    }

    /**
     * Stage 2: the rest of the request for the matched client and redirect URI. `$resource` is
     * our canonical resource.
     *
     * @throws AuthorizeError redirect it to the client
     */
    public static function validate(Params $params, MatchedRedirect $matched, string $resource, bool $allowHttp = false): AuthorizeRequest
    {
        // A state that cannot be read (repeated or too long) is not echoed.
        try {
            $state = $params->one('state');
        } catch (OAuthError $error) {
            throw new AuthorizeError($error, null);
        }
        if ($state !== null && strlen($state) > self::MAX_STATE_BYTES) {
            throw new AuthorizeError(OAuthError::invalidRequest('state is too long'), null);
        }
        $fail = static fn (OAuthError $error): AuthorizeError => new AuthorizeError($error, $state);
        $one = static function (string $name) use ($params, $fail): ?string {
            try {
                return $params->one($name);
            } catch (OAuthError $error) {
                throw $fail($error);
            }
        };
        if ($params->has('request') || $params->has('request_uri')) {
            throw $fail(OAuthError::invalidRequest('request objects are not supported'));
        }
        $responseType = $one('response_type');
        if ($responseType === null) {
            throw $fail(OAuthError::invalidRequest('response_type is required'));
        }
        if ($responseType !== 'code') {
            throw $fail(new OAuthError(OAuthErrorCode::UnsupportedResponseType, 'only response_type=code is supported'));
        }
        $mode = $one('response_mode');
        if ($mode !== null && $mode !== 'query') {
            throw $fail(OAuthError::invalidRequest('only response_mode=query is supported'));
        }
        $challenge = $one('code_challenge') ?? throw $fail(OAuthError::invalidRequest('code_challenge is required'));
        if ($one('code_challenge_method') !== 'S256') {
            throw $fail(OAuthError::invalidRequest('code_challenge_method must be S256'));
        }
        if (! Pkce::isWellFormedChallenge($challenge)) {
            throw $fail(OAuthError::invalidRequest('code_challenge is malformed'));
        }
        $presented = $one('resource');
        if ($presented !== null && ! Uri::sameResource($resource, $presented, $allowHttp)) {
            throw $fail(new OAuthError(OAuthErrorCode::InvalidTarget, 'the resource is not served here'));
        }
        $scope = $one('scope');
        $requested = ($scope === null ? null : McpLevel::fromScopes($scope)) ?? McpLevel::Read;

        return new AuthorizeRequest($matched->clientId, $matched->redirect->text(), $challenge, $state, $resource, $requested);
    }

    /** `redirect_uri?code&state&iss` (RFC 9207). */
    public static function codeRedirect(Redirect $redirect, #[\SensitiveParameter] string $code, ?string $state, string $issuer): string
    {
        $params = [['code', $code]];
        if ($state !== null) {
            $params[] = ['state', $state];
        }
        $params[] = ['iss', $issuer];

        return $redirect->withQuery($params);
    }

    /** `redirect_uri?error&error_description&state&iss`. */
    public static function errorRedirect(Redirect $redirect, OAuthError $error, ?string $state, string $issuer): string
    {
        $params = [['error', $error->error->value], ['error_description', $error->description]];
        if ($state !== null) {
            $params[] = ['state', $state];
        }
        $params[] = ['iss', $issuer];

        return $redirect->withQuery($params);
    }
}
