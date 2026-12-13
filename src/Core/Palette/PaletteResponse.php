<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Palette;

use InvalidArgumentException;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Lint\Lint;

/**
 * The answer of `GET /_xk/palette` (`paletteResponse`, D79), sent with `Cache-Control: no-store`.
 * At most 20 modules with unique ids; a module without results is left out. Every request the
 * server cannot use (short term, unknown module, unusable cursor) gets {@see self::empty()}.
 */
final class PaletteResponse
{
    public const int MAX_MODULES = 20;

    /** @var list<PaletteModule> */
    private array $modules = [];

    public static function empty(): self
    {
        return new self;
    }

    public function module(PaletteModule ...$modules): self
    {
        foreach ($modules as $module) {
            if (count($this->modules) >= self::MAX_MODULES) {
                throw new InvalidArgumentException('palette: more than '.self::MAX_MODULES.' modules');
            }
            foreach ($this->modules as $held) {
                if ($held->id === $module->id) {
                    throw new InvalidArgumentException("palette: duplicate module id `{$module->id}`");
                }
            }
            $this->modules[] = clone $module;
        }

        return $this;
    }

    /** @return array{modules: list<array<string, mixed>>} */
    public function toArray(): array
    {
        $sent = array_values(array_filter($this->modules, static fn (PaletteModule $module): bool => ! $module->isEmpty()));
        $wire = ['modules' => array_map(static fn (PaletteModule $module): array => $module->toArray(), $sent)];
        $problems = Lint::problems('shared-props#/$defs/paletteResponse', CanonicalJson::decode(CanonicalJson::encode($wire)));
        if ($problems !== []) {
            throw new InvalidPayload("palette: {$problems[0]}");
        }

        return $wire;
    }
}
