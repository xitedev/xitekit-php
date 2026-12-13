<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Detail;

use InvalidArgumentException;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Core\Number;
use Xite\Xitekit\Core\SecretName;
use Xite\Xitekit\Core\Validate;

/**
 * An app component with its props (`$defs/componentBlock`). Props reach the browser as they
 * are, so a prop key at any depth that looks like a secret, or names a handle, cookie or
 * signature, fails the render unless its dotted path is cleared with `notSecret()`.
 */
final class ComponentBlock extends DetailBlock
{
    /** The props as the client reads them, decoded once when set. */
    private ?\stdClass $props = null;

    /** @var array<string, true> */
    private array $notSecret = [];

    private function __construct(string $id, public readonly string $component)
    {
        parent::__construct($id);
    }

    /** @throws InvalidArgumentException */
    public static function make(string $id, string $component): self
    {
        if (! Validate::componentName($component)) {
            throw new InvalidArgumentException("component block `{$id}`: `{$component}` is not a component name");
        }

        return new self(Check::identifier($id, 'component block id'), $component);
    }

    public function title(string $title): self
    {
        $this->setTitle($title);

        return $this;
    }

    /** @param array<mixed> $props an object */
    public function props(array $props): self
    {
        if ($props !== [] && array_is_list($props)) {
            throw new InvalidArgumentException("component block `{$this->id}`: props are an object");
        }
        try {
            $decoded = CanonicalJson::decode(CanonicalJson::encode((object) $props));
            Number::checkJson($decoded);
        } catch (\JsonException $error) {
            throw new InvalidArgumentException("component block `{$this->id}`: props are not plain JSON: {$error->getMessage()}", 0, $error);
        }
        if (! $decoded instanceof \stdClass) {
            throw new InvalidArgumentException("component block `{$this->id}`: props are an object");
        }
        $this->props = $decoded;

        return $this;
    }

    /** The prop at this dotted path (`a.b`) only looks like a secret: send it. */
    public function notSecret(string $path): self
    {
        $this->notSecret[$path] = true;

        return $this;
    }

    /** The dotted path of the first prop key that looks like a secret, if any. */
    public function secretKey(): ?string
    {
        return $this->props === null ? null : $this->walk($this->props, '');
    }

    protected function type(): string
    {
        return 'component';
    }

    /** @return array<string, mixed> */
    protected function body(): array
    {
        $key = $this->secretKey();
        if ($key !== null) {
            throw new InvalidArgumentException(SecretName::refused('component block prop', $key));
        }

        return [
            'component' => $this->component,
            'props' => $this->props === null ? null : CanonicalJson::decode(CanonicalJson::encode($this->props)),
        ];
    }

    /** @param array<mixed> $map */
    private function find(array $map, string $prefix): ?string
    {
        foreach ($map as $key => $value) {
            $key = (string) $key;
            $path = $prefix === '' ? $key : "{$prefix}.{$key}";
            if (self::isSecretKey($key) && ! isset($this->notSecret[$path])) {
                return $path;
            }
            $found = $this->walk($value, $path);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function walk(mixed $value, string $path): ?string
    {
        if (is_object($value)) {
            return $this->find(get_object_vars($value), $path);
        }
        if (! is_array($value)) {
            return null;
        }
        foreach ($value as $item) {
            $found = $this->walk($item, $path);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private static function isSecretKey(string $key): bool
    {
        $lower = strtolower($key);

        return SecretName::looks($key) || str_contains($lower, 'handle') || str_contains($lower, 'cookie') || str_contains($lower, 'signature');
    }
}
