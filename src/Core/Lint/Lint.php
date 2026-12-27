<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Lint;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Xite\Xitekit\Core\Href;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Money\Currency;

/**
 * The payload rules JSON Schema cannot express: the spec's `check:schema` rules
 * (`scripts/validate.mjs` `semanticProblems` and `scripts/lib.mjs` of xitekit-spec), ported
 * rule for rule. A payload is valid when it passes its schema and this returns no problem.
 *
 * Values are decoded JSON: objects as `stdClass`, arrays as lists.
 */
final class Lint
{
    /** D112 item 8: page query names a `history` widget id may not take (D72). */
    private const array HISTORY_RESERVED = ['filter', 'search', 'sort', 'page', 'strict'];

    private const int DEFAULT_GRID_COLS = 12;

    /** D215: `profile.social` re-authenticates with the same two-factor codes; so do `auth.consent` (D241) and `profile.mcp` (D242). */
    private const array TWO_FACTOR_PRESETS = ['auth.twofactor', 'profile.twofactor', 'profile.social', 'auth.consent', 'profile.mcp'];

    private const array MCP_LEVELS = ['read', 'write', 'full'];

    private const string UPLOAD_TOKEN = '/^[A-Za-z0-9._~-]{22,256}$/D';

    private const array NESTED_TYPES = ['text', 'textarea', 'boolean', 'select', 'radio', 'checkbox', 'datetime', 'time', 'money', 'phone', 'tags', 'text_list', 'key_value', 'rich_text', 'markdown', 'group', 'repeater'];

    private const array NESTED_KEYS = ['masked', 'mask', 'revealable', 'sensitive', 'dependsOn', 'disableUntilDependenciesSet', 'generator'];

    private const array CHILD_SOURCE_TYPES = ['select', 'async_select', 'radio', 'checkbox', 'boolean', 'datetime', 'time'];

    private const array FREE_FORM = ['values', 'selected', 'props'];

    private const array CATEGORY_CHARTS = ['line', 'area', 'bar', 'bar_horizontal', 'radar'];

    private const array PART_CHARTS = ['pie', 'donut', 'funnel'];

    /** ECMAScript `String.prototype.trim` characters (WhiteSpace and LineTerminator). */
    private const string ES_SPACE = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    private function __construct() {}

    /**
     * Problems of `$value` read as `$ref` (`table`, `form`, `dashboard#/$defs/stat`, ...); empty
     * when consistent. `$sharedLabels` are the `auth.field.*` keys of the shared dictionaries,
     * which label preset fields (D29, D51).
     *
     * @param  list<string>  $sharedLabels
     * @return list<string>
     */
    public static function problems(string $ref, mixed $value, array $sharedLabels = []): array
    {
        // D73: a bare formRef is checked by its schema alone; placement is checked in payloads.
        $placement = $ref === 'common#/$defs/formRef'
            ? []
            : [...self::childRefPlacementProblems($value, '$', false, false), ...self::keylessPlacementProblems($value, '$', false)];

        return [...$placement, ...self::payloadProblems($ref, $value, $sharedLabels)];
    }

    /**
     * @param  list<string>  $sharedLabels
     * @return list<string>
     */
    private static function payloadProblems(string $ref, mixed $value, array $sharedLabels): array
    {
        $form = static fn (mixed $form): array => [
            ...self::phoneValueProblems($form),
            ...self::passwordValueProblems($form),
            ...self::modelTargetProblems($form),
            ...self::inputNameProblems($form),
            ...self::childRefProblems($form),
            ...self::authIdentifierProblems($form),
            ...self::secretInputProblems($form),
        ];

        switch ($ref) {
            case 'dashboard':
                return self::dashboardProblems($value);
            case 'detail':
                return self::detailProblems($value);
            case 'dashboard#/$defs/stat':
                return self::statMoneyProblems('stat', $value);
            case 'dashboard#/$defs/statWidgetResponse':
                return self::statMoneyProblems('lazy stat', $value);
            case 'dashboard#/$defs/list':
            case 'dashboard#/$defs/listWidgetResponse':
                return self::listProblems('list', $value);
            case 'dashboard#/$defs/progress':
            case 'dashboard#/$defs/progressWidgetResponse':
                return self::progressProblems('progress', $value);
            case 'form':
            case 'auth':
                return $form($value);
            case 'dashboard#/$defs/chartWidgetResponse':
                return self::chartProblems('lazy chart', $value, Json::MISSING, Json::MISSING);
            case 'dashboard#/$defs/chart':
                $where = 'chart '.Json::text(Json::get($value, 'id'));

                return [
                    ...self::chartProblems($where, Json::at($value, 'data'), Json::get($value, 'chart'), Json::get($value, 'xType')),
                    ...self::chartAxisProblems($where, $value),
                ];
            case 'auth#/$defs/mcpResponse':
                return self::mcpResponseProblems($value);
            case 'auth#/$defs/twoFactorResponse':
                return self::twoFactorResponseProblems($value);
            case 'shared-props#/$defs/paletteResponse':
                return self::paletteProblems($value);
            case 'shared-props':
                return self::chromeProblems($value);
            case 'layout#/$defs/page':
                return self::chromeProblems((object) ['page' => $value]);
            case 'menu#/$defs/userMenu':
                return self::chromeProblems((object) ['userMenu' => $value]);
            case 'form#/$defs/resolveResponse':
                return [...self::phoneValueProblems($value), ...self::passwordValueProblems($value), ...self::inputNameProblems($value)];
            case 'page':
                $props = Json::at($value, 'props');
                $chrome = self::chromeProblems(Json::at($props, 'xk'));
                if ($chrome !== []) {
                    return $chrome;
                }
                $payload = Json::at($props, 'schema');

                return match (Json::at($payload, 'kind')) {
                    'form' => [...$form($payload), ...self::presetLabelProblems($payload, Json::at(Json::at($props, 'xk'), 'i18n'), $sharedLabels)],
                    'dashboard' => self::dashboardProblems($payload),
                    'detail' => self::detailProblems($payload),
                    'table' => self::tableProblems($payload),
                    default => [],
                };
            case 'dashboard#/$defs/tableWidgetResponse':
                $table = Json::at($value, 'table');
                $includes = Json::get($table, 'includes');

                return [
                    ...self::tableProblems($table),
                    ...self::includedProblems(Json::at($value, 'data'), $includes === Json::MISSING ? null : $includes),
                ];
            case 'table':
                return self::tableProblems($value);
            case 'table-data':
                return self::includedProblems($value, Json::MISSING);
            case 'table#/$defs/reorderRequest':
                return self::reorderKeyProblems($value);
            case 'table#/$defs/view':
                return self::viewStateProblems('view', Json::at($value, 'state'));
            case 'table#/$defs/viewState':
                return self::viewStateProblems('view', $value);
            case 'table#/$defs/viewSaveResponse':
                return self::viewStateProblems('view', Json::at(Json::at($value, 'view'), 'state'));
            case 'table#/$defs/viewList':
                $problems = [];
                foreach (Json::list(Json::at($value, 'items')) as $i => $view) {
                    array_push($problems, ...self::viewStateProblems("items/{$i}", Json::at($view, 'state')));
                }

                return $problems;
            case 'command':
                $fields = Json::get($value, 'fields');

                return Json::isList($fields) ? self::secretInputProblems((object) ['fields' => $fields]) : [];
            case 'case-input':
                return self::caseInputProblems($value);
            case 'dev-mcp':
                // D248: tool names are unique within a dev MCP server.
                $names = array_map(static fn (mixed $tool): mixed => Json::at($tool, 'name'), Json::list(Json::at($value, 'tools')));
                $problems = [];
                foreach ($names as $i => $name) {
                    if (is_string($name) && array_search($name, $names, true) !== $i) {
                        $problems[] = "dev MCP tool {$name} is listed twice (D248)";
                    }
                }

                return $problems;
            case 'filter':
                return self::filterDefaultProblems($value);
            case 'search':
                return self::searchSpecProblems($value);
            case 'case':
                return Json::at($value, 'kind') === 'search' ? self::searchSpecProblems(Json::at($value, 'spec')) : [];
            case 'change-log':
                return self::changeLogProblems($value);
            default:
                return [];
        }
    }

    // ---- change log ----------------------------------------------------------------------

    /**
     * D249/D250: `description` equals `event` (`check:schema`). JSON Schema can pair the three
     * model events; an own event's `description` is a free `ownEvent` string.
     *
     * @return list<string>
     */
    private static function changeLogProblems(mixed $value): array
    {
        if (! Json::isObject($value)) {
            return [];
        }
        $event = Json::at($value, 'event');
        $description = Json::at($value, 'description');
        if (is_string($event) && is_string($description) && $event !== $description) {
            return ['change-log description '.Json::text($description).' is not event '.Json::text($event).' (D249)'];
        }

        return [];
    }

    // ---- search, table, filters ----------------------------------------------------------

    /** @return list<string> */
    public static function searchSpecProblems(mixed $spec): array
    {
        if (! Json::isObject($spec)) {
            return [];
        }
        $declared = [];
        foreach ([...Json::list(Json::at($spec, 'fields')), ...Json::list(Json::at($spec, 'exact'))] as $name) {
            $declared[Json::text($name)] = true;
        }
        foreach (Json::list(Json::at($spec, 'relations')) as $relation) {
            foreach (Json::list(Json::at($relation, 'fields')) as $field) {
                $declared[Json::text(Json::get($relation, 'path')).'.'.Json::text($field)] = true;
            }
        }
        $problems = [];
        foreach (Json::list(Json::at($spec, 'allowlist')) as $key) {
            if (! isset($declared[Json::text($key)])) {
                $problems[] = 'allowlist key '.Json::text($key).' is not in fields, exact or relations';
            }
        }
        foreach (['normalize', 'strategy'] as $map) {
            foreach (Json::keys(Json::at($spec, $map)) as $key) {
                if (! isset($declared[$key])) {
                    $problems[] = "{$map} key {$key} is not in fields, exact or relations";
                }
            }
        }

        return $problems;
    }

    /**
     * D39, D41: filter names unique, command keys unique per list; D112: cell names unique;
     * D36 filter defaults; the search spec rules.
     *
     * @return list<string>
     */
    public static function tableProblems(mixed $table): array
    {
        if (! Json::isObject($table)) {
            return [];
        }
        $problems = [
            ...self::searchSpecProblems(Json::at($table, 'search')),
            ...self::viewStateProblems('views.defaultState', Json::at(Json::at($table, 'views'), 'defaultState')),
        ];
        $buttons = Json::at($table, 'buttons');
        $cells = [];
        foreach (Json::list(Json::at($table, 'columns')) as $column) {
            if (Json::at($column, 'type') === 'stack') {
                array_push($cells, ...Json::list(Json::at($column, 'columns')));
            } else {
                $cells[] = $column;
            }
        }
        foreach ([
            [Json::at($table, 'filters'), 'filter name', 'name', 'D41'],
            [Json::at($buttons, 'global'), 'buttons.global key', 'key', 'D39'],
            [Json::at($buttons, 'row'), 'buttons.row key', 'key', 'D39'],
            [Json::at($table, 'actions'), 'actions key', 'key', 'D39'],
            [$cells, 'cell name', 'name', 'D90, D112'],
        ] as [$items, $what, $key, $decision]) {
            array_push($problems, ...self::duplicates($items, $key, "{$what} %s is not unique ({$decision})"));
        }
        foreach (Json::list(Json::at($table, 'actions')) as $command) {
            $fields = Json::get($command, 'fields');
            if (Json::isList($fields)) {
                foreach (self::secretInputProblems((object) ['fields' => $fields]) as $problem) {
                    $problems[] = 'command '.Json::text(Json::get($command, 'key')).": {$problem}";
                }
            }
        }
        foreach (Json::list(Json::at($table, 'filters')) as $filter) {
            array_push($problems, ...self::filterDefaultProblems($filter));
        }

        return $problems;
    }

    /**
     * D246: a view state holds at most 4096 bytes of UTF-8 in its keys and values together.
     *
     * @return list<string>
     */
    public static function viewStateProblems(string $where, mixed $state): array
    {
        if (! Json::isList($state)) {
            return [];
        }
        $bytes = 0;
        foreach ($state as $pair) {
            foreach (Json::list($pair) as $part) {
                $bytes += strlen(Json::text($part));
            }
        }

        return $bytes > 4096 ? ["{$where}: the view state holds {$bytes} bytes of keys and values, more than 4096 (D246)"] : [];
    }

    /**
     * D36: a filter `default` is a valid value for its filter.
     *
     * @return list<string>
     */
    public static function filterDefaultProblems(mixed $filter): array
    {
        $value = Json::get($filter, 'default');
        if (! Json::isObject($filter) || $value === Json::MISSING) {
            return [];
        }
        $where = 'filter '.Json::text(Json::get($filter, 'name')).': default';
        $type = Json::at($filter, 'type');
        $state = Json::at($filter, 'state');
        $list = Json::at($filter, 'multiple') === true || $state === 'list';
        $range = $state === 'range' || $type === 'date_range' || $type === 'number_range';
        $options = Json::get($filter, 'options');
        $fits = static fn (mixed $v): bool => self::scalarFits($type, $v);

        if (Json::isList($options) && ! $range) {
            $allowed = array_map(static fn (mixed $option): string => Json::id(Json::get($option, 'value')), $options);
            $isOption = static fn (mixed $v): bool => in_array(Json::id($v), $allowed, true);
            if ($list) {
                return Json::isList($value) && $value !== [] && self::every($value, $isOption) ? [] : ["{$where} is not a non-empty list of option values (D36)"];
            }

            return $isOption($value) ? [] : ["{$where} is not one of the option values (D36)"];
        }
        if ($range) {
            if (! Json::isObject($value)) {
                return ["{$where} is not a range (D36)"];
            }
            foreach (['from', 'to'] as $bound) {
                $at = Json::get($value, $bound);
                if ($at !== Json::MISSING && ! $fits($at)) {
                    return ["{$where} has a bound that does not fit the filter type (D36)"];
                }
            }

            return [];
        }
        if ($list) {
            return Json::isList($value) && $value !== [] && self::every($value, $fits) ? [] : ["{$where} is not a non-empty list of the filter type (D36)"];
        }

        return $fits($value) ? [] : ["{$where} does not fit the filter type (D36)"];
    }

    private static function scalarFits(mixed $type, mixed $value): bool
    {
        return match ($type) {
            'number', 'number_range' => (Json::isInteger($value) && abs($value) <= 9_007_199_254_740_991)
                || (is_string($value) && strlen($value) <= 40 && preg_match('/^-?(0|[1-9][0-9]*)\.[0-9]*[1-9]$/D', $value) === 1),
            'boolean' => is_bool($value),
            'date', 'date_range' => is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) === 1,
            default => is_string($value) && self::esTrim($value) !== '' && preg_match('/\p{Cc}/u', $value) !== 1
                && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= 255,
        };
    }

    /**
     * D52: an `order` reorder request names each row once by `String(key)`.
     *
     * @return list<string>
     */
    public static function reorderKeyProblems(mixed $request): array
    {
        if (Json::at($request, 'op') !== 'order' || ! Json::isList(Json::get($request, 'keys'))) {
            return [];
        }
        $seen = [];
        $problems = [];
        foreach (Json::list(Json::at($request, 'keys')) as $key) {
            $text = Json::text($key);
            if (isset($seen[$text])) {
                $problems[] = "reorder keys name row {$text} twice (D52, D112)";
            }
            $seen[$text] = true;
        }

        return $problems;
    }

    /**
     * D28, D39 in the case DSL (D68).
     *
     * @return list<string>
     */
    public static function caseInputProblems(mixed $input): array
    {
        if (! Json::isObject($input)) {
            return [];
        }
        $table = Json::at($input, 'table');
        $problems = [...self::searchSpecProblems(Json::at($table, 'search')), ...self::inputNameProblems(Json::at($input, 'form'))];
        array_push($problems, ...self::duplicates(Json::at($table, 'filters'), 'name', 'filter name %s is not unique (D41)', true));
        $keys = [];
        foreach (Json::list(Json::at($table, 'commands')) as $command) {
            $id = Json::text(Json::get($command, 'scope')).':'.Json::text(Json::get($command, 'key'));
            if (isset($keys[$id])) {
                $problems[] = 'command key '.Json::text(Json::get($command, 'key')).' is not unique in scope '.Json::text(Json::get($command, 'scope')).' (D39)';
            }
            $keys[$id] = true;
        }

        return $problems;
    }

    // ---- dashboards, detail pages, widgets ------------------------------------------------

    /** @return list<string> */
    public static function dashboardProblems(mixed $page): array
    {
        if (! Json::isObject($page) || ! Json::isList(Json::get($page, 'widgets'))) {
            return [];
        }
        $cols = Json::at(Json::at($page, 'grid'), 'cols') ?? self::DEFAULT_GRID_COLS;
        $problems = self::duplicates(Json::at($page, 'buttons'), 'key', 'button key %s is not unique (D100)');
        $widgetIds = [];
        $tableIds = [];
        foreach (Json::list(Json::at($page, 'widgets')) as $widget) {
            $id = Json::get($widget, 'id');
            $name = Json::text($id);
            if (isset($widgetIds[Json::id($id)])) {
                $problems[] = "widget id {$name} is not unique";
            }
            $widgetIds[Json::id($id)] = true;
            $span = Json::at($widget, 'span');
            if (Json::isNumber($span) && Json::isNumber($cols) && $span > $cols) {
                $problems[] = "widget {$name}: span {$span} exceeds grid.cols {$cols}";
            }
            $table = Json::at($widget, 'table');
            $tableId = Json::get($table, 'id');
            if ($tableId !== Json::MISSING) {
                if (isset($tableIds[Json::id($tableId)])) {
                    $problems[] = 'embedded table id '.Json::text($tableId).' is not unique';
                }
                $tableIds[Json::id($tableId)] = true;
                foreach (self::tableProblems($table) as $problem) {
                    $problems[] = "widget {$name}: {$problem}";
                }
            }
            $type = Json::at($widget, 'type');
            if ($type === 'table' && Json::at(Json::at($widget, 'features'), 'history') === true && in_array($id, self::HISTORY_RESERVED, true)) {
                $problems[] = "widget {$name}: a history widget id is none of the page query's own names (D72, D112)";
            }
            array_push($problems, ...match ($type) {
                'stat' => self::statMoneyProblems("widget {$name}", $widget),
                'chart' => [
                    ...self::chartProblems("widget {$name}", Json::at($widget, 'data'), Json::get($widget, 'chart'), Json::get($widget, 'xType')),
                    ...self::chartAxisProblems("widget {$name}", $widget),
                ],
                'list' => self::listProblems("widget {$name}", $widget),
                'progress' => self::progressProblems("widget {$name}", $widget),
                default => [],
            });
        }

        return $problems;
    }

    /**
     * D120: `included` has an entry for every row under each applied name and no other row
     * keys; a to-many list names each related key once, ordered by key. `$includes` is the
     * table's `includes` (null when it has none, MISSING when unknown).
     *
     * @return list<string>
     */
    public static function includedProblems(mixed $data, mixed $includes): array
    {
        $included = Json::get($data, 'included');
        if (! Json::isObject($included) || ! Json::isList(Json::get($data, 'rows'))) {
            return [];
        }
        $problems = [];
        $rowKeys = array_map(static fn (mixed $row): string => Json::text(Json::get($row, 'key')), Json::list(Json::at($data, 'rows')));
        $refused = [];
        foreach (Json::list(Json::at(Json::at($data, 'meta'), 'ignored')) as $entry) {
            if (Json::at($entry, 'param') === 'include') {
                $refused[Json::id(Json::get($entry, 'value'))] = true;
            }
        }
        foreach (Json::members($included) as $name => $byRow) {
            $name = (string) $name;
            if (! Json::isObject($byRow) && ! is_array($byRow)) {
                continue;
            }
            if ($includes !== Json::MISSING && ! in_array($name, Json::list($includes), true)) {
                $problems[] = "included.{$name}: not in the table's includes (D120)";
            }
            if (isset($refused[Json::id($name)])) {
                $problems[] = "included.{$name}: also listed in meta.ignored (D120)";
            }
            $entries = Json::isObject($byRow) ? Json::members($byRow) : array_combine(array_map(strval(...), array_keys($byRow)), $byRow);
            foreach ($rowKeys as $key) {
                if (! array_key_exists($key, $entries)) {
                    $problems[] = "included.{$name}: no entry for row {$key} (D120)";
                }
            }
            foreach (array_keys($entries) as $key) {
                if (! in_array((string) $key, $rowKeys, true)) {
                    $problems[] = "included.{$name}: {$key} is no row of this answer (D120)";
                }
            }
            $shapes = [];
            foreach ($entries as $entry) {
                if ($entry !== null) {
                    $shapes[is_array($entry) ? 'many' : 'one'] = true;
                }
            }
            if (count($shapes) > 1) {
                $problems[] = "included.{$name}: mixes to-one and to-many entries (D120)";
            }
            if (isset($shapes['many']) && in_array(null, $entries, true)) {
                $problems[] = "included.{$name}: a to-many entry is a list, never null (D120)";
            }
            foreach ($entries as $key => $related) {
                if (! is_array($related)) {
                    continue;
                }
                $keys = array_map(static fn (mixed $r): mixed => Json::get($r, 'key'), $related);
                $seen = array_map(Json::text(...), $keys);
                if (count(array_unique($seen)) !== count($seen)) {
                    $problems[] = "included.{$name}.{$key}: a related key occurs twice (D120)";
                }
                for ($i = 1, $n = count($keys); $i < $n; $i++) {
                    if (self::keyOrder($keys[$i - 1], $keys[$i]) > 0) {
                        $problems[] = "included.{$name}.{$key}: related records are not ordered by key (D120)";
                        break;
                    }
                }
            }
        }

        return $problems;
    }

    /** Integers before strings; each kind in its natural order (JavaScript `<`). */
    private static function keyOrder(mixed $a, mixed $b): int
    {
        $aNumber = Json::isNumber($a);
        if ($aNumber === Json::isNumber($b)) {
            if ($aNumber) {
                return $a <=> $b;
            }

            return strcmp(mb_convert_encoding(Json::text($a), 'UTF-16BE', 'UTF-8'), mb_convert_encoding(Json::text($b), 'UTF-16BE', 'UTF-8')) <=> 0;
        }

        return $aNumber ? -1 : 1;
    }

    /**
     * D119: money values of list items are at the currency scale.
     *
     * @return list<string>
     */
    public static function listProblems(string $where, mixed $list): array
    {
        $problems = [];
        foreach (Json::list(Json::at($list, 'items')) as $index => $item) {
            array_push($problems, ...self::statMoneyProblems("{$where} item {$index}", $item));
        }

        return $problems;
    }

    /**
     * D119: a progress bar has `max` > 0 and 0 <= `value` <= `max`, compared exactly.
     *
     * @return list<string>
     */
    public static function progressProblems(string $where, mixed $progress): array
    {
        $value = Json::at($progress, 'value');
        $max = Json::at($progress, 'max');
        $isFigure = static fn (mixed $v): bool => is_int($v) || (is_float($v) && floor($v) === $v) || is_string($v);
        if (! $isFigure($value) || ! $isFigure($max)) {
            return [];
        }
        $problems = [];
        if (self::compareFigures($max, 0) <= 0) {
            $problems[] = "{$where}: max ".Json::text($max).' must be greater than 0 (D119)';
        }
        if (self::compareFigures($value, $max) > 0) {
            $problems[] = "{$where}: value ".Json::text($value).' exceeds max '.Json::text($max).' (D119)';
        }

        return $problems;
    }

    /**
     * D19: a money stat amount (no `valueType`) and a money delta (no `unit`) sit at the
     * currency scale.
     *
     * @return list<string>
     */
    public static function statMoneyProblems(string $where, mixed $stat): array
    {
        if (! Json::isObject($stat) || Json::has($stat, 'valueType')) {
            return [];
        }
        $money = Json::at($stat, 'value');
        if (! Json::isObject($money)) {
            return [];
        }
        $currency = Json::at($money, 'currency');
        $problems = self::moneyScaleProblems($where, Json::at($money, 'amount'), $currency);
        $delta = Json::at($stat, 'delta');
        if (Json::isObject($delta) && ! Json::has($delta, 'unit') && is_string(Json::at($delta, 'value'))) {
            array_push($problems, ...self::moneyScaleProblems("{$where} delta", Json::at($delta, 'value'), $currency));
        }

        return $problems;
    }

    /** @return list<string> */
    private static function moneyScaleProblems(string $where, mixed $amount, mixed $currency): array
    {
        $minor = is_string($currency) ? (Currency::MINOR_UNITS[$currency] ?? null) : null;
        if ($minor === null) {
            return ["{$where}: ".Json::text($currency).' has no ISO 4217 minor unit, so it is not money'];
        }
        $scale = is_string($amount) && str_contains($amount, '.') ? strlen(explode('.', $amount)[1]) : 0;

        return $scale === $minor ? [] : ["{$where}: amount ".Json::text($amount)." must have exactly {$minor} decimal place(s) for {$currency} (ISO 4217 minor unit)"];
    }

    /**
     * D54, D77: unique section ids, item names, button keys and block ids; spans within their
     * columns; widget blocks follow the dashboard rules; media ids unique per media block.
     *
     * @return list<string>
     */
    public static function detailProblems(mixed $page): array
    {
        if (! Json::isObject($page)) {
            return [];
        }
        $problems = [];
        $sectionIds = [];
        $names = [];
        $name = static function (mixed $item) use (&$names, &$problems): void {
            $id = Json::id(Json::get($item, 'name'));
            if (isset($names[$id])) {
                $problems[] = 'item name '.Json::text(Json::get($item, 'name')).' is not unique';
            }
            $names[$id] = true;
        };
        foreach (Json::list(Json::at($page, 'sections')) as $section) {
            $id = Json::id(Json::get($section, 'id'));
            if (isset($sectionIds[$id])) {
                $problems[] = 'section id '.Json::text(Json::get($section, 'id')).' is not unique';
            }
            $sectionIds[$id] = true;
            foreach (Json::list(Json::at($section, 'items')) as $item) {
                $name($item);
                $span = Json::at($item, 'span');
                $columns = Json::at($section, 'columns');
                if (Json::isNumber($span) && Json::isNumber($columns) && $span > $columns) {
                    $problems[] = 'item '.Json::text(Json::get($item, 'name'))." exceeds section columns {$columns}";
                }
            }
        }
        array_push($problems, ...self::duplicates(Json::at($page, 'buttons'), 'key', 'button key %s is not unique (D39)'));
        $grid = Json::get($page, 'grid');
        $withGrid = static fn (array $widgets): object => $grid === Json::MISSING
            ? (object) ['widgets' => $widgets]
            : (object) ['grid' => $grid, 'widgets' => $widgets];
        if (Json::isList(Json::get($page, 'widgets'))) {
            array_push($problems, ...self::dashboardProblems($withGrid(Json::list(Json::at($page, 'widgets')))));
        }
        foreach (Json::list(Json::at($page, 'meta')) as $item) {
            $name($item);
        }
        $blocks = Json::get($page, 'blocks');
        if (! Json::isList($blocks)) {
            return $problems;
        }
        $widgetTypes = ['stat', 'table', 'chart'];
        $widgets = array_values(array_filter($blocks, static fn (mixed $block): bool => in_array(Json::at($block, 'type'), $widgetTypes, true)));
        array_push($problems, ...self::dashboardProblems($withGrid($widgets)));
        $blockIds = [];
        foreach ($widgets as $block) {
            $blockIds[Json::id(Json::get($block, 'id'))] = true;
        }
        $cols = Json::at(Json::at($page, 'grid'), 'cols') ?? self::DEFAULT_GRID_COLS;
        foreach ($blocks as $block) {
            $type = Json::at($block, 'type');
            if (in_array($type, $widgetTypes, true)) {
                continue;
            }
            $blockName = Json::text(Json::get($block, 'id'));
            $id = Json::id(Json::get($block, 'id'));
            if (isset($blockIds[$id])) {
                $problems[] = "block id {$blockName} is not unique (D77)";
            }
            $blockIds[$id] = true;
            $span = Json::at($block, 'span');
            if (Json::isNumber($span) && Json::isNumber($cols) && $span > $cols) {
                $problems[] = "block {$blockName}: span {$span} exceeds grid.cols {$cols} (D77)";
            }
            if ($type === 'media') {
                foreach (self::duplicates(Json::at($block, 'items'), 'id', 'media id %s is not unique (D77)', true) as $problem) {
                    $problems[] = "block {$blockName}: {$problem}";
                }
            }
            if ($type === 'flow') {
                array_push($problems, ...self::flowProblems($block));
            }
            if ($type === 'changes') {
                $changed = [];
                foreach (Json::list(Json::at($block, 'items')) as $item) {
                    $field = Json::text(Json::get($item, 'name'));
                    if (isset($changed[$field])) {
                        $problems[] = "block {$blockName}: changed field {$field} is listed twice (D249)";
                    }
                    $changed[$field] = true;
                }
            }
            if ($type !== 'fields') {
                continue;
            }
            foreach (Json::list(Json::at($block, 'items')) as $item) {
                $name($item);
                $span = Json::at($item, 'span');
                $columns = Json::at($block, 'columns');
                if (Json::isNumber($span) && Json::isNumber($columns) && $span > $columns) {
                    $problems[] = 'item '.Json::text(Json::get($item, 'name'))." exceeds block columns {$columns}";
                }
            }
        }

        return $problems;
    }

    /**
     * D228: a flow block's ids, lanes and edges are consistent.
     *
     * @return list<string>
     */
    private static function flowProblems(mixed $block): array
    {
        $where = 'block '.Json::text(Json::get($block, 'id'));
        $problems = [];
        $lanes = [];
        foreach (Json::list(Json::at($block, 'lanes')) as $lane) {
            $id = Json::id(Json::get($lane, 'id'));
            if (isset($lanes[$id])) {
                $problems[] = "{$where}: lane id ".Json::text(Json::get($lane, 'id')).' is not unique (D228)';
            }
            $lanes[$id] = true;
        }
        $nodes = [];
        $rows = 0;
        foreach (Json::list(Json::at($block, 'nodes')) as $node) {
            $nodeName = Json::text(Json::get($node, 'id'));
            $id = Json::id(Json::get($node, 'id'));
            if (isset($nodes[$id])) {
                $problems[] = "{$where}: node id {$nodeName} is not unique (D228)";
            }
            $nodes[$id] = true;
            $lane = Json::get($node, 'lane');
            if ($lane !== Json::MISSING && ! isset($lanes[Json::id($lane)])) {
                $problems[] = "{$where}: node {$nodeName} names no lane ".Json::text($lane).' (D228)';
            }
            if ($lane === Json::MISSING && $lanes !== []) {
                $problems[] = "{$where}: node {$nodeName} has no lane while the block has lanes (D228)";
            }
            $rows += count(Json::list(Json::at(Json::at($node, 'drawer'), 'rows')));
        }
        if ($rows > 1000) {
            $problems[] = "{$where}: {$rows} drawer rows, at most 1000 in a block (D228)";
        }
        $pairs = [];
        foreach (Json::list(Json::at($block, 'edges')) as $edge) {
            $from = Json::get($edge, 'from');
            $to = Json::get($edge, 'to');
            foreach ([$from, $to] as $end) {
                if (! isset($nodes[Json::id($end)])) {
                    $problems[] = "{$where}: an edge names no node ".Json::text($end).' (D228)';
                }
            }
            if (Json::id($from) === Json::id($to)) {
                $problems[] = "{$where}: an edge joins node ".Json::text($from).' to itself (D228)';
            }
            $pair = Json::id($from)."\0".Json::id($to);
            if (isset($pairs[$pair])) {
                $problems[] = "{$where}: more than one edge from ".Json::text($from).' to '.Json::text($to).' (D228)';
            }
            $pairs[$pair] = true;
        }

        return $problems;
    }

    // ---- forms -----------------------------------------------------------------------------

    /**
     * Password inputs: every `text` field with `inputType: "password"`, plus
     * `<name>_confirmation` when it has `confirmation: true`.
     *
     * @return list<string>
     */
    public static function passwordFieldNames(mixed $fields): array
    {
        $names = [];
        foreach (Json::list($fields) as $field) {
            $name = Json::at($field, 'name');
            if (Json::at($field, 'type') !== 'text' || Json::at($field, 'inputType') !== 'password' || ! is_string($name)) {
                continue;
            }
            $names[] = $name;
            if (Json::at($field, 'confirmation') === true) {
                $names[] = "{$name}_confirmation";
            }
        }

        return $names;
    }

    /**
     * D76, D109: the one-time inputs of an auth or profile preset form.
     *
     * @return list<string>
     */
    public static function oneTimeFieldNames(mixed $form): array
    {
        $preset = Json::at($form, 'preset');
        $preset = is_string($preset) ? $preset : '';
        $twoFactor = in_array($preset, self::TWO_FACTOR_PRESETS, true);
        if (! $twoFactor && ! str_starts_with($preset, 'auth.') && ! str_starts_with($preset, 'profile.')) {
            return [];
        }
        $names = $twoFactor ? ['code', 'recovery_code'] : ($preset === 'auth.otp' ? ['code'] : []);
        foreach (Json::list(Json::at($form, 'fields')) as $field) {
            $name = Json::at($field, 'name');
            if (Json::at($field, 'autocomplete') === 'one-time-code' && is_string($name) && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * D20, D76, D109: password and one-time inputs never carry a value.
     *
     * @return list<string>
     */
    public static function passwordValueProblems(mixed $form): array
    {
        $values = Json::at($form, 'values');
        if (! Json::isObject($form) || ! Json::isObject($values) && ! is_array($values)) {
            return [];
        }
        $carries = static function (string $name) use ($values): bool {
            $value = is_array($values) ? ($values[$name] ?? null) : Json::at($values, $name);

            return $value !== null && $value !== '';
        };
        $problems = [];
        foreach (self::passwordFieldNames(Json::at($form, 'fields')) as $name) {
            if ($carries($name)) {
                $problems[] = "password input {$name} carries a value; password values are never echoed (D20)";
            }
        }
        $twoFactor = in_array(Json::at($form, 'preset'), self::TWO_FACTOR_PRESETS, true);
        foreach (self::oneTimeFieldNames($form) as $name) {
            if ($carries($name)) {
                $problems[] = $twoFactor
                    ? "one-time input {$name} carries a value; two-factor codes are never echoed (D76)"
                    : "one-time input {$name} carries a value; one-time codes are never echoed (D109)";
            }
        }

        return $problems;
    }

    /**
     * D114: no `country: null` phone value on a field without `nonGeographic`.
     *
     * @return list<string>
     */
    public static function phoneValueProblems(mixed $form): array
    {
        return self::strayPhoneProblems(Json::list(Json::at($form, 'fields')), Json::at($form, 'values'), '');
    }

    /**
     * @param  list<mixed>  $fields
     * @return list<string>
     */
    private static function strayPhoneProblems(array $fields, mixed $values, string $path): array
    {
        $problems = [];
        foreach ($fields as $field) {
            $name = Json::at($field, 'name');
            if (! is_string($name) || ! Json::has($values, $name)) {
                continue;
            }
            $at = $path === '' ? $name : "{$path}.{$name}";
            $type = Json::at($field, 'type');
            $value = Json::at($values, $name);
            if ($type === 'phone' && Json::at($field, 'nonGeographic') !== true) {
                foreach (Json::isList($value) ? $value : [$value] as $one) {
                    if (Json::isObject($one) && Json::has($one, 'country') && Json::at($one, 'country') === null) {
                        $problems[] = "phone input {$at} carries a non-geographic value without nonGeographic (D114)";
                        break;
                    }
                }
            } elseif (($type === 'group' || $type === 'repeater') && Json::isList(Json::at($field, 'fields'))) {
                $rows = $type === 'repeater' ? Json::list($value) : [$value];
                foreach ($rows as $index => $row) {
                    if (Json::isObject($row)) {
                        array_push($problems, ...self::strayPhoneProblems(Json::list(Json::at($field, 'fields')), $row, $type === 'repeater' ? "{$at}.{$index}" : $at));
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * The fields of `$fields` and, at every depth, the children of their groups and repeaters.
     *
     * @param  list<mixed>  $fields
     * @return list<mixed>
     */
    private static function allFields(array $fields): array
    {
        $all = [];
        foreach ($fields as $field) {
            if (Json::isObject($field)) {
                $all[] = $field;
                array_push($all, ...self::allFields(Json::list(Json::at($field, 'fields'))));
            }
        }

        return $all;
    }

    /**
     * D69 items 6, 7 and 9 (XIT-516): a `file` or `media_gallery` value is `null`, one item for a
     * single file or a list for a `multiple` file or a gallery (at most `maxFiles` and 1000
     * items); each item exactly `{id}` of the field's `existing` or `{token}` of the token shape
     * (kept on the 303 of a failed submit); no item twice.
     *
     * @return list<string>
     */
    private static function uploadValueProblems(mixed $form): array
    {
        $values = Json::at($form, 'values');
        $problems = [];
        foreach (Json::list(Json::at($form, 'fields')) as $field) {
            $type = Json::at($field, 'type');
            $name = Json::at($field, 'name');
            if (($type !== 'file' && $type !== 'media_gallery') || ! is_string($name) || ! Json::has($values, $name)) {
                continue;
            }
            $value = Json::at($values, $name);
            if ($value === null) {
                continue;
            }
            $where = "upload field {$name}";
            $list = Json::at($field, 'multiple') === true || $type === 'media_gallery';
            if (Json::isList($value) !== $list) {
                $problems[] = $list ? "{$where}: one item, but the field takes a list (D69)" : "{$where}: a list value, but the field takes one file (D69)";

                continue;
            }
            $items = $list ? Json::list($value) : [$value];
            $maxFiles = Json::at($field, 'maxFiles');
            $cap = min(Json::isNumber($maxFiles) ? $maxFiles : 1000, 1000);
            if (count($items) > $cap) {
                $problems[] = "{$where}: ".count($items).' items, more than the field takes (D69)';
            }
            $existing = [];
            foreach (Json::list(Json::at($field, 'existing')) as $media) {
                $existing[Json::text(Json::get($media, 'id'))] = true;
            }
            $seen = [];
            foreach ($items as $item) {
                $keys = Json::isObject($item) ? Json::keys($item) : [];
                $identity = null;
                if ($keys === ['id']) {
                    $id = Json::at($item, 'id');
                    if ((is_string($id) || Json::isNumber($id)) && isset($existing[Json::text($id)])) {
                        $identity = 'id:'.Json::text($id);
                    } else {
                        $problems[] = "{$where}: id ".Json::show($id).' is none of existing (D69)';
                    }
                } elseif ($keys === ['token']) {
                    $token = Json::at($item, 'token');
                    if (is_string($token) && preg_match(self::UPLOAD_TOKEN, $token) === 1) {
                        $identity = "token:{$token}";
                    } else {
                        $problems[] = "{$where}: a malformed upload token (D69)";
                    }
                } else {
                    $problems[] = "{$where}: every item is exactly {id} or {token} (D69)";
                }
                if ($identity !== null && isset($seen[$identity])) {
                    $problems[] = "{$where}: an item is listed twice (D69)";
                }
                if ($identity !== null) {
                    $seen[$identity] = true;
                }
            }
        }

        return $problems;
    }

    /**
     * D109, D114: phone as the account identifier on `auth.*` forms.
     *
     * @return list<string>
     */
    public static function authIdentifierProblems(mixed $form): array
    {
        $preset = Json::at($form, 'preset');
        if (! is_string($preset)) {
            return [];
        }
        $providers = [...self::providerIdProblems($form), ...self::mcpStateProblems($form)];
        if ($providers !== []) {
            return $providers;
        }
        $fields = Json::list(Json::at($form, 'fields'));
        $problems = [];
        if (str_starts_with($preset, 'auth.') || str_starts_with($preset, 'profile.')) {
            foreach (self::allFields($fields) as $field) {
                if (Json::at($field, 'type') === 'phone' && Json::at($field, 'nonGeographic') === true) {
                    $problems[] = "{$preset} phone input ".Json::text(Json::get($field, 'name')).' accepts non-geographic numbers; auth.* and profile.* forms never do (D114)';
                }
            }
        }
        if (! str_starts_with($preset, 'auth.')) {
            return $problems;
        }
        $named = static fn (string $name): array => array_values(array_filter($fields, static fn (mixed $f): bool => Json::at($f, 'name') === $name));
        $oneTime = array_filter($fields, static fn (mixed $f): bool => Json::at($f, 'autocomplete') === 'one-time-code');
        $password = self::some($fields, static fn (mixed $f): bool => Json::at($f, 'type') === 'text' && Json::at($f, 'inputType') === 'password');
        $hasEmail = $named('email') !== [];
        $hasPhone = $named('phone') !== [];
        $identifierForm = $preset === 'auth.login' || $preset === 'auth.forgot' || ($preset === 'auth.register' && ! $password);
        if ($identifierForm && $hasEmail && $hasPhone) {
            $problems[] = "{$preset} names the account by both email and phone (D109)";
        }
        foreach ($named('phone') as $field) {
            if (Json::at($field, 'type') !== 'phone') {
                $problems[] = "{$preset} input phone is not a phone field (D109)";
            }
        }
        if ($preset === 'auth.register' && $hasPhone && ! $hasEmail && $password) {
            $problems[] = 'auth.register by phone asks for a password; the code page sets it (D109)';
        }
        if (in_array($preset, ['auth.login', 'auth.register', 'auth.forgot'], true) && $oneTime !== []) {
            $problems[] = "{$preset} carries a one-time-code input; codes are entered on the code page (D109)";
        }
        if ($preset === 'auth.otp' || ($preset === 'auth.reset' && $oneTime !== [])) {
            $code = self::some($named('code'), static fn (mixed $f): bool => Json::at($f, 'type') === 'text' && Json::at($f, 'autocomplete') === 'one-time-code');
            if (! $code) {
                $problems[] = "{$preset} has no code input with autocomplete one-time-code (D109)";
            }
            if ($hasEmail || $hasPhone) {
                $problems[] = "{$preset} code page carries the account identifier (D109)";
            }
        }

        return $problems;
    }

    /**
     * D25: the update target `endpoint + "/" + encodeURIComponent(String(model.key))` is a
     * localHref.
     *
     * @return list<string>
     */
    public static function modelTargetProblems(mixed $form): array
    {
        $endpoint = Json::at($form, 'endpoint');
        $key = Json::get(Json::at($form, 'model'), 'key');
        if (! is_string($endpoint) || ! Json::isObject(Json::at($form, 'model')) || $key === Json::MISSING) {
            return [];
        }
        $target = Href::computedTarget($endpoint, Href::encodeUriComponent(Json::text($key)));

        return Href::isLocal($target) ? [] : ['update target '.Json::show($target).' is not a localHref (D25)'];
    }

    /**
     * D28: input names unique; D121–D123 nested fields, nested values and wizard steps.
     *
     * @return list<string>
     */
    public static function inputNameProblems(mixed $form): array
    {
        $fields = Json::get($form, 'fields');
        if (! Json::isObject($form) || ! Json::isList($fields)) {
            return [];
        }
        $problems = [
            ...self::nestedFieldProblems($fields, '', 0, false, false),
            ...self::nestedValueProblems($fields, Json::at($form, 'values'), ''),
            ...self::stepProblems($form),
            ...self::uploadValueProblems($form),
        ];
        $seen = [];
        foreach ($fields as $field) {
            $name = Json::at($field, 'name');
            $names = is_string($name) ? [$name] : [];
            if (Json::at($field, 'type') === 'text' && Json::at($field, 'confirmation') === true && $names !== []) {
                $names[] = "{$name}_confirmation";
            }
            foreach ($names as $one) {
                if (isset($seen[$one])) {
                    $problems[] = "input name {$one} is not unique (D28)";
                }
                $seen[$one] = true;
            }
        }

        return $problems;
    }

    /**
     * @param  list<mixed>  $fields
     * @return list<string>
     */
    private static function nestedFieldProblems(array $fields, string $path, int $depth, bool $inRepeater, bool $editable): array
    {
        $problems = [];
        $seen = [];
        foreach ($fields as $field) {
            if (! Json::isObject($field)) {
                continue;
            }
            $name = Json::text(Json::get($field, 'name'));
            $at = $path !== '' ? "{$path}.{$name}" : $name;
            $type = Json::at($field, 'type');
            if ($path !== '') {
                $id = Json::id(Json::get($field, 'name'));
                if (isset($seen[$id])) {
                    $problems[] = "nested field {$at} is not unique among its siblings (D121)";
                }
                $seen[$id] = true;
                if (! in_array($type, self::NESTED_TYPES, true)) {
                    $problems[] = "nested field {$at}: ".Json::text($type).' is not allowed inside a group or repeater (D121)';
                }
                $inputType = Json::at($field, 'inputType');
                if ($type === 'text' && ($inputType === 'password' || $inputType === 'hidden' || Json::at($field, 'confirmation') === true)) {
                    $problems[] = "nested field {$at}: no password, hidden or confirmation input inside a group or repeater (D121)";
                }
                if (Json::at($field, 'autocomplete') === 'one-time-code') {
                    $problems[] = "nested field {$at}: no one-time-code input inside a group or repeater (D121)";
                }
                foreach (self::NESTED_KEYS as $key) {
                    $value = Json::get($field, $key);
                    if ($value !== Json::MISSING && $value !== false && $value !== null && $value !== []) {
                        $problems[] = "nested field {$at}: {$key} is not allowed inside a group or repeater (D121)";
                    }
                }
                if ($editable && (Json::at($field, 'visible') === false || Json::at($field, 'readonly') === true || Json::at($field, 'disabled') === true)) {
                    $problems[] = "nested field {$at}: an editable repeater has no readonly, disabled or invisible child (D122)";
                }
            }
            $min = Json::at($field, 'min');
            $max = Json::at($field, 'max') ?? 100;
            if ($type === 'repeater' && Json::isNumber($min) && $min > $max) {
                $problems[] = "repeater {$at}: min {$min} exceeds max ".Json::text($max).' (D122)';
            }
            if ($type === 'repeater' && $inRepeater) {
                $problems[] = "repeater {$at}: no repeater inside a repeater (D122)";
            }
            $children = Json::get($field, 'fields');
            if (($type === 'group' || $type === 'repeater') && Json::isList($children)) {
                if ($depth + 1 > 3) {
                    $problems[] = "field {$at}: groups and repeaters nest at most 3 levels deep (D121)";
                }
                $locked = Json::at($field, 'readonly') === true || Json::at($field, 'disabled') === true;
                $childEditable = $type === 'repeater' ? ! $locked : $editable && ! $locked;
                array_push($problems, ...self::nestedFieldProblems($children, $at, $depth + 1, $inRepeater || $type === 'repeater', $childEditable));
            }
        }

        return $problems;
    }

    /**
     * @param  list<mixed>  $fields
     * @return list<string>
     */
    private static function nestedValueProblems(array $fields, mixed $values, string $path): array
    {
        $problems = [];
        foreach ($fields as $field) {
            $type = Json::at($field, 'type');
            $children = Json::get($field, 'fields');
            if (($type !== 'group' && $type !== 'repeater') || ! Json::isList($children)) {
                continue;
            }
            $name = Json::text(Json::get($field, 'name'));
            if (! Json::has($values, $name) || Json::at($values, $name) === null) {
                continue;
            }
            $value = Json::at($values, $name);
            $at = $path !== '' ? "{$path}.{$name}" : $name;
            $names = array_map(static fn (mixed $f): string => Json::text(Json::get($f, 'name')), $children);
            $checkObject = static function (mixed $object, string $where) use ($names, $children): array {
                if (! Json::isObject($object)) {
                    return ["value {$where} is an object (D121)"];
                }
                $out = [];
                foreach (Json::keys($object) as $key) {
                    if (! in_array($key, $names, true)) {
                        $out[] = "value {$where}.{$key} names no field of the template (D121)";
                    }
                }

                return [...$out, ...self::nestedValueProblems($children, $object, $where)];
            };
            if ($type === 'group') {
                array_push($problems, ...$checkObject($value, $at));
            } elseif (! Json::isList($value)) {
                $problems[] = "value {$at} is a list (D122)";
            } else {
                $max = Json::at($field, 'max') ?? 100;
                if (count($value) > $max) {
                    $problems[] = "value {$at} has ".count($value).' rows, more than max '.Json::text($max).' (D122)';
                }
                foreach ($value as $index => $row) {
                    array_push($problems, ...$checkObject($row, "{$at}.{$index}"));
                }
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function stepProblems(mixed $form): array
    {
        $steps = Json::get($form, 'steps');
        if (! Json::isList($steps)) {
            return [];
        }
        $problems = [];
        $preset = Json::at($form, 'preset');
        if (is_string($preset)) {
            $problems[] = "preset {$preset} has no steps (D123)";
        }
        $names = array_map(static fn (mixed $f): string => Json::id(Json::get($f, 'name')), Json::list(Json::at($form, 'fields')));
        $listed = [];
        foreach ($steps as $step) {
            foreach (Json::list(Json::at($step, 'fields')) as $name) {
                $listed[] = Json::id($name);
            }
        }
        $ids = array_map(static fn (mixed $s): string => Json::id(Json::get($s, 'id')), $steps);
        if (count(array_unique($ids)) !== count($ids)) {
            $problems[] = 'step ids are not unique (D123)';
        }
        $counts = array_count_values($listed);
        foreach ($names as $name) {
            $count = $counts[$name] ?? 0;
            if ($count !== 1) {
                $problems[] = "field {$name} is in {$count} steps, not exactly one (D123)";
            }
        }
        foreach (array_keys($counts) as $name) {
            if (! in_array((string) $name, $names, true)) {
                $problems[] = "step field {$name} is no top-level field (D123)";
            }
        }

        return $problems;
    }

    /**
     * D73: `fillFrom` names key-like fields of the same form, never masked, sensitive or hidden.
     *
     * @return list<string>
     */
    public static function childRefProblems(mixed $form): array
    {
        $fields = Json::get($form, 'fields');
        if (! Json::isObject($form) || ! Json::isList($fields)) {
            return [];
        }
        $byName = [];
        foreach ($fields as $field) {
            $name = Json::at($field, 'name');
            if (is_string($name)) {
                $byName[$name] = $field;
            }
        }
        $problems = [];
        foreach ($fields as $field) {
            foreach (['create', 'edit'] as $ref) {
                $fillFrom = Json::at(Json::at($field, $ref), 'fillFrom');
                foreach (Json::members($fillFrom) as $child => $source) {
                    $child = (string) $child;
                    $where = 'field '.Json::text(Json::get($field, 'name'))." {$ref}.fillFrom.{$child}";
                    $parent = is_string($source) ? ($byName[$source] ?? null) : null;
                    if ($parent === null) {
                        $problems[] = "{$where}: ".Json::text($source).' is not a field of this form (D73)';
                    } elseif (! self::childSourceAllowed($parent)) {
                        $problems[] = "{$where}: ".Json::text($source).' may not be sent as fill (D73)';
                    }
                }
            }
        }

        return $problems;
    }

    private static function childSourceAllowed(mixed $field): bool
    {
        if (Json::at($field, 'masked') === true || Json::at($field, 'sensitive') === true || Json::at($field, 'visible') === false) {
            return false;
        }
        $type = Json::at($field, 'type');
        if ($type === 'text') {
            return Json::at($field, 'inputType') === 'number';
        }

        return in_array($type, self::CHILD_SOURCE_TYPES, true);
    }

    /**
     * D215: provider ids unique; `account` is display text.
     *
     * @return list<string>
     */
    public static function providerIdProblems(mixed $form): array
    {
        $problems = [];
        $social = Json::at($form, 'social');
        foreach (['providers' => Json::get($form, 'providers'), 'social.providers' => Json::get($social, 'providers')] as $where => $list) {
            if (! Json::isList($list)) {
                continue;
            }
            $seen = [];
            foreach ($list as $provider) {
                $id = Json::id(Json::get($provider, 'id'));
                if (isset($seen[$id])) {
                    $problems[] = "{$where}: provider id ".Json::show(Json::get($provider, 'id')).' twice; ids are unique (D215)';
                    break;
                }
                $seen[$id] = true;
            }
        }
        foreach (Json::list(Json::at($social, 'providers')) as $provider) {
            $account = Json::at($provider, 'account');
            if (is_string($account) && (preg_match('/^\d+$/D', $account) === 1 || str_contains($account, '://')
                || preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/D', $account) === 1)) {
                $problems[] = 'social.providers '.Json::text(Json::get($provider, 'id')).': account is display text, never the subject id, a URL or a token (D215)';
            }
        }

        return $problems;
    }

    /**
     * D241: the preselected level and every level that re-authenticates are levels the actor may
     * grant; a loopback redirect is never verified and `loopbackOnly` goes with a loopback host.
     * D242: token and connection ids unique; an item above `maxLevel` offers `level`; at `none`
     * nothing but `revoke`; `create` only under the limit; the re-authentication field matches
     * `mcp.reauth`.
     *
     * @return list<string>
     */
    public static function mcpStateProblems(mixed $form): array
    {
        $problems = [];
        $consent = Json::at($form, 'consent');
        if (Json::isObject($consent) && Json::isList(Json::at($consent, 'levels'))) {
            $allowed = [];
            foreach (Json::list(Json::at($consent, 'levels')) as $level) {
                if (Json::at($level, 'allowed') === true) {
                    $allowed[Json::id(Json::get($level, 'id'))] = true;
                }
            }
            $requested = Json::at($consent, 'requested');
            if (is_string($requested) && ! isset($allowed[Json::id($requested)])) {
                $problems[] = "consent.requested {$requested} is a level the actor may not grant (D241)";
            }
            foreach (Json::list(Json::at($consent, 'reauth')) as $level) {
                if (! isset($allowed[Json::id($level)])) {
                    $problems[] = 'consent.reauth names '.Json::text($level).', a level the actor may not grant (D241)';
                }
            }
            $host = Json::at($consent, 'redirectHost');
            $loopback = is_string($host) && preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$/D', $host) === 1;
            if ($loopback && Json::at(Json::at($consent, 'client'), 'verified') === true) {
                $problems[] = 'consent.client is verified with a loopback redirect; loopback is never verified (D241, D243)';
            }
            if (Json::at($consent, 'loopbackOnly') === true && ! $loopback) {
                $problems[] = 'consent.loopbackOnly with a public redirect host (D241)';
            }
        }
        $mcp = Json::at($form, 'mcp');
        if (Json::isObject($mcp)) {
            foreach (['tokens', 'connections'] as $where) {
                $seen = [];
                foreach (Json::list(Json::at($mcp, $where)) as $item) {
                    $id = Json::text(Json::get($item, 'id'));
                    if (isset($seen[$id])) {
                        $problems[] = "mcp.{$where}: id ".Json::show($id).' twice; ids are unique (D242)';
                        break;
                    }
                    $seen[$id] = true;
                }
            }
            $maxLevel = Json::at($mcp, 'maxLevel');
            $max = $maxLevel === 'none' ? -1 : self::mcpLevel($maxLevel);
            foreach (['tokens', 'connections'] as $where) {
                foreach (Json::list(Json::at($mcp, $where)) as $item) {
                    $actions = Json::list(Json::at($item, 'actions'));
                    $id = Json::text(Json::get($item, 'id'));
                    if ($maxLevel === 'none') {
                        if (in_array('level', $actions, true)) {
                            $problems[] = "mcp.{$where} {$id}: level offered at maxLevel none; only revoke (D242)";
                        }
                    } elseif (self::mcpLevel(Json::at($item, 'level')) > $max && ! in_array('level', $actions, true)) {
                        $problems[] = "mcp.{$where} {$id}: a level above maxLevel without the level action; the actor can always lower it (D242)";
                    }
                }
            }
            $create = in_array('create', Json::list(Json::at($mcp, 'actions')), true);
            if ($create && $maxLevel === 'none') {
                $problems[] = 'mcp.actions offers create at maxLevel none (D242)';
            }
            $limit = Json::at(Json::at($mcp, 'limits'), 'tokens');
            if ($create && Json::isList(Json::at($mcp, 'tokens')) && Json::isInteger($limit) && count(Json::list(Json::at($mcp, 'tokens'))) >= $limit) {
                $problems[] = 'mcp.actions offers create at the token limit (D242)';
            }
            $fields = Json::list(Json::at($form, 'fields'));
            $reauth = Json::at($mcp, 'reauth');
            if ($reauth === 'code' && ! self::some($fields, static fn (mixed $f): bool => Json::at($f, 'name') === 'code')) {
                $problems[] = 'profile.mcp re-authenticates with code but has no code field (D242)';
            }
            if ($reauth === 'password' && ! self::some($fields, static fn (mixed $f): bool => Json::at($f, 'type') === 'text' && Json::at($f, 'inputType') === 'password' && Json::at($f, 'autocomplete') === 'current-password')) {
                $problems[] = 'profile.mcp re-authenticates with the password but has no current-password input (D242)';
            }
        }

        return $problems;
    }

    /** Index of an MCP level in `read`, `write`, `full`; -1 for anything else (JS `indexOf`). */
    private static function mcpLevel(mixed $level): int
    {
        $index = array_search($level, self::MCP_LEVELS, true);

        return $index === false ? -1 : $index;
    }

    /**
     * D242: a secret comes with its token and starts with the token's prefix.
     *
     * @return list<string>
     */
    public static function mcpResponseProblems(mixed $answer): array
    {
        $secret = Json::at($answer, 'secret');
        $prefix = Json::at(Json::at($answer, 'token'), 'prefix');
        if (! is_string($secret) || ! is_string($prefix)) {
            return [];
        }

        return str_starts_with($secret, $prefix) ? [] : ["mcpResponse secret does not start with its token's prefix (D242)"];
    }

    /**
     * D112: secret inputs are no `dependsOn` source; `current_password` and the two-factor
     * inputs send their autocomplete tokens.
     *
     * @return list<string>
     */
    public static function secretInputProblems(mixed $form): array
    {
        $fields = Json::get($form, 'fields');
        if (! Json::isObject($form) || ! Json::isList($fields)) {
            return [];
        }
        $secret = [...self::passwordFieldNames($fields), ...self::oneTimeFieldNames($form)];
        foreach ($fields as $field) {
            $name = Json::at($field, 'name');
            if (is_string($name) && (Json::at($field, 'masked') === true || Json::at($field, 'sensitive') === true)) {
                $secret[] = $name;
            }
        }
        $problems = [];
        $twoFactor = ['code' => 'one-time-code', 'recovery_code' => 'off'];
        foreach ($fields as $field) {
            $name = Json::at($field, 'name');
            foreach (Json::list(Json::at($field, 'dependsOn')) as $source) {
                if (in_array($source, $secret, true)) {
                    $problems[] = 'field '.Json::text($name).' dependsOn '.Json::text($source).': a password, one-time, masked or sensitive field is never a dependsOn source (D74, D112)';
                }
            }
            if ($name === 'current_password' && Json::at($field, 'type') === 'text' && Json::at($field, 'inputType') === 'password' && Json::at($field, 'autocomplete') !== 'current-password') {
                $problems[] = 'input current_password sends autocomplete current-password (D51, D112)';
            }
            if (Json::at($form, 'preset') === 'auth.twofactor' && is_string($name) && isset($twoFactor[$name]) && Json::at($field, 'autocomplete') !== $twoFactor[$name]) {
                $problems[] = "auth.twofactor input {$name} sends autocomplete {$twoFactor[$name]} (D76, D112)";
            }
        }

        return $problems;
    }

    /**
     * D73: `fillFrom` and `parent` belong only to the `create` / `edit` refs of an
     * `async_select` entry of a form's `fields`.
     *
     * @return list<string>
     */
    public static function childRefPlacementProblems(mixed $value, string $path, bool $allowed, bool $inFields): array
    {
        if (Json::isList($value)) {
            $problems = [];
            foreach ($value as $i => $item) {
                if (! ($inFields && Json::at($item, 'type') === 'async_select')) {
                    array_push($problems, ...self::childRefPlacementProblems($item, "{$path}[{$i}]", false, false));

                    continue;
                }
                foreach (Json::members($item) as $key => $child) {
                    $key = (string) $key;
                    array_push($problems, ...self::childRefPlacementProblems($child, "{$path}[{$i}].{$key}", $key === 'create' || $key === 'edit', false));
                }
            }

            return $problems;
        }
        if (! Json::isObject($value)) {
            return [];
        }
        $problems = [];
        if (! $allowed && is_string(Json::at($value, 'form')) && (Json::has($value, 'fillFrom') || Json::has($value, 'parent'))) {
            $problems[] = "{$path}: fillFrom and parent are only for create / edit refs of an async_select field (D73)";
        }
        foreach (Json::members($value) as $key => $child) {
            $key = (string) $key;
            if (! in_array($key, self::FREE_FORM, true)) {
                array_push($problems, ...self::childRefPlacementProblems($child, "{$path}.{$key}", false, $key === 'fields'));
            }
        }

        return $problems;
    }

    /**
     * D95: `keyless: true` belongs only to the `modal` ref of a `scope: "global"` command.
     *
     * @return list<string>
     */
    public static function keylessPlacementProblems(mixed $value, string $path, bool $allowed): array
    {
        if (Json::isList($value)) {
            $problems = [];
            foreach ($value as $i => $item) {
                array_push($problems, ...self::keylessPlacementProblems($item, "{$path}[{$i}]", false));
            }

            return $problems;
        }
        if (! Json::isObject($value)) {
            return [];
        }
        $problems = [];
        if (is_string(Json::at($value, 'form')) && Json::at($value, 'keyless') === true && ! $allowed) {
            $problems[] = "{$path}: keyless is only for the modal ref of a global command (D95)";
        }
        $globalModal = Json::at($value, 'scope') === 'global' && Json::at($value, 'kind') === 'modal';
        foreach (Json::members($value) as $key => $child) {
            $key = (string) $key;
            if (! in_array($key, self::FREE_FORM, true)) {
                array_push($problems, ...self::keylessPlacementProblems($child, "{$path}.{$key}", $globalModal && $key === 'modal'));
            }
        }

        return $problems;
    }

    /**
     * D29, D51, D112: every shown field of a preset form has a label, its own or a dictionary
     * row's (`auth.field.<name>` of the shared dictionaries or of the page's `xk.i18n`).
     *
     * @param  list<string>  $sharedLabels
     * @return list<string>
     */
    public static function presetLabelProblems(mixed $form, mixed $i18n, array $sharedLabels): array
    {
        $preset = Json::at($form, 'preset');
        if (! is_string($preset) || ! Json::isList(Json::get($form, 'fields'))) {
            return [];
        }
        $problems = [];
        foreach (Json::list(Json::at($form, 'fields')) as $field) {
            $name = Json::at($field, 'name');
            if (! is_string($name) || Json::at($field, 'visible') === false) {
                continue;
            }
            $text = Json::at($field, 'type') === 'text';
            $inputType = Json::at($field, 'inputType');
            if ($text && $inputType === 'hidden') {
                continue;
            }
            $label = Json::at($field, 'label');
            if (is_string($label) && self::esTrim($label) !== '') {
                continue;
            }
            if ($text && $inputType === 'password' && (Json::at($field, 'autocomplete') === 'new-password' || $name === 'current_password')) {
                continue;
            }
            $key = "auth.field.{$name}";
            $own = Json::at($i18n, $key);
            if (in_array($key, $sharedLabels, true) || (is_string($own) && self::esTrim($own) !== '')) {
                continue;
            }
            $problems[] = "{$preset} field {$name} has no label and no dictionary row labels it (D29, D51, D112)";
        }

        return $problems;
    }

    // ---- two-factor, charts, chrome --------------------------------------------------------

    /**
     * D76: a two-factor setup answer is consistent and recovery codes are strong and unique.
     *
     * @return list<string>
     */
    public static function twoFactorResponseProblems(mixed $answer): array
    {
        $problems = [];
        $setup = Json::at($answer, 'setup');
        $secret = Json::at($setup, 'secret');
        if (is_string($secret) && ! in_array(strlen($secret) % 8, [0, 2, 4, 5, 7], true)) {
            $problems[] = 'setup.secret has '.strlen($secret).' characters, not a whole unpadded base32 key (D76)';
        }
        $uri = Json::at($setup, 'otpauthUri');
        if (is_string($uri)) {
            $allowed = ['secret' => null, 'issuer' => null, 'algorithm' => '/^(SHA1|SHA256|SHA512)$/D', 'digits' => '/^(6|8)$/D', 'period' => '/^30$/D'];
            $question = strpos($uri, '?');
            $query = $question === false ? $uri : substr($uri, $question + 1);
            $seen = [];
            foreach (explode('&', $query) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $equals = strpos($pair, '=');
                $name = self::decodeUriComponent($equals === false ? $pair : substr($pair, 0, $equals));
                $value = self::decodeUriComponent($equals === false ? '' : substr($pair, $equals + 1));
                if ($name === null || $value === null) {
                    $problems[] = 'otpauthUri parameter '.Json::show($pair).' is not valid percent-encoding (D76)';

                    continue;
                }
                $name = mb_strtolower($name, 'UTF-8');
                if (! array_key_exists($name, $allowed)) {
                    $problems[] = "otpauthUri parameter {$name} is not allowed (D76)";

                    continue;
                }
                if (array_key_exists($name, $seen)) {
                    $problems[] = "otpauthUri repeats the parameter {$name} (D76)";
                }
                $seen[$name] = $value;
                if ($allowed[$name] !== null && preg_match($allowed[$name], $value) !== 1) {
                    $problems[] = "otpauthUri {$name}={$value} is not allowed (D76)";
                }
            }
            if (($seen['secret'] ?? Json::MISSING) !== ($secret ?? Json::MISSING)) {
                $problems[] = 'otpauthUri secret differs from setup.secret (D76)';
            }
        }
        $codes = Json::get($answer, 'recoveryCodes');
        if (Json::isList($codes)) {
            $normalized = [];
            foreach ($codes as $code) {
                if (! is_string($code)) {
                    continue;
                }
                $bare = mb_strtolower((string) preg_replace('/[-'.self::ES_SPACE.']/u', '', $code), 'UTF-8');
                if (strlen(mb_convert_encoding($bare, 'UTF-16LE', 'UTF-8')) / 2 < 10) {
                    $problems[] = 'recovery code '.Json::show($code).' has fewer than 10 letters or digits (D76)';
                }
                if (preg_match('/[a-z]/', $bare) !== 1 || preg_match('/[0-9]/', $bare) !== 1 || preg_match('/^(.)\1*$/Du', $bare) === 1) {
                    $problems[] = 'recovery code '.Json::show($code).' needs letters and digits and is not one repeated character (D76)';
                }
                if (isset($normalized[$bare])) {
                    $problems[] = 'recovery code '.Json::show($code).' repeats another after normalization (D76)';
                }
                $normalized[$bare] = true;
            }
        }

        return $problems;
    }

    /**
     * D78, D228: chart data fits its kind (`$kind` MISSING checks only the kind-independent
     * rules). Figures compare exactly.
     *
     * @return list<string>
     */
    public static function chartProblems(string $where, mixed $data, mixed $kind, mixed $xType): array
    {
        if (! Json::isObject($data)) {
            return [];
        }
        $problems = [];
        $seriesList = Json::get($data, 'series');
        $series = Json::list($seriesList);
        $labels = Json::get($data, 'labels');
        $labels = Json::isList($labels) ? $labels : null;
        $keys = [];
        foreach ($series as $one) {
            $key = Json::get($one, 'key');
            $name = Json::text($key);
            if ($key !== Json::MISSING && isset($keys[Json::id($key)])) {
                $problems[] = "{$where}: series key {$name} is not unique (D78)";
            }
            $keys[Json::id($key)] = true;
            $values = Json::get($one, 'values');
            if (Json::isList($values) && Json::isList(Json::get($one, 'points'))) {
                $problems[] = "{$where}: series {$name} has both values and points (D78)";
            }
            if (Json::isList($values) && $values !== [] && $labels === null) {
                $problems[] = "{$where}: series {$name} has values but the chart has no labels (D78)";
            }
            if (Json::isList($values) && $labels !== null && count($values) !== count($labels)) {
                $problems[] = "{$where}: series {$name} has ".count($values).' values for '.count($labels).' labels (D78)';
            }
        }
        if ($labels !== null && count(array_unique(array_map(Json::id(...), $labels))) !== count($labels)) {
            $problems[] = "{$where}: labels are not unique (D78)";
        }
        if (Json::has($data, 'totals')) {
            array_push($problems, ...self::waterfallTotalProblems($where, $data, $labels, $series));
        }
        $gauge = Json::has($data, 'min') && Json::has($data, 'max') && Json::has($data, 'value');
        if ($gauge) {
            [$min, $max, $value] = [Json::at($data, 'min'), Json::at($data, 'max'), Json::at($data, 'value')];
            if (self::compareFigures($min, $max) >= 0) {
                $problems[] = "{$where}: min is not below max (D78)";
            } elseif (self::compareFigures($value, $min) < 0 || self::compareFigures($value, $max) > 0) {
                $problems[] = "{$where}: value is outside min and max (D78)";
            }
        }
        if ($kind === Json::MISSING) {
            return $problems;
        }
        if (Json::has($data, 'totals') && $kind !== 'waterfall') {
            $problems[] = "{$where}: totals are only on a waterfall chart (D228)";
        }
        $kindName = Json::text($kind);
        if ($kind === 'waterfall') {
            if ($gauge) {
                $problems[] = "{$where}: a waterfall chart has no value, min or max (D228)";
            }
            if (! Json::isList($seriesList)) {
                $problems[] = "{$where}: a waterfall chart needs series (D228)";
            }
            if (count($series) > 1) {
                $problems[] = "{$where}: a waterfall chart has at most one series (D228)";
            }
            if ($labels !== null && count($labels) > 100) {
                $problems[] = "{$where}: a waterfall chart has at most 100 labels (D228)";
            }
            foreach ($series as $one) {
                $values = Json::get($one, 'values');
                if (! Json::isList($values) || in_array(null, $values, true)) {
                    $problems[] = "{$where}: series ".Json::text(Json::get($one, 'key')).' of a waterfall chart needs values without gaps (D228)';
                }
            }

            return $problems;
        }
        if ($kind === 'gauge') {
            if (! $gauge) {
                $problems[] = "{$where}: a gauge needs value, min and max (D78)";
            }

            return $problems;
        }
        if (! Json::isList($seriesList)) {
            $problems[] = "{$where}: a {$kindName} chart needs series (D78)";
        }
        if ($kind === 'scatter') {
            if ($labels !== null) {
                $problems[] = "{$where}: a scatter chart has no labels (D78)";
            }
            foreach ($series as $one) {
                if (! Json::isList(Json::get($one, 'points'))) {
                    $problems[] = "{$where}: series ".Json::text(Json::get($one, 'key')).' of a scatter chart needs points (D78)';
                }
            }

            return $problems;
        }
        foreach ($series as $one) {
            if (! Json::isList(Json::get($one, 'values'))) {
                $problems[] = "{$where}: series ".Json::text(Json::get($one, 'key'))." of a {$kindName} chart needs values (D78)";
            }
        }
        if ($kind === 'radar' && $labels !== null && $series !== [] && count($labels) < 3) {
            $problems[] = "{$where}: a radar chart needs at least 3 labels (D78)";
        }
        if (in_array($kind, self::PART_CHARTS, true)) {
            if (count($series) > 1) {
                $problems[] = "{$where}: a {$kindName} chart has at most one series (D78)";
            }
            if ($labels !== null && count($labels) > 50) {
                $problems[] = "{$where}: a {$kindName} chart has at most 50 labels (D78)";
            }
            foreach ($series as $one) {
                foreach (Json::list(Json::at($one, 'values')) as $value) {
                    if ($value !== null && str_starts_with(Json::text($value), '-')) {
                        $problems[] = "{$where}: {$kindName} values must not be negative (D78)";
                    }
                }
            }
        }
        if (in_array($kind, self::CATEGORY_CHARTS, true) && $labels !== null && ($xType === 'date' || $xType === 'datetime')) {
            $previous = null;
            $ascending = true;
            foreach ($labels as $label) {
                if (! is_string($label) || ! self::calendarLabel($label, $xType)) {
                    $problems[] = "{$where}: label ".Json::show($label)." is not a {$xType} (D78)";
                } elseif ($previous !== null && strcmp($label, $previous) <= 0) {
                    $ascending = false;
                }
                $previous = is_string($label) ? $label : $previous;
            }
            if (! $ascending) {
                $problems[] = "{$where}: {$xType} labels are not strictly ascending (D78)";
            }
        }

        return $problems;
    }

    /**
     * @param  list<mixed>|null  $labels
     * @param  list<mixed>  $series
     * @return list<string>
     */
    private static function waterfallTotalProblems(string $where, mixed $data, ?array $labels, array $series): array
    {
        $totals = Json::list(Json::at($data, 'totals'));
        $count = $labels === null ? 0 : count($labels);
        foreach ($totals as $at => $index) {
            if (! Json::isInteger($index) || $index < 0 || $index >= $count || ($at > 0 && $index <= $totals[$at - 1])) {
                return ["{$where}: totals are ascending unique indexes of labels (D228)"];
            }
        }
        $values = Json::get($series[0] ?? null, 'values');
        if (! Json::isList($values)) {
            return [];
        }
        $problems = [];
        $sum = BigDecimal::zero();
        foreach ($values as $index => $value) {
            if ($value === null) {
                return $problems;
            }
            $one = self::figure($value);
            if ($one === null) {
                return $problems;
            }
            if (in_array($index, array_map(static fn (int|float $total): int => (int) $total, $totals), true)) {
                if (! $sum->isEqualTo($one)) {
                    $problems[] = "{$where}: the total at ".Json::show($labels[$index] ?? null).' is not the sum of the changes before it (D228)';
                }

                continue;
            }
            $sum = $sum->plus($one);
        }

        return $problems;
    }

    /**
     * D108: `yMin` below `yMax`; a zero-based axis takes only a positive `yMax`.
     *
     * @return list<string>
     */
    public static function chartAxisProblems(string $where, mixed $chart): array
    {
        $problems = [];
        if (Json::has($chart, 'yMin') && Json::has($chart, 'yMax') && self::compareFigures(Json::at($chart, 'yMin'), Json::at($chart, 'yMax')) >= 0) {
            $problems[] = "{$where}: yMin is not below yMax (D108)";
        }
        if (Json::at($chart, 'yScale') === 'zero' && Json::has($chart, 'yMax') && self::compareFigures(Json::at($chart, 'yMax'), 0) <= 0) {
            $problems[] = "{$where}: yMax with yScale zero is not above zero (D108)";
        }

        return $problems;
    }

    /**
     * D79: module ids unique in a palette answer, result ids unique within each module.
     *
     * @return list<string>
     */
    public static function paletteProblems(mixed $value): array
    {
        $problems = self::duplicates(Json::at($value, 'modules'), 'id', 'palette: module id %s is not unique', true);
        foreach (Json::list(Json::at($value, 'modules')) as $module) {
            foreach (self::duplicates(Json::at($module, 'items'), 'id', 'result id %s is not unique', true) as $problem) {
                $problems[] = 'palette module '.Json::text(Json::get($module, 'id')).": {$problem}";
            }
        }

        return $problems;
    }

    /**
     * D85, D86, D125: tab ids unique, at most one active tab, user menu ids unique, robots
     * index only on guest pages.
     *
     * @return list<string>
     */
    public static function chromeProblems(mixed $xk): array
    {
        $tabs = Json::list(Json::at(Json::at($xk, 'page'), 'tabs'));
        $problems = self::duplicates($tabs, 'id', 'page tabs: id %s is not unique', true);
        if (count(array_filter($tabs, static fn (mixed $tab): bool => Json::at($tab, 'active') === true)) > 1) {
            $problems[] = 'page tabs: more than one tab is active';
        }
        $kind = Json::at(Json::at($xk, 'layout'), 'kind');
        if (Json::at(Json::at($xk, 'head'), 'robots') === 'index' && $kind !== 'guest') {
            $problems[] = 'head: robots index on a '.($kind === null ? 'layout-less' : Json::text($kind)).' page; only guest pages are indexed (D125)';
        }

        return [...$problems, ...self::duplicates(Json::at($xk, 'userMenu'), 'id', 'user menu: id %s is not unique', true)];
    }

    // ---- helpers ---------------------------------------------------------------------------

    /**
     * One problem per repeated `$key` value among the objects of `$items`. Items without the
     * key are skipped unless `$counting` (the checker adds `undefined` to its set then).
     *
     * @return list<string>
     */
    private static function duplicates(mixed $items, string $key, string $message, bool $counting = false): array
    {
        $seen = [];
        $problems = [];
        foreach (Json::list($items) as $item) {
            $value = Json::get($item, $key);
            if ($value === Json::MISSING && ! $counting) {
                continue;
            }
            $id = Json::id($value);
            if (isset($seen[$id])) {
                $problems[] = sprintf($message, Json::text($value));
            }
            $seen[$id] = true;
        }

        return $problems;
    }

    /** @param list<mixed> $items */
    private static function every(array $items, callable $test): bool
    {
        foreach ($items as $item) {
            if (! $test($item)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<mixed> $items */
    private static function some(array $items, callable $test): bool
    {
        foreach ($items as $item) {
            if ($test($item)) {
                return true;
            }
        }

        return false;
    }

    /** ECMAScript `trim()`: also U+FEFF, not U+0085. */
    private static function esTrim(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        return (string) preg_replace('/^['.self::ES_SPACE.']+|['.self::ES_SPACE.']+$/u', '', $text);
    }

    /** ECMAScript `decodeURIComponent`, or null where it throws. */
    private static function decodeUriComponent(string $text): ?string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $text) === 1) {
            return null;
        }
        $decoded = rawurldecode($text);

        return mb_check_encoding($decoded, 'UTF-8') ? $decoded : null;
    }

    private static function figure(mixed $value): ?BigDecimal
    {
        if (! is_int($value) && ! is_string($value) && ! is_float($value)) {
            return null;
        }
        try {
            return BigDecimal::of(is_float($value) ? CanonicalJson::number($value) : $value);
        } catch (MathException) {
            return null;
        }
    }

    /** Exact comparison of two figures, like `a - b`; unreadable figures compare equal. */
    private static function compareFigures(mixed $a, mixed $b): int
    {
        $x = self::figure($a);
        $y = self::figure($b);

        return $x === null || $y === null ? 0 : $x->compareTo($y);
    }

    private static function calendarLabel(string $label, string $xType): bool
    {
        $pattern = $xType === 'date'
            ? '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D'
            : '/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})Z$/D';
        if (preg_match($pattern, $label, $m) !== 1 || (int) $m[1] < 100 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }

        return $xType === 'date' || ((int) ($m[4] ?? 0) < 24 && (int) ($m[5] ?? 0) < 60 && (int) ($m[6] ?? 0) < 60);
    }
}
