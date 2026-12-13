<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\ErrorPage;

use InvalidArgumentException;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Layout\SharedProps;
use Xite\Xitekit\Core\Lint\Lint;
use Xite\Xitekit\Core\Validate;

/**
 * Props of an HTTP error page, the Inertia component `XitekitError` (D127). `message` is plain
 * text for the visitor; on a 5xx use {@see self::generic()}, never exception, query or trace
 * text. `retryAfter` (1 to 86400 s) only on 429 and 503; `reference` is an opaque support id.
 * Plain-JSON calls under `/_xk/` keep their `errorBody` answers.
 */
final class ErrorProps
{
    public const string COMPONENT = 'XitekitError';

    public const int MAX_RETRY_AFTER = 86_400;

    private ?int $retryAfter = null;

    private ?string $reference = null;

    private ?SharedProps $xk = null;

    private function __construct(private readonly int $status, private readonly string $message) {}

    public static function make(int $status, string $message): self
    {
        if ($status < 400 || $status > 599) {
            throw new InvalidArgumentException("error page status {$status} is not 400 to 599");
        }
        if ($message === '' || ! Validate::plainText($message)) {
            throw new InvalidArgumentException('error page message is empty or not plain text');
        }

        return new self($status, $message);
    }

    /** Props with the generic English text of `$status` ({@see self::genericMessage()}). */
    public static function generic(int $status): self
    {
        return self::make($status, self::genericMessage($status));
    }

    /** The wait in whole seconds, from the answer's `Retry-After` (429 and 503 only). */
    public function retryAfter(int $seconds): self
    {
        if ($seconds < 1 || $seconds > self::MAX_RETRY_AFTER) {
            throw new InvalidArgumentException("retryAfter {$seconds} is not 1 to ".self::MAX_RETRY_AFTER);
        }
        if ($this->status !== 429 && $this->status !== 503) {
            throw new InvalidArgumentException("retryAfter on a {$this->status} error page");
        }
        $this->retryAfter = $seconds;

        return $this;
    }

    public function reference(string $reference): self
    {
        if (! self::isReference($reference)) {
            throw new InvalidArgumentException('error page reference is not an opaque support id');
        }
        $this->reference = $reference;

        return $this;
    }

    /** Shared props, for an adapter that builds the whole page. */
    public function shared(SharedProps $xk): self
    {
        $this->xk = clone $xk;

        return $this;
    }

    /** `^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$`: no space, slash or backslash of a path or trace. */
    public static function isReference(string $reference): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $reference) === 1;
    }

    /** The generic English text of a status, never anything about the failure itself. */
    public static function genericMessage(int $status): string
    {
        return match (true) {
            $status === 400 => 'Bad Request',
            $status === 401 => 'Unauthenticated.',
            $status === 403 => 'This action is unauthorized.',
            $status === 404 => 'Not Found',
            $status === 405 => 'Method Not Allowed',
            $status === 408 => 'Request Timeout',
            $status === 409 => 'Conflict',
            $status === 410 => 'Gone',
            $status === 413 => 'Content Too Large',
            $status === 415 => 'Unsupported Media Type',
            $status === 419 => 'Page Expired',
            $status === 422 => 'Unprocessable Content',
            $status === 423 => 'Locked',
            $status === 429 => 'Too Many Attempts.',
            $status === 503 => 'Service Unavailable',
            $status >= 500 && $status <= 599 => 'Server Error',
            default => 'Error',
        };
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidPayload
     */
    public function toArray(): array
    {
        $wire = array_filter([
            'status' => $this->status,
            'message' => $this->message,
            'retryAfter' => $this->retryAfter,
            'reference' => $this->reference,
            'xk' => $this->xk?->toArray(),
        ], static fn (mixed $value): bool => $value !== null);
        $problems = Lint::problems('page#/$defs/errorProps', CanonicalJson::decode(CanonicalJson::encode($wire)));
        if ($problems !== []) {
            throw new InvalidPayload("error page: {$problems[0]}");
        }

        return $wire;
    }
}
