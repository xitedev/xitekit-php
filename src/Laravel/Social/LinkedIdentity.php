<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

/** A link of the actor, for the settings page. */
final readonly class LinkedIdentity
{
    /**
     * @param  string  $provider  the provider id
     * @param  string  $account  the display text stored at link time ({@see SocialIdentity::$display})
     * @param  string|\DateTimeInterface|null  $linkedAt  when it was linked
     */
    public function __construct(
        public string $provider,
        public string $account,
        public string|\DateTimeInterface|null $linkedAt = null,
    ) {}
}
