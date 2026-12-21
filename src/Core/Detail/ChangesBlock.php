<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\ChangeLog\ChangeLog;
use Xite\Xitekit\Core\Check;

/**
 * The fields one change-log entry changed, for the actor (`$defs/changesBlock`, D249): fields
 * the actor may not see are absent, masked ones carry no value. At most 200 items with unique
 * names, in the field declaration order; sent with no item too (a `created` or `deleted` entry
 * whose fields are all hidden). Send it only to renderers pinned on 1.9.0 or later.
 */
final class ChangesBlock extends DetailBlock
{
    /** @var list<ChangeItem> */
    private array $items = [];

    private function __construct(string $id, private readonly ChangeEvent $event)
    {
        parent::__construct($id);
    }

    /** @throws InvalidArgumentException */
    public static function make(string $id, ChangeEvent $event): self
    {
        return new self(Check::identifier($id, 'changes block id'), $event);
    }

    public function title(string $title): self
    {
        $this->setTitle($title);

        return $this;
    }

    /** @throws InvalidArgumentException */
    public function item(ChangeItem ...$items): self
    {
        $held = $this->items;
        foreach ($items as $item) {
            if (count($held) >= ChangeLog::MAX_ITEMS) {
                throw new InvalidArgumentException("changes block `{$this->id}` has at most ".ChangeLog::MAX_ITEMS.' items');
            }
            foreach ($held as $other) {
                if ($other->name === $item->name) {
                    throw new InvalidArgumentException("changes block `{$this->id}` lists `{$item->name}` twice");
                }
            }
            // A shown value of a secret name is a leak the reader should have masked.
            if (! $item->masked && ChangeLog::secret($item->name)) {
                throw new InvalidArgumentException("changes block `{$this->id}` shows the value of secret `{$item->name}`: mask it");
            }
            $held[] = $item;
        }
        $this->items = $held;

        return $this;
    }

    protected function type(): string
    {
        return 'changes';
    }

    /** @return array<string, mixed> */
    protected function body(): array
    {
        return [
            'event' => $this->event->value,
            'items' => array_map(fn (ChangeItem $item): array => $item->toWire($this->event), $this->items),
        ];
    }
}
