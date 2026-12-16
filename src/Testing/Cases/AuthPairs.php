<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use JsonException;
use stdClass;

/**
 * D106 enumeration pairs of `auth` cases: a `sameAs` step is the unknown-account twin of an
 * earlier step and must answer like it once the unknown email reads as the known one. Submits
 * compare status, `Location` and the whole body; visits compare status, `component`, `url`,
 * `props.errors`, `props.schema`, `props.xk.head` and `props.xk.notify` without toast ids; both
 * compare the names of the cookies they set (D174). A pair visit carries exactly the preset's
 * message, as the JSON pair that sends the same values expects it.
 *
 * @internal
 */
final class AuthPairs
{
    private const array REFUSED = ['at', 'restart', 'factor'];

    private function __construct() {}

    /** The account a submit body names (`values.email`, or `values.phone.number`, D111). */
    public static function identifier(mixed $body): ?string
    {
        foreach (['/values/email', '/values/phone/number'] as $pointer) {
            [$found, $value] = Pointer::get($body, $pointer);
            if ($found && is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The pair rules of D106 item 3: a twin repeats an earlier step that is no twin, with the same
     * method, URL and headers and a body that differs only in the email it names; a twin visit
     * opens the same page right after its twin submit; pair steps carry no `at`, `restart` or
     * `factor`. A device pair (D172) sends the same login twice, before and with a token. Phone
     * pairs name the number; a code submit pairs right after its twin's request (D111).
     */
    public static function check(ResourceCase $case): void
    {
        $steps = $case->steps;
        $ids = array_map(static fn (stdClass $step): mixed => $step->id ?? null, $steps);
        $twins = [];
        foreach ($steps as $at => $step) {
            if (! property_exists($step, 'sameAs')) {
                continue;
            }
            $id = is_string($step->id ?? null) ? $step->id : '?';
            $twinAt = is_string($step->sameAs) ? array_search($step->sameAs, $ids, true) : false;
            if (! is_int($twinAt) || $twinAt >= $at || count(array_keys($ids, $step->id ?? null, true)) !== 1) {
                throw new MalformedCase("{$case->id}: {$id}: sameAs names no earlier step");
            }
            $twin = $steps[$twinAt];
            // D172: a device pair sends one wrong-password login before any token and again with
            // one; several such logins (a token, a revoked token) may repeat the same twin.
            [, $login] = Pointer::get($case->input, '/auth/login/endpoint');
            [, $remember] = Pointer::get($case->input, '/auth/rememberDevice');
            $devicePair = $remember instanceof stdClass && property_exists($step, 'body') && property_exists($twin, 'body')
                && ($step->url ?? null) === $login && JsonValue::equal($step->body, $twin->body);
            if (property_exists($twin, 'sameAs') || (! $devicePair && in_array($step->sameAs, $twins, true))) {
                throw new MalformedCase("{$case->id}: {$id}: sameAs names a twin, or one that already has a twin");
            }
            $twins[] = $step->sameAs;
            foreach ([$step, $twin] as $pair) {
                foreach ([...self::REFUSED, 'jarFrom', 'csrf', 'anonymous', 'deviceOf', 'account'] as $key) {
                    if (property_exists($pair, $key)) {
                        throw new MalformedCase(sprintf('%s: %s: a pair step with `%s`', $case->id, is_string($pair->id ?? null) ? $pair->id : '?', $key));
                    }
                }
            }
            foreach (['method', 'url', 'headers'] as $key) {
                if (! JsonValue::equal($step->{$key} ?? null, $twin->{$key} ?? null)) {
                    throw new MalformedCase("{$case->id}: {$id}: the twin's {$key} differs");
                }
            }
            if (property_exists($step, 'body') !== property_exists($twin, 'body')) {
                throw new MalformedCase("{$case->id}: {$id}: a submit and a visit are no pair");
            }
            if ($devicePair) {
                continue;
            }
            if (property_exists($step, 'body')) {
                $unknown = self::identifier($step->body);
                if ($unknown === null) {
                    // A submit that names no account (a code, D111): its twin's body, after the
                    // twin of the request its twin follows.
                    if (! JsonValue::equal($step->body, $twin->body)) {
                        throw new MalformedCase("{$case->id}: {$id}: a twin that names no account sends its twin's body");
                    }
                    $request = static function (int $before) use ($steps): ?stdClass {
                        for ($i = $before - 1; $i >= 0; $i--) {
                            if (self::identifier($steps[$i]->body ?? null) !== null) {
                                return $steps[$i];
                            }
                        }

                        return null;
                    };
                    $mine = $request($at);
                    $theirs = $request($twinAt);
                    if ($mine === null || $theirs === null || ($mine->sameAs ?? null) !== ($theirs->id ?? null)) {
                        throw new MalformedCase("{$case->id}: {$id}: a code twin follows the twin of its twin's request");
                    }

                    continue;
                }
                $pointer = Pointer::get($step->body, '/values/email')[0] ? '/values/email' : '/values/phone/number';
                [, $known] = Pointer::get($twin->body, $pointer);
                if (! is_string($known) || $known === $unknown) {
                    throw new MalformedCase("{$case->id}: {$id}: the twin does not name another account at {$pointer}");
                }
                $swapped = JsonValue::copy($step->body);
                assert($swapped instanceof stdClass && $swapped->values instanceof stdClass);
                if ($pointer === '/values/email') {
                    $swapped->values->email = $known;
                } else {
                    assert($swapped->values->phone instanceof stdClass);
                    $swapped->values->phone->number = $known;
                }
                if (! JsonValue::equal($swapped, $twin->body)) {
                    throw new MalformedCase("{$case->id}: {$id}: the twin changes more than the account");
                }

                continue;
            }
            $submit = $steps[$at - 1] ?? null;
            $twinSubmit = $steps[$twinAt - 1] ?? null;
            if (! $submit instanceof stdClass || ! $twinSubmit instanceof stdClass || ! property_exists($submit, 'body')
                || ($submit->sameAs ?? null) !== ($twinSubmit->id ?? null)) {
                throw new MalformedCase("{$case->id}: {$id}: a twin visit follows its twin submit");
            }
        }
    }

    /**
     * How the twin answer `$answer` of step `$id` differs from its known twin `$known`, and, for
     * a visit, from the preset's message.
     *
     * @param  list<stdClass>  $steps
     * @param  list<stdClass>  $expected
     * @return list<string>
     */
    public static function problems(string $id, string $twin, bool $submit, AuthAnswer $known, AuthAnswer $answer, array $steps, array $expected, ?stdClass $previous): array
    {
        if ($known->identifier === null || $answer->identifier === null) {
            throw new MalformedCase("{$id}: a pair that names no account");
        }
        $renamed = $answer->renamed($answer->identifier, $known->identifier);
        $problems = [];
        if ($renamed->cookies !== $known->cookies) {
            $problems[] = sprintf('%s: sets cookies %s, unlike its twin %s (%s): the account shows', $id, JsonValue::show($renamed->cookies), $twin, JsonValue::show($known->cookies));
        }
        if ($submit) {
            if ($renamed->status !== $known->status || $renamed->location !== $known->location || ! JsonValue::equal($renamed->body, $known->body)) {
                $problems[] = sprintf('%s: answers %s, unlike its known twin %s (%s): the account shows', $id, $renamed->show(), $twin, $known->show());
            }

            return $problems;
        }
        if ($renamed->status !== $known->status || ! JsonValue::equal($renamed->visit(), $known->visit())) {
            $problems[] = sprintf('%s: the visit shows %s, unlike its known twin %s (%s): the account shows', $id, JsonValue::show($renamed->visit()), $twin, JsonValue::show($known->visit()));
        }

        return [...$problems, ...self::messageProblems($id, $renamed, self::presetAnswer($id, $steps, $expected, $previous))];
    }

    /**
     * The expected body of the JSON pair that sends what the Inertia submit before a visit sends:
     * the same endpoint and known values, no `X-Inertia`, itself the known side of a pair.
     *
     * @param  list<stdClass>  $steps
     * @param  list<stdClass>  $expected
     */
    private static function presetAnswer(string $id, array $steps, array $expected, ?stdClass $submit): mixed
    {
        $twinId = $submit->sameAs ?? null;
        $known = array_find($steps, static fn (stdClass $step): bool => ($step->id ?? null) === $twinId);
        if (! $known instanceof stdClass) {
            throw new MalformedCase("{$id}: a twin visit without its twin submit");
        }
        foreach ($steps as $index => $step) {
            if (($step->url ?? null) === ($known->url ?? null) && JsonValue::equal($step->body ?? null, $known->body ?? null)
                && ! property_exists($step, 'sameAs') && Pointer::get($step, '/headers/X-Inertia')[1] !== 'true'
                && array_any($steps, static fn (stdClass $other): bool => ($other->sameAs ?? null) === ($step->id ?? null))
                && property_exists($expected[$index], 'body')) {
                return $expected[$index]->body;
            }
        }

        throw new MalformedCase("{$id}: no JSON pair sends what ".(is_string($known->id ?? null) ? $known->id : '?').' sends, so none names the preset\'s message');
    }

    /**
     * A pair visit carries exactly the preset's message (D106 item 3): `props.errors` as the JSON
     * pair's `errors` (one message each), or one `success` toast of its `message`.
     *
     * @return list<string>
     */
    private static function messageProblems(string $id, AuthAnswer $visit, mixed $json): array
    {
        if (! $visit->body instanceof stdClass) {
            return ["{$id}: the visit is not JSON"];
        }
        $listed = $json instanceof stdClass ? ($json->errors ?? null) : null;
        if ($listed instanceof stdClass) {
            $want = new stdClass;
            foreach (get_object_vars($listed) as $key => $messages) {
                if (! is_array($messages) || count($messages) !== 1 || ! is_string($messages[0])) {
                    throw new MalformedCase("{$id}: the JSON pair's `{$key}` is not one message");
                }
                $want->{$key} = $messages[0];
            }
            if ($want === new stdClass) {
                throw new MalformedCase("{$id}: the JSON pair names no error");
            }
            [, $errors] = Pointer::get($visit->body, '/props/errors');

            return JsonValue::equal($errors, $want) ? [] : [sprintf('%s: props.errors %s, expected exactly %s', $id, JsonValue::show($errors), JsonValue::show($want))];
        }
        $message = $json instanceof stdClass && is_string($json->message ?? null) ? $json->message : throw new MalformedCase("{$id}: the JSON pair names no message");
        $notify = $visit->visit()->notify;
        $want = [(object) ['type' => 'success', 'message' => $message]];

        return JsonValue::equal($notify, $want) ? [] : [sprintf('%s: props.xk.notify %s, expected exactly %s', $id, JsonValue::show($notify), JsonValue::show($want))];
    }

    /** @internal */
    public static function decode(string $text): mixed
    {
        try {
            return json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $text;
        }
    }
}
