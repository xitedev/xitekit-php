<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Uri\WhatWg\Url;
use Xite\Xitekit\Core\Auth\LevelDays;
use Xite\Xitekit\Core\Auth\McpLimits;

/** The optional hooks of {@see McpApp} with their defaults. */
abstract class McpAppDefaults implements McpApp
{
    /** {@see mcpUrl()} without its last `/mcp` segment, else its origin. */
    public function issuer(): string
    {
        $url = rtrim($this->mcpUrl(), '/');
        if (str_ends_with($url, '/mcp')) {
            $base = substr($url, 0, -4);
            if (substr_count($base, '/') >= 2 && ! str_ends_with($base, '/') && ! str_ends_with($base, ':/')) {
                return $base;
            }
        }
        $parsed = Url::parse($url);

        return $parsed === null ? '' : $parsed->getScheme().'://'.$parsed->getAsciiHost().($parsed->getPort() === null ? '' : ':'.$parsed->getPort());
    }

    /** 120 reads, 30 writes and 10 destructive calls a minute, 4 at once, 300 requests a minute, 1 MiB bodies. */
    public function budget(): Budget
    {
        return new Budget;
    }

    /**
     * The system resolver: A and AAAA records, one try of one second per name server (an
     * agent's name server must not hold a worker); none when the lookup fails.
     */
    public function resolve(string $host): array
    {
        $before = getenv('RES_OPTIONS');
        putenv('RES_OPTIONS=timeout:1 attempts:1');
        try {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        } finally {
            putenv($before === false ? 'RES_OPTIONS' : "RES_OPTIONS={$before}");
        }
        if (! is_array($records)) {
            return [];
        }
        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /** `/oauth/authorize/consent`. */
    public function consentUrl(): string
    {
        return '/oauth/authorize/consent';
    }

    /** None: every client is shown unverified. */
    public function trustedClientHosts(): array
    {
        return [];
    }

    /** Any public host. */
    public function redirectHosts(): ?array
    {
        return null;
    }

    /** Unknown: an actor without password or two-factor approves `read` only. */
    public function signedInAt(Request $request): ?int
    {
        return null;
    }

    /** 20 tokens; at most 365, 90 and 30 days. */
    public function limits(): McpLimits
    {
        return McpLimits::defaults();
    }

    public function grantDays(): LevelDays
    {
        return McpGrants::defaultCeilingDays();
    }

    public function refreshDays(): LevelDays
    {
        return McpGrants::defaultRefreshDays();
    }

    /** A log entry on the default channel. */
    public function notify(Authenticatable $user, McpEvent $event): void
    {
        Log::info('MCP event', ['xitekit_mcp' => $event->toArray()]);
    }

    /** A log entry on the default channel. */
    public function oauthAudit(OAuthAudit $entry): void
    {
        Log::info('MCP OAuth event', ['xitekit_mcp' => $entry->toArray()]);
    }

    /** A log entry on the default channel. */
    public function audit(Authenticatable $user, CallAudit $entry): void
    {
        Log::info('MCP tool call', ['xitekit_mcp' => $entry->toArray()]);
    }
}
