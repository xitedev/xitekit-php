<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;

/**
 * An answer of an `auth` case as D106 pairs compare it: status, `Location`, the body (decoded,
 * else its text), the names of the cookies it sets (D174) and the account its step names (the
 * email of its submit, else of the last submit that named one).
 *
 * @internal
 */
final readonly class AuthAnswer
{
    /** @param list<string> $cookies */
    public function __construct(
        public int $status,
        public ?string $location,
        public mixed $body,
        public array $cookies,
        public ?string $identifier,
    ) {}

    /** @param list<string> $cookies */
    public static function of(Answer $answer, array $cookies, ?string $identifier): self
    {
        return new self($answer->status, $answer->header('Location')[0] ?? null, AuthPairs::decode($answer->body), $cookies, $identifier);
    }

    /** The answer with every string exactly `$from` replaced by `$to`. */
    public function renamed(string $from, string $to): self
    {
        $rename = static function (mixed $value) use (&$rename, $from, $to): mixed {
            if (is_string($value)) {
                return $value === $from ? $to : $value;
            }
            if (is_array($value)) {
                return array_map($rename, $value);
            }
            if ($value instanceof stdClass) {
                $copy = new stdClass;
                foreach (get_object_vars($value) as $key => $item) {
                    $copy->{$key} = $rename($item);
                }

                return $copy;
            }

            return $value;
        };

        return new self($this->status, $this->location === $from ? $to : $this->location, $rename($this->body), $this->cookies, $this->identifier);
    }

    /** What a twin visit compares (D106 item 3, D174). */
    public function visit(): stdClass
    {
        $get = fn (string $pointer): mixed => Pointer::get($this->body, $pointer)[1];
        $notify = $get('/props/xk/notify');
        if (is_array($notify)) {
            $notify = array_map(static function (mixed $toast): mixed {
                if ($toast instanceof stdClass) {
                    $toast = clone $toast;
                    unset($toast->id);
                }

                return $toast;
            }, $notify);
        }

        return (object) [
            'component' => $get('/component'),
            'url' => $get('/url'),
            'errors' => $get('/props/errors'),
            'schema' => $get('/props/schema'),
            'head' => $get('/props/xk/head'),
            'notify' => $notify,
        ];
    }

    public function show(): string
    {
        return sprintf('%d %s %s', $this->status, JsonValue::show($this->location), is_string($this->body) ? JsonValue::show(mb_substr($this->body, 0, 200)) : JsonValue::show($this->body));
    }
}
