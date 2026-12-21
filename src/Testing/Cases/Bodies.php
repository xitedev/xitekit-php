<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/** How the runner compares an answer's body with the expected one. */
final class Bodies
{
    /** Inertia's own page-object keys that the spec's page bodies do not fix. */
    private const array INERTIA_KEYS = [
        'clearHistory', 'deepMergeProps', 'deferredProps', 'encryptHistory', 'matchPropsOn',
        'mergeProps', 'onceProps', 'prependProps', 'scrollProps', 'sharedProps',
    ];

    private function __construct() {}

    /**
     * How an answer's body differs from the expected `$body`: the whole body after `$ignore`
     * pointers (each must exist), with the runner's leniencies: an
     * `auth.schema.json#/$defs/response` compares only `redirect`; a `validation-error` body's
     * `message` is not compared when the case has none (unless `$strictMessage`, D102); an
     * `options.schema.json` body's `cursor: null` counts as absent unless the case names a cursor
     * (D101).
     *
     * @param  list<string>  $ignore
     * @return list<string>
     */
    public static function problems(?string $schema, mixed $body, mixed $actual, array $ignore, bool $strictMessage): array
    {
        if ($schema === 'auth.schema.json#/$defs/response') {
            $mine = self::field($actual, 'redirect');
            $want = self::field($body, 'redirect');

            return JsonValue::equal($mine, $want) && self::has($actual, 'redirect') === self::has($body, 'redirect')
                ? []
                : [sprintf('redirect %s, expected %s', JsonValue::show($mine), JsonValue::show($want))];
        }
        $problems = [];
        $actual = JsonValue::copy($actual);
        $body = JsonValue::copy($body);
        foreach ($ignore as $pointer) {
            if (! JsonValue::remove($actual, $pointer)) {
                $problems[] = "{$pointer} is missing";
            }
            JsonValue::remove($body, $pointer);
        }
        // A table, alone or in a lazy table widget's answer, is compared with its defaults
        // written out, as the expected files write them.
        if ($schema === 'dashboard.schema.json#/$defs/tableWidgetResponse') {
            foreach ([$actual, $body] as $value) {
                if ($value instanceof stdClass && property_exists($value, 'table')) {
                    self::tableDefaults($value->table);
                }
            }
        }
        if ($schema === 'table.schema.json') {
            self::tableDefaults($actual);
            self::tableDefaults($body);
        }
        if ($schema === 'page.schema.json') {
            self::inertiaPageKeys($actual, $body);
            foreach ([$actual, $body] as $value) {
                [$found, $page] = Pointer::get($value, '/props/schema');
                if ($found && $page instanceof stdClass && ($page->kind ?? null) === 'table') {
                    self::tableDefaults($page);
                }
            }
        }
        // Laravel's 422 also carries `message` (the first error), which the schema allows; it
        // is not compared when the case has none.
        if ($schema === 'validation-error.schema.json' && ! $strictMessage && ! self::has($body, 'message') && $actual instanceof stdClass) {
            unset($actual->message);
        }
        if ($schema === 'options.schema.json' && ! self::has($body, 'cursor') && $actual instanceof stdClass
            && property_exists($actual, 'cursor') && $actual->cursor === null) {
            unset($actual->cursor);
        }
        if (! JsonValue::equal($actual, $body)) {
            $problems[] = sprintf('body %s, expected %s', JsonValue::show($actual), JsonValue::show($body));
        }

        return $problems;
    }

    /**
     * `$schema` with the table defaults written out, as the expected files write them: no
     * `actions`, `buttons` lists or `filters` is an empty list, no `selectable` is `false`, and a
     * column without `sortable`, `filterable` or `searchable` is not.
     */
    public static function tableDefaults(mixed $table): void
    {
        if (! $table instanceof stdClass) {
            return;
        }
        self::orInsert($table, 'actions', []);
        self::orInsert($table, 'filters', []);
        self::orInsert($table, 'selectable', false);
        self::orInsert($table, 'buttons', new stdClass);
        if ($table->buttons instanceof stdClass) {
            self::orInsert($table->buttons, 'global', []);
            self::orInsert($table->buttons, 'row', []);
        }
        foreach (is_array($table->columns ?? null) ? $table->columns : [] as $column) {
            if ($column instanceof stdClass) {
                foreach (['sortable', 'filterable', 'searchable'] as $flag) {
                    self::orInsert($column, $flag, false);
                }
            }
        }
    }

    /** Sets `$key` only when the object has no such key (a present null stays). */
    private static function orInsert(stdClass $object, string $key, mixed $value): void
    {
        if (! property_exists($object, $key)) {
            $object->{$key} = $value;
        }
    }

    /** Drops Inertia's page-object keys from `$actual` that `$expected` does not name. */
    public static function inertiaPageKeys(mixed $actual, mixed $expected): void
    {
        if (! $actual instanceof stdClass) {
            return;
        }
        foreach (self::INERTIA_KEYS as $key) {
            if (! self::has($expected, $key)) {
                unset($actual->{$key});
            }
        }
    }

    /** Whether `$step` is sent as an Inertia visit of a page: a `GET` outside `/_xk/` without its own headers. */
    public static function isPageVisit(stdClass $step): bool
    {
        $method = is_string($step->method ?? null) ? $step->method : 'GET';

        return $method === 'GET'
            && ! property_exists($step, 'headers')
            && is_string($step->url ?? null)
            && ! str_starts_with($step->url, '/_xk/');
    }

    /**
     * Whether `$step` is compared on the page payload: the page step of a dashboard or detail
     * case, or the change log's list page (D249), the visit with `X-Inertia: true` (its plain
     * `GET` is the data call).
     */
    public static function comparesPayload(stdClass $step, ?string $schema): bool
    {
        if ($schema === 'table.schema.json') {
            $headers = $step->headers ?? null;

            return (is_string($step->method ?? null) ? $step->method : 'GET') === 'GET'
                && $headers instanceof stdClass && ($headers->{'X-Inertia'} ?? null) === 'true';
        }

        return in_array($schema, ['dashboard.schema.json', 'detail.schema.json'], true) && self::isPageVisit($step);
    }

    /** `$body` as a step is compared and captured on: a page step's `props.schema` (D16). */
    public static function pagePayload(stdClass $step, ?string $schema, mixed $body): mixed
    {
        if (self::comparesPayload($step, $schema) && $body instanceof stdClass && ($body->component ?? null) === 'Xitekit') {
            [, $payload] = Pointer::get($body, '/props/schema');

            return JsonValue::copy($payload);
        }

        return $body;
    }

    /** Whether a `422` must carry no top-level `message`: a `POST` to a path ending in `/validate` (D102). */
    public static function strictMessage(stdClass $step): bool
    {
        if (($step->method ?? null) !== 'POST' || ! is_string($step->url ?? null)) {
            return false;
        }

        return str_ends_with(substr($step->url, 0, strcspn($step->url, '?#')), '/validate');
    }

    private static function has(mixed $value, string $key): bool
    {
        return $value instanceof stdClass && property_exists($value, $key);
    }

    private static function field(mixed $value, string $key): mixed
    {
        return $value instanceof stdClass ? ($value->{$key} ?? null) : null;
    }
}
