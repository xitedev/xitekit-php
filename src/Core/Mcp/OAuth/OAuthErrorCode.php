<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

/** An OAuth error code (RFC 6749, RFC 7009, RFC 8707). */
enum OAuthErrorCode: string
{
    case InvalidRequest = 'invalid_request';
    case InvalidClient = 'invalid_client';
    case InvalidGrant = 'invalid_grant';
    case UnauthorizedClient = 'unauthorized_client';
    case UnsupportedGrantType = 'unsupported_grant_type';
    case UnsupportedResponseType = 'unsupported_response_type';
    case UnsupportedTokenType = 'unsupported_token_type';
    case InvalidScope = 'invalid_scope';
    case InvalidTarget = 'invalid_target';
    case AccessDenied = 'access_denied';
    case ServerError = 'server_error';
    case TemporarilyUnavailable = 'temporarily_unavailable';
}
