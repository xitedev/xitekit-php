<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\File;

/** A media owner of the spatie bridge tests: `photos` (images, keeps 3), `cover` (one file), `notes` (open). */
final class MediaArticle extends Model implements HasMedia
{
    use InteractsWithMedia;

    public $timestamps = false;

    protected $table = 'articles';

    protected $guarded = [];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('photos')
            ->acceptsMimeTypes(['image/png'])
            ->onlyKeepLatest(3);
        $this->addMediaCollection('cover')->singleFile();
        $this->addMediaCollection('notes')
            ->acceptsFile(static fn (File $file): bool => ! str_starts_with($file->name, 'draft'));
    }
}
