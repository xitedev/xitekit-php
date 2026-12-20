<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Mcp\OAuth\Authorize;
use Xite\Xitekit\Core\Mcp\OAuth\AuthorizeError;
use Xite\Xitekit\Core\Mcp\OAuth\AuthorizeRequest;
use Xite\Xitekit\Core\Mcp\OAuth\ClientAndRedirect;
use Xite\Xitekit\Core\Mcp\OAuth\ClientCredentials;
use Xite\Xitekit\Core\Mcp\OAuth\ClientDocument;
use Xite\Xitekit\Core\Mcp\OAuth\DocumentRefusal;
use Xite\Xitekit\Core\Mcp\OAuth\Ip;
use Xite\Xitekit\Core\Mcp\OAuth\MatchedRedirect;
use Xite\Xitekit\Core\Mcp\OAuth\Metadata;
use Xite\Xitekit\Core\Mcp\OAuth\OAuthError;
use Xite\Xitekit\Core\Mcp\OAuth\OAuthErrorCode;
use Xite\Xitekit\Core\Mcp\OAuth\PageError;
use Xite\Xitekit\Core\Mcp\OAuth\Params;
use Xite\Xitekit\Core\Mcp\OAuth\Pkce;
use Xite\Xitekit\Core\Mcp\OAuth\Redirect;
use Xite\Xitekit\Core\Mcp\OAuth\RedirectRefusal;
use Xite\Xitekit\Core\Mcp\OAuth\TokenRequest;
use Xite\Xitekit\Core\Mcp\OAuth\TokenResponse;
use Xite\Xitekit\Core\Mcp\OAuth\Uri;

const OAUTH_RESOURCE = 'https://app.example.com/mcp';
const OAUTH_VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
const OAUTH_CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
const OAUTH_CIMD = 'https://agent.example.com/oauth/client.json';

function oauthCode(callable $run): OAuthErrorCode
{
    try {
        $run();
    } catch (OAuthError $error) {
        return $error->error;
    }
    throw new RuntimeException('no OAuth error');
}

function authorizeQuery(string $extra = ''): string
{
    return 'client_id=https%3A%2F%2Fclaude.ai%2Fmeta&redirect_uri=https%3A%2F%2Fclaude.ai%2Fcb'
        .'&response_type=code&code_challenge='.OAUTH_CHALLENGE.'&code_challenge_method=S256&state=st'.$extra;
}

function authorizeRun(string $raw): AuthorizeRequest
{
    $params = Params::parse($raw);
    $matched = Authorize::clientAndRedirect($params);
    assert($matched instanceof ClientAndRedirect);
    $checked = Authorize::match($matched, ['https://claude.ai/cb']);
    assert($checked instanceof MatchedRedirect);

    return Authorize::validate($params, $checked, OAUTH_RESOURCE);
}

function authorizeRefusal(string $raw): AuthorizeError
{
    try {
        authorizeRun($raw);
    } catch (AuthorizeError $error) {
        return $error;
    }
    throw new RuntimeException('no refusal');
}

/** @param array<string, mixed> $extra */
function cimdBody(array $extra = []): string
{
    return json_encode([
        'client_id' => OAUTH_CIMD,
        'client_name' => 'Agent',
        'redirect_uris' => ['https://agent.example.com/cb', 'http://127.0.0.1/cb'],
        ...$extra,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

it('reads one value per name', function (): void {
    $params = Params::parse('a=1&b=&c=x%20y&d=1&d=2');
    expect($params->one('a'))->toBe('1')
        ->and($params->one('b'))->toBeNull()
        ->and($params->has('b'))->toBeTrue()
        ->and($params->one('c'))->toBe('x y')
        ->and(oauthCode(fn () => $params->one('d')))->toBe(OAuthErrorCode::InvalidRequest)
        ->and($params->one('e'))->toBeNull()
        ->and(oauthCode(fn () => Params::parse('a=1&a=')->one('a')))->toBe(OAuthErrorCode::InvalidRequest)
        ->and(Params::parse('a=x+y%2B')->one('a'))->toBe('x y+');
    foreach ([str_repeat('a', Params::MAX_BYTES + 1), 'state=%FF', 'state=%ZZ', 'state=%00'] as $bad) {
        expect(oauthCode(fn () => Params::parse($bad)))->toBe(OAuthErrorCode::InvalidRequest);
    }
});

it('checks PKCE with the RFC 7636 vector', function (): void {
    expect(Pkce::challengeOf(OAUTH_VERIFIER))->toBe(OAUTH_CHALLENGE)
        ->and(Pkce::verify(OAUTH_VERIFIER, OAUTH_CHALLENGE))->toBeTrue()
        ->and(Pkce::verify(OAUTH_VERIFIER.'x', OAUTH_CHALLENGE))->toBeFalse()
        ->and(Pkce::verify('short', Pkce::challengeOf('short')))->toBeFalse()
        ->and(Pkce::isWellFormed(str_repeat('a', 43)))->toBeTrue()
        ->and(Pkce::isWellFormed(str_repeat('a', 42)))->toBeFalse()
        ->and(Pkce::isWellFormed(str_repeat('a', 129)))->toBeFalse()
        ->and(Pkce::isWellFormed(str_repeat('a', 42).'+'))->toBeFalse()
        ->and(Pkce::isWellFormedChallenge(OAUTH_CHALLENGE))->toBeTrue()
        ->and(Pkce::isWellFormedChallenge('short'))->toBeFalse();
});

it('passes only global unicast addresses', function (): void {
    foreach (['1.1.1.1', '8.8.8.8', '160.79.104.10', '2606:4700::1111', '2a00:1450::1'] as $public) {
        expect(Ip::isGlobalUnicast($public))->toBeTrue($public);
    }
    foreach ([
        '0.0.0.0', '0.1.2.3', '10.1.2.3', '100.64.0.1', '127.0.0.1', '169.254.169.254', '172.16.0.1',
        '172.31.255.255', '192.0.0.8', '192.0.2.1', '192.168.1.1', '198.18.0.1', '198.19.255.255',
        '198.51.100.1', '203.0.113.1', '224.0.0.1', '240.0.0.1', '255.255.255.255', '::', '::1',
        '::ffff:8.8.8.8', '64:ff9b::808:808', 'fc00::1', 'fd12::1', 'fe80::1', 'ff02::1', '2001::1',
        '2001:db8::1', '2002::1', '3fff::1', 'not an ip', '', "8.8.8.8\0x", "2606:4700::1111\0",
    ] as $special) {
        expect(Ip::isGlobalUnicast($special))->toBeFalse($special);
    }
});

it('makes resources canonical', function (): void {
    expect(Uri::canonicalResource('HTTPS://App.Example.COM:443/mcp/'))->toBe('https://app.example.com/mcp')
        ->and(Uri::canonicalResource('https://a.example.com/'))->toBe('https://a.example.com')
        ->and(Uri::canonicalResource('http://a.example.com/mcp'))->toBeNull()
        ->and(Uri::canonicalResource('http://localhost:8000/mcp', true))->not->toBeNull()
        ->and(Uri::canonicalResource('https://a.example.com/mcp?x=1'))->toBeNull()
        ->and(Uri::canonicalResource('https://a.example.com/mcp#x'))->toBeNull()
        ->and(Uri::sameResource('https://a.example.com/mcp', 'https://A.example.com/mcp/'))->toBeTrue()
        ->and(Uri::sameResource('https://a.example.com/mcp', 'https://a.example.com/MCP'))->toBeFalse()
        ->and(Uri::canonicalResource('https://a.example.com/mcp?'))->toBeNull()
        ->and(Uri::canonicalResource('https://a.example.com/mcp#'))->toBeNull()
        ->and(Uri::sameResource('https://a.example.com/mcp', 'https://a.example.com/mcp?'))->toBeFalse()
        ->and(Uri::canonicalResource('https://u:p@a.example.com/mcp'))->toBeNull();
});

it('checks redirect URIs against the profile', function (): void {
    $claude = Uri::checkRedirect('https://claude.ai/api/mcp/auth_callback');
    expect($claude)->toBeInstanceOf(Redirect::class);
    assert($claude instanceof Redirect);
    expect($claude->loopback)->toBeFalse()
        ->and($claude->hostDisplay())->toBe('claude.ai');
    $local = Uri::checkRedirect('http://127.0.0.1:53211/callback');
    assert($local instanceof Redirect);
    expect($local->loopback)->toBeTrue()
        ->and($local->hostDisplay())->toBe('127.0.0.1:53211');
    $six = Uri::checkRedirect('http://[::1]:9/cb');
    $bare = Uri::checkRedirect('http://localhost:3000');
    $named = Uri::checkRedirect('http://localhost:9/cb');
    assert($six instanceof Redirect && $bare instanceof Redirect && $named instanceof Redirect);
    expect($six->loopback)->toBeTrue()
        ->and($bare->text())->toBe('http://localhost:3000')
        ->and($named->loopback)->toBeTrue()
        ->and(Uri::checkRedirect('https://10.0.0.1/cb'))->toBe(RedirectRefusal::NotPublic);
    foreach ([
        'http://claude.ai/cb', 'https://claude.ai/cb#frag', 'https://user@claude.ai/cb', 'https://10.0.0.1/cb',
        'https://[2606:4700::1]/cb', 'https://intranet/cb', 'https://app.local/cb', 'https://localhost/cb',
        'https://claude.ai:8443/cb', 'https://claude.ai./cb', 'https://service.alt/cb', 'https://x.in-addr.arpa/cb',
        'http://192.168.1.2/cb', 'javascript:alert(1)', 'custom.scheme:/cb', 'not a url', ' https://claude.ai/cb',
        "https://claude.ai/c\tb", '', 'https://2130706433/cb', 'https://0x7f.1/cb', 'https://127.1/cb',
        'https://[::ffff:127.0.0.1]/cb', 'http://[::ffff:127.0.0.1]/cb', 'http://127.0.0.1.evil.com/cb',
        'http://user@127.0.0.1/cb', 'https://claude.ai:pw@evil.com/cb', 'https://:@claude.ai/cb', 'https://claude.ai/cb#',
        "https://cla\u{200B}ude.ai/cb", "https://claude.ai/c\u{A0}b", 'https://claude.ai:8443/cb', "https://claude.ai/cb\r\n",
        'https://@claude.ai/cb', 'https://cl%61ude.ai/cb', 'https:\\\\claude.ai\\cb', 'https:/claude.ai/cb', 'https://claude.ai:/cb',
        "https://cl\u{AD}aude.ai/cb", 'http://localhost./cb', 'https://bücher.example.org/cb',
    ] as $refused) {
        expect(Uri::checkRedirect($refused))->toBeInstanceOf(RedirectRefusal::class);
    }
    $idn = Redirect::check('https://xn--bcher-kva.example.org/cb');
    assert($idn instanceof Redirect);
    expect($idn->hostDisplay())->toBe('xn--bcher-kva.example.org')
        ->and(Uri::checkRedirect('https://claude.ai:443/cb'))->toBeInstanceOf(Redirect::class)
        ->and(Uri::checkRedirect('https://Claude.AI/cb'))->toBeInstanceOf(Redirect::class)
        ->and(Uri::checkRedirect('http://[::1]/cb'))->toBeInstanceOf(Redirect::class);
    expect($claude->withQuery([['code', 'c d'], ['state', 's&t'], ['iss', 'https://a.example.com']]))
        ->toBe('https://claude.ai/api/mcp/auth_callback?code=c+d&state=s%26t&iss=https%3A%2F%2Fa.example.com');
});

it('lets loopback ports vary but not paths', function (): void {
    expect(Uri::redirectMatches('http://127.0.0.1/cb', 'http://127.0.0.1:5000/cb'))->toBeTrue()
        ->and(Uri::redirectMatches('http://127.0.0.1:1/cb', 'http://127.0.0.1:5000/cb'))->toBeTrue()
        ->and(Uri::redirectMatches('http://127.0.0.1/cb', 'http://localhost:5000/cb'))->toBeFalse()
        ->and(Uri::redirectMatches('http://127.0.0.1/cb', 'http://127.0.0.1:5000/cb/'))->toBeFalse()
        ->and(Uri::redirectMatches('https://claude.ai/cb', 'https://claude.ai/cb'))->toBeTrue()
        ->and(Uri::redirectMatches('https://claude.ai/cb', 'https://claude.ai/cb?x=1'))->toBeFalse()
        ->and(Uri::redirectMatches('https://claude.ai/cb', 'https://CLAUDE.ai/cb'))->toBeFalse();
});

it('accepts only plain client document URLs', function (): void {
    expect(Uri::clientDocumentUrl('https://claude.ai/oauth/mcp-oauth-client-metadata'))->not->toBeNull();
    foreach ([
        'http://claude.ai/meta', 'https://claude.ai/', 'https://claude.ai', 'https://claude.ai/meta?x=1',
        'https://claude.ai/meta#x', 'https://u@claude.ai/meta', 'https://1.2.3.4/meta', 'https://claude.ai/a/../meta',
        'https://claude.ai/a/%2e%2e/meta', 'https://claude.ai/a/.%2e/meta', 'https://claude.ai./meta',
        'https://claude.ai:444/meta', 'https://CLAUDE.ai/meta', 'https://host.internal/meta', 'https://claude.ai/meta?',
        'https://claude.ai/meta#',
    ] as $refused) {
        expect(Uri::clientDocumentUrl($refused))->toBeNull($refused);
    }
});

it('parses a good client document', function (): void {
    $parsed = ClientDocument::parse(OAUTH_CIMD, cimdBody([
        'client_uri' => 'https://agent.example.com',
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ]));
    assert($parsed instanceof ClientDocument);
    expect($parsed->name)->toBe('Agent')
        ->and($parsed->clientUri)->toBe('https://agent.example.com/')
        ->and($parsed->redirectUris)->toHaveCount(2);
    $plain = ClientDocument::parse(OAUTH_CIMD, cimdBody(['client_uri' => 'javascript:alert(1)']));
    assert($plain instanceof ClientDocument);
    expect($plain->clientUri)->toBeNull();
});

it('refuses bad client documents', function (array $extra, DocumentRefusal $refusal): void {
    expect(ClientDocument::parse(OAUTH_CIMD, cimdBody($extra)))->toBe($refusal);
})->with([
    'id mismatch' => [['client_id' => OAUTH_CIMD.'x'], DocumentRefusal::IdMismatch],
    'invisible name' => [['client_name' => "\u{202E}\u{200B} "], DocumentRefusal::Name],
    'number name' => [['client_name' => 5], DocumentRefusal::Name],
    'filler name' => [['client_name' => "\u{3164}\u{2800}\u{E0041}\u{FE0F}"], DocumentRefusal::Name],
    'no redirects' => [['redirect_uris' => []], DocumentRefusal::RedirectUris],
    'private redirect' => [['redirect_uris' => ['https://10.0.0.1/cb']], DocumentRefusal::RedirectUris],
    'string redirect' => [['redirect_uris' => 'https://agent.example.com/cb'], DocumentRefusal::RedirectUris],
    'secret client' => [['token_endpoint_auth_method' => 'client_secret_basic'], DocumentRefusal::AuthMethod],
    'null auth method' => [['token_endpoint_auth_method' => null], DocumentRefusal::AuthMethod],
    'implicit grant' => [['grant_types' => ['implicit']], DocumentRefusal::Types],
    'token response' => [['response_types' => ['token']], DocumentRefusal::Types],
    'string grants' => [['grant_types' => 'authorization_code'], DocumentRefusal::Types],
    'too many redirects' => [['redirect_uris' => array_map(fn (int $i): string => "https://agent.example.com/cb{$i}", range(1, 21))], DocumentRefusal::RedirectUris],
    'long redirect' => [['redirect_uris' => ['https://agent.example.com/'.str_repeat('a', 1024)]], DocumentRefusal::RedirectUris],
]);

it('refuses documents that are not small objects', function (): void {
    expect(ClientDocument::parse(OAUTH_CIMD, '[]'))->toBe(DocumentRefusal::NotObject)
        ->and(ClientDocument::parse(OAUTH_CIMD, 'not json'))->toBe(DocumentRefusal::NotObject)
        ->and(ClientDocument::parse('https://10.0.0.1/c.json', '{"client_id":"https://10.0.0.1/c.json"}'))->toBe(DocumentRefusal::IdMismatch)
        ->and(ClientDocument::parse(OAUTH_CIMD, str_repeat(' ', ClientDocument::MAX_BYTES + 1)))->toBe(DocumentRefusal::TooLarge);
});

it('cleans client names and bounds the cache', function (): void {
    expect(ClientDocument::sanitizeName("  Claude\u{202E}  Code\n"))->toBe('Claude Code')
        ->and(mb_strlen((string) ClientDocument::sanitizeName(str_repeat('я', 150))))->toBe(ClientDocument::MAX_NAME_CHARS)
        ->and(ClientDocument::cacheSeconds(null))->toBe(300)
        ->and(ClientDocument::cacheSeconds('public, max-age=60'))->toBe(300)
        ->and(ClientDocument::cacheSeconds('max-age=3600'))->toBe(3600)
        ->and(ClientDocument::cacheSeconds('max-age=999999'))->toBe(86400)
        ->and(ClientDocument::cacheSeconds('no-store, max-age=3600'))->toBe(300)
        ->and(ClientDocument::cacheSeconds('max-age="600"'))->toBe(600)
        ->and(ClientDocument::cacheSeconds('max-age=99999999999999999999'))->toBeGreaterThanOrEqual(300)->toBeLessThanOrEqual(86400);
});

it('names the configured URLs in the metadata', function (): void {
    $server = Metadata::authorizationServer('https://app.example.com');
    expect($server['token_endpoint'])->toBe('https://app.example.com/oauth/token')
        ->and($server['client_id_metadata_document_supported'])->toBeTrue()
        ->and($server)->not->toHaveKey('registration_endpoint');
    $resource = Metadata::protectedResource(OAUTH_RESOURCE, 'https://app.example.com', 'App');
    expect($resource['authorization_servers'][0])->toBe('https://app.example.com')
        ->and($resource['scopes_supported'])->toBe(['mcp:read']);
    expect(Metadata::wellKnown(OAUTH_RESOURCE, 'oauth-protected-resource'))
        ->toBe('https://app.example.com/.well-known/oauth-protected-resource/mcp')
        ->and(Metadata::wellKnown('https://app.example.com', 'oauth-authorization-server'))
        ->toBe('https://app.example.com/.well-known/oauth-authorization-server')
        ->and(Metadata::wellKnown('https://app.example.com:8443/admin/', 'oauth-authorization-server'))
        ->toBe('https://app.example.com:8443/.well-known/oauth-authorization-server/admin')
        ->and(Metadata::wellKnown('nope', 'x'))->toBeNull()
        ->and(Metadata::wellKnown('https://a.example.com/?x=1', 'x'))->toBeNull()
        ->and(Metadata::wellKnown('https://a.example.com/mcp?', 'x'))->toBeNull()
        ->and(Metadata::wellKnown('https://a.example.com/mcp#', 'x'))->toBeNull();
});

it('asks for read unless a scope names more', function (): void {
    $request = authorizeRun(authorizeQuery('&scope=offline_access'));
    expect($request->requested)->toBe(McpLevel::Read)
        ->and($request->resource)->toBe(OAUTH_RESOURCE)
        ->and($request->state)->toBe('st')
        ->and($request->redirectUri)->toBe('https://claude.ai/cb')
        ->and($request->codeChallenge)->toBe(OAUTH_CHALLENGE);
    $full = authorizeRun(authorizeQuery('&scope=mcp%3Aread+mcp%3Afull+other&resource=https%3A%2F%2FAPP.example.com%2Fmcp%2F'));
    expect($full->requested)->toBe(McpLevel::Full);
});

it('never redirects in stage one', function (string $raw, PageError|RedirectRefusal $page): void {
    expect(Authorize::clientAndRedirect(Params::parse($raw)))->toBe($page);
})->with([
    'no client' => ['redirect_uri=https%3A%2F%2Fclaude.ai%2Fcb', PageError::Client],
    'long client' => ['client_id='.str_repeat('x', 513).'&redirect_uri=https%3A%2F%2Fclaude.ai%2Fcb', PageError::Client],
    'no redirect' => ['client_id=x', PageError::MissingRedirect],
    'repeated client' => ['client_id=x&client_id=y&redirect_uri=a', PageError::Malformed],
    'private redirect' => ['client_id=x&redirect_uri=https%3A%2F%2F10.0.0.1%2Fcb', RedirectRefusal::NotPublic],
    'repeated redirect' => ['client_id=x&redirect_uri=https%3A%2F%2Fa.example.com%2Fcb&redirect_uri=https%3A%2F%2Fb.example.com%2Fcb', PageError::Malformed],
]);

it('redirects only to a registered URI', function (): void {
    $stage = Authorize::clientAndRedirect(Params::parse('client_id=x&redirect_uri=http%3A%2F%2F127.0.0.1%3A5000%2Fcb'));
    assert($stage instanceof ClientAndRedirect);
    expect(Authorize::match($stage, ['http://127.0.0.1/cb']))->toBeInstanceOf(MatchedRedirect::class)
        ->and(Authorize::match($stage, ['http://127.0.0.1/cb/', 'http://localhost/cb']))->toBe(PageError::UnregisteredRedirect)
        ->and(Authorize::match($stage, []))->toBe(PageError::UnregisteredRedirect);
});

it('refuses in stage two with the state', function (): void {
    $wrong = authorizeRefusal(authorizeQuery('&resource=https%3A%2F%2Fother.example.com%2Fmcp'));
    expect($wrong->error->error)->toBe(OAuthErrorCode::InvalidTarget)
        ->and($wrong->state)->toBe('st');
    foreach (['&request=x', '&request_uri=', '&scope=a&scope=b', '&response_mode=fragment'] as $extra) {
        expect(authorizeRefusal(authorizeQuery($extra))->error->error)->toBe(OAuthErrorCode::InvalidRequest);
    }
    $repeated = authorizeRefusal(authorizeQuery('&state=two'));
    expect($repeated->error->error)->toBe(OAuthErrorCode::InvalidRequest)
        ->and($repeated->state)->toBeNull()
        ->and(authorizeRefusal(authorizeQuery(str_repeat('x', Authorize::MAX_STATE_BYTES)))->state)->toBeNull()
        ->and(authorizeRefusal(str_replace('response_type=code', 'response_type=token', authorizeQuery()))->error->error)
        ->toBe(OAuthErrorCode::UnsupportedResponseType)
        ->and(authorizeRefusal(str_replace('&response_type=code', '', authorizeQuery()))->error->error)
        ->toBe(OAuthErrorCode::InvalidRequest)
        ->and(authorizeRefusal(str_replace('S256', 'plain', authorizeQuery()))->error->error)->toBe(OAuthErrorCode::InvalidRequest)
        ->and(authorizeRefusal(str_replace('&code_challenge_method=S256', '', authorizeQuery()))->error->error)->toBe(OAuthErrorCode::InvalidRequest)
        ->and(authorizeRefusal(str_replace(OAUTH_CHALLENGE, 'short', authorizeQuery()))->error->error)->toBe(OAuthErrorCode::InvalidRequest)
        ->and(authorizeRun(str_replace('state=st', 'state='.str_repeat('s', Authorize::MAX_STATE_BYTES), authorizeQuery()))->state)
        ->toBe(str_repeat('s', Authorize::MAX_STATE_BYTES));
});

it('carries state and issuer on redirects', function (): void {
    $redirect = Uri::checkRedirect('https://claude.ai/cb?keep=1');
    assert($redirect instanceof Redirect);
    expect(Authorize::codeRedirect($redirect, 'c', 's', 'https://app.example.com'))
        ->toBe('https://claude.ai/cb?keep=1&code=c&state=s&iss=https%3A%2F%2Fapp.example.com')
        ->and(Authorize::errorRedirect($redirect, new OAuthError(OAuthErrorCode::AccessDenied, 'denied'), null, 'https://app.example.com'))
        ->toBe('https://claude.ai/cb?keep=1&error=access_denied&error_description=denied&iss=https%3A%2F%2Fapp.example.com')
        ->and(Authorize::errorRedirect($redirect, new OAuthError(OAuthErrorCode::AccessDenied, 'denied'), "a\r\n&b#c", 'https://app.example.com'))
        ->toBe('https://claude.ai/cb?keep=1&error=access_denied&error_description=denied&state=a%0D%0A%26b%23c&iss=https%3A%2F%2Fapp.example.com');
});

it('parses code and refresh grants', function (): void {
    $code = TokenRequest::parse(Params::parse('grant_type=authorization_code&code=c&redirect_uri=https%3A%2F%2Fclaude.ai%2Fcb&code_verifier='.OAUTH_VERIFIER.'&resource=https%3A%2F%2Fapp.example.com%2Fmcp'), OAUTH_RESOURCE);
    expect($code->refresh)->toBeFalse()
        ->and($code->token->expose())->toBe('c')
        ->and($code->redirectUri)->toBe('https://claude.ai/cb')
        ->and($code->codeVerifier?->expose())->toBe(OAUTH_VERIFIER);
    $refresh = TokenRequest::parse(Params::parse('grant_type=refresh_token&refresh_token=r&scope=mcp%3Aread'), OAUTH_RESOURCE);
    expect($refresh->refresh)->toBeTrue()
        ->and($refresh->token->expose())->toBe('r')
        ->and($refresh->requestedLevel)->toBe(McpLevel::Read)
        ->and(TokenRequest::parse(Params::parse('grant_type=refresh_token&refresh_token=r'), OAUTH_RESOURCE)->requestedLevel)->toBeNull()
        ->and(TokenRequest::parse(Params::parse('grant_type=refresh_token&refresh_token=r&scope=mcp%3Afull'), OAUTH_RESOURCE)->requestedLevel)->toBe(McpLevel::Full);
    $err = fn (string $raw): OAuthErrorCode => oauthCode(fn () => TokenRequest::parse(Params::parse($raw), OAUTH_RESOURCE));
    expect($err('grant_type=password'))->toBe(OAuthErrorCode::UnsupportedGrantType)
        ->and($err('code=c'))->toBe(OAuthErrorCode::InvalidRequest)
        ->and($err('grant_type=refresh_token&refresh_token=a&refresh_token=b'))->toBe(OAuthErrorCode::InvalidRequest)
        ->and($err('grant_type=refresh_token'))->toBe(OAuthErrorCode::InvalidRequest)
        ->and($err('grant_type=authorization_code&code=c&code_verifier='.OAUTH_VERIFIER))->toBe(OAuthErrorCode::InvalidRequest)
        ->and($err('grant_type=authorization_code&code=c&redirect_uri=x&code_verifier=short'))->toBe(OAuthErrorCode::InvalidRequest)
        ->and($err('grant_type=refresh_token&refresh_token=r&resource=https%3A%2F%2Fevil.example.com%2Fmcp'))->toBe(OAuthErrorCode::InvalidTarget)
        ->and($err('grant_type=refresh_token&refresh_token='.str_repeat('r', TokenRequest::MAX_TOKEN_BYTES + 1)))->toBe(OAuthErrorCode::InvalidGrant);
});

it('reads client authentication', function (): void {
    $public = ClientCredentials::read(null, Params::parse('client_id=abc'));
    expect($public->clientId)->toBe('abc')
        ->and($public->secret)->toBeNull()
        ->and($public->basic)->toBeFalse();
    $header = 'Basic '.base64_encode('my%20client:s+cr%3At');
    $basic = ClientCredentials::read($header, Params::parse(''));
    expect($basic->clientId)->toBe('my client')
        ->and($basic->secret?->expose())->toBe('s cr:t')
        ->and($basic->basic)->toBeTrue()
        ->and(ClientCredentials::read($header, Params::parse('client_id=my+client'))->clientId)->toBe('my client');
    $err = fn (?string $header, string $raw): OAuthErrorCode => oauthCode(fn () => ClientCredentials::read($header, Params::parse($raw)));
    expect($err($header, 'client_secret=x'))->toBe(OAuthErrorCode::InvalidRequest)
        ->and($err($header, 'client_id=other'))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err('Bearer x', ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err('Basic !!', ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err('Basic '.base64_encode(':secret'), ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err('Basic '.base64_encode('id:'), ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err('Basic '.base64_encode('id'), ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err('Basic '.base64_encode('id:a%0Ab'), ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err('Basic '.base64_encode("i\xFF:s"), ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err(null, 'client_id=a&client_id=b'))->toBe(OAuthErrorCode::InvalidRequest)
        ->and($err('Basic aWQ6\nc2Vj cmV0', ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err('Basic '.rtrim(base64_encode('id:secret1'), '='), ''))->toBe(OAuthErrorCode::InvalidClient)
        ->and($err(null, 'client_id=a&client_secret='.str_repeat('s', ClientCredentials::MAX_SECRET_BYTES + 1)))->toBe(OAuthErrorCode::InvalidClient)
        ->and(ClientCredentials::read('basic '.base64_encode('id:s'), Params::parse(''))->clientId)->toBe('id')
        ->and(ClientCredentials::read('Basic  '.base64_encode('id:s'), Params::parse(''))->clientId)->toBe('id');
});

it('reads revocation requests', function (): void {
    expect(TokenRequest::revoked(Params::parse('token=xkmcp_rt_abc'))?->expose())->toBe('xkmcp_rt_abc')
        ->and(TokenRequest::revoked(Params::parse('token=xkmcp_at_abc&token_type_hint=whatever'))?->expose())->toBe('xkmcp_at_abc')
        ->and(TokenRequest::revoked(Params::parse('token=random')))->toBeNull()
        ->and(TokenRequest::revoked(Params::parse('token=xkmcp_at_'.str_repeat('a', TokenRequest::MAX_TOKEN_BYTES))))->toBeNull()
        ->and(oauthCode(fn () => TokenRequest::revoked(Params::parse('token=xkmcp_pat_abc'))))->toBe(OAuthErrorCode::UnsupportedTokenType)
        ->and(oauthCode(fn () => TokenRequest::revoked(Params::parse(''))))->toBe(OAuthErrorCode::InvalidRequest)
        ->and(oauthCode(fn () => TokenRequest::revoked(Params::parse('token=a&token_type_hint=x&token_type_hint=y'))))->toBe(OAuthErrorCode::InvalidRequest);
});

it('answers tokens once', function (): void {
    $answer = new TokenResponse('xkmcp_at_a', 'xkmcp_rt_r', 3600, McpLevel::Write);
    expect($answer->toArray())->toBe([
        'access_token' => 'xkmcp_at_a',
        'token_type' => 'Bearer',
        'expires_in' => 3600,
        'refresh_token' => 'xkmcp_rt_r',
        'scope' => 'mcp:write',
    ])
        ->and(var_export((array) $answer, true))->not->toContain('xkmcp_')
        ->and(print_r($answer, true))->not->toContain('xkmcp_')
        ->and(fn () => serialize($answer))->toThrow(LogicException::class)
        ->and(fn () => json_encode($answer))->toThrow(LogicException::class);
});

it('keeps request secrets out of dumps', function (): void {
    $params = Params::parse('grant_type=refresh_token&refresh_token=xkmcp_rt_hidden&client_secret=hidden-secret');
    $credentials = ClientCredentials::read(null, $params);
    $token = TokenRequest::parse($params, OAUTH_RESOURCE);
    foreach ([$params, $credentials, $token] as $value) {
        expect(print_r($value, true))->not->toContain('hidden')
            ->and(var_export((array) $value, true))->not->toContain('hidden')
            ->and(fn () => serialize($value))->toThrow(LogicException::class);
    }
});

it('keeps OAuth errors to the wire shape', function (): void {
    $error = OAuthError::invalidClient('bad client');
    expect($error->status())->toBe(401)
        ->and($error->body())->toBe(['error' => 'invalid_client', 'error_description' => 'bad client'])
        ->and(OAuthError::invalidGrant('x')->status())->toBe(400);
});
