<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use RuntimeException;
use Xite\Xitekit\Core\Auth\McpLevel;
use Xite\Xitekit\Core\Auth\McpLimits;
use Xite\Xitekit\Core\Auth\McpMaxLevel;
use Xite\Xitekit\Core\Mcp\Args;
use Xite\Xitekit\Core\Mcp\Mode;
use Xite\Xitekit\Core\Mcp\Principal;
use Xite\Xitekit\Core\Mcp\Registry;
use Xite\Xitekit\Core\Mcp\Tool;
use Xite\Xitekit\Laravel\Mcp\Budget;
use Xite\Xitekit\Laravel\Mcp\CallAudit;
use Xite\Xitekit\Laravel\Mcp\McpAppDefaults;
use Xite\Xitekit\Laravel\Mcp\McpEvent;
use Xite\Xitekit\Laravel\Mcp\McpInfo;
use Xite\Xitekit\Laravel\Mcp\OAuthAudit;

/** An MCP app for the adapter tests: accounts by id with a cap and permissions, recorded audits and events. */
final class McpTestApp extends McpAppDefaults
{
    /** @var array<string, array{cap: ?McpLevel, permissions: list<string>}> */
    public array $accounts = [];

    /** @var list<CallAudit> */
    public array $audits = [];

    public Budget $budget;

    public string $type = 'admin';

    public string $url = 'https://app.example.com/mcp';

    public bool $boom = false;

    public bool $impersonating = false;

    public ?McpLimits $limitsOverride = null;

    /** @var list<string> the user ids that are not actors of this app's user type (another user model) */
    public array $strangers = [];

    public ?int $signedInAt = null;

    /** @var ?list<string> */
    public ?array $redirectHosts = null;

    /** @var list<string> */
    public array $trusted = [];

    public bool $auditFails = false;

    /** @var list<McpEvent> */
    public array $events = [];

    /** @var list<OAuthAudit> */
    public array $oauthAudits = [];

    /** @var list<string> */
    public array $records = [];

    public function __construct()
    {
        $this->budget = new Budget;
    }

    public function registry(): Registry
    {
        return Registry::of(
            Tool::whoami('whoami', 'Who you are.', static fn (McpTestApp $app): array => ['type' => $app->type]),
            Tool::read('items_list', 'items.view', 'Lists items.', Args::make()->string('q', 'Search.'), static fn (McpTestApp $app): array => $app->boom ? throw new RuntimeException('boom') : ['items' => $app->records]),
            Tool::write('items_add', 'items.manage', 'Adds an item.', Args::make()->string('name', required: true)->string('note', 'A note.'), static function (McpTestApp $app, array $args, Mode $mode): array {
                if ($mode === Mode::Apply) {
                    $app->records[] = $args['name'];
                }

                return ['added' => $args['name'], 'applied' => $mode === Mode::Apply];
            }),
            Tool::destructive('items_clear', 'items.manage', 'Clears items.', Args::none(), static fn (McpTestApp $app): array => ['cleared' => true]),
        );
    }

    public function info(): McpInfo
    {
        return new McpInfo('Test', '1.0.0', 'Start with whoami.');
    }

    public function userType(): string
    {
        return $this->type;
    }

    public function user(string $id): ?Authenticatable
    {
        return isset($this->accounts[$id]) ? new GenericUser(['id' => (int) $id]) : null;
    }

    public function maxLevel(Authenticatable $user): McpMaxLevel
    {
        return McpMaxLevel::of($this->accounts[(string) $user->getAuthIdentifier()]['cap'] ?? null);
    }

    public function permissions(Authenticatable $user): iterable
    {
        return $this->accounts[(string) $user->getAuthIdentifier()]['permissions'] ?? [];
    }

    public function context(Authenticatable $user, Principal $principal, string $requestId): mixed
    {
        return $this;
    }

    public function mcpUrl(): string
    {
        return $this->url;
    }

    public function limits(): McpLimits
    {
        return $this->limitsOverride ?? parent::limits();
    }

    public function owns(Authenticatable $user): bool
    {
        return ! in_array((string) $user->getAuthIdentifier(), $this->strangers, true);
    }

    public function impersonated(Request $request): bool
    {
        return $this->impersonating;
    }

    public function account(Authenticatable $user): string
    {
        return 'user'.$user->getAuthIdentifier().'@example.test';
    }

    public function signedInAt(Request $request): ?int
    {
        return $this->signedInAt;
    }

    public function redirectHosts(): ?array
    {
        return $this->redirectHosts;
    }

    public function trustedClientHosts(): array
    {
        return $this->trusted;
    }

    public function resolve(string $host): array
    {
        return ['93.184.215.14'];
    }

    public function budget(): Budget
    {
        return $this->budget;
    }

    public function audit(Authenticatable $user, CallAudit $entry): void
    {
        if ($this->auditFails) {
            throw new RuntimeException('audit store down');
        }
        $this->audits[] = $entry;
    }

    public function notify(Authenticatable $user, McpEvent $event): void
    {
        $this->events[] = $event;
    }

    public function oauthAudit(OAuthAudit $entry): void
    {
        $this->oauthAudits[] = $entry;
    }
}
