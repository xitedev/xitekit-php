<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

/**
 * The response overrides a temporary storage URL must carry in its signed query (D143 item 3),
 * so the storage answers with them and nobody can strip them: the stored type,
 * `Cache-Control: no-store`, and for anything but the raster images of {@see Media::INLINE_TYPES}
 * `Content-Disposition: attachment` with the name as {@see Media::contentDisposition()} writes it.
 */
final readonly class TemporaryOverrides
{
    public string $cacheControl;

    /** @internal made by {@see MediaRedirect} */
    public function __construct(
        /** `Content-Disposition`; null for a raster image, served inline. */
        public ?string $contentDisposition,
        /** `Content-Type`: the stored type. */
        public string $contentType,
    ) {
        $this->cacheControl = 'no-store';
    }

    /**
     * The overrides as the options of an S3 presigned `GET` (`Storage::temporaryUrl()` on an
     * `s3` disk): `ResponseContentType`, `ResponseCacheControl` and, when set,
     * `ResponseContentDisposition`.
     *
     * @return array<string, string>
     */
    public function s3(): array
    {
        return array_filter([
            'ResponseContentType' => $this->contentType,
            'ResponseCacheControl' => $this->cacheControl,
            'ResponseContentDisposition' => $this->contentDisposition,
        ], static fn (?string $value): bool => $value !== null);
    }
}
