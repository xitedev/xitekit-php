<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Mcp;

use GuzzleHttp\ClientInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use Uri\WhatWg\Url;
use Xite\Xitekit\Core\Mcp\OAuth\ClientDocument;
use Xite\Xitekit\Core\Mcp\OAuth\DocumentRefusal;
use Xite\Xitekit\Core\Mcp\OAuth\Ip;
use Xite\Xitekit\Core\Mcp\OAuth\Redirect;
use Xite\Xitekit\Core\Mcp\OAuth\Uri;
use Xite\Xitekit\Core\Mcp\TokenSecret;
use Xite\Xitekit\Core\Secret;

/**
 * OAuth clients (D243 item 4): stored client metadata documents and pre-registered clients.
 * There is no dynamic registration: a client exists once the authorize page fetched its
 * metadata document after sign-in, or an operator registered it
 * (`xitekit:mcp:client:create`). The token and revocation endpoints only look clients up.
 */
final readonly class McpClients
{
    /** The most redirect URIs of a pre-registered client. */
    public const int MAX_REDIRECT_URIS = 10;

    /** The longest client id the table keeps. */
    public const int MAX_CLIENT_ID_BYTES = 512;

    /** How long a metadata document fetch may take, connection and body included (the lookup before it has its own bound, {@see McpAppDefaults::resolve()}). */
    public const int FETCH_SECONDS = 3;

    private const array COLUMNS = ['id', 'client_id', 'kind', 'name', 'client_uri', 'redirect_uris', 'auth_method', 'disabled_at'];

    public function __construct(private McpDatabase $db = new McpDatabase) {}

    /** The client `$clientId`, disabled or not. */
    public function find(string $clientId): ?McpClient
    {
        if (strlen($clientId) > self::MAX_CLIENT_ID_BYTES) {
            return null;
        }
        // Looked up by the digest: no collation folds two ids into one.
        $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::CLIENTS)->select(self::COLUMNS)
            ->where('client_key', self::keyOf($clientId))->first());

        return $row === null || $row->client_id !== $clientId ? null : McpClient::fromRow($row);
    }

    /** The client with row id `$id`. */
    public function findByRef(int $id): ?McpClient
    {
        $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::CLIENTS)->select(self::COLUMNS)->where('id', $id)->first());

        return $row === null ? null : McpClient::fromRow($row);
    }

    /** Whether `$presented` is the secret of the confidential `$client`, compared by digest in constant time. */
    public function secretMatches(McpClient $client, #[\SensitiveParameter] string $presented): bool
    {
        $stored = $this->db->run(fn (): mixed => $this->db->table(McpTables::CLIENTS)->where('id', $client->id)->value('secret_hash'));

        return $client->isConfidential() && is_string($stored) && hash_equals($stored, TokenSecret::hashOf($presented));
    }

    /**
     * Registers a client by hand: an agent without client metadata documents. A confidential
     * client gets a secret, returned once.
     *
     * @param  list<string>  $redirectUris
     */
    public function register(string $name, array $redirectUris, bool $confidential): RegisteredClient|ClientRefusal
    {
        $name = mb_strlen($name) > ClientDocument::MAX_NAME_CHARS ? null : ClientDocument::sanitizeName($name);
        if ($name === null || $name === '') {
            return ClientRefusal::BadName;
        }
        if ($redirectUris === [] || count($redirectUris) > self::MAX_REDIRECT_URIS || array_any($redirectUris, static fn (string $uri): bool => ! Redirect::check($uri) instanceof Redirect)) {
            return ClientRefusal::BadRedirect;
        }
        // Not `xkmcp_`: that prefix marks tokens, which every other route refuses.
        do {
            $clientId = 'xkclient_'.substr(TokenSecret::randomText(), 0, 22);
            $secret = $confidential ? TokenSecret::randomText() : null;
        } while (stripos($clientId.$secret, 'xkmcp_') !== false);
        $this->db->run(fn (): bool => $this->db->table(McpTables::CLIENTS)->insert([
            'client_key' => self::keyOf($clientId), 'client_id' => $clientId, 'kind' => 'preregistered', 'name' => $name,
            'redirect_uris' => json_encode($redirectUris, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'auth_method' => $confidential ? 'secret' : 'none', 'secret_hash' => $secret === null ? null : TokenSecret::hashOf($secret),
            'created_at' => McpTokens::clock(),
        ]));
        $client = $this->find($clientId) ?? throw new \RuntimeException('the MCP client was not stored');

        return new RegisteredClient($client, $secret === null ? null : new Secret($secret));
    }

    /** Disables `$clientId`: its tokens stop working at once, its grants stay for the record. False when there is no such enabled client. */
    public function disable(string $clientId): bool
    {
        if (strlen($clientId) > self::MAX_CLIENT_ID_BYTES) {
            return false;
        }

        return $this->db->run(fn (): int => $this->db->table(McpTables::CLIENTS)->where('client_key', self::keyOf($clientId))
            ->where('client_id', $clientId)->whereNull('disabled_at')->update(['disabled_at' => McpTokens::clock()])) > 0;
    }

    /**
     * The client whose id is the metadata document `$url`, fetched and stored when the stored
     * copy is missing or stale: only after sign-in, on port 443 to an address the resolver gave
     * that is public unicast (every address checked, the connection pinned to the first), no
     * proxy, no redirects, 3 seconds, 16 KiB. A fresh stored copy is used as is; a disabled
     * client stays disabled (and is not fetched again).
     */
    public function cimdClient(McpApp $app, Url $url): McpClient|FetchRefusal|DocumentRefusal
    {
        $clientId = $url->toAsciiString();
        if (Uri::clientDocumentUrl($clientId) === null || strlen($clientId) > self::MAX_CLIENT_ID_BYTES) {
            return DocumentRefusal::IdMismatch;
        }
        $now = McpTokens::clock();
        $stored = $this->db->run(fn (): ?object => $this->db->table(McpTables::CLIENTS)->select([...self::COLUMNS, 'metadata_expires_at'])
            ->where('client_key', self::keyOf($clientId))->where('kind', 'cimd')->first());
        if ($stored !== null && $stored->client_id === $clientId
            && (isset($stored->disabled_at) || (McpClient::number($stored->metadata_expires_at ?? null) ?? 0) > $now)) {
            return McpClient::fromRow($stored);
        }
        $fetched = self::fetch($app, $url);
        if (! is_array($fetched)) {
            return $fetched;
        }

        return $this->store($fetched[0], $now, $fetched[1]);
    }

    /** Records a use of the client, at most once a minute. */
    public function touch(int $id): void
    {
        $now = McpTokens::clock();
        $this->db->run(fn (): int => $this->db->table(McpTables::CLIENTS)->where('id', $id)
            ->where(static fn (Builder $query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<=', $now - 60))
            ->update(['last_used_at' => $now]));
    }

    /** The unique key of a client id. */
    public static function keyOf(string $clientId): string
    {
        return hash('sha256', $clientId);
    }

    /** @return array{ClientDocument, int}|FetchRefusal|DocumentRefusal */
    private static function fetch(McpApp $app, Url $url): array|FetchRefusal|DocumentRefusal
    {
        // The transport guarantees below hold on Guzzle 8's cURL handler only: refuse otherwise.
        if (! self::transportHolds()) {
            Log::error('xitekit: MCP client documents need guzzlehttp/guzzle 8 and ext-curl; the fetch is refused');

            return FetchRefusal::Unreachable;
        }
        $host = (string) $url->getAsciiHost();
        try {
            $addresses = (static fn (): mixed => $app->resolve($host))();
        } catch (Throwable) {
            return FetchRefusal::Unreachable;
        }
        if (! is_array($addresses) || $addresses === []) { // @phpstan-ignore function.alreadyNarrowedType (an app's resolver may return anything)
            return FetchRefusal::Unreachable;
        }
        $pinned = [];
        foreach ($addresses as $address) {
            if (! is_string($address) || ! Ip::isGlobalUnicast($address)) { // @phpstan-ignore function.alreadyNarrowedType
                return FetchRefusal::Address;
            }
            $pinned[] = str_contains($address, ':') ? "[{$address}]" : $address;
        }
        try {
            $response = Http::withOptions(self::transport($host, $pinned))
                ->withHeaders(['Accept' => 'application/json', 'Accept-Encoding' => 'identity'])
                ->get($url->toAsciiString());
        } catch (Throwable) {
            return FetchRefusal::Unreachable;
        }
        if ($response->status() !== 200) {
            return FetchRefusal::Status;
        }
        $encoding = strtolower(trim($response->header('Content-Encoding')));
        if ($encoding !== '' && $encoding !== 'identity') {
            return DocumentRefusal::TooLarge;
        }
        $body = $response->body();
        if (strlen($body) > ClientDocument::MAX_BYTES) {
            return DocumentRefusal::TooLarge;
        }
        $document = ClientDocument::parse($url->toAsciiString(), $body);
        if ($document instanceof DocumentRefusal) {
            return $document;
        }

        return [$document, ClientDocument::cacheSeconds($response->header('Cache-Control') ?: null)];
    }

    /**
     * The Guzzle options of a document fetch: every guarantee said out loud, so no global
     * option of the application weakens it.
     *
     * @param  list<string>  $pinned
     * @return array<string, mixed>
     *
     * @internal
     */
    public static function transport(string $host, array $pinned): array
    {
        return [
            'allow_redirects' => false,
            'verify' => true,
            'timeout' => self::FETCH_SECONDS,
            'connect_timeout' => self::FETCH_SECONDS,
            'protocols' => ['https'],
            // No proxy, environment ones included: a proxy would resolve the host itself.
            'proxy' => ['http' => null, 'https' => null, 'no' => ['*']],
            // Bytes as sent: a compressed body would inflate past the limit after the check.
            'decode_content' => false,
            // Stops a body past the limit while it downloads, whatever its length says (the
            // fetch then answers unreachable).
            'progress' => static fn (int $total, int $downloaded): bool => $downloaded > ClientDocument::MAX_BYTES || $total > ClientDocument::MAX_BYTES,
            'curl' => [
                // Connect to the addresses checked above, never ones a second lookup gives,
                // on a connection of its own.
                CURLOPT_RESOLVE => ["{$host}:443:".implode(',', $pinned)],
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
            ],
        ];
    }

    private static function transportHolds(): bool
    {
        // Read at run time: the Guzzle installed with the app may be 7, which composer allows.
        $major = constant(ClientInterface::class.'::MAJOR_VERSION');

        return function_exists('curl_init') && is_int($major) && $major >= 8; // @phpstan-ignore function.alreadyNarrowedType, greaterOrEqual.alwaysTrue
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @phpstan-impure
     */
    private function updateDocument(string $key, array $values): int
    {
        return $this->db->run(fn (): int => $this->db->table(McpTables::CLIENTS)->where('client_key', $key)->where('kind', 'cimd')->update($values));
    }

    /** Stores a fetched document: a new client, or the stored one updated (its grants stay; a redirect URI it dropped stops new authorizations). */
    private function store(ClientDocument $document, int $now, int $seconds): McpClient
    {
        $key = self::keyOf($document->clientId);
        $values = [
            'name' => $document->name, 'client_uri' => $document->clientUri,
            'redirect_uris' => json_encode($document->redirectUris, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'metadata_fetched_at' => $now, 'metadata_expires_at' => $now + $seconds,
        ];
        if ($this->updateDocument($key, $values) === 0) {
            try {
                $this->db->run(fn (): bool => $this->db->table(McpTables::CLIENTS)->insert([
                    'client_key' => $key, 'client_id' => $document->clientId, 'kind' => 'cimd', 'auth_method' => 'none', 'created_at' => $now, ...$values,
                ]));
            } catch (McpRace $race) {
                // Two fetches racing (MySQL counts changed rows, so an identical update reads
                // 0): the row is there. A pre-registered client of that id is never updated.
                $this->updateDocument($key, $values);
                if (! $this->db->run(fn (): bool => $this->db->table(McpTables::CLIENTS)->where('client_key', $key)->where('kind', 'cimd')->exists())) {
                    throw $race;
                }
            }
        }
        $row = $this->db->run(fn (): ?object => $this->db->table(McpTables::CLIENTS)->select(self::COLUMNS)
            ->where('client_key', $key)->where('kind', 'cimd')->first());

        return $row === null ? throw new \RuntimeException('the MCP client document was not stored') : McpClient::fromRow($row);
    }
}
