<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;
use Xite\Xitekit\Core\Href;

/**
 * D158 in an `auth` case that lists `effects.mail`: after every step the mails the backend's
 * fake recorded since the step before are compared with the entries naming that step, in order;
 * each link must be a page link on the backend's origin (also under a forged `X-Forwarded-Host`)
 * and is captured as a `localHref` for later steps. At the end no answer body or header carries
 * a mailed link (but the visit of that link) or a token captured from a link page (but that
 * page); a link is also found by its long path segments and query values.
 *
 * @internal
 */
final class MailRecord
{
    private int $seen;

    /** @var list<array{string, string, string}> name, localHref, recipient */
    private array $links = [];

    /** @var list<array{string, string}> link page step, token */
    private array $tokens = [];

    /** @var list<array{string, string}> step, body and headers */
    private array $echoes = [];

    /**
     * @param  list<stdClass>  $expected  `effects.mail`
     * @param  list<string>  $whole  the register and forgot endpoints
     */
    private function __construct(private readonly AuthBackend $backend, private readonly array $expected, private readonly array $whole)
    {
        $this->seen = count($backend->sentMail());
    }

    public static function of(AuthBackend $backend, ResourceCase $case, mixed $mail): self
    {
        if (! is_array($mail)) {
            throw new MalformedCase("{$case->id}: effects.mail is not a list");
        }
        $ids = array_map(static fn (stdClass $step): mixed => $step->id ?? null, $case->steps);
        $entries = [];
        foreach ($mail as $entry) {
            if (! $entry instanceof stdClass || ! is_string($entry->capture ?? null) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $entry->capture) !== 1) {
                throw new MalformedCase("{$case->id}: an effects.mail entry without a capture name");
            }
            if (! in_array($entry->step ?? null, $ids, true)) {
                throw new MalformedCase("{$case->id}: effects.mail names no step ".JsonValue::show($entry->step ?? null));
            }
            $entries[] = $entry;
        }

        $whole = [];
        foreach (['/auth/register/endpoint', '/auth/forgot/endpoint'] as $pointer) {
            [, $endpoint] = Pointer::get($case->input, $pointer);
            if (is_string($endpoint)) {
                $whole[] = $endpoint;
            }
        }

        return new self($backend, $entries, $whole);
    }

    /**
     * Whether the auth response of `$step` is compared whole, `message` included: a sign-up or
     * reset-link request, so a pending email answers like a new one (D158).
     */
    public function comparesWhole(stdClass $step): bool
    {
        return ($step->method ?? null) === 'POST' && in_array($step->url ?? null, $this->whole, true);
    }

    /** @return list<string> */
    public function afterStep(string $id, stdClass $declared, stdClass $want, Answer $answer, Placeholders $placeholders): array
    {
        $problems = [];
        $sent = $this->backend->sentMail();
        if (count($sent) < $this->seen) {
            $problems[] = "{$id}: effects.mail: the mail fake lost mails";
        }
        $recorded = array_slice($sent, $this->seen);
        $this->seen = count($sent);
        $listed = array_values(array_filter($this->expected, static fn (stdClass $entry): bool => ($entry->step ?? null) === $id));
        $got = array_map(static fn (SentMail $mail): array => [$mail->to, $mail->purpose], $recorded);
        $wanted = array_map(static fn (stdClass $entry): array => [$entry->to ?? null, $entry->purpose ?? null], $listed);
        if ($got === $wanted) {
            foreach ($recorded as $index => $mail) {
                $name = $listed[$index]->capture;
                assert(is_string($name));
                $local = self::local($mail->link, $this->backend->origin());
                if ($local === null) {
                    $problems[] = "{$id}: effects.mail: the link {$mail->link} is no page link on {$this->backend->origin()}";

                    continue;
                }
                $placeholders->keep($name, $local);
                $this->links[] = [$name, $local, $mail->to];
            }
        } else {
            $problems[] = sprintf('%s: effects.mail: the fake recorded %s, expected %s', $id, JsonValue::show($got), JsonValue::show($wanted));
        }
        // A link page: what it gave to capture is its own token.
        $visited = is_string($declared->url ?? null) ? Placeholders::whole($declared->url) : null;
        if ($visited !== null && array_any($this->expected, static fn (stdClass $entry): bool => $entry->capture === $visited) && ($want->capture ?? null) instanceof stdClass) {
            foreach (array_keys(get_object_vars($want->capture)) as $from) {
                $value = $placeholders->captured((string) $from);
                if ($value !== null) {
                    $this->tokens[] = [$id, (string) $value];
                }
            }
        }
        $headers = implode("\n", array_map(static fn (array $line): string => $line[0].': '.$line[1], $answer->headers));
        $this->echoes[] = [$id, $answer->body."\n".$headers];

        return $problems;
    }

    /**
     * @param  list<stdClass>  $steps
     * @return list<string>
     */
    public function echoProblems(array $steps): array
    {
        $problems = [];
        foreach ($this->echoes as [$step, $text]) {
            $declared = array_find($steps, static fn (stdClass $declared): bool => ($declared->id ?? null) === $step);
            $visited = $declared !== null && is_string($declared->url ?? null) ? Placeholders::whole($declared->url) : null;
            foreach ($this->links as [$name, $local, $to]) {
                if ($visited !== $name && array_any(self::parts($local, $to), static fn (string $part): bool => self::carries($text, $part))) {
                    $problems[] = "{$step}: the answer carries the mailed link {$name}";
                }
            }
            foreach ($this->tokens as [$page, $token]) {
                if ($page !== $step && self::carries($text, $token)) {
                    $problems[] = "{$step}: the answer carries the token of link page {$page}";
                }
            }
        }

        return $problems;
    }

    /** The `localHref` (path and query) of a mailed link on `$origin`, or null. */
    private static function local(string $link, string $origin): ?string
    {
        if (! str_starts_with($link, $origin) || ! str_starts_with(substr($link, strlen($origin)), '/')) {
            return null;
        }
        $rest = substr($link, strlen($origin));
        $local = explode('#', $rest, 2)[0];

        return Href::isLocal($local) ? $local : null;
    }

    /**
     * What identifies a mailed link in an answer: the link and each path segment and decoded
     * query value of 16 characters or more, but the address it was sent to.
     *
     * @return list<string>
     */
    private static function parts(string $local, string $to): array
    {
        [$path, $query] = array_pad(explode('?', $local, 2), 2, '');
        $parts = [$local];
        $values = array_map(static fn (string $pair): string => Placeholders::percentDecoded(explode('=', $pair, 2)[1] ?? ''), explode('&', $query));
        foreach ([...array_map(Placeholders::percentDecoded(...), explode('/', $path)), ...$values] as $part) {
            if (mb_strlen($part) >= 16 && strcasecmp($part, $to) !== 0 && ! in_array($part, $parts, true)) {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    /** Whether `$text` carries `$value` as it is or as JSON or HTML write a `&`. */
    private static function carries(string $text, string $value): bool
    {
        return str_contains($text, $value)
            || (str_contains($value, '&') && (str_contains($text, str_replace('&', '&amp;', $value)) || str_contains($text, str_replace('&', '\\u0026', $value))));
    }
}
