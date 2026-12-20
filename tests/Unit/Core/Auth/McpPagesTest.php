<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\ConsentResponse;
use Xite\Xitekit\Core\Auth\ConsentState;
use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\Mcp;
use Xite\Xitekit\Core\Auth\McpClient;
use Xite\Xitekit\Core\Auth\McpConnection;
use Xite\Xitekit\Core\Auth\McpItemAction;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpLimits;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Auth\McpReauth;
use Xite\Xitekit\Core\Auth\McpResponse;
use Xite\Xitekit\Core\Auth\McpState;
use Xite\Xitekit\Core\Auth\McpToken;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormPreset;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Tests\Support\Spec;

const MCP_REQUEST = 'Qm9vS2V5RXhhbXBsZVJlcXVlc3QxMjM';

function mcpWire(array $payload, string $schema, ?string $def = null): mixed
{
    $wire = CanonicalJson::decode(CanonicalJson::encode($payload));
    expect(Spec::errors($schema, $def, $wire))->toBe([]);

    return $wire;
}

function mcpClient(): McpClient
{
    return McpClient::of('Acme Assistant', 'agent.example.com', true);
}

function mcpToken(): McpToken
{
    return McpToken::of(7, 'Reports script', McpLevel::Read, 'xkmcp_pat_Ab12', '2026-12-01T09:00:00Z', '2027-12-01T09:00:00Z');
}

function mcpConnection(): McpConnection
{
    return McpConnection::of(3, mcpClient(), McpLevel::Write, '2026-12-10T08:00:00Z', '2027-03-10T08:00:00Z');
}

function mcpProblem(Closure $build): ?string
{
    try {
        $build()->toArray();

        return null;
    } catch (InvalidPayload|InvalidArgumentException $error) {
        return $error->getMessage();
    }
}

describe('MCP pages (D241, D242)', function (): void {
    it('rebuilds the consent and profile fixtures', function (string $file, Closure $build): void {
        expect(mcpWire($build()->toArray(), 'auth'))->toEqual(Spec::json("fixtures/auth/valid/{$file}.json"));
    })->with([
        'consent' => ['consent', fn (): Form => AuthForms::consent(ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana Example', McpLevel::Write, McpLevel::Write), McpReauth::Password)],
        'consent code' => ['consent-code-reauth', fn (): Form => AuthForms::consent(ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana Example', McpLevel::Full, McpLevel::Full), McpReauth::Code)],
        'consent loopback' => ['consent-read-loopback', fn (): Form => AuthForms::consent(ConsentState::of(MCP_REQUEST, McpClient::of('Local agent', 'tools.example.net'), '127.0.0.1:53682', 'Dana Example', McpLevel::Read, McpLevel::Read)->loopbackOnly(), McpReauth::Password)],
        'profile' => ['profile-mcp', fn (): Form => AuthForms::profileMcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::Write, McpReauth::Password, [mcpToken()->lastUsedAt('2026-12-12T18:30:00Z')], [mcpConnection()]))],
        'profile at none' => ['profile-mcp-cap-none', fn (): Form => AuthForms::profileMcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::None, McpReauth::Signin, [mcpToken()->lastUsedAt('2026-12-12T18:30:00Z')], [mcpConnection()]))],
        'profile empty' => ['profile-mcp-empty-code-reauth', fn (): Form => AuthForms::profileMcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Code, [], []))],
    ]);

    it('rebuilds the answer fixtures', function (): void {
        $created = Spec::json('fixtures/auth/defs/mcpResponse/valid/created.json');

        expect(mcpWire(McpResponse::created(mcpToken(), $created->secret)->toArray(), 'auth', 'mcpResponse'))->toEqual($created)
            ->and(mcpWire(McpResponse::token(mcpToken()->lastUsedAt('2026-12-12T18:30:00Z'))->toArray(), 'auth', 'mcpResponse'))->toEqual(Spec::json('fixtures/auth/defs/mcpResponse/valid/lowered.json'))
            ->and(mcpWire(McpResponse::connection(mcpConnection())->toArray(), 'auth', 'mcpResponse'))->toEqual(Spec::json('fixtures/auth/defs/mcpResponse/valid/connection.json'))
            ->and(mcpWire(McpResponse::revoked()->toArray(), 'auth', 'mcpResponse'))->toEqual(Spec::json('fixtures/auth/defs/mcpResponse/valid/revoked.json'));
        foreach (['approved', 'loopback', 'loopback-no-path'] as $file) {
            $fixture = Spec::json("fixtures/auth/defs/consentResponse/valid/{$file}.json");
            expect(mcpWire(ConsentResponse::redirectTo($fixture->redirect)->toArray(), 'auth', 'consentResponse'))->toEqual($fixture);
        }
    });

    it('signs-in-only actors are asked no level again', function (): void {
        $form = AuthForms::consent(ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Full, McpLevel::Write), McpReauth::Signin)->toArray();

        expect($form['fields'])->toBe([])->and($form['consent']['reauth'])->toBe([]);
    });

    it('caps the requested level and offers create only below the limit', function (): void {
        $state = ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Read, McpLevel::Full);
        $full = McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Password, [mcpToken()], [], McpLimits::of(1, LevelDays::of(30, 30, 7)));

        expect($state->requested())->toBe(McpLevel::Read)
            ->and($state->toArray()['reauth'])->toBe([])
            ->and($full->offersCreate())->toBeFalse()
            ->and(McpState::of('https://admin.example.com/mcp', McpMaxLevel::None, McpReauth::Password, [], [])->offersCreate())->toBeFalse();
    });

    it('refuses what the schema refuses', function (Closure $build, string $message): void {
        expect(mcpProblem($build))->toContain($message);
    })->with([
        'short request id' => [fn () => ConsentState::of('short', mcpClient(), 'agent.example.com', 'Dana', McpLevel::Read, McpLevel::Read), '`request`'],
        'verified loopback' => [fn () => ConsentState::of(MCP_REQUEST, mcpClient(), '127.0.0.1:5000', 'Dana', McpLevel::Read, McpLevel::Read), 'never verified'],
        'loopback only public' => [fn () => ConsentState::of(MCP_REQUEST, McpClient::of('A', 'a.example.com'), 'a.example.com', 'Dana', McpLevel::Read, McpLevel::Read)->loopbackOnly(), '`loopbackOnly`'],
        'reauth read' => [fn () => ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Full, McpLevel::Read)->reauth(McpLevel::Read), '`reauth`'],
        'reauth above max' => [fn () => ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Read, McpLevel::Read)->reauth(McpLevel::Write), '`reauth`'],
        'bidi client name' => [fn () => McpClient::of("Acme\u{202E}", 'agent.example.com'), '`client.name`'],
        'upper host' => [fn () => McpClient::of('Acme', 'Agent.example.com'), '`client.clientHost`'],
        'token prefix too long' => [fn () => McpToken::of(1, 'x', McpLevel::Read, 'xkmcp_pat_Ab12x', '2026-12-01T09:00:00Z', '2027-12-01T09:00:00Z'), '`prefix`'],
        'mcp url http' => [fn () => McpState::of('http://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Password, [], []), '`mcpUrl`'],
        'mcp url query' => [fn () => McpState::of('https://admin.example.com/mcp?x=1', McpMaxLevel::Read, McpReauth::Password, [], []), '`mcpUrl`'],
        'duplicate token ids' => [fn () => McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Password, [mcpToken(), mcpToken()], []), 'ids are unique'],
        'above max without level' => [fn () => McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Password, [], [mcpConnection()->actions(McpItemAction::Revoke)]), 'above maxLevel'],
        'secret of another token' => [fn () => McpResponse::created(mcpToken(), 'xkmcp_pat_Zz12x9Fq3LmN0pQrS7tUvWyZ2aBcDeFgHiJkLmNoPqRsTuV'), '`secret`'],
        'short secret' => [fn () => McpResponse::created(mcpToken(), 'xkmcp_pat_Ab12x9Fq'), '`secret`'],
        'redirect with fragment' => [fn () => ConsentResponse::redirectTo('https://agent.example.com/cb?code=a#x'), '`redirect`'],
        'redirect to ip' => [fn () => ConsentResponse::redirectTo('https://10.0.0.1/cb?code=a'), '`redirect`'],
        'redirect http public' => [fn () => ConsentResponse::redirectTo('http://agent.example.com/cb?code=a'), '`redirect`'],
        'redirect reserved tld' => [fn () => ConsentResponse::redirectTo('https://agent.internal/cb?code=a'), '`redirect`'],
        'consent on another preset' => [fn () => AuthForms::profilePassword()->consent(ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Read, McpLevel::Read)), 'only allowed'],
        'mcp on another preset' => [fn () => AuthForms::profilePassword()->mcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Signin, [], [])), 'only allowed'],
        'consent without field' => [fn () => Form::preset(FormPreset::Consent, 'auth.consent', '/_xk/auth/consent')->consent(ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Write, McpLevel::Read)), 'needs a current-password input'],
        'profile code field missing' => [fn () => Form::preset(FormPreset::ProfileMcp, 'profile.mcp', '/_xk/profile/mcp')->mcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Code, [], [])), 'no code field'],
        'reauth code echoed' => [fn () => AuthForms::profileMcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Code, [], []))->value('code', '123456'), 'never echoed'],
        'redirect localhost suffix' => [fn () => ConsentResponse::redirectTo('http://localhost.evil.com/cb?code=a'), '`redirect`'],
        'redirect userinfo' => [fn () => ConsentResponse::redirectTo('https://user@agent.example.com/cb?code=a'), '`redirect`'],
        'redirect https port' => [fn () => ConsentResponse::redirectTo('https://agent.example.com:8443/cb?code=a'), '`redirect`'],
        'redirect port zero' => [fn () => ConsentResponse::redirectTo('http://127.0.0.1:0/cb?code=a'), '`redirect`'],
        'redirect port high' => [fn () => ConsentResponse::redirectTo('http://127.0.0.1:99999/cb?code=a'), '`redirect`'],
        'redirect upper host' => [fn () => ConsentResponse::redirectTo('https://Agent.example.com/cb?code=a'), '`redirect`'],
        'redirect trailing dot' => [fn () => ConsentResponse::redirectTo('https://agent.example.com./cb?code=a'), '`redirect`'],
        'redirect home arpa' => [fn () => ConsentResponse::redirectTo('https://router.home.arpa/cb?code=a'), '`redirect`'],
        'redirect localhost tld' => [fn () => ConsentResponse::redirectTo('https://a.localhost/cb?code=a'), '`redirect`'],
        'redirect space' => [fn () => ConsentResponse::redirectTo('https://agent.example.com/cb?code=a b'), '`redirect`'],
        'redirect too long' => [fn () => ConsentResponse::redirectTo('https://agent.example.com/cb?code='.str_repeat('a', 4100)), '`redirect`'],
        'request id long' => [fn () => ConsentState::of(str_repeat('a', 129), mcpClient(), 'agent.example.com', 'Dana', McpLevel::Read, McpLevel::Read), '`request`'],
        'request id newline' => [fn () => ConsentState::of(MCP_REQUEST."\n", mcpClient(), 'agent.example.com', 'Dana', McpLevel::Read, McpLevel::Read), '`request`'],
        'blank account' => [fn () => ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', "  \u{3000}", McpLevel::Read, McpLevel::Read), '`account`'],
        'duplicate reauth' => [fn () => ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Full, McpLevel::Read)->reauth(McpLevel::Write, McpLevel::Write), 'twice'],
        'days zero' => [fn () => LevelDays::of(0, 30, 7), 'lifetime'],
        'days over' => [fn () => LevelDays::of(366, 30, 7), 'lifetime'],
        'limit over' => [fn () => McpLimits::of(101, LevelDays::of(30, 30, 7)), '`limits.tokens`'],
        'mcp url fragment' => [fn () => McpState::of('https://admin.example.com/mcp#x', McpMaxLevel::Read, McpReauth::Signin, [], []), '`mcpUrl`'],
        'mcp url userinfo' => [fn () => McpState::of('https://u@admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Signin, [], []), '`mcpUrl`'],
        'bad instant' => [fn () => McpToken::of(1, 'x', McpLevel::Read, 'xkmcp_pat_Ab12', '2026-12-01 09:00', '2027-12-01T09:00:00Z'), 'UTC instant'],
        'duplicate connection ids' => [fn () => McpState::of('https://admin.example.com/mcp', McpMaxLevel::Write, McpReauth::Signin, [], [mcpConnection(), mcpConnection()]), 'ids are unique'],
        'consent under profile' => [fn () => Form::preset(FormPreset::Consent, 'auth.consent', '/_xk/profile/consent')->consent(ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Read, McpLevel::Read)), '/_xk/'],
        'profile under auth' => [fn () => Form::preset(FormPreset::ProfileMcp, 'profile.mcp', '/_xk/auth/mcp')->mcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Signin, [], [])), '/_xk/'],
        'profile password field missing' => [fn () => Form::preset(FormPreset::ProfileMcp, 'profile.mcp', '/_xk/profile/mcp')->mcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Password, [], [])), 'no current-password input'],
        'plain code field echoed' => [fn () => Form::preset(FormPreset::ProfileMcp, 'profile.mcp', '/_xk/profile/mcp')->mcp(McpState::of('https://admin.example.com/mcp', McpMaxLevel::Read, McpReauth::Code, [], []))->field(Field::text('code')->label('Code'))->value('code', '123456'), 'never echoed'],
        'password echoed' => [fn () => AuthForms::consent(ConsentState::of(MCP_REQUEST, mcpClient(), 'agent.example.com', 'Dana', McpLevel::Write, McpLevel::Read), McpReauth::Password)->value('current_password', 'hunter2'), 'D20'],
    ]);

    it('keeps the secret out of dumps and serialization', function (): void {
        $answer = McpResponse::created(mcpToken(), 'xkmcp_pat_Ab12x9Fq3LmN0pQrS7tUvWyZ2aBcDeFgHiJkLmNoPqRsTuV');

        expect(print_r($answer, true))->not->toContain('x9Fq3')
            ->and(var_export($answer, true))->not->toContain('x9Fq3')
            ->and(print_r((array) $answer, true))->not->toContain('x9Fq3')
            ->and(var_export(ConsentResponse::redirectTo('https://agent.example.com/cb?code=abc123'), true))->not->toContain('abc123')
            ->and(fn () => serialize($answer))->toThrow(LogicException::class)
            ->and(fn () => serialize(ConsentResponse::redirectTo('https://agent.example.com/cb?code=abc')))->toThrow(LogicException::class)
            ->and(Mcp::isTokenSecret('xkmcp_pat_Ab12x9Fq3LmN0pQrS7tUvWyZ2aBcDeFgHiJkLmNoPqRsTuV'))->toBeTrue();
    });
});
