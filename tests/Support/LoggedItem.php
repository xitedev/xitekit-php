<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Xite\Xitekit\Laravel\Spatie\ChangeLogged;
use Xite\Xitekit\Laravel\Spatie\HasChangeLog;

/** A change-logged item of the change-log writer tests (morph name `logged_item`). */
#[ChangeLogged(subject: 'logged_item', secret: ['vault_code'], json: ['settings'], ignore: ['views'], scope: ['team_id'])]
final class LoggedItem extends Model
{
    use HasChangeLog;

    protected $table = 'logged_items';

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true, 'views' => 0];

    /** @var list<string> */
    protected $hidden = ['internal_note'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['settings' => 'array', 'meta' => 'array', 'sealed' => 'encrypted', 'sealed_list' => 'encrypted:array', 'sealed_items' => AsEncryptedCollection::class, 'access_code' => 'hashed', 'active' => 'boolean'];
    }
}
