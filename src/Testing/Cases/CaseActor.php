<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/** One actor of `actor.json`, under its name in the case (`member`). */
final readonly class CaseActor
{
    /**
     * @param  list<string>  $roles
     * @param  list<string>  $abilities
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public string $nameInCase,
        public int|string $id,
        public string $email,
        public string $name,
        public ?string $password,
        public array $roles,
        public array $abilities,
        public array $attributes,
        public stdClass $raw,
    ) {}

    public static function of(string $nameInCase, stdClass $actor): self
    {
        $id = $actor->id ?? null;
        if (! is_int($id) && ! is_string($id)) {
            throw new MalformedCase("actor {$nameInCase}: `id` is not an integer or a string");
        }
        $strings = static fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, is_string(...))) : [];

        return new self(
            $nameInCase,
            $id,
            is_string($actor->email ?? null) ? $actor->email : '',
            is_string($actor->name ?? null) ? $actor->name : '',
            is_string($actor->password ?? null) ? $actor->password : null,
            $strings($actor->roles ?? null),
            $strings($actor->abilities ?? null),
            self::attributes($actor->attributes ?? null),
            $actor,
        );
    }

    /** @return array<string, mixed> */
    private static function attributes(mixed $attributes): array
    {
        $out = [];
        foreach ($attributes instanceof stdClass ? get_object_vars($attributes) : [] as $name => $value) {
            $out[(string) $name] = $value;
        }

        return $out;
    }

    /** The value a scope condition names (`where[].actor`): `id`, or a key of `attributes`. */
    public function attribute(string $name): mixed
    {
        return $name === 'id' ? $this->id : ($this->attributes[$name] ?? null);
    }

    /**
     * Every secret value of the actor, never in an answer: its password, reset token, second
     * factor secret and recovery codes.
     *
     * @return list<string>
     */
    public function secrets(): array
    {
        $secrets = [];
        foreach ([$this->password, $this->raw->resetToken ?? null] as $value) {
            if (is_string($value)) {
                $secrets[] = $value;
            }
        }
        $twoFactor = $this->raw->twoFactor ?? null;
        if ($twoFactor instanceof stdClass) {
            if (is_string($twoFactor->secret ?? null)) {
                $secrets[] = $twoFactor->secret;
            }
            foreach (is_array($twoFactor->recoveryCodes ?? null) ? $twoFactor->recoveryCodes : [] as $code) {
                if (is_string($code)) {
                    $secrets[] = $code;
                }
            }
        }

        return $secrets;
    }
}
