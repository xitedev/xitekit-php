<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/**
 * An identity a provider vouched for, reduced to what the application may keep: the provider's
 * tokens and raw claims are dropped before the application sees it (D215 item 8). Dumps redact
 * the subject.
 */
final readonly class SocialIdentity
{
    /**
     * @param  string  $provider  the provider id (`google`)
     * @param  string  $subject  the provider's `sub`: the only key the actor is found by; never send it to a client, a URL, a flash or a log
     * @param  string  $display  display text for the settings page (a masked email or a name), never the subject
     * @param  ?string  $verifiedEmail  the email the provider marked as verified; never a key (v1 links nothing by email)
     * @param  ?string  $hostedDomain  Google's hosted domain (`hd`), for an application that requires one
     */
    public function __construct(
        public string $provider,
        public string $subject,
        public string $display,
        public ?string $verifiedEmail = null,
        public ?string $hostedDomain = null,
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['provider' => $this->provider, 'subject' => '<redacted>', 'display' => $this->display];
    }
}
