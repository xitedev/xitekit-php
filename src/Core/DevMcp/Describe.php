<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\DevMcp;

use Xite\Xitekit\Core\Access\Gate;
use Xite\Xitekit\Core\Dashboard\Dashboard;
use Xite\Xitekit\Core\Dashboard\TableWidget;
use Xite\Xitekit\Core\Dashboard\Widget;
use Xite\Xitekit\Core\Detail\Detail;
use Xite\Xitekit\Core\Detail\DetailItem;
use Xite\Xitekit\Core\Detail\FieldsBlock;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\Table;

/**
 * The declared elements of a page for `describe-page` (D248 item 4): every column, field,
 * filter, command, widget, section, block, export and views store its builders declare, the
 * first ability the declaration checks and whether this actor receives it. An element the
 * actor does not receive carries no flags; no element carries a label, option or value.
 *
 * Walk a builder after it was authorized for the actor ({@see self::of()}), or, for a JSON
 * payload whose builder is not at hand, the elements the payload holds ({@see self::payload()}).
 *
 * @phpstan-type Element array{kind: string, path: string, name: string, ability: string|null, seen: bool, flags?: list<string>}
 */
final class Describe
{
    /** The most elements one page lists. */
    public const int MAX_ELEMENTS = 5000;

    /** @var list<Element> */
    private array $list = [];

    /** Set while walking the contents of an element the actor does not receive. */
    private bool $underUnseen = false;

    private function __construct() {}

    /** @return list<Element> */
    public static function of(Form|Table|Dashboard|Detail $page): array
    {
        $out = new self;
        match (true) {
            $page instanceof Table => $out->table('', $page),
            $page instanceof Form => $out->fields('fields', $page->fields(), true),
            $page instanceof Dashboard => $out->dashboard($page),
            $page instanceof Detail => $out->detail($page),
        };

        return array_slice($out->list, 0, self::MAX_ELEMENTS);
    }

    /**
     * The elements a payload of kind `table`, `form`, `dashboard` or `detail` holds, all
     * received, with the abilities unknown.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<Element>
     */
    public static function payload(array $payload): array
    {
        $out = new self;
        match ($payload['kind'] ?? null) {
            'table' => $out->sentTable('', $payload),
            'form' => $out->sentFields('fields', $payload['fields'] ?? null),
            'dashboard' => $out->sentDashboard($payload),
            'detail' => $out->sentDetail($payload),
            default => null,
        };

        return array_slice($out->list, 0, self::MAX_ELEMENTS);
    }

    /** @param  list<string>  $flags */
    private function push(string $kind, string $path, string $name, ?string $ability, bool $seen, array $flags = []): void
    {
        $seen = $seen && ! $this->underUnseen;
        $element = [
            'kind' => $kind,
            'path' => mb_substr($path, 0, 500, 'UTF-8'),
            'name' => mb_substr($name, 0, 200, 'UTF-8'),
            'ability' => $ability === null ? null : mb_substr($ability, 0, 200, 'UTF-8'),
            'seen' => $seen,
        ];
        if ($seen) {
            $element['flags'] = $flags;
        }
        $this->list[] = $element;
    }

    /** @param  list<string>  $flags */
    private function gated(string $kind, string $path, string $name, Gate $gate, array $flags = [], bool $parentSeen = true): bool
    {
        $seen = $parentSeen && $gate->isVisible();
        $this->push($kind, $path, $name, $gate->ability(), $seen, $flags);

        return $seen && ! $this->underUnseen;
    }

    private function table(string $prefix, Table $table): void
    {
        $this->columns($prefix.'columns', $table->columns(), true);
        foreach ($table->filters() as $filter) {
            $this->gated('filter', $prefix.'filters.'.$filter->name, $filter->name, $filter->gate());
        }
        $commands = $table->declaredCommands();
        $this->commands($prefix.'buttons.global', $commands['global']);
        $this->commands($prefix.'buttons.row', $commands['row']);
        $this->commands($prefix.'actions', $commands['actions']);
        $export = $table->exportSpec();
        if ($export !== null) {
            $this->gated('export', $prefix.'export', 'export', $export->gate());
        }
        if ($table->viewsSpec() !== null) {
            $this->push('views', $prefix.'views', 'views', null, true);
        }
    }

    /** @param  list<Column>  $columns */
    private function columns(string $prefix, array $columns, bool $parentSeen): void
    {
        foreach ($columns as $column) {
            $path = $prefix.'.'.$column->name;
            $flags = [];
            if ($column->isSecretName()) {
                $flags[] = 'secret';
            }
            if ($column->isMasked()) {
                $flags[] = 'masked';
            }
            if ($column->isSensitive()) {
                $flags[] = 'sensitive';
            }
            if ($column->isRevealable()) {
                $flags[] = 'revealable';
            }
            $seen = $this->gated('column', $path, $column->name, $column->gate(), $flags, $parentSeen);
            $this->columns($path.'.columns', $column->declaredColumns(), $seen);
        }
    }

    /** @param  list<Field>  $fields */
    private function fields(string $prefix, array $fields, bool $parentSeen): void
    {
        foreach ($fields as $field) {
            $path = $prefix.'.'.$field->name;
            $flags = [];
            if ($field->isPassword() || $field->isSecretName()) {
                $flags[] = 'secret';
            }
            foreach (['masked', 'sensitive', 'revealable', 'readonly'] as $flag) {
                if ($field->declared($flag) === true) {
                    $flags[] = $flag;
                }
            }
            if ($field->declared('visible') === false) {
                $flags[] = 'hidden';
            }
            if ($field->declared('required') === true) {
                $flags[] = 'required';
            }
            $seen = $this->gated('field', $path, $field->name, $field->gate(), $flags, $parentSeen);
            $this->fields($path.'.fields', $field->children(), $seen);
        }
    }

    /** @param  list<Command>  $commands */
    private function commands(string $prefix, array $commands): void
    {
        foreach ($commands as $command) {
            $this->gated('command', $prefix.'.'.$command->key, $command->key, $command->gate());
        }
    }

    private function dashboard(Dashboard $dashboard): void
    {
        foreach ($dashboard->widgets() as $widget) {
            $this->widget('widgets', $widget);
        }
        $this->commands('buttons', $dashboard->declaredButtons());
    }

    private function widget(string $prefix, Widget $widget): void
    {
        $path = $prefix.'.'.$widget->id;
        $seen = $this->gated('widget', $path, $widget->id, $widget->gate());
        $table = $widget instanceof TableWidget ? $widget->embeddedTable() : null;
        if ($table !== null) {
            $outer = $this->underUnseen;
            $this->underUnseen = ! $seen;
            $this->table($path.'.', $table);
            $this->underUnseen = $outer;
        }
    }

    private function detail(Detail $detail): void
    {
        $this->items('meta', $detail->declaredMeta(), true);
        foreach ($detail->declaredSections() as $section) {
            $path = 'sections.'.$section->id;
            $this->push('section', $path, $section->id, null, true);
            $this->items($path.'.items', $section->items(), true);
        }
        foreach ($detail->declaredBlocks() as $block) {
            if ($block instanceof Widget) {
                $this->widget('blocks', $block);

                continue;
            }
            $path = 'blocks.'.$block->id;
            $seen = $this->gated('block', $path, $block->id, $block->gate());
            if ($block instanceof FieldsBlock) {
                $this->items($path.'.items', $block->items(), $seen);
            }
        }
        $this->commands('buttons', $detail->declaredButtons());
        foreach ($detail->declaredWidgets() as $widget) {
            $this->widget('widgets', $widget);
        }
    }

    /** @param  list<DetailItem>  $items */
    private function items(string $prefix, array $items, bool $parentSeen): void
    {
        foreach ($items as $item) {
            $this->gated('section', $prefix.'.'.$item->name, $item->name, $item->gate(), $item->value->isMasked() ? ['masked'] : [], $parentSeen);
        }
    }

    // The elements a payload holds.

    /** @param  array<array-key, mixed>  $table */
    private function sentTable(string $prefix, array $table): void
    {
        $this->sentColumns($prefix.'columns', $table['columns'] ?? null);
        foreach (self::listOf($table['filters'] ?? null) as $filter) {
            $name = self::name($filter, 'name');
            if ($name !== null) {
                $this->push('filter', $prefix.'filters.'.$name, $name, null, true);
            }
        }
        $buttons = is_array($table['buttons'] ?? null) ? $table['buttons'] : [];
        $this->sentCommands($prefix.'buttons.global', $buttons['global'] ?? null);
        $this->sentCommands($prefix.'buttons.row', $buttons['row'] ?? null);
        $this->sentCommands($prefix.'actions', $table['actions'] ?? null);
        if (is_array($table['export'] ?? null)) {
            $this->push('export', $prefix.'export', 'export', null, true);
        }
        if (is_array($table['views'] ?? null)) {
            $this->push('views', $prefix.'views', 'views', null, true);
        }
    }

    private function sentColumns(string $prefix, mixed $columns): void
    {
        foreach (self::listOf($columns) as $column) {
            $name = self::name($column, 'name');
            if ($name === null) {
                continue;
            }
            $flags = [];
            if (SecretName::looks($name) && ($column['notSecret'] ?? false) !== true) {
                $flags[] = 'secret';
            }
            foreach (['masked', 'sensitive', 'revealable'] as $flag) {
                if (($column[$flag] ?? null) === true) {
                    $flags[] = $flag;
                }
            }
            $this->push('column', $prefix.'.'.$name, $name, null, true, $flags);
            $this->sentColumns($prefix.'.'.$name.'.columns', $column['columns'] ?? null);
        }
    }

    private function sentFields(string $prefix, mixed $fields): void
    {
        foreach (self::listOf($fields) as $field) {
            $name = self::name($field, 'name');
            if ($name === null) {
                continue;
            }
            $flags = [];
            if (($field['type'] ?? null) === 'password' || (SecretName::looks($name) && ($field['notSecret'] ?? false) !== true)) {
                $flags[] = 'secret';
            }
            foreach (['masked', 'sensitive', 'revealable', 'readonly'] as $flag) {
                if (($field[$flag] ?? null) === true) {
                    $flags[] = $flag;
                }
            }
            if (($field['visible'] ?? null) === false) {
                $flags[] = 'hidden';
            }
            if (($field['required'] ?? null) === true) {
                $flags[] = 'required';
            }
            $this->push('field', $prefix.'.'.$name, $name, null, true, $flags);
            $this->sentFields($prefix.'.'.$name.'.fields', $field['fields'] ?? null);
        }
    }

    private function sentCommands(string $prefix, mixed $commands): void
    {
        foreach (self::listOf($commands) as $command) {
            $key = self::name($command, 'key');
            if ($key !== null) {
                $this->push('command', $prefix.'.'.$key, $key, null, true);
            }
        }
    }

    /** @param  array<array-key, mixed>  $dashboard */
    private function sentDashboard(array $dashboard): void
    {
        foreach (self::listOf($dashboard['widgets'] ?? null) as $widget) {
            $this->sentWidget('widgets', $widget);
        }
        $this->sentCommands('buttons', $dashboard['buttons'] ?? null);
    }

    /** @param  array<array-key, mixed>  $widget */
    private function sentWidget(string $prefix, array $widget): void
    {
        $id = self::name($widget, 'id');
        if ($id === null) {
            return;
        }
        $this->push('widget', $prefix.'.'.$id, $id, null, true);
        if (is_array($widget['table'] ?? null)) {
            $this->sentTable($prefix.'.'.$id.'.', $widget['table']);
        }
    }

    /** @param  array<array-key, mixed>  $detail */
    private function sentDetail(array $detail): void
    {
        $this->sentItems('meta', $detail['meta'] ?? null);
        foreach (self::listOf($detail['sections'] ?? null) as $section) {
            $id = self::name($section, 'id');
            if ($id !== null) {
                $this->push('section', 'sections.'.$id, $id, null, true);
                $this->sentItems('sections.'.$id.'.items', $section['items'] ?? null);
            }
        }
        foreach (self::listOf($detail['blocks'] ?? null) as $block) {
            if (in_array($block['type'] ?? null, ['stat', 'table', 'chart'], true)) {
                $this->sentWidget('blocks', $block);

                continue;
            }
            $id = self::name($block, 'id');
            if ($id !== null) {
                $this->push('block', 'blocks.'.$id, $id, null, true);
                $this->sentItems('blocks.'.$id.'.items', $block['items'] ?? null);
            }
        }
        $this->sentCommands('buttons', $detail['buttons'] ?? null);
        foreach (self::listOf($detail['widgets'] ?? null) as $widget) {
            $this->sentWidget('widgets', $widget);
        }
    }

    private function sentItems(string $prefix, mixed $items): void
    {
        foreach (self::listOf($items) as $item) {
            $name = self::name($item, 'name');
            if ($name !== null) {
                $value = $item['value'] ?? null;
                $masked = is_array($value) && ($value['masked'] ?? null) === true;
                $this->push('section', $prefix.'.'.$name, $name, null, true, $masked ? ['masked'] : []);
            }
        }
    }

    /** @return list<array<array-key, mixed>> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /** @param  array<array-key, mixed>  $entry */
    private static function name(array $entry, string $key): ?string
    {
        $name = $entry[$key] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}
