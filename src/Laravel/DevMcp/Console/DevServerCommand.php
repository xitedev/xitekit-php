<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp\Console;

use Illuminate\Console\Command;
use stdClass;
use Xite\Xitekit\Core\Spec;
use Xite\Xitekit\Laravel\DevMcp\DevMcpApp;
use Xite\Xitekit\Laravel\DevMcp\DevServer;
use Xite\Xitekit\Laravel\Mcp\McpServer;

/**
 * `php artisan xitekit:mcp`: the development MCP server over stdio (D248), one JSON-RPC message
 * per line. Off unless `XITEKIT_DEV_MCP=true` and `APP_ENV` is `local` or `testing`; then it
 * prints the closed text on stderr and ends with 1. stdout carries only protocol messages.
 */
final class DevServerCommand extends Command
{
    protected $signature = 'xitekit:mcp';

    protected $description = 'Serve the xitekit development MCP server for coding agents over stdio (off unless XITEKIT_DEV_MCP=true in a local or testing environment)';

    /** The longest message line read; a longer one is refused and the server goes on. */
    private const int MAX_LINE_BYTES = 1024 * 1024;

    public function handle(): int
    {
        // `--env` picks another `.env` file, and with it both locks: the server runs only on the default one.
        if (! DevServer::isOpen() || $this->input->hasParameterOption('--env', true)) {
            fwrite(STDERR, DevServer::spec()['closed']."\n");

            return self::FAILURE;
        }
        // A notice printed to stdout would break the protocol stream.
        ini_set('display_errors', 'stderr');
        $server = new DevServer($this->laravel->bound(DevMcpApp::class) ? $this->laravel->make(DevMcpApp::class) : null);
        $this->serve($server, STDIN, STDOUT);

        return self::SUCCESS;
    }

    /**
     * Answers each message read from `$in` on `$out` until `$in` ends.
     *
     * @param  resource  $in
     * @param  resource  $out
     */
    public function serve(DevServer $server, $in, $out): void
    {
        while (($line = fgets($in, self::MAX_LINE_BYTES + 2)) !== false) {
            if (strlen($line) > self::MAX_LINE_BYTES && ! str_ends_with($line, "\n")) {
                // Skip the rest of the oversized line.
                while (($more = fgets($in, self::MAX_LINE_BYTES)) !== false && ! str_ends_with($more, "\n")) {
                }
                $this->send($out, self::failure(null, -32600, 'Invalid Request'));

                continue;
            }
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $answer = $this->answer($server, $line);
            if ($answer !== null) {
                $this->send($out, $answer);
            }
        }
    }

    /** @return array<string, mixed>|null the response, or null for a notification */
    public function answer(DevServer $server, string $line): ?array
    {
        try {
            $message = json_decode($line, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::failure(null, -32700, 'Parse error');
        }
        if (! $message instanceof stdClass || ($message->jsonrpc ?? null) !== '2.0') {
            return self::failure(null, -32600, 'Invalid Request');
        }
        if (! property_exists($message, 'id') || ! property_exists($message, 'method')) {
            // A notification, or a response to nothing this server asked.
            return null;
        }
        $id = $message->id;
        $method = $message->method;
        if (! is_int($id) && ! is_string($id)) {
            return self::failure(null, -32600, 'Invalid Request');
        }
        if (! is_string($method)) {
            return self::failure($id, -32600, 'Invalid Request');
        }
        $params = $message->params ?? new stdClass;
        if (! $params instanceof stdClass) {
            return self::failure($id, -32602, 'Invalid params');
        }

        return match ($method) {
            'initialize' => self::result($id, self::handshake($params->protocolVersion ?? null)),
            'ping' => self::result($id, new stdClass),
            'tools/list' => self::result($id, ['tools' => DevServer::tools()]),
            'tools/call' => $this->toolCall($server, $id, $params),
            default => self::failure($id, -32601, 'Method not found'),
        };
    }

    /** @return array<string, mixed> */
    private function toolCall(DevServer $server, int|string $id, stdClass $params): array
    {
        $name = $params->name ?? null;
        $args = $params->arguments ?? new stdClass;
        if (! is_string($name) || ! $args instanceof stdClass) {
            return self::failure($id, -32602, 'Invalid params');
        }
        [$ok, $value] = $server->call($name, $args);
        if (! $ok) {
            return self::result($id, ['content' => [['type' => 'text', 'text' => $value]], 'isError' => true]);
        }

        return self::result($id, [
            'content' => [['type' => 'text', 'text' => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'structuredContent' => $value,
        ]);
    }

    /** @return array<string, mixed> */
    private static function handshake(mixed $asked): array
    {
        $versions = McpServer::PROTOCOL_VERSIONS;

        return [
            'protocolVersion' => is_string($asked) && in_array($asked, $versions, true) ? $asked : $versions[array_key_last($versions)],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'xitekit-dev', 'version' => Spec::VERSION],
            'instructions' => DevServer::spec()['instructions'],
        ];
    }

    /** @return array<string, mixed> */
    private static function result(int|string $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private static function failure(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $message
     */
    private function send($out, array $message): void
    {
        fwrite($out, json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
        fflush($out);
    }
}
