<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\DevMcp\Describe;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Page;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Laravel\Http\Middleware\SessionBeforeCsrf;
use Xite\Xitekit\Laravel\Pages;

/**
 * One page run as a user (D248 item 4): a GET through the application's HTTP kernel, as `as`,
 * with every database connection inside a transaction that is rolled back afterwards, cache
 * and session kept in the process, and the outbound subsystems faked.
 *
 * Each connection gets two nested transactions, so a handler that commits once more than it
 * began still leaves the server's own open; a call that ends the server's transaction anyway
 * (a raw `COMMIT`, MySQL DDL) is reported, since its writes may have stayed. A database
 * account that may only read is the firm boundary (docs/guide/coding-agents.md).
 *
 * @phpstan-import-type Element from Describe
 */
final class PageRun
{
    /** The largest answer read. */
    public const int MAX_ANSWER_BYTES = 1024 * 1024;

    private const string UNHELD = 'A database connection of the application could not open a transaction, so the page did not run.';

    /** Transactions the server opens on each connection. */
    private const int LEVELS = 2;

    private static bool $active = false;

    private static ?Page $captured = null;

    /** The application the fakes and stores were set up in. */
    private static ?Container $containedIn = null;

    /** @var array<int, array{0: Connection, 1: int}> connections in the run, by object id, with their level before it */
    private static array $held = [];

    /** Whether a connection could not be held. */
    private static bool $unheld = false;

    private function __construct(
        public readonly int $status,
        /** A `Content-Security-Policy` whose scripts are neither inline nor `eval` nor any origin (D133). */
        public readonly bool $cspStrict,
        /** A payload of a Xitekit kind that breaks a `check:schema` rule (doctor `page.rule`). */
        public readonly bool $ruleBroken = false,
        public readonly ?string $component = null,
        public readonly ?stdClass $schema = null,
        public readonly ?stdClass $shared = null,
        /** @var list<Element> */
        public readonly array $elements = [],
    ) {}

    /** Called by {@see Pages::render()}: the page a run renders. */
    public static function capture(Page $page): void
    {
        if (self::$active) {
            self::$captured = $page;
        }
    }

    public const string TOO_LARGE = 'The page answered more than 1 MiB.';

    /** @throws ToolRefusal */
    public static function run(?DevMcpApp $app, string $route, string $key): self
    {
        if ($app === null) {
            throw new ToolRefusal('No user has this key.');
        }
        self::contain();
        self::$active = true;
        self::$captured = null;
        self::$held = [];
        self::$unheld = false;
        try {
            $database = Container::getInstance()->make(DatabaseManager::class);
            foreach ($database->getConnections() as $connection) {
                self::hold($connection);
            }
            $user = $app->actAs($key);
            if ($user === null) {
                throw new ToolRefusal('No user has this key.');
            }
            $response = self::send($route, $user);
            $page = self::$captured;
        } catch (ToolRefusal $refusal) {
            throw $refusal;
        } catch (\Throwable) {
            throw new ToolRefusal('The page could not run.');
        } finally {
            self::$active = false;
            self::$captured = null;
            $kept = self::release();
            self::forgetSession();
        }
        if (self::$unheld) {
            throw new ToolRefusal(self::UNHELD);
        }
        if (! $kept) {
            throw new ToolRefusal('The page ended the server\'s database transaction, so its writes may have stayed; give the server a database account that may only read (docs/guide/coding-agents.md).');
        }

        return self::read($response, $page);
    }

    /** The fakes and in-process stores, once for the server's process; the stores emptied for each run. */
    private static function contain(): void
    {
        $app = Container::getInstance();
        if (self::$containedIn !== $app) {
            $config = $app->make('config');
            // Every named store and connection, not only the defaults: a handler may name one.
            $stores = $config->get('cache.stores');
            $config->set('cache.stores', array_map(static fn (): array => ['driver' => 'array', 'serialize' => true], is_array($stores) ? $stores : []) + ['array' => ['driver' => 'array', 'serialize' => true]]);
            $config->set(['cache.default' => 'array', 'cache.limiter' => 'array', 'session.driver' => 'array']);
            $connections = $config->get('broadcasting.connections');
            $config->set('broadcasting.connections', array_map(static fn (): array => ['driver' => 'null'], is_array($connections) ? $connections : []) + ['null' => ['driver' => 'null']]);
            $config->set('broadcasting.default', 'null');
            $app->make(BroadcastManager::class)->forgetDrivers();
            $cache = $app->make('cache');
            $cache->forgetDriver(array_keys(is_array($stores) ? $stores : []));
            $cache->setDefaultDriver('array');
            $app->make('session')->setDefaultDriver('array');
            foreach (['cache.store', 'session.store', RateLimiter::class, 'mailer'] as $instance) {
                $app->forgetInstance($instance);
            }
            Cache::clearResolvedInstances();
            Mail::fake();
            Notification::fake();
            Queue::fake();
            Bus::fake();
            Http::fake([]);
            Http::preventStrayRequests();
            Process::fake();
            Process::preventStrayProcesses();
            $disks = $config->get('filesystems.disks');
            foreach (array_keys(is_array($disks) ? $disks : []) as $disk) {
                Storage::fake((string) $disk);
            }
            Event::listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
                if (self::$active) {
                    self::hold($event->connection);
                }
            });
            self::$containedIn = $app;
        }
        $config = $app->make('config');
        $stores = $config->get('cache.stores');
        foreach (array_keys(is_array($stores) ? $stores : []) as $name) {
            $store = Cache::store((string) $name)->getStore();
            if (! $store instanceof ArrayStore) {
                throw new ToolRefusal('The page tools could not keep the cache and session stores in the process.');
            }
            // Nothing a run cached, counted or locked reaches the next run.
            $store->flush();
        }
        $session = $app->make('session')->driver();
        if (! $session instanceof Store || ! $session->getHandler() instanceof ArraySessionHandler) {
            throw new ToolRefusal('The page tools could not keep the cache and session stores in the process.');
        }
    }

    /** Opens the server's transactions on `$connection`, again after a reconnect reset them. */
    private static function hold(Connection $connection): void
    {
        $id = spl_object_id($connection);
        try {
            if (! isset(self::$held[$id])) {
                self::$held[$id] = [$connection, $connection->transactionLevel()];
            }
            $before = self::$held[$id][1];
            while ($connection->transactionLevel() < $before + self::LEVELS) {
                $connection->beginTransaction();
            }
        } catch (\Throwable) {
            // A connection that cannot open a transaction runs nothing in this call.
            self::$unheld = true;
            throw new ToolRefusal(self::UNHELD);
        }
    }

    /** Rolls every held connection back; whether each kept the server's transactions to the end. */
    private static function release(): bool
    {
        $kept = ! self::$unheld;
        foreach (self::$held as [$connection, $before]) {
            try {
                $pdo = $connection->getRawPdo();
                if ($pdo === null) {
                    // Disconnected: the server drops an open transaction with the session.
                    continue;
                }
                // A raw `COMMIT` or MySQL DDL ends the transaction behind Laravel's counter.
                if ($connection->transactionLevel() < $before + self::LEVELS || ! $pdo instanceof \PDO || ! $pdo->inTransaction()) {
                    $kept = false;
                }
                if ($connection->transactionLevel() > $before) {
                    $connection->rollBack($before);
                }
            } catch (\Throwable) {
                $kept = false;
            }
        }
        self::$held = [];

        return $kept;
    }

    /** The array handler keeps each run's saved payload for the life of the process. */
    private static function forgetSession(): void
    {
        try {
            $session = Container::getInstance()->make('session')->driver();
            if (! $session instanceof Store) {
                return;
            }
            $session->getHandler()->destroy($session->getId());
            $session->flush();
        } catch (\Throwable) {
        }
    }

    private static function send(string $route, Authenticatable $user): Response
    {
        $app = Container::getInstance();
        $auth = $app->make('auth');
        $auth->forgetGuards();
        $session = $app->make('session')->driver();
        assert($session instanceof Store);
        $session->flush();
        $session->setId(null);
        $app->forgetScopedInstances();
        Inertia::flushShared();
        $app->make('cookie')->flushQueuedCookies();
        $guard = SessionBeforeCsrf::guards()[0];
        if ($guard !== null) {
            $auth->shouldUse($guard);
        }
        $request = self::request($route);
        $stateful = $auth->guard($guard);
        if ($stateful instanceof StatefulGuard) {
            // A real sign-in, so the login listeners run (session secrets, D73 handles) and the
            // request carries the session cookie as the user's browser would.
            $stateful->login($user);
            $session->save();
            $name = $session->getName();
            $id = $session->getId();
            $encrypter = $app->make(Encrypter::class);
            $plain = $app->make(EncryptCookies::class)->isDisabled($name);
            $request->cookies->set($name, $plain ? $id : $encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()).$id, false));
            $auth->forgetGuards();
        } else {
            $stateful->setUser($user);
        }
        $kernel = $app->make(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    /**
     * The GET of `$route` as the renderer sends it from the application's origin: the request
     * the route check matches and the kernel then handles.
     */
    public static function request(string $route): Request
    {
        $headers = str_starts_with($route, DevServer::PROTOCOL_PREFIX)
            // As the renderer sends its plain-JSON calls (D24).
            ? ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_XITEKIT' => '1']
            : ['HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_INERTIA_VERSION' => (string) Inertia::getVersion()];
        $origin = rtrim(is_string(config('app.url')) ? config('app.url') : 'http://localhost', '/');

        return Request::create($origin.$route, 'GET', server: [...$headers, 'HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    /** @throws ToolRefusal */
    private static function read(Response $response, ?Page $page): self
    {
        $status = $response->getStatusCode();
        $csp = self::strictCsp($response->headers->get('Content-Security-Policy'));
        $body = $response->getContent();
        if (is_string($body) && strlen($body) > self::MAX_ANSWER_BYTES) {
            throw new ToolRefusal(self::TOO_LARGE);
        }
        if ($status !== 200 || ! is_string($body)) {
            return new self($status, $csp);
        }
        try {
            $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new self($status, $csp);
        }
        if (! $decoded instanceof stdClass) {
            return new self($status, $csp);
        }
        if ($response->headers->get('X-Inertia') === 'true') {
            $props = $decoded->props ?? null;
            $schema = $props instanceof stdClass ? ($props->schema ?? null) : null;
            if (! $schema instanceof stdClass) {
                return new self($status, $csp);
            }
            // Only the page the answer carries: a handler may have rendered another one first.
            if ($page !== null && ($schema->kind ?? null) !== self::kindOf($page)) {
                $page = null;
            }
            if (($decoded->component ?? null) !== 'Xitekit') {
                return new self($status, $csp);
            }
            $valid = self::valid($schema, $page !== null);
            if ($valid !== true) {
                return new self($status, $csp, $valid === false);
            }
            $shared = $props->xk ?? null;

            return new self(
                $status,
                $csp,
                false,
                'Xitekit',
                $schema,
                $shared instanceof stdClass ? $shared : null,
                $page !== null ? Describe::of($page->builder()) : Describe::payload(self::assoc($schema)),
            );
        }
        $valid = self::valid($decoded, false);
        if ($valid !== true) {
            return new self($status, $csp, $valid === false);
        }

        return new self($status, $csp, false, null, $decoded, null, Describe::payload(self::assoc($decoded)));
    }

    private static function kindOf(Page $page): string
    {
        return match (true) {
            $page->builder() instanceof Table => 'table',
            $page->builder() instanceof Form => 'form',
            $page->builder() instanceof Dashboard => 'dashboard',
            default => 'detail',
        };
    }

    /**
     * A Xitekit payload: built by the builders, or one of the four kinds without a rule broken.
     * `true` when it is one, `false` for a Xitekit kind that breaks a rule, `null` for no kind.
     */
    private static function valid(stdClass $schema, bool $built): ?bool
    {
        $kind = $schema->kind ?? null;
        if (! in_array($kind, ['table', 'form', 'dashboard', 'detail'], true)) {
            return null;
        }
        try {
            return $built || Lint::problems($kind, $schema) === [];
        } catch (\Throwable) {
            return false;
        }
    }

    private static function strictCsp(?string $policy): bool
    {
        if ($policy === null) {
            return false;
        }
        $directives = [];
        foreach (explode(';', $policy) as $directive) {
            $words = preg_split('/\s+/', trim($directive), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words !== [] && ! isset($directives[strtolower($words[0])])) {
                $directives[strtolower($words[0])] = array_slice($words, 1);
            }
        }
        $scripts = $directives['script-src'] ?? $directives['default-src'] ?? null;
        if ($scripts === null) {
            return false;
        }

        return array_intersect(array_map(strtolower(...), $scripts), ["'unsafe-inline'", "'unsafe-eval'", '*', 'http:', 'https:', 'data:']) === [];
    }

    /** @return array<array-key, mixed> */
    private static function assoc(stdClass $value): array
    {
        $array = json_decode((string) json_encode($value), true);

        return is_array($array) ? $array : [];
    }
}
