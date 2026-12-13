<?php

declare(strict_types=1);

use Xite\Xitekit\Testing\Cases\Bodies;
use Xite\Xitekit\Testing\Cases\Effects;
use Xite\Xitekit\Testing\Cases\JsonValue;

function beJ(string $json): mixed
{
    return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
}

it('compares JSON as serde does', function (): void {
    expect(JsonValue::equal(beJ('{"a":1,"b":[1,{}]}'), beJ('{"b":[1,{}],"a":1}')))->toBeTrue()
        ->and(JsonValue::equal(1, 1.0))->toBeFalse()
        ->and(JsonValue::equal(beJ('[]'), beJ('{}')))->toBeFalse()
        ->and(JsonValue::equal(beJ('{"a":null}'), beJ('{}')))->toBeFalse()
        ->and(JsonValue::equal(beJ('[1,2]'), beJ('[2,1]')))->toBeFalse();
});

it('requires ignored pointers to exist', function (): void {
    $body = beJ('{"errors": {"code": ["x"]}, "a/b": 1, "l": [[1, 2]]}');
    expect(JsonValue::remove($body, '/errors/code/0'))->toBeTrue()
        ->and(JsonValue::remove($body, '/a~1b'))->toBeTrue()
        ->and(JsonValue::remove($body, '/l/0/1'))->toBeTrue()
        ->and(JsonValue::remove($body, '/errors/email/0'))->toBeFalse()
        ->and(JsonValue::remove($body, '/errors/code/3'))->toBeFalse()
        ->and(JsonValue::remove($body, 'x'))->toBeFalse()
        ->and(JsonValue::show($body))->toBe('{"errors":{"code":[null]},"l":[[1,null]]}');
    expect(Bodies::problems(null, beJ('{"a":1}'), beJ('{"a":1}'), ['/b'], false))->toBe(['/b is missing']);
    expect(Bodies::problems(null, beJ('{"a":1,"t":"x"}'), beJ('{"a":1,"t":"y"}'), ['/t'], false))->toBe([]);
});

it('leaves the message of a live validation 422 compared (D102)', function (): void {
    $schema = 'validation-error.schema.json';
    $body = beJ('{"errors": {"name": ["Name is required."]}}');
    $actual = beJ('{"errors": {"name": ["Name is required."]}, "message": "Name is required."}');
    expect(Bodies::problems($schema, $body, $actual, [], false))->toBe([])
        ->and(Bodies::problems($schema, $body, $actual, [], true))->not->toBe([]);
    $step = fn (string $method, string $url): stdClass => (object) ['method' => $method, 'url' => $url];
    expect(Bodies::strictMessage($step('POST', '/_xk/form/items.edit/validate')))->toBeTrue()
        ->and(Bodies::strictMessage($step('POST', '/_xk/form/items.edit/validate?x=1')))->toBeTrue()
        ->and(Bodies::strictMessage($step('GET', '/_xk/form/items.edit/validate')))->toBeFalse()
        ->and(Bodies::strictMessage($step('POST', '/login')))->toBeFalse();
});

it('compares options bodies whole (D101)', function (): void {
    $schema = 'options.schema.json';
    $body = beJ('{"items": [{"value": 1, "label": "A"}, {"value": 2, "label": "B"}], "hasMore": false}');
    $with = function (array $extra) use ($schema, $body): array {
        $actual = JsonValue::copy($body);
        foreach ($extra as $key => $value) {
            $actual->{$key} = $value;
        }

        return Bodies::problems($schema, $body, $actual, [], false);
    };
    expect($with(['cursor' => null]))->toBe([])
        ->and($with(['cursor' => 'x']))->not->toBe([])
        ->and($with(['hasMore' => true]))->not->toBe([]);
    $extraKey = JsonValue::copy($body);
    $extraKey->items[0]->description = 'secret';
    expect(Bodies::problems($schema, $body, $extraKey, [], false))->not->toBe([]);
    $reordered = JsonValue::copy($body);
    $reordered->items = array_reverse($reordered->items);
    expect(Bodies::problems($schema, $body, $reordered, [], false))->not->toBe([]);
    $pinned = JsonValue::copy($body);
    $pinned->cursor = '20';
    $nullCursor = JsonValue::copy($body);
    $nullCursor->cursor = null;
    expect(Bodies::problems($schema, $pinned, $nullCursor, [], false))->not->toBe([])
        ->and(Bodies::problems(null, $body, $nullCursor, [], false))->not->toBe([])
        ->and($body)->not->toHaveProperty('cursor');
});

it('compares only redirect of an auth response', function (): void {
    $schema = 'auth.schema.json#/$defs/response';
    expect(Bodies::problems($schema, beJ('{"redirect":"/a"}'), beJ('{"redirect":"/a","x":1}'), [], false))->toBe([])
        ->and(Bodies::problems($schema, beJ('{"redirect":"/a"}'), beJ('{"redirect":"/b"}'), [], false))->toBe(['redirect "/b", expected "/a"'])
        ->and(Bodies::problems($schema, beJ('{}'), beJ('{"redirect":null}'), [], false))->not->toBe([]);
});

it('compares a page body without the Inertia keys the case leaves out', function (): void {
    $expected = beJ('{"component": "Xitekit", "props": {"schema": {"kind": "table"}}, "url": "/items", "version": "", "clearHistory": false}');
    $actual = beJ('{"component": "Xitekit", "props": {"schema": {"kind": "table", "actions": [], "filters": [], "selectable": false,
        "buttons": {"global": [], "row": []}}}, "url": "/items", "version": "", "clearHistory": true, "encryptHistory": true, "sharedProps": ["errors", "xk"]}');
    $problems = Bodies::problems('page.schema.json', $expected, $actual, [], false);
    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toContain('"clearHistory":true')->not->toContain('sharedProps');
    // A prop held back as deferred is still a missing prop.
    expect(Bodies::problems('page.schema.json', beJ('{"component": "Xitekit", "props": {"data": {}}, "url": "/items"}'),
        beJ('{"component": "Xitekit", "props": {}, "url": "/items", "deferredProps": {"default": ["data"]}}'), [], false))->toHaveCount(1);
});

it('fills only absent table defaults', function (): void {
    $sent = beJ('{"kind": "table", "columns": [{"name": "id", "sortable": true}], "buttons": {"row": [{"key": "archive"}]}}');
    Bodies::tableDefaults($sent);
    expect(JsonValue::equal($sent, beJ('{"kind": "table", "actions": [], "filters": [], "selectable": false,
        "buttons": {"global": [], "row": [{"key": "archive"}]},
        "columns": [{"name": "id", "sortable": true, "filterable": false, "searchable": false}]}')))->toBeTrue();
    $kept = beJ('{"selectable": true, "filters": [{"name": "status"}], "actions": null}');
    Bodies::tableDefaults($kept);
    expect($kept->selectable)->toBeTrue()
        ->and($kept->actions)->toBeNull()
        ->and(JsonValue::show($kept->filters))->toBe('[{"name":"status"}]');
    $widget = beJ('{"table": {"kind": "table"}}');
    expect(Bodies::problems('dashboard.schema.json#/$defs/tableWidgetResponse', $widget,
        beJ('{"table": {"kind": "table", "actions": [], "filters": [], "selectable": false, "buttons": {"global": [], "row": []}}}'), [], false))->toBe([]);
});

it('treats only page GETs without headers as page visits', function (): void {
    expect(Bodies::isPageVisit(beJ('{"method": "GET", "url": "/dashboard"}')))->toBeTrue()
        ->and(Bodies::isPageVisit(beJ('{"url": "/items/1"}')))->toBeTrue()
        ->and(Bodies::isPageVisit(beJ('{"method": "GET", "url": "/dashboard", "headers": {"X-Xitekit": "1"}}')))->toBeFalse()
        ->and(Bodies::isPageVisit(beJ('{"method": "GET", "url": "/_xk/dashboard/x/widgets/y"}')))->toBeFalse()
        ->and(Bodies::isPageVisit(beJ('{"method": "POST", "url": "/dashboard"}')))->toBeFalse();
    $page = beJ('{"component": "Xitekit", "props": {"schema": {"kind": "dashboard"}}}');
    expect(Bodies::pagePayload(beJ('{"url": "/d"}'), 'dashboard.schema.json', $page))->toEqual(beJ('{"kind": "dashboard"}'))
        ->and(Bodies::pagePayload(beJ('{"url": "/d"}'), 'page.schema.json', $page))->toBe($page);
});

it('compares repeater columns as JSON (D142)', function (): void {
    $want = [beJ('{"id": 1, "lines": "[{\"qty\":\"2\",\"sku\":\"A-1\"}]"}')];
    $reordered = [beJ('{"id": 1, "lines": "[{\"sku\": \"A-1\", \"qty\": \"2\"}]"}')];
    expect(Effects::rowsProblems('t', $want, $reordered, ['lines']))->toBe([])
        ->and(Effects::rowsProblems('t', $want, $reordered))->toHaveCount(1)
        ->and(Effects::rowsProblems('t', $want, [beJ('{"id": 1, "lines": "[{\"qty\":\"3\",\"sku\":\"A-1\"}]"}')], ['lines']))->toHaveCount(1)
        ->and(Effects::rowsProblems('t', $want, [beJ('{"id": 1, "lines": "[{\"discount\":\"1\",\"qty\":\"2\",\"sku\":\"A-1\"}]"}')], ['lines']))->toHaveCount(1)
        ->and(Effects::rowsProblems('t', [beJ('{"id": 1, "n": "1"}')], [beJ('{"id": 1, "n": "1.0"}')], ['n']))->toHaveCount(1);
});

it('matches effect rows by id on their own columns', function (): void {
    $want = [beJ('{"id": "n1", "read_at": null}'), beJ('{"id": 2, "read_at": "t"}')];
    $got = [beJ('{"id": "2", "read_at": "t"}'), beJ('{"id": "n1", "read_at": null}')];
    expect(Effects::rowsProblems('t', $want, $got))->toBe([])
        ->and(Effects::rowsProblems('t', $want, [$got[0], beJ('{"id": "n1", "read_at": "t"}')]))->toHaveCount(1)
        ->and(Effects::rowsProblems('t', $want, [$got[0]]))->not->toBe([])
        ->and(Effects::rowsProblems('t', $want, [...$got, beJ('{"id": "n9"}')]))->not->toBe([]);
    // Unlisted rows must stay as seeded, and no row may appear.
    $seeded = [beJ('{"id": "2", "read_at": "t"}'), beJ('{"id": 7, "read_at": null}')];
    expect(Effects::unlistedProblems('t', [$want[0]], $seeded, [$got[0], beJ('{"id": 7, "read_at": null}')]))->toBe([])
        ->and(Effects::unlistedProblems('t', $want, $seeded, [beJ('{"id": 7, "read_at": "t"}')]))
        ->toBe(['effects: t row 7 changed: {"id":7,"read_at":"t"}, seeded {"id":7,"read_at":null}'])
        ->and(Effects::unlistedProblems('t', $want, $seeded, [beJ('{"id": 8, "read_at": null}')]))
        ->toBe(['effects: t has an unseeded row 8']);
    expect(Effects::sameValue(2, '2'))->toBeTrue()
        ->and(Effects::sameValue(1.5, '1.5'))->toBeTrue()
        ->and(Effects::sameValue(1, '01'))->toBeFalse()
        ->and(Effects::sameValue(true, 'true'))->toBeFalse();
});
