<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;
use Xite\Xitekit\Core\InvalidPayload;

/**
 * The authorization request an `auth.consent` page asks the actor to approve
 * (`form.schema.json#/$defs/consentState`, D241). No OAuth parameter travels in it: `request` is
 * the opaque id of the request the server keeps, the page shows the agent, the redirect host,
 * the account and the levels.
 */
final class ConsentState
{
    private bool $loopbackOnly = false;

    /** @var list<McpLevel> */
    private array $reauth;

    private LevelDays $grantDays;

    /** @var array<string, bool> level => allowed */
    private readonly array $allowed;

    private readonly McpLevel $requested;

    private function __construct(
        private readonly string $request,
        private readonly McpClient $client,
        private readonly string $redirectHost,
        private readonly string $account,
        McpLevel $max,
        McpLevel $requested,
    ) {
        $allowed = [];
        foreach (McpLevel::all() as $level) {
            $allowed[$level->value] = $level->atMost($max);
        }
        $this->allowed = $allowed;
        $this->requested = $requested->min($max);
        $this->reauth = array_values(array_filter(McpLevel::all(), static fn (McpLevel $level): bool => $level !== McpLevel::Read && $level->atMost($max)));
        $this->grantDays = LevelDays::of(180, 90, 30);
    }

    /**
     * A consent state for `$request` of `$client`, answering to `$redirectHost`, for the actor
     * named `$account` who may grant up to `$max` (`read` always). `$requested` is capped to
     * `$max`; `write` and `full` re-authenticate; grants last 180, 90 and 30 days.
     */
    public static function of(string $request, McpClient $client, string $redirectHost, string $account, McpLevel $max, McpLevel $requested): self
    {
        if (! Mcp::isRequestId($request)) {
            throw new InvalidArgumentException('consent: `request` is 22 to 128 base64url characters (D241)');
        }
        if (! Mcp::isMcpHost($redirectHost)) {
            throw new InvalidArgumentException('consent: `redirectHost` is not a lowercase host name or loopback address with its port (D241)');
        }
        if (! Mcp::isDisplayText($account, Mcp::MAX_ACCOUNT)) {
            throw new InvalidArgumentException('consent: `account` is 1 to '.Mcp::MAX_ACCOUNT.' characters');
        }

        return new self($request, $client, $redirectHost, $account, $max, $requested);
    }

    /** Every redirect URI of the client is a loopback address. */
    public function loopbackOnly(bool $loopbackOnly = true): self
    {
        $this->loopbackOnly = $loopbackOnly;

        return $this;
    }

    /** The levels that re-authenticate (only allowed levels above `read`). */
    public function reauth(McpLevel ...$levels): self
    {
        $this->reauth = array_values($levels);

        return $this;
    }

    public function grantDays(LevelDays $days): self
    {
        $this->grantDays = $days;

        return $this;
    }

    public function allows(McpLevel $level): bool
    {
        return $this->allowed[$level->value] ?? false;
    }

    public function requested(): McpLevel
    {
        return $this->requested;
    }

    public function needsReauth(McpLevel $level): bool
    {
        return in_array($level, $this->reauth, true);
    }

    public function reauthNamesALevel(): bool
    {
        return $this->reauth !== [];
    }

    public function requestId(): string
    {
        return $this->request;
    }

    /** Why the state breaks D241, if it does. */
    public function problem(): ?string
    {
        foreach ($this->reauth as $level) {
            if ($level === McpLevel::Read || ! $this->allows($level)) {
                return "consent: `reauth` names {$level->value}, a level the actor may not grant or `read` (D241)";
            }
        }
        $twice = Mcp::twice(array_map(static fn (McpLevel $level): string => $level->value, $this->reauth));
        if ($twice !== null) {
            return "consent: `reauth` {$twice}";
        }
        $loopback = Mcp::isLoopbackHost($this->redirectHost);
        if ($loopback && $this->client->verified) {
            return 'consent: a loopback redirect is never verified (D241, D243)';
        }
        if ($this->loopbackOnly && ! $loopback) {
            return 'consent: `loopbackOnly` with a public redirect host (D241)';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new InvalidPayload($problem);
        }

        return [
            'request' => $this->request,
            'client' => $this->client->toArray(),
            'redirectHost' => $this->redirectHost,
            'loopbackOnly' => $this->loopbackOnly,
            'account' => $this->account,
            'levels' => array_map(fn (McpLevel $level): array => ['id' => $level->value, 'allowed' => $this->allowed[$level->value] ?? false], McpLevel::all()),
            'requested' => $this->requested->value,
            'reauth' => array_map(static fn (McpLevel $level): string => $level->value, $this->reauth),
            'grantDays' => $this->grantDays->toArray(),
        ];
    }
}
