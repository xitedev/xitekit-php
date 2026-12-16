<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use stdClass;

/**
 * A loaded case: its files as decoded JSON (objects as `stdClass`) and its actors. Load it after
 * {@see CaseFiles::assertValid()}: a resource case (every subject but `auth`) with
 * {@see self::load()}, an `auth` case with {@see self::loadAuth()}.
 */
final readonly class ResourceCase
{
    /**
     * @param  list<stdClass>  $steps
     * @param  array<string, CaseActor>  $actors  every actor of `actor.json`, by name
     */
    private function __construct(
        public string $dir,
        public string $id,
        public stdClass $case,
        public stdClass $input,
        public array $steps,
        public stdClass $request,
        public array $actors,
    ) {}

    public static function load(string $dir): self
    {
        $case = self::read($dir);
        if ($case->isAuth()) {
            throw new MalformedCase("{$case->id}: an auth case is not a resource case");
        }

        return $case;
    }

    public static function loadAuth(string $dir): self
    {
        $case = self::read($dir);
        if (! $case->isAuth()) {
            throw new MalformedCase("{$case->id}: not an auth case");
        }

        return $case;
    }

    /**
     * Whether the backend runs the case without the D26 login, reset and sign-up submit limits:
     * an `auth` case with enumeration pairs (D106), so a throttled answer never stands in for a
     * refused one, or with recorded mail (D161 item 3).
     */
    public function liftsSubmitLimits(): bool
    {
        if (! $this->isAuth()) {
            return false;
        }
        if (array_any($this->steps, static fn (stdClass $step): bool => property_exists($step, 'sameAs'))) {
            return true;
        }
        foreach ($this->actors as $name => $actor) {
            if (is_file("{$this->dir}/expected.{$name}.protocol.json") && Pointer::get($this->effects($name), '/mail')[0]) {
                return true;
            }
        }

        return false;
    }

    /** Whether the case's subject is `auth`. */
    public function isAuth(): bool
    {
        return ($this->case->subject ?? null) === 'auth';
    }

    /** A phone case (D111): `auth.identifier` is `phone`. */
    public function isPhone(): bool
    {
        return $this->isAuth() && Pointer::get($this->input, '/auth/identifier')[1] === 'phone';
    }

    private static function read(string $dir): self
    {
        $dir = rtrim($dir, '/');
        $case = self::object($dir, 'case.json');
        $id = is_string($case->id ?? null) ? $case->id : basename($dir);
        $request = self::object($dir, 'request.json');
        $steps = is_array($request->steps ?? null) ? array_values(array_filter($request->steps, static fn (mixed $step): bool => $step instanceof stdClass)) : [];
        $actors = [];
        foreach (get_object_vars(self::object($dir, 'actor.json')) as $name => $actor) {
            if ($actor instanceof stdClass) {
                $actors[(string) $name] = CaseActor::of((string) $name, $actor);
            }
        }

        return new self($dir, $id, $case, self::object($dir, 'input.json'), $steps, $request, $actors);
    }

    /**
     * The actors the case runs, in `case.json` order.
     *
     * @return list<CaseActor>
     */
    public function running(): array
    {
        $running = [];
        foreach (is_array($this->case->actors ?? null) ? $this->case->actors : [] as $name) {
            if (! is_string($name) || ! isset($this->actors[$name])) {
                throw new MalformedCase("{$this->id}: case.json runs an actor actor.json does not have");
            }
            $running[] = $this->actors[$name];
        }

        return $running === [] ? throw new MalformedCase("{$this->id}: case.json names no actors") : $running;
    }

    public function actor(string $name): CaseActor
    {
        return $this->actors[$name] ?? throw new MalformedCase("{$this->id}: no actor `{$name}`");
    }

    /** `case.json` `clock`, the case time of the first step. */
    public function clock(): DateTimeImmutable
    {
        $clock = $this->case->clock ?? null;
        $time = is_string($clock) ? DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $clock, new DateTimeZone('UTC')) : false;

        return $time === false ? throw new MalformedCase("{$this->id}: `clock` is not a UTC time") : $time;
    }

    /** The case's `seed.sql`, or null when it has none. */
    public function seed(): ?string
    {
        $path = $this->dir.'/seed.sql';

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /**
     * The steps of `expected.<actor>.protocol.json`, aligned by `id` with `request.json`.
     *
     * @return list<stdClass>
     */
    public function expected(string $actor): array
    {
        $file = self::object($this->dir, "expected.{$actor}.protocol.json");
        $expected = is_array($file->steps ?? null) ? array_values(array_filter($file->steps, static fn (mixed $step): bool => $step instanceof stdClass)) : [];
        $ids = static fn (array $steps): array => array_map(static fn (mixed $step): mixed => $step instanceof stdClass ? ($step->id ?? null) : null, $steps);
        if ($ids($expected) !== $ids($this->steps)) {
            throw new MalformedCase("{$this->id}: the request and expected steps of {$actor} differ");
        }

        return $expected;
    }

    /** The `effects` of `expected.<actor>.protocol.json`, null when it has none. */
    public function effects(string $actor): mixed
    {
        $file = self::object($this->dir, "expected.{$actor}.protocol.json");

        return $file->effects ?? null;
    }

    /** A file of the case directory, decoded (objects as `stdClass`). */
    public function file(string $name): mixed
    {
        if (str_contains($name, '/') || str_contains($name, '\\') || str_starts_with($name, '.')) {
            throw new MalformedCase("{$this->id}: `{$name}` is not a file of the case directory");
        }

        return self::decode($this->dir, $name);
    }

    private static function object(string $dir, string $name): stdClass
    {
        $value = self::decode($dir, $name);

        return $value instanceof stdClass ? $value : throw new MalformedCase("{$dir}/{$name} is not a JSON object");
    }

    private static function decode(string $dir, string $name): mixed
    {
        $text = @file_get_contents($dir.'/'.$name);
        if ($text === false) {
            throw new MalformedCase("{$dir}/{$name} cannot be read");
        }
        try {
            return json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new MalformedCase("{$dir}/{$name} is not JSON: {$error->getMessage()}");
        }
    }
}
