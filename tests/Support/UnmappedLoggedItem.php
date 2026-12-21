<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Xite\Xitekit\Laravel\Spatie\ChangeLogged;
use Xite\Xitekit\Laravel\Spatie\HasChangeLog;

/** A change-logged model whose morph name is not in the morph map: refused on boot. */
#[ChangeLogged(subject: 'unmapped_item')]
final class UnmappedLoggedItem extends Model
{
    use HasChangeLog;

    protected $table = 'logged_items';

    protected $guarded = [];
}
