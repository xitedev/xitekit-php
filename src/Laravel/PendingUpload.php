<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

/**
 * An upload a save sent by token and {@see Uploads::sent()} resolved: once
 * {@see Uploads::consume()}d, the file at {@see $path} on {@see $disk} is the application's to
 * move into its media storage. The token itself is never kept here.
 */
final readonly class PendingUpload
{
    /**
     * @param  string  $key  the value key the item came under (`photo`, `gallery.1`)
     * @param  string  $id  the public half of the token: the cache entry, never the secret
     */
    public function __construct(
        public string $key,
        public string $id,
        public ?string $disk,
        public string $path,
        public ?string $name,
        public ?string $mime,
        public int $size,
        public int $expires,
    ) {}
}
