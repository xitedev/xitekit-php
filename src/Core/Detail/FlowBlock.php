<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Access\Permissions;
use Xite\Xitekit\Core\Chart\ChartHeight;
use Xite\Xitekit\Core\Check;

/**
 * A decision path or process as nodes and edges (`$defs/flowBlock`, D228), optionally in lanes.
 * Every edge names declared nodes and every node a declared lane (all of them, or none). Hidden
 * nodes are left out with their edges and with lanes nobody sits in; a block whose nodes are
 * all hidden is left out.
 */
final class FlowBlock extends DetailBlock
{
    public const int MAX_NODES = 200;

    public const int MAX_EDGES = 400;

    public const int MAX_LANES = 20;

    /** Most drawer rows over all nodes of a block. */
    public const int MAX_DRAWER_ROWS = 1000;

    public const int MAX_LABEL = 80;

    private ?FlowDirection $direction = null;

    private ?ChartHeight $height = null;

    /** @var array<string, string> lane id => title */
    private array $lanes = [];

    /** @var array<string, FlowNode> */
    private array $nodes = [];

    /** @var array<string, FlowEdge> "from\0to" => edge */
    private array $edges = [];

    /** @throws InvalidArgumentException */
    public static function make(string $id, string $title): self
    {
        $block = new self(Check::identifier($id, 'flow block id'));
        $block->setTitle($title);

        return $block;
    }

    public function direction(FlowDirection $direction): self
    {
        $this->direction = $direction;

        return $this;
    }

    public function height(ChartHeight $height): self
    {
        $this->height = $height;

        return $this;
    }

    public function lane(string $id, string $title): self
    {
        Check::identifier($id, "flow block `{$this->id}` lane id");
        if (isset($this->lanes[$id])) {
            throw new InvalidArgumentException("flow block `{$this->id}`: lane id `{$id}` is not unique");
        }
        if (count($this->lanes) >= self::MAX_LANES) {
            throw new InvalidArgumentException("flow block `{$this->id}` has at most ".self::MAX_LANES.' lanes');
        }
        $this->lanes[$id] = Check::text($title, self::MAX_LABEL, "flow block `{$this->id}` lane title");

        return $this;
    }

    public function node(FlowNode ...$nodes): self
    {
        foreach ($nodes as $node) {
            if (isset($this->nodes[$node->id])) {
                throw new InvalidArgumentException("flow block `{$this->id}`: node id `{$node->id}` is not unique");
            }
            if (count($this->nodes) >= self::MAX_NODES) {
                throw new InvalidArgumentException("flow block `{$this->id}` has at most ".self::MAX_NODES.' nodes');
            }
            $this->nodes[$node->id] = clone $node;
        }

        return $this;
    }

    public function edge(FlowEdge ...$edges): self
    {
        foreach ($edges as $edge) {
            $pair = "{$edge->from}\0{$edge->to}";
            if (isset($this->edges[$pair])) {
                throw new InvalidArgumentException("flow block `{$this->id}`: more than one edge from `{$edge->from}` to `{$edge->to}`");
            }
            $this->edges[$pair] = clone $edge;
        }

        return $this;
    }

    public function authorize(Permissions $permissions): void
    {
        parent::authorize($permissions);
        foreach ($this->nodes as $node) {
            $node->gate()->authorize($permissions);
        }
    }

    public function __clone()
    {
        parent::__clone();
        $this->nodes = array_map(static fn (FlowNode $node): FlowNode => clone $node, $this->nodes);
        $this->edges = array_map(static fn (FlowEdge $edge): FlowEdge => clone $edge, $this->edges);
    }

    protected function type(): string
    {
        return 'flow';
    }

    protected function body(): ?array
    {
        foreach ($this->nodes as $node) {
            $node->toWire();
            $lane = $node->laneId();
            if ($lane === null && $this->lanes !== []) {
                throw new InvalidArgumentException("flow block `{$this->id}` node `{$node->id}` has no lane while the block has lanes");
            }
            if ($lane !== null && ! isset($this->lanes[$lane])) {
                throw new InvalidArgumentException("flow block `{$this->id}` node `{$node->id}` names no lane `{$lane}`");
            }
        }
        foreach ($this->edges as $edge) {
            if (! isset($this->nodes[$edge->from], $this->nodes[$edge->to])) {
                throw new InvalidArgumentException("flow block `{$this->id}`: an edge from `{$edge->from}` to `{$edge->to}` names no node");
            }
        }
        $nodes = [];
        $rows = 0;
        foreach ($this->nodes as $id => $node) {
            if ($node->gate()->check()) {
                $nodes[$id] = $node;
                $rows += $node->drawerRows();
            }
        }
        if ($nodes === []) {
            return null;
        }
        if ($rows > self::MAX_DRAWER_ROWS) {
            throw new InvalidArgumentException("flow block `{$this->id}`: {$rows} drawer rows, at most ".self::MAX_DRAWER_ROWS);
        }
        $used = [];
        foreach ($nodes as $node) {
            $used[(string) $node->laneId()] = true;
        }
        $lanes = [];
        foreach ($this->lanes as $id => $title) {
            if (isset($used[$id])) {
                $lanes[] = ['id' => (string) $id, 'title' => $title];
            }
        }
        $edges = [];
        foreach ($this->edges as $edge) {
            if (isset($nodes[$edge->from], $nodes[$edge->to])) {
                $edges[] = $edge->toWire();
            }
        }
        if (count($edges) > self::MAX_EDGES) {
            throw new InvalidArgumentException("flow block `{$this->id}` sends ".count($edges).' edges, at most '.self::MAX_EDGES);
        }

        return [
            'direction' => $this->direction?->value,
            'height' => $this->height?->value,
            'lanes' => $lanes === [] ? null : $lanes,
            'nodes' => array_values(array_map(static fn (FlowNode $node): array => $node->toWire(), $nodes)),
            'edges' => $edges === [] ? null : $edges,
        ];
    }
}
