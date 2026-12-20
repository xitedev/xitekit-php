<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\DevMcp;

use stdClass;

/**
 * The payload the development MCP server answers with `page-schema` (D248 item 5), without what
 * records, users and sessions put in it: the spec's `devSchema` over its allowlist table
 * (`dev-mcp.schema.json#/$defs/redaction`, vectors `fixtures/dev-schema/redact`). Works on
 * decoded JSON with objects as `stdClass`.
 */
final class DevSchema
{
    /** @var array{keep: array<string, true>, data: array<string, true>, hrefs: array<string, true>, flags: array<string, true>, recordRoot: list<string>} */
    private readonly array $table;

    /** @param  stdClass  $table  the decoded redaction table */
    public function __construct(stdClass $table)
    {
        $set = static function (mixed $names): array {
            $out = [];
            foreach (is_array($names) ? $names : [] as $name) {
                if (is_string($name)) {
                    $out[$name] = true;
                }
            }

            return $out;
        };
        $this->table = [
            'keep' => $set($table->keep ?? null),
            'data' => $set($table->data ?? null),
            'hrefs' => $set($table->hrefs ?? null),
            'flags' => $set($table->flags ?? null),
            'recordRoot' => array_keys($set($table->recordRoot ?? null)),
        ];
    }

    public function redact(mixed $value): mixed
    {
        $out = $this->walk($value, null);
        if ($value instanceof stdClass && $out instanceof stdClass) {
            $kind = $value->kind ?? null;
            if ($kind === 'form' || $kind === 'detail') {
                // A detail page and a form that edits a record take their title from the record;
                // any form's subtitle and description may come from the user or the record.
                $isRecordPage = $kind === 'detail' || (property_exists($value, 'model') && $value->model !== null);
                foreach ($this->table['recordRoot'] as $name) {
                    if (property_exists($value, $name) && ($name !== 'title' || $isRecordPage)) {
                        $out->{$name} = self::redacted($value->{$name});
                    }
                }
            }
        }

        return $out;
    }

    /** What stands in for a removed value: its JSON type, `null` kept. */
    public static function redacted(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_array($value) => '[redacted:array]',
            $value instanceof stdClass || is_object($value) => '[redacted:object]',
            is_string($value) => '[redacted:string]',
            is_bool($value) => '[redacted:boolean]',
            default => '[redacted:number]',
        };
    }

    /**
     * The path of a local href stays; its query and fragment carry values. Anything that is not
     * a local path is replaced whole.
     */
    public static function href(string $text): string
    {
        if (! str_starts_with($text, '/') || str_starts_with($text, '//')) {
            return (string) self::redacted($text);
        }
        $cut = strcspn($text, '?#');
        if ($cut === strlen($text)) {
            return $text;
        }

        return substr($text, 0, $cut).($text[$cut] === '?' ? '?[redacted]' : '#[redacted]');
    }

    private function walk(mixed $node, ?string $key): mixed
    {
        if (is_array($node)) {
            return array_map(fn (mixed $item): mixed => $this->walk($item, $key), array_values($node));
        }
        if ($node instanceof stdClass) {
            $out = [];
            foreach (get_object_vars($node) as $name => $child) {
                $name = (string) $name;
                $out[$name] = match (true) {
                    isset($this->table['data'][$name]), ! isset($this->table['keep'][$name]) => self::redacted($child),
                    isset($this->table['flags'][$name]) && ! is_bool($child) => self::redacted($child),
                    default => $this->walk($child, $name),
                };
            }

            // A cast keeps member names an assignment cannot (the empty name).
            return (object) $out;
        }
        if (is_string($node) && $key !== null && isset($this->table['hrefs'][$key])) {
            return self::href($node);
        }

        return $node;
    }
}
