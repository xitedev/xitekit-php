<?php

declare(strict_types=1);

use Xite\Xitekit\Core\DevMcp\Docs;
use Xite\Xitekit\Tests\Support\Spec;

// D248: the data the development MCP server ships under resources/dev-mcp/ is the vendored
// spec's tool list (output schemas inlined), its redaction table, and the docs indexes of the
// spec's and this package's docs. `XK_BLESS_DEV_MCP=1` rewrites them after a repin or a docs
// change.

function devMcpData(string $name): string
{
    return dirname(__DIR__, 3).'/resources/dev-mcp/'.$name;
}

function devMcpGolden(string $name, mixed $expected): void
{
    $text = json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    if (getenv('XK_BLESS_DEV_MCP') === '1') {
        file_put_contents(devMcpData($name), $text);
    }
    expect((string) file_get_contents(devMcpData($name)))
        ->toBe($text, "resources/dev-mcp/{$name} is stale: run the test with XK_BLESS_DEV_MCP=1");
}

/** `$ref`s of the dev MCP schema inlined, against it and `common.schema.json` (decoded with objects). */
function devMcpResolve(mixed $node, stdClass $own, stdClass $common): mixed
{
    if (is_array($node)) {
        return array_map(static fn (mixed $value): mixed => devMcpResolve($value, $own, $common), $node);
    }
    if (! $node instanceof stdClass) {
        return $node;
    }
    $ref = $node->{'$ref'} ?? null;
    if (is_string($ref)) {
        [$document, $pointer] = explode('#', $ref, 2);
        expect($document === '' || $document === 'common.schema.json')->toBeTrue($ref);
        $found = $document === '' ? $own : $common;
        foreach (array_slice(explode('/', $pointer), 1) as $part) {
            $found = $found->{str_replace(['~1', '~0'], ['/', '~'], $part)};
        }
        $resolved = devMcpResolve($found, $own, $common);
        foreach (get_object_vars($node) as $name => $value) {
            if ($name !== '$ref') {
                $resolved->{$name} = devMcpResolve($value, $own, $common);
            }
        }
        unset($resolved->{'$id'});

        return $resolved;
    }
    $out = new stdClass;
    foreach (get_object_vars($node) as $name => $value) {
        $out->{$name} = devMcpResolve($value, $own, $common);
    }

    return $out;
}

it('ships the spec tool list with each output schema inlined', function (): void {
    $list = Spec::json('fixtures/dev-mcp/valid/xitekit.json');
    $own = Spec::json('schema/dev-mcp.schema.json');
    $common = Spec::json('schema/common.schema.json');
    foreach ($list->tools as $tool) {
        $schema = devMcpResolve($own->{'$defs'}->{$tool->output}, $own, $common);
        $schema->{'$schema'} = 'https://json-schema.org/draft/2020-12/schema';
        $tool->outputSchema = $schema;
    }
    devMcpGolden('tools.json', $list);
});

it('ships the spec redaction table', function (): void {
    devMcpGolden('keys.json', json_decode(Spec::read('fixtures/dev-mcp/defs/redaction/valid/keys.json'), true));
});

it('ships the docs indexes of the spec and of this package', function (): void {
    $root = dirname(__DIR__, 3);
    devMcpGolden('docs-spec.json', Docs::build('spec', trim(Spec::read('SPEC_VERSION')), Spec::dir().'/docs'));
    preg_match('/^## \[([^\]]+)\]/m', (string) file_get_contents($root.'/CHANGELOG.md'), $heading);
    devMcpGolden('docs-backend.json', Docs::build('backend', strtolower($heading[1] ?? 'unreleased'), $root.'/docs'));
});
