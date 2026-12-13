<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Dashboard;

use JsonSerializable;
use Xite\Xitekit\Core\Access\UnresolvedPermission;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;

/**
 * The answer of a lazy table widget's URL (`$defs/tableWidgetResponse`): the table and its
 * page, with the data narrowed to what the table sends this actor. Call `Table::authorize()`
 * first when the table has `can()` gates.
 */
final readonly class TableWidgetResponse implements JsonSerializable
{
    private function __construct(public Table $table, public TableData $data) {}

    public static function of(Table $table, TableData $data): self
    {
        return new self($table, $data);
    }

    /**
     * @return array{table: array<string, mixed>, data: array<string, mixed>}
     *
     * @throws InvalidPayload
     * @throws UnresolvedPermission
     */
    public function toArray(): array
    {
        $payload = ['table' => $this->table->toArray(), 'data' => $this->table->visibleData($this->data)->toArray()];
        $problems = Lint::problems('dashboard#/$defs/tableWidgetResponse', CanonicalJson::decode(CanonicalJson::encode($payload)));
        if ($problems !== []) {
            throw new InvalidPayload("table widget `{$this->table->id}`: {$problems[0]}");
        }

        return $payload;
    }

    /** @return array{table: array<string, mixed>, data: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
