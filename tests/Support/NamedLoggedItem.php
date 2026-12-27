<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Xite\Xitekit\Laravel\Spatie\ChangeLogged;
use Xite\Xitekit\Laravel\Spatie\HasChangeLog;

/** A change-logged item whose rows go to log `items` (D250). */
#[ChangeLogged(subject: 'named_item', log: 'items')]
final class NamedLoggedItem extends Model
{
    use HasChangeLog;

    protected $table = 'logged_items';

    protected $guarded = [];
}
