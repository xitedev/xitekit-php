<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Xite\Xitekit\Laravel\DevMcp\Console\DevServerCommand;
use Xite\Xitekit\Laravel\DevMcp\DevMcpApp;
use Xite\Xitekit\Laravel\DevMcp\DevPage;
use Xite\Xitekit\Laravel\DevMcp\DevServer;
use Xite\Xitekit\Laravel\DevMcp\PageKind;
use Xite\Xitekit\Tests\Support\Spec;

// D248: the development MCP server's locks, tool list, docs tools and stdio protocol.

final class DevServerTestApp implements DevMcpApp
{
    public function pages(): array
    {
        return [
            DevPage::at('/admin/items', PageKind::Table)->named('admin.items')->menu('Catalog', 'Items')->ability('items.see'),
            DevPage::at('/admin/items/{item}', PageKind::Detail),
        ];
    }

    public function actAs(string $key): ?Authenticatable
    {
        return null;
    }
}

function devLock(?string $value): void
{
    if ($value === null) {
        putenv(DevServer::ENABLE_VARIABLE);
        unset($_ENV[DevServer::ENABLE_VARIABLE], $_SERVER[DevServer::ENABLE_VARIABLE]);
    } else {
        putenv(DevServer::ENABLE_VARIABLE.'='.$value);
        $_ENV[DevServer::ENABLE_VARIABLE] = $_SERVER[DevServer::ENABLE_VARIABLE] = $value;
    }
}

function devCall(string $tool, array $args = []): array
{
    return new DevServer(new DevServerTestApp)->call($tool, (object) $args);
}

beforeEach(fn () => devLock('true'));
afterEach(fn () => devLock(null));

it('stays closed unless the variable is exactly true and the environment local or testing', function (): void {
    expect(DevServer::isOpen())->toBeTrue();
    foreach ([null, 'false', '1', 'TRUE', 'yes', ''] as $value) {
        devLock($value);
        expect(DevServer::isOpen())->toBeFalse((string) $value)
            ->and(DevServer::tools())->toBe([])
            ->and(devCall('search-docs', ['query' => 'table']))->toBe([false, DevServer::spec()['closed']]);
    }
    devLock('true');
    foreach (['production', 'staging', 'Local', 'local ', null] as $env) {
        config(['app.env' => $env]);
        expect(DevServer::isOpen())->toBeFalse((string) $env)
            ->and(devCall('list-pages'))->toBe([false, DevServer::spec()['closed']]);
    }
    config(['app.env' => 'local']);
    expect(DevServer::isOpen())->toBeTrue();
});

it('refuses to start while closed, saying so on stderr only', function (): void {
    devLock(null);
    $this->artisan('xitekit:mcp')->assertExitCode(1)->doesntExpectOutputToContain('jsonrpc');
});

it('lists the spec tools word for word with their output schemas', function (): void {
    $fixture = Spec::json('fixtures/dev-mcp/valid/xitekit.json');
    $tools = DevServer::tools();
    expect(array_column($tools, 'name'))->toBe(array_map(static fn (stdClass $tool): string => $tool->name, $fixture->tools));
    foreach ($fixture->tools as $i => $tool) {
        expect(json_encode($tools[$i]['inputSchema']))->toBe(json_encode($tool->inputSchema))
            ->and($tools[$i]['description'])->toBe($tool->description)
            ->and(json_encode($tools[$i]['annotations']))->toBe(json_encode($tool->annotations))
            ->and($tools[$i]['outputSchema'])->toBeInstanceOf(stdClass::class);
    }
    expect(DevServer::spec()['closed'])->toBe($fixture->closed);
});

it('searches and reads the docs of the spec and of this package', function (): void {
    [$ok, $found] = devCall('search-docs', ['query' => 'development MCP']);
    expect($ok)->toBeTrue()->and($found->matches)->not->toBeEmpty();
    $match = $found->matches[0];
    [$ok, $page] = devCall('read-doc', ['page' => $match['page'], 'section' => $match['section']]);
    expect($ok)->toBeTrue()->and($page->page)->toBe($match['page'])->and($page->markdown)->toContain($match['heading']);

    [$ok, $only] = devCall('search-docs', ['query' => 'table', 'area' => 'backend']);
    expect($ok)->toBeTrue();
    foreach ($only->matches as $hit) {
        expect($hit['page'])->toStartWith('backend/');
    }
    expect(devCall('read-doc', ['page' => 'spec/nowhere']))->toBe([false, 'No such page; find pages with `search-docs`.'])
        ->and(devCall('read-doc', ['page' => $match['page'], 'section' => 100000]))->toBe([false, 'No such section in this page.']);
});

it('reads the renderer package beside the application when it is installed', function (): void {
    $root = base_path('node_modules/@xitedev/xitekit');
    @mkdir($root, 0777, true);
    file_put_contents($root.'/package.json', json_encode(['name' => '@xitedev/xitekit', 'xitekit' => ['spec' => '1.8.0']]));
    file_put_contents($root.'/docs.json', json_encode(['source' => 'renderer', 'version' => '9.9.9', 'pages' => [
        ['page' => 'renderer/guide/zebra', 'title' => 'Zebra', 'sections' => [['heading' => 'Zebra', 'depth' => 1, 'text' => 'Striped quokka rows.']]],
    ]]));
    try {
        [$ok, $found] = devCall('search-docs', ['query' => 'quokka']);
        expect($ok)->toBeTrue()->and($found->matches[0]['page'])->toBe('renderer/guide/zebra');
        // A file that is not a renderer index is not read.
        file_put_contents($root.'/docs.json', json_encode(['source' => 'renderer', 'version' => '1', 'pages' => [
            ['page' => 'spec/guide/zebra', 'title' => 'Zebra', 'sections' => [['heading' => 'Zebra', 'depth' => 1, 'text' => 'quokka']]],
        ]]));
        expect(devCall('search-docs', ['query' => 'quokka'])[1]->matches)->toBe([]);
    } finally {
        @unlink($root.'/package.json');
        @unlink($root.'/docs.json');
        @rmdir($root);
        @rmdir(dirname($root));
        @rmdir(dirname($root, 2));
    }
});

it('lists the pages the application declares', function (): void {
    [$ok, $list] = devCall('list-pages');
    expect($ok)->toBeTrue()->and($list->pages)->toBe([
        ['route' => '/admin/items', 'kind' => 'table', 'name' => 'admin.items', 'menu' => ['Catalog', 'Items'], 'ability' => 'items.see'],
        ['route' => '/admin/items/{item}', 'kind' => 'detail', 'name' => '/admin/items/{item}'],
    ]);
});

it('refuses arguments the input schemas do not allow', function (): void {
    foreach ([
        ['search-docs', ['query' => 'x', 'method' => 'POST'], 'Unknown argument `method`.'],
        ['search-docs', [], '`query` is required.'],
        ['search-docs', ['query' => str_repeat('a', 201)], '`query` must be a string of 1 to 200 characters.'],
        ['search-docs', ['query' => 5], '`query` must be a string of 1 to 200 characters.'],
        ['read-doc', ['page' => 'spec/decisions', 'section' => -1], '`section` must be an integer of 0 or more.'],
        ['read-doc', ['page' => 'spec/decisions', 'section' => '1'], '`section` must be an integer of 0 or more.'],
        ['list-pages', ['route' => '/'], 'Unknown argument `route`.'],
        ['delete-everything', [], 'Unknown tool.'],
    ] as [$tool, $args, $message]) {
        expect(devCall($tool, $args))->toBe([false, $message], $tool.' '.json_encode($args));
    }
});

it('runs only listed pages and GET endpoints under the protocol prefix', function (): void {
    $server = new DevServer(new DevServerTestApp);
    foreach (['/admin/items', '/admin/items?page=2', '/admin/items/12', '/_xk/table/items?page=2'] as $route) {
        expect($server->routeAllowed($route))->toBeTrue($route);
    }
    foreach ([
        '/admin', '/admin/items/12/edit', 'https://example.test/admin/items', '//example.test/admin/items', 'admin/items',
        '/_xk/../logout', '/_xk/%2e%2e/logout', '/_xk/%2E%2E/logout', '/_xk/a%2fb', '/_xk\\..\\logout', '/_xk//x',
        '/admin/items/12/../../logout', '/admin/items/%2e%2e', '/\\example.test/admin/items', "/admin/items\n",
    ] as $route) {
        expect($server->routeAllowed($route))->toBeFalse($route);
    }
});

it('speaks JSON-RPC over stdio: initialize, tools, a call, errors and notifications', function (): void {
    $in = fopen('php://memory', 'r+');
    $lines = [
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'agent', 'version' => '1']]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'list-pages', 'arguments' => new stdClass]],
        ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'nope', 'arguments' => new stdClass]],
        ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/list'],
    ];
    fwrite($in, implode("\n", array_map(static fn (array $line): string => json_encode($line), $lines))."\n{broken\n");
    rewind($in);
    $out = fopen('php://memory', 'r+');
    app(DevServerCommand::class)->serve(new DevServer(new DevServerTestApp), $in, $out);
    rewind($out);
    $answers = array_map(static fn (string $line): array => json_decode($line, true), array_values(array_filter(explode("\n", (string) stream_get_contents($out)))));

    expect($answers)->toHaveCount(6)
        ->and($answers[0]['result']['protocolVersion'])->toBe('2025-06-18')
        ->and($answers[0]['result']['instructions'])->toBe(DevServer::spec()['instructions'])
        ->and(array_column($answers[1]['result']['tools'], 'name'))->toBe(['search-docs', 'read-doc', 'list-pages', 'describe-page', 'page-schema', 'doctor'])
        ->and($answers[2]['result']['structuredContent']['pages'])->toHaveCount(2)
        ->and($answers[3]['result'])->toBe(['content' => [['type' => 'text', 'text' => 'Unknown tool.']], 'isError' => true])
        ->and($answers[4]['error']['code'])->toBe(-32601)
        ->and($answers[5])->toBe(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
});

it('answers every failure inside a tool with fixed text', function (): void {
    $server = new DevServer(new class implements DevMcpApp
    {
        public function pages(): array
        {
            throw new RuntimeException('SELECT secret FROM users');
        }

        public function actAs(string $key): ?Authenticatable
        {
            return null;
        }
    });
    expect($server->call('list-pages', new stdClass))->toBe([false, 'The tool failed.']);
});

it('reads no renderer index that breaks the docs index schema', function (): void {
    $root = base_path('node_modules/@xitedev/xitekit');
    @mkdir($root, 0777, true);
    file_put_contents($root.'/package.json', json_encode(['name' => '@xitedev/xitekit']));
    $page = static fn (array $over): array => ['source' => 'renderer', 'version' => '1', 'pages' => [
        array_merge(['page' => 'renderer/guide/zebra', 'title' => 'Zebra', 'sections' => [['heading' => 'Zebra', 'depth' => 1, 'text' => 'quokka']]], $over),
    ]];
    try {
        foreach ([
            ['sections' => [['heading' => 'Zebra', 'depth' => 4000000000, 'text' => 'quokka']]],
            ['sections' => [['heading' => 'Zebra', 'depth' => -1, 'text' => 'quokka']]],
            ['sections' => []],
            ['page' => 'renderer/../spec'],
            ['page' => 'renderer/Guide'],
            ['page' => "renderer/guide\n"],
            ['title' => str_repeat('t', 201)],
            ['sections' => [['heading' => 'Zebra', 'depth' => 1, 'text' => 'quokka '.str_repeat('a', 200001)]]],
        ] as $over) {
            file_put_contents($root.'/docs.json', json_encode($page($over)));
            expect(devCall('search-docs', ['query' => 'quokka']))->toEqual([true, (object) ['matches' => []]], json_encode(array_keys($over)));
        }
    } finally {
        @unlink($root.'/package.json');
        @unlink($root.'/docs.json');
        @rmdir($root);
        @rmdir(dirname($root));
        @rmdir(dirname($root, 2));
    }
});

it('answers a request without a string method as invalid', function (): void {
    $command = app(DevServerCommand::class);
    $server = new DevServer(new DevServerTestApp);
    expect($command->answer($server, '{"jsonrpc":"2.0","id":7,"method":5}'))->toBe(['jsonrpc' => '2.0', 'id' => 7, 'error' => ['code' => -32600, 'message' => 'Invalid Request']])
        ->and($command->answer($server, '{"jsonrpc":"2.0","id":7,"result":{}}'))->toBeNull()
        ->and($command->answer($server, '{"jsonrpc":"2.0","method":"tools/list"}'))->toBeNull();
});

it('takes only plain path templates as pages', function (): void {
    foreach (['items', '/items?x', '/items#x', "/items\0", "/it\u{00A0}ems", '/items/{1x}', '/items/{item', '/a\\b'] as $route) {
        expect(fn () => DevPage::at($route, PageKind::Table))->toThrow(InvalidArgumentException::class);
    }
    expect(DevPage::at('/items/{item}', PageKind::Detail)->matches("/items/1\n"))->toBeFalse();
});

it('lets application tests call a tool without lock (a), never outside testing', function (): void {
    devLock(null);
    $server = new DevServer(new DevServerTestApp);
    expect($server->callForTests('list-pages', new stdClass)[0])->toBeTrue();
    config(['app.env' => 'production']);
    expect($server->callForTests('list-pages', new stdClass))->toBe([false, DevServer::spec()['closed']]);
});

it('adds no route, open or closed (D248 item 6 (c))', function (): void {
    $actions = array_map(static fn ($route): string => (string) json_encode($route->getAction()), app('router')->getRoutes()->getRoutes());
    expect(array_filter($actions, static fn (string $action): bool => str_contains($action, 'DevMcp')))->toBe([]);
    devLock(null);
    expect(DevServer::tools())->toBe([]);
});
