<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;
use Xite\Xitekit\Core\Auth\Totp;
use Xite\Xitekit\Core\Auth\TotpSecret;
use Xite\Xitekit\Core\Href;

/**
 * D126 placeholders of one actor: the case's fallbacks (`vars`) and the values the actor's
 * earlier answers issued (`capture`). Steps are decoded JSON (objects as `stdClass`).
 */
final class Placeholders
{
    private const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    /** @var array<string, string> */
    private array $vars = [];

    /** @var array<string, string|int> */
    private array $captured = [];

    /** @var array<string, true> D151 item 2: names an `as` step captures, whose fallback is never sent. */
    private array $fromOthers = [];

    /** @var array<string, ?string> D155: `/setup/secret` of the answer each setup URI was captured from */
    private array $setupSecrets = [];

    public function __construct(private readonly string $caseId, stdClass $request)
    {
        $vars = $request->vars ?? new stdClass;
        if (! $vars instanceof stdClass) {
            throw new MalformedCase("{$caseId}: vars is not an object");
        }
        foreach (get_object_vars($vars) as $name => $value) {
            if (! is_string($value)) {
                throw new MalformedCase("{$caseId}: vars.{$name} is not a string");
            }
            $this->vars[(string) $name] = $value;
        }
    }

    /** Keeps `$value` as `$name`, as `expected.capture` does; the name must be in `vars`. */
    public function keep(string $name, string|int $value): void
    {
        if (! array_key_exists($name, $this->vars)) {
            throw new MalformedCase("{$this->caseId}: captured {$name} is not in vars");
        }
        $this->captured[$name] = $value;
    }

    /**
     * D155: `$name` was captured from `/setup/otpauthUri`, with `/setup/secret` of the same
     * answer (null when it had none); any other capture of `$name` forgets it.
     */
    public function keepSetup(string $name, ?string $secret, bool $isSetup): void
    {
        if ($isSetup) {
            $this->setupSecrets[$name] = $secret;
        } else {
            unset($this->setupSecrets[$name]);
        }
    }

    /**
     * D155: `$step` with each body string that is exactly `TOTP` replaced by the code of the
     * setup its `factor.uri` names, at the step `floor($unixSeconds / 30) + offset`, or why it
     * cannot be sent. A step without `factor.uri` comes back as it is.
     */
    public function totp(stdClass $step, int $unixSeconds): stdClass|string
    {
        $id = is_string($step->id ?? null) ? $step->id : '';
        $factor = $step->factor ?? null;
        if (! $factor instanceof stdClass || ! is_string($factor->uri ?? null) || ($factor->type ?? null) !== 'totp') {
            return $step;
        }
        $name = $factor->uri;
        $offset = is_int($factor->offset ?? null) ? $factor->offset : 0;
        if ($offset < -1 || $offset > 1) {
            return "{$id}: factor.offset {$offset} is not -1 to 1 with `uri`";
        }
        if (! array_key_exists($name, $this->captured) || ! array_key_exists($name, $this->setupSecrets)) {
            return "{$id}: factor.uri {$name} was never captured from /setup/otpauthUri";
        }
        $code = self::setupCode(self::text($this->captured[$name]), $this->setupSecrets[$name], $unixSeconds, $offset);
        if (! is_array($code)) {
            return "{$id}: factor.uri {$name}: {$code}";
        }
        $replaced = 0;
        if (property_exists($step, 'body')) {
            $step->body = self::replaceMarker($step->body, $code[0], $replaced);
        }

        return $replaced === 0 ? "{$id}: factor.uri {$name} but no `TOTP` value in the body" : $step;
    }

    /**
     * The RFC 6238 code of an `otpauth://totp/` URI at `floor($unixSeconds / 30) + $offset`, with
     * its `algorithm` and `digits`, as a one-item list; or why the URI fails (no secret, not
     * base32, not `$answerSecret`, a period other than 30, an unknown algorithm or digits).
     *
     * @return array{string}|string
     */
    public static function setupCode(string $uri, ?string $answerSecret, int $unixSeconds, int $offset): array|string
    {
        if (! str_starts_with($uri, 'otpauth://totp/')) {
            return 'is not an otpauth://totp/ URI';
        }
        $rest = explode('#', substr($uri, strlen('otpauth://totp/')), 2)[0];
        $query = str_contains($rest, '?') ? explode('?', $rest, 2)[1] : '';
        $params = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = str_contains($pair, '=') ? explode('=', $pair, 2) : [$pair, ''];
            // Keys are matched in lower case, so `Period=60` is never left out as unknown.
            $key = strtolower(self::percentDecoded($key));
            if (array_key_exists($key, $params)) {
                return "names `{$key}` twice";
            }
            $params[$key] = self::percentDecoded($value);
        }
        $text = $params['secret'] ?? null;
        if ($text === null) {
            return 'names no secret';
        }
        if ($answerSecret !== $text) {
            return 'its secret is not /setup/secret of its answer';
        }
        $secret = TotpSecret::anyLength($text);
        if ($secret === null) {
            return 'its secret is not base32';
        }
        if (isset($params['period']) && $params['period'] !== (string) Totp::PERIOD) {
            return "period {$params['period']} is not ".Totp::PERIOD;
        }
        $algorithm = match ($params['algorithm'] ?? 'SHA1') {
            'SHA1' => 'sha1',
            'SHA256' => 'sha256',
            'SHA512' => 'sha512',
            default => null,
        };
        if ($algorithm === null) {
            return 'algorithm '.$params['algorithm'].' is unknown';
        }
        $totp = Totp::make()->algorithm($algorithm);
        $digits = $params['digits'] ?? '6';
        if ($digits === '8') {
            $totp = $totp->eightDigits();
        } elseif ($digits !== '6') {
            return "digits {$digits} is neither 6 nor 8";
        }
        $step = intdiv($unixSeconds, Totp::PERIOD) - ($unixSeconds < 0 && $unixSeconds % Totp::PERIOD !== 0 ? 1 : 0) + $offset;
        if ($step < 0) {
            return 'the step is before 1970';
        }

        return [$totp->code($secret, $step)];
    }

    private static function replaceMarker(mixed $value, string $code, int &$count): mixed
    {
        if ($value === 'TOTP') {
            $count++;

            return $code;
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::replaceMarker($item, $code, $count), $value);
        }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = self::replaceMarker($item, $code, $count);
            }
        }

        return $value;
    }

    /** D151: `$name` is captured by an `as` step, so its `vars` fallback is never sent. */
    public function capturedByOthers(string $name): void
    {
        $this->fromOthers[$name] = true;
    }

    /** The value captured as `$name`, null before its capture. */
    public function captured(string $name): string|int|null
    {
        return $this->captured[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->captured);
    }

    /**
     * What `$from` captures (D126): a non-empty string or a safe integer at the body pointer
     * `$from`, or the one value of exactly one header when `$from` is `header:<Name>`
     * (`$headers` holds that header's values, null for one that is not text).
     *
     * @param  list<?string>  $headers
     */
    public static function capturedValue(string $from, mixed $body, bool $hasBody, array $headers): string|int|null
    {
        if (str_starts_with($from, 'header:')) {
            if (count($headers) !== 1 || $headers[0] === null) {
                return null;
            }
            $value = $headers[0];
        } else {
            if (! $hasBody) {
                return null;
            }
            [$found, $value] = Pointer::get($body, $from);
            if (! $found) {
                return null;
            }
        }
        if (is_string($value)) {
            return $value === '' ? null : $value;
        }
        if (is_int($value) && $value >= -self::MAX_SAFE_INTEGER && $value <= self::MAX_SAFE_INTEGER) {
            return $value;
        }

        return null;
    }

    /**
     * The placeholder names `$step` uses: in its text and as its `queryFrom`.
     *
     * @return list<string>
     */
    public static function names(stdClass $step): array
    {
        $text = json_encode($step, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $names = [];
        foreach (array_slice(explode('{{', $text), 1) as $rest) {
            $end = strpos($rest, '}}');
            if ($end !== false && self::isVarName(substr($rest, 0, $end))) {
                $names[] = substr($rest, 0, $end);
            }
        }
        if (isset($step->queryFrom) && is_string($step->queryFrom)) {
            $names[] = $step->queryFrom;
        }

        return $names;
    }

    /**
     * The step with its placeholders filled (D126 item 1), or why it cannot be sent.
     *
     * @return stdClass|string the filled copy, or the reason the step cannot be sent
     */
    public function step(stdClass $step): stdClass|string
    {
        $id = is_string($step->id ?? null) ? $step->id : '';
        // D151 item 2: the refusal of a fallback looks exactly like the refusal under test.
        foreach (self::names($step) as $name) {
            if (isset($this->fromOthers[$name]) && ! $this->has($name)) {
                return "{$id}: {{{$name}}} has no value from its `as` step (not run, failed or captured nothing); its fallback is never sent";
            }
        }
        $step = self::copyObject($step);
        $url = is_string($step->url ?? null) ? $step->url : '';
        $changes = count(array_filter(['tamper', 'queryFrom', 'anonymous'], static fn (string $key): bool => property_exists($step, $key)));
        // D164: `anonymous` also goes on a media endpoint step, whose url is a plain path.
        $altered = property_exists($step, 'tamper') || property_exists($step, 'queryFrom');
        if ($changes > 1 || ($altered && self::whole($url) === null)) {
            throw new MalformedCase("{$this->caseId}: {$id}: one of tamper, queryFrom and anonymous; tamper and queryFrom on a url that is one placeholder");
        }
        $whole = self::whole($url);
        if ($whole !== null) {
            $value = self::text($this->value($whole));
            // The prefix test reads the path as a server decodes it (`/%5Fxk/` is `/_xk/`).
            $path = substr($value, 0, strcspn($value, '?#'));
            $decoded = self::percentDecoded($path);
            if (! Href::isLocal($value) || str_starts_with($decoded, '/_xk/') || $decoded === '/_xk') {
                return "{$id}: {{{$whole}}} is no page link outside /_xk/: {$value}";
            }
            // The fragment never reaches the server.
            $url = explode('#', $value, 2)[0];
        } else {
            $url = $this->fill($url, static fn (string|int $value): string => Href::encodeUriComponent(self::text($value)));
        }
        // D134: this URL's path with the grant of another captured URL.
        if (isset($step->queryFrom) && is_string($step->queryFrom)) {
            $other = self::text($this->value($step->queryFrom));
            $path = explode('?', $url, 2)[0];
            $url = str_contains($other, '?') ? $path.'?'.explode('?', $other, 2)[1] : $path;
        }
        $step->url = $url;
        if (isset($step->headers) && $step->headers instanceof stdClass) {
            foreach (get_object_vars($step->headers) as $name => $value) {
                $filled = $this->fill(is_string($value) ? $value : '', self::text(...));
                if (preg_match('/^[\x20-\x7E]*$/D', $filled) !== 1) {
                    return "{$id}: header {$name} is not visible ASCII";
                }
                $step->headers->{$name} = $filled;
            }
        }
        if (property_exists($step, 'body')) {
            $step->body = $this->body($step->body);
        }
        $fields = isset($step->multipart) && $step->multipart instanceof stdClass ? ($step->multipart->fields ?? null) : null;
        if ($fields instanceof stdClass) {
            foreach (get_object_vars($fields) as $name => $value) {
                if (! is_string($value)) {
                    throw new MalformedCase("{$this->caseId}: {$id}: multipart field {$name} is not a string");
                }
                $fields->{$name} = $this->fill($value, self::text(...));
            }
        }

        return $step;
    }

    /** The value of `$name`: the captured one, else the fallback. */
    private function value(string $name): string|int
    {
        if (array_key_exists($name, $this->captured)) {
            return $this->captured[$name];
        }
        if (! array_key_exists($name, $this->vars)) {
            throw new MalformedCase("{$this->caseId}: placeholder {{{$name}}} is not in vars");
        }

        return $this->vars[$name];
    }

    /**
     * `$template` with every placeholder replaced by `$insert(value)`, in one pass: inserted text
     * is never scanned again.
     *
     * @param  callable(string|int): string  $insert
     */
    private function fill(string $template, callable $insert): string
    {
        $out = '';
        $rest = $template;
        while (($start = strpos($rest, '{{')) !== false) {
            $out .= substr($rest, 0, $start);
            $after = substr($rest, $start + 2);
            $end = strpos($after, '}}');
            if ($end === false) {
                throw new MalformedCase("{$this->caseId}: a `{{` without `}}`");
            }
            $name = substr($after, 0, $end);
            if (! self::isVarName($name)) {
                throw new MalformedCase("{$this->caseId}: malformed placeholder `{{{$name}}}`");
            }
            $out .= $insert($this->value($name));
            $rest = substr($after, $end + 2);
        }

        return $out.$rest;
    }

    private function body(mixed $value): mixed
    {
        if (is_string($value)) {
            $name = self::whole($value);

            return $name !== null ? $this->value($name) : $this->fill($value, self::text(...));
        }
        if (is_array($value)) {
            return array_map($this->body(...), $value);
        }
        if ($value instanceof stdClass) {
            $out = new stdClass;
            foreach (get_object_vars($value) as $key => $item) {
                $out->{$key} = $this->body($item);
            }

            return $out;
        }

        return $value;
    }

    /** The name of a string that is exactly one placeholder (for the runner; not an API). */
    public static function whole(string $text): ?string
    {
        if (strlen($text) < 4 || ! str_starts_with($text, '{{') || ! str_ends_with($text, '}}')) {
            return null;
        }
        $name = substr($text, 2, -2);

        return self::isVarName($name) ? $name : null;
    }

    private static function isVarName(string $name): bool
    {
        return preg_match('/^[a-z][A-Za-z0-9]*$/D', $name) === 1;
    }

    /** How a captured or fallback value reads as text: a string as it is, a number in decimal. */
    private static function text(string|int $value): string
    {
        return (string) $value;
    }

    /** `$text` with every `%XX` escape decoded (bytes as they are: enough for a prefix test). */
    public static function percentDecoded(string $text): string
    {
        return (string) preg_replace_callback(
            '/%([0-9A-Fa-f]{2})/',
            static fn (array $m): string => chr((int) hexdec($m[1]) & 0xFF),
            $text,
        );
    }

    private static function copyObject(stdClass $value): stdClass
    {
        $out = new stdClass;
        foreach (get_object_vars($value) as $key => $item) {
            $out->{$key} = self::copy($item);
        }

        return $out;
    }

    private static function copy(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $out = new stdClass;
            foreach (get_object_vars($value) as $key => $item) {
                $out->{$key} = self::copy($item);
            }

            return $out;
        }

        return is_array($value) ? array_map(self::copy(...), $value) : $value;
    }
}
