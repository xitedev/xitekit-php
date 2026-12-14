<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Spatie\Tags\HasTags;
use Spatie\Translatable\HasTranslations;

/** A post of the spatie tags and translatable bridge tests: `title` and `keywords` translate. */
final class BridgePost extends Model
{
    use HasTags;
    use HasTranslations;

    public $timestamps = false;

    protected $table = 'bridge_posts';

    protected $guarded = [];

    /** @var list<string> */
    public array $translatable = ['title', 'keywords'];
}
