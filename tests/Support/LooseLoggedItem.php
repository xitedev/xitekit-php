<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Xite\Xitekit\Laravel\Spatie\ChangeLogged;
use Xite\Xitekit\Laravel\Spatie\HasChangeLog;

/** A change-logged model whose log name is outside D250: refused on boot. */
#[ChangeLogged(subject: 'loose_item', log: 'Loose items')]
final class LooseLoggedItem extends Model
{
    use HasChangeLog;

    protected $table = 'logged_items';

    protected $guarded = [];
}
