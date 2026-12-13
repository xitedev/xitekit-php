<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use InvalidArgumentException;

/** The actor's sign-in providers on a `profile.social` form (D215): 1 to 8, unique ids. */
final class SocialState
{
    /** @param list<SocialProvider> $providers */
    private function __construct(private readonly array $providers) {}

    public static function of(SocialProvider ...$providers): self
    {
        $providers = array_values($providers);
        if ($providers === [] || count($providers) > Social::MAX_PROVIDERS) {
            throw new InvalidArgumentException('`social.providers` lists 1 to '.Social::MAX_PROVIDERS.' providers (D215)');
        }
        $seen = [];
        foreach ($providers as $provider) {
            if (isset($seen[$provider->id])) {
                throw new InvalidArgumentException("provider id `{$provider->id}` twice; ids are unique (D215)");
            }
            $seen[$provider->id] = true;
        }

        return new self(array_map(static fn (SocialProvider $provider): SocialProvider => clone $provider, $providers));
    }

    public function provider(string $id): ?SocialProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->id === $id) {
                return clone $provider;
            }
        }

        return null;
    }

    /** @return array{providers: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return ['providers' => array_map(static fn (SocialProvider $provider): array => $provider->toArray(), $this->providers)];
    }
}
