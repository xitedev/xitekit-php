<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Xite\Xitekit\Laravel\Spatie\ChangeLogged;
use Xite\Xitekit\Laravel\Spatie\HasChangeLog;

/** A change-logged model whose description names a secret placeholder: the row keeps the event. */
#[ChangeLogged(subject: 'loud_item')]
final class LoudLoggedItem extends Model
{
    use HasChangeLog;

    protected $table = 'logged_items';

    protected $guarded = [];

    public function getDescriptionForEvent(string $eventName): string
    {
        return $eventName.' :subject.api_token';
    }
}
