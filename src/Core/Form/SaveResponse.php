<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use InvalidArgumentException;
use JsonSerializable;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\InvalidPayload;

/**
 * The answer of a JSON save (`form.schema.json#/$defs/saveResponse`): a status, an optional
 * message, the saved model (key and label), a local redirect and a secret shown once (D160).
 * An answer with a secret is sent with `Cache-Control: no-store`.
 */
final class SaveResponse implements JsonSerializable
{
    private ?string $message = null;

    private ?FormModel $model = null;

    private ?string $redirect = null;

    private ?CreatedSecret $secret = null;

    private function __construct(public readonly SaveStatus $status) {}

    public static function of(SaveStatus $status): self
    {
        return new self($status);
    }

    public static function created(): self
    {
        return new self(SaveStatus::Created);
    }

    public static function updated(): self
    {
        return new self(SaveStatus::Updated);
    }

    public static function submitted(): self
    {
        return new self(SaveStatus::Submitted);
    }

    public function message(string $message): self
    {
        $this->message = Check::plainText($message, 'save message');

        return $this;
    }

    /** The saved record; it needs a `label`. */
    public function model(FormModel $model): self
    {
        if ($model->labelText() === null) {
            throw new InvalidArgumentException('a saved model needs a `label`');
        }
        $this->model = $model;

        return $this;
    }

    public function redirectTo(string $href): self
    {
        $this->redirect = Check::localHref($href);

        return $this;
    }

    public function secret(CreatedSecret $secret): self
    {
        $this->secret = $secret;

        return $this;
    }

    /** Whether the answer carries a secret and must not be stored (`no-store`). */
    public function hasSecret(): bool
    {
        return $this->secret !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->model !== null && $this->model->labelText() === null) {
            throw new InvalidPayload('a saved model needs a `label`');
        }

        return array_filter([
            'status' => $this->status->value,
            'message' => $this->message,
            'model' => $this->model?->toArray(),
            'redirect' => $this->redirect,
            'secret' => $this->secret?->toArray(),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['status' => $this->status, 'message' => $this->message, 'model' => $this->model, 'redirect' => $this->redirect, 'secret' => $this->secret === null ? null : '[redacted]'];
    }
}
