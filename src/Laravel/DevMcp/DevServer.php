<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

use Illuminate\Container\Container;
use Illuminate\Support\Env;
use stdClass;
use Xite\Xitekit\Core\DevMcp\DevSchema;
use Xite\Xitekit\Core\DevMcp\Docs;
use Xite\Xitekit\Core\Href;

/**
 * The development MCP server's tools (D248): the locks, the tool list of the spec, argument
 * checks and each tool's answer. {@see Console\DevServerCommand} serves it over stdio; nothing
 * serves it over HTTP.
 *
 * @phpstan-import-type DocsIndex from Docs
 */
final class DevServer
{
    /** The variable of lock (a); lock (b) is `APP_ENV` exactly `local` or `testing`. */
    public const string ENABLE_VARIABLE = 'XITEKIT_DEV_MCP';

    /** The protocol prefix under which GET endpoints may run besides the listed pages. */
    public const string PROTOCOL_PREFIX = '/_xk/';

    /** The size an answer may have. */
    public const int MAX_ANSWER_BYTES = 1024 * 1024;

    private const string DATA = __DIR__.'/../../../resources/dev-mcp/';

    private static ?DevSchema $redaction = null;

    /** @var array{closed: string, instructions: string, tools: list<stdClass>}|null */
    private static ?array $spec = null;

    /** @var array<string, DocsIndex> */
    private static array $indexes = [];

    public function __construct(private readonly ?DevMcpApp $app = null) {}

    /** Both locks open: the variable is exactly `true` and the environment `local` or `testing`. */
    public static function isOpen(): bool
    {
        return Env::getRepository()->get(self::ENABLE_VARIABLE) === 'true' && self::environmentOpen();
    }

    /** Lock (b) alone. */
    public static function environmentOpen(): bool
    {
        $env = config('app.env');

        return $env === 'local' || $env === 'testing';
    }

    /** @return array{closed: string, instructions: string, tools: list<stdClass>} */
    public static function spec(): array
    {
        if (self::$spec === null) {
            $list = json_decode((string) file_get_contents(self::DATA.'tools.json'), false, 512, JSON_THROW_ON_ERROR);
            if (! $list instanceof stdClass || ! is_string($list->closed ?? null) || ! is_string($list->instructions ?? null) || ! is_array($list->tools ?? null)) {
                throw new \LogicException('resources/dev-mcp/tools.json is broken');
            }
            /** @var list<stdClass> $tools */
            $tools = array_values($list->tools);
            self::$spec = ['closed' => $list->closed, 'instructions' => $list->instructions, 'tools' => $tools];
        }

        return self::$spec;
    }

    /**
     * What `tools/list` answers now: every tool while both locks are open, none otherwise.
     *
     * @return list<array<string, mixed>>
     */
    public static function tools(): array
    {
        if (! self::isOpen()) {
            return [];
        }

        return array_map(static fn (stdClass $tool): array => array_filter([
            'name' => $tool->name,
            'title' => $tool->title ?? null,
            'description' => $tool->description,
            'inputSchema' => $tool->inputSchema,
            'outputSchema' => $tool->outputSchema,
            'annotations' => $tool->annotations,
        ], static fn (mixed $value): bool => $value !== null), self::spec()['tools']);
    }

    /**
     * One call: the answer, or the refusal's text (a tool error). Both locks are checked again.
     *
     * @return array{0: true, 1: stdClass}|array{0: false, 1: string}
     */
    public function call(string $name, stdClass $args): array
    {
        if (! self::isOpen()) {
            return [false, self::spec()['closed']];
        }

        return $this->tool($name, $args);
    }

    /**
     * A call with lock (a) taken as open, for an application's tests: only inside the unit-test
     * runner, and the environment lock still holds. Never reachable from the command.
     *
     * @internal
     *
     * @return array{0: true, 1: stdClass}|array{0: false, 1: string}
     */
    public function callForTests(string $name, stdClass $args): array
    {
        if (! self::environmentOpen() || ! app()->runningUnitTests()) {
            return [false, self::spec()['closed']];
        }

        return $this->tool($name, $args);
    }

    /** @return array{0: true, 1: stdClass}|array{0: false, 1: string} */
    private function tool(string $name, stdClass $args): array
    {
        try {
            $args = new ToolArgs($args);
            $answer = match ($name) {
                'search-docs' => $this->search($args->only('query', 'area')),
                'read-doc' => $this->read($args->only('page', 'section')),
                'list-pages' => $this->listPages($args->only()),
                'describe-page' => $this->describe($args->only('route', 'as')),
                'page-schema' => $this->pageSchema($args->only('route', 'as')),
                'doctor' => $this->doctor($args->only('route', 'as')),
                default => throw new ToolRefusal('Unknown tool.'),
            };
        } catch (ToolRefusal $refusal) {
            return [false, $refusal->getMessage()];
        } catch (\Throwable) {
            // D248: a message is the backend's fixed text, never an exception's.
            return [false, 'The tool failed.'];
        }
        $json = json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || strlen($json) > self::MAX_ANSWER_BYTES) {
            return [false, 'The answer is larger than 1 MiB; ask for less.'];
        }

        return [true, $answer];
    }

    private function search(ToolArgs $args): stdClass
    {
        $query = $args->text('query', 1, 200) ?? throw new ToolRefusal('`query` is required.');
        $area = $args->text('area', 0, 200);
        $matches = Docs::search(self::indexes(), $query, $area === '' ? null : $area);

        return (object) ['matches' => $matches];
    }

    private function read(ToolArgs $args): stdClass
    {
        $id = $args->text('page', 1, 200) ?? throw new ToolRefusal('`page` is required.');
        $section = $args->count('section');
        foreach (self::indexes() as $index) {
            foreach ($index['pages'] as $page) {
                if ($page['page'] === $id) {
                    $answer = Docs::read($page, $section) ?? throw new ToolRefusal('No such section in this page.');

                    return (object) $answer;
                }
            }
        }
        throw new ToolRefusal('No such page; find pages with `search-docs`.');
    }

    private function listPages(ToolArgs $args): stdClass
    {
        return (object) ['pages' => array_map(static fn (DevPage $page): array => $page->toArray(), array_slice($this->pages(), 0, 2000))];
    }

    private function describe(ToolArgs $args): stdClass
    {
        [$route, $ran] = $this->runPage($args);
        $answer = ['route' => $route, 'actor' => $args->actor(), 'status' => $ran->status];
        $kind = $ran->schema->kind ?? null;
        if (is_string($kind)) {
            $answer['kind'] = $kind;
        }
        $answer['elements'] = $ran->schema !== null ? $ran->elements : [];

        return (object) $answer;
    }

    private function pageSchema(ToolArgs $args): stdClass
    {
        [$route, $ran] = $this->runPage($args);
        $answer = ['route' => $route, 'actor' => $args->actor(), 'status' => $ran->status];
        if ($ran->schema !== null) {
            $redaction = self::redaction();
            if ($ran->component !== null) {
                $answer['component'] = $ran->component;
            }
            $answer['schema'] = $redaction->redact($ran->schema);
            if ($ran->shared !== null) {
                $answer['shared'] = $redaction->redact($ran->shared);
            }
        }

        return (object) $answer;
    }

    private function doctor(ToolArgs $args): stdClass
    {
        $route = $args->text('route', 1, 2048);
        $user = $args->user();

        return (object) ['findings' => Doctor::report($this, $this->app, $route, $user, $user === null ? null : $args->actor())];
    }

    /** The redaction table of `resources/dev-mcp/keys.json` (the spec's, word for word). */
    /** @internal */
    public static function redaction(): DevSchema
    {
        if (self::$redaction === null) {
            $table = json_decode((string) file_get_contents(self::DATA.'keys.json'), false, 512, JSON_THROW_ON_ERROR);
            if (! $table instanceof stdClass) {
                throw new \LogicException('resources/dev-mcp/keys.json is broken');
            }
            self::$redaction = new DevSchema($table);
        }

        return self::$redaction;
    }

    /** @return array{0: string, 1: PageRun} */
    private function runPage(ToolArgs $args): array
    {
        $route = $args->text('route', 1, 2048) ?? throw new ToolRefusal('`route` is required.');
        $user = $args->user() ?? throw new ToolRefusal('`as` is required.');
        if (! $this->routeAllowed($route) || ! $this->dispatched($route)) {
            throw new ToolRefusal('The route is not a page `list-pages` lists or a GET endpoint under /_xk/.');
        }

        return [$route, PageRun::run($this->app, $route, $user)];
    }

    /**
     * Whether the router sends a GET of `$route` to a listed page's own route, or to a route
     * under the protocol prefix: a template that also fills another route's path is not enough.
     */
    public function dispatched(string $route): bool
    {
        $path = substr($route, 0, strcspn($route, '?#'));
        try {
            $matched = Container::getInstance()->make('router')->getRoutes()->match(PageRun::request($route));
        } catch (\Throwable) {
            return false;
        }
        $uri = '/'.ltrim($matched->uri(), '/');
        if (str_starts_with($path, self::PROTOCOL_PREFIX)) {
            return str_starts_with($uri, self::PROTOCOL_PREFIX);
        }
        foreach ($this->pages() as $page) {
            if ($page->route === $uri && $page->matches($path)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<DevPage> */
    public function pages(): array
    {
        return $this->app?->pages() ?? [];
    }

    /**
     * Whether `$route` may run: a `localHref` without dot segments whose path is under the
     * protocol prefix or fills a listed page's template.
     */
    public function routeAllowed(string $route): bool
    {
        if (! Href::isLocal($route)) {
            return false;
        }
        $path = substr($route, 0, strcspn($route, '?#'));
        if (str_starts_with($path, self::PROTOCOL_PREFIX)) {
            return true;
        }
        foreach ($this->pages() as $page) {
            if ($page->matches($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The docs indexes in search order: the spec's and this package's (built with the package),
     * then the renderer's when its package is installed beside the application.
     *
     * @return list<DocsIndex>
     */
    public static function indexes(): array
    {
        $out = [self::stored('spec'), self::stored('backend')];
        $renderer = Renderer::installed();
        if ($renderer?->docs !== null) {
            $out[] = $renderer->docs;
        }

        return $out;
    }

    /** @return DocsIndex */
    private static function stored(string $source): array
    {
        if (! isset(self::$indexes[$source])) {
            /** @var DocsIndex $index */
            $index = json_decode((string) file_get_contents(self::DATA."docs-{$source}.json"), true, 512, JSON_THROW_ON_ERROR);
            self::$indexes[$source] = $index;
        }

        return self::$indexes[$source];
    }
}
