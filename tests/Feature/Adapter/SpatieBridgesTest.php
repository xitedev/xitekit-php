<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\PermissionServiceProvider;
use Spatie\Tags\Tag;
use Spatie\Tags\TagsServiceProvider;
use Spatie\Translatable\TranslatableServiceProvider;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Access\Scopes;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\Translations;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Laravel\Spatie\PermissionSet;
use Xite\Xitekit\Laravel\Spatie\TagScope;
use Xite\Xitekit\Laravel\Spatie\TagsField;
use Xite\Xitekit\Laravel\Spatie\Translatable;
use Xite\Xitekit\Tests\Support\BridgePost;
use Xite\Xitekit\Tests\Support\BridgeUser;

function bridgeStub(string $package, string $stub): void
{
    (require dirname(__DIR__, 3)."/vendor/spatie/{$package}/database/migrations/{$stub}")->up();
}

beforeEach(function (): void {
    Schema::create('bridge_users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    Schema::create('bridge_posts', function (Blueprint $table): void {
        $table->id();
        $table->integer('team_id');
        $table->json('title')->nullable();
        $table->json('keywords')->nullable();
    });
});

describe('PermissionSet', function (): void {
    beforeEach(function (): void {
        config(['permission.teams' => true]);
        $this->app->register(PermissionServiceProvider::class);
        bridgeStub('laravel-permission', 'create_permission_tables.php.stub');
        $this->user = BridgeUser::query()->create(['name' => 'Ada']);
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(1);
        foreach (['items.view', 'items.edit', 'items.delete', 'posts.*', 'members.invite'] as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        Permission::create(['name' => 'items.export', 'guard_name' => 'api']);
        $this->user->givePermissionTo('items.view');
        $editor = Role::create(['name' => 'editor', 'guard_name' => 'web', 'team_id' => 1]);
        $editor->givePermissionTo('items.edit');
        $this->user->assignRole($editor);
        $registrar->setPermissionsTeamId(2);
        $inviter = Role::create(['name' => 'inviter', 'guard_name' => 'web', 'team_id' => 2]);
        $inviter->givePermissionTo('members.invite');
        $this->user->unsetRelation('roles')->assignRole($inviter);
        // The api guard's permission, held directly in team 1.
        $registrar->setPermissionsTeamId(1);
        $this->user->unsetRelation('permissions');
        DB::table('model_has_permissions')->insert(['permission_id' => Permission::query()->where('guard_name', 'api')->value('id'), 'model_type' => BridgeUser::class, 'model_id' => $this->user->id, 'team_id' => 1]);
    });

    it('holds what the subject has in the current team and guard, read once', function (): void {
        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $teamOne = PermissionSet::load($this->user);
        app(PermissionRegistrar::class)->setPermissionsTeamId(2);
        $teamTwo = PermissionSet::load($this->user);
        expect($teamOne->allows('items.view'))->toBeTrue()
            ->and($teamOne->allows('items.edit'))->toBeTrue()
            ->and($teamOne->allows('items.delete'))->toBeFalse()
            ->and($teamOne->allows('members.invite'))->toBeFalse()
            // Another guard's permission, and an unknown code.
            ->and($teamOne->allows('items.export'))->toBeFalse()
            ->and($teamOne->allows('nope'))->toBeFalse()
            // Wildcards off: a name with `*` is only its own exact code.
            ->and($teamOne->allows('posts.edit'))->toBeFalse()
            ->and($teamTwo->allows('members.invite'))->toBeTrue()
            ->and($teamTwo->allows('items.edit'))->toBeFalse()
            // The team-one set keeps its answers after the team changed.
            ->and($teamOne->allows('items.edit'))->toBeTrue()
            ->and($teamOne->names())->toBe(['items.edit', 'items.view'])
            ->and(PermissionSet::load($this->user, 'api')->allows('items.export'))->toBeFalse();
        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        expect(PermissionSet::load($this->user, 'api')->allows('items.export'))->toBeTrue()
            ->and(PermissionSet::load($this->user, 'api')->allows('items.view'))->toBeFalse();
    });

    it('applies wildcards only when the library has them on, failing closed', function (): void {
        config(['permission.enable_wildcard_permission' => true]);
        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $this->user->givePermissionTo('posts.*');
        $user = BridgeUser::query()->findOrFail($this->user->id);
        $set = PermissionSet::load($user);
        expect($set->allows('posts.edit'))->toBeTrue()
            ->and($set->allows('items.view'))->toBeTrue()
            ->and($set->allows('items.delete'))->toBeFalse()
            ->and($set->allows('items.export'))->toBeFalse()
            ->and($set->allows(''))->toBeFalse();
        // A malformed held name denies everything.
        Permission::create(['name' => 'broken..name', 'guard_name' => 'web']);
        $user->givePermissionTo('broken..name');
        expect(PermissionSet::load(BridgeUser::query()->findOrFail($this->user->id))->allows('items.view'))->toBeFalse();
    });

    it('asks the gate in the current team, never with relations of another', function (bool $wildcards): void {
        config(['permission.enable_wildcard_permission' => $wildcards]);
        $user = BridgeUser::query()->findOrFail($this->user->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId(2);
        expect(PermissionSet::viaGate($user, ['members.invite'])->names())->toBe(['members.invite'])
            ->and(PermissionSet::load($user)->allows('members.invite'))->toBeTrue();
        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        expect(PermissionSet::viaGate($user, ['members.invite', 'items.edit'])->names())->toBe(['items.edit'])
            ->and(PermissionSet::load($user)->allows('members.invite'))->toBeFalse();
    })->with([false, true]);

    it('reads wildcards in the subject’s guard and team only', function (): void {
        config(['permission.enable_wildcard_permission' => true]);
        $registrar = app(PermissionRegistrar::class);
        Permission::create(['name' => 'reports.*', 'guard_name' => 'api']);
        $registrar->setPermissionsTeamId(2);
        $this->user->givePermissionTo('posts.*');
        DB::table('model_has_permissions')->insert(['permission_id' => Permission::query()->where('name', 'reports.*')->value('id'), 'model_type' => BridgeUser::class, 'model_id' => $this->user->id, 'team_id' => 1]);
        $registrar->setPermissionsTeamId(1);
        $teamOne = PermissionSet::load(BridgeUser::query()->findOrFail($this->user->id));
        expect($teamOne->allows('posts.edit'))->toBeFalse()
            ->and($teamOne->allows('reports.view'))->toBeFalse()
            ->and(PermissionSet::load(BridgeUser::query()->findOrFail($this->user->id), 'api')->allows('reports.view'))->toBeTrue();
        $registrar->setPermissionsTeamId(2);
        expect(PermissionSet::load(BridgeUser::query()->findOrFail($this->user->id))->allows('posts.edit'))->toBeTrue();
    });

    it('asks the gate for listed codes only, and has allow-all and none', function (): void {
        Gate::before(static fn (BridgeUser $user, string $ability): ?bool => $ability === 'admin.everything' ? true : null);
        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $set = PermissionSet::viaGate($this->user, ['items.view', 'admin.everything', 'items.delete', 'items.view']);
        expect($set->names())->toBe(['admin.everything', 'items.view'])
            ->and($set->allows('items.edit'))->toBeFalse()
            ->and(PermissionSet::allowAll()->allows('anything'))->toBeTrue()
            ->and(PermissionSet::allowAll()->isAllowAll())->toBeTrue()
            ->and(PermissionSet::none()->allows('items.view'))->toBeFalse()
            ->and(fn () => PermissionSet::load(new BridgePost))->toThrow(InvalidArgumentException::class);
    });
});

describe('TagsField', function (): void {
    beforeEach(function (): void {
        $this->app->register(TagsServiceProvider::class);
        $this->app->register(TranslatableServiceProvider::class);
        bridgeStub('laravel-tags', 'create_tag_tables.php.stub');
        BridgePost::query()->insert([['id' => 1, 'team_id' => 10], ['id' => 2, 'team_id' => 10], ['id' => 3, 'team_id' => 20]]);
        $this->post = static fn (int $id): BridgePost => BridgePost::query()->findOrFail($id);
        $this->topics = TagsField::make('en')->ofType('team-10:topics');
        $this->reach = static fn (int $id) => Scopes::reach(new class implements Scope
        {
            public function reach(Key $key): mixed
            {
                return BridgePost::query()->where('team_id', 10)->find($key->value);
            }

            public function reachMany(array $keys): iterable
            {
                return [];
            }
        }, Key::of($id));
        ($this->post)(1)->attachTags(['Laravel', 'Rust'], 'team-10:topics');
        ($this->post)(1)->attachTags(['internal'], 'team-10:labels');
        ($this->post)(3)->attachTags(['Secret project'], 'team-20:topics');
    });

    it('shows the model’s tags of its namespace and suggests only what the scope allows', function (): void {
        $reach = $this->reach;
        expect($this->topics->value(($this->post)(1)))->toBe(['Laravel', 'Rust'])
            ->and($this->topics->value(($this->post)(2)))->toBe([])
            ->and($this->topics->suggestions(TagScope::none(), 10))->toBe([])
            ->and($this->topics->suggestions(TagScope::wholeNamespace(), 10))->toBe(['Laravel', 'Rust'])
            ->and($this->topics->suggestions(TagScope::wholeNamespace(), 1))->toBe(['Laravel'])
            ->and($this->topics->suggestions(TagScope::attachedTo($reach(1)), 10))->toBe(['Laravel', 'Rust'])
            ->and($reach(3))->toBeNull()
            ->and(TagsField::make('uk')->ofType('team-10:topics')->value(($this->post)(1)))->toBe([]);
    });

    it('replaces the namespace’s tags with the cleaned value, keeping the others', function (): void {
        $field = Field::tags('topics');
        $this->topics->save($field, ['topics' => ['  Rust ', 'Vue', 'Vue', 'laravel']], ($this->reach)(1));
        // `laravel` is the slug of the attached `Laravel`: the library's lookup reuses that tag.
        expect($this->topics->value(($this->post)(1)))->toBe(['Laravel', 'Rust', 'Vue'])
            ->and(TagsField::make('en')->ofType('team-10:labels')->value(($this->post)(1)))->toBe(['internal'])
            // The other team's namespace got no tag.
            ->and(Tag::query()->where('type', 'team-20:topics')->count())->toBe(1);
        // Absent, or a field a save does not write: nothing written.
        $this->topics->save($field, [], ($this->reach)(1));
        $denied = Form::make('posts.edit', '/_xk/form/posts.edit')->field(Field::tags('topics')->can('posts.tag'))->authorize([])->fieldNamed('topics');
        foreach ([
            Field::tags('topics')->readonlyUnless(false),
            Field::tags('topics')->disabled(),
            Field::tags('topics')->visible(false),
            Field::tags('topics')->visibleIf(false),
            Field::tags('topics')->can('posts.tag'),
            $denied,
        ] as $unwritten) {
            $this->topics->save($unwritten, ['topics' => []], ($this->reach)(1));
        }
        expect($this->topics->value(($this->post)(1)))->toBe(['Laravel', 'Rust', 'Vue'])
            ->and(fn () => $this->topics->save(Field::textList('topics'), ['topics' => []], ($this->reach)(1)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => TagsField::make("en'), ('x"))->toThrow(InvalidArgumentException::class);
    });

    it('accepts attached names on a closed field and refuses a bad value with nothing written', function (): void {
        $closed = Field::tags('topics')->suggestions(['Vue'])->onlySuggestions();
        $this->topics->save($closed, ['topics' => ['Rust', 'Vue']], ($this->reach)(1));
        expect($this->topics->value(($this->post)(1)))->toBe(['Rust', 'Vue']);
        $refusal = function (array $value) use ($closed): array {
            try {
                $this->topics->save($closed, ['topics' => $value], ($this->reach)(1));
            } catch (HttpResponseException $exception) {
                return [$exception->getResponse()->getStatusCode(), json_decode((string) $exception->getResponse()->getContent(), true)];
            }

            return [];
        };
        expect($refusal(['Go']))->toBe([422, ['errors' => ['topics.0' => ['Is not one of the offered labels.']]]])
            ->and($refusal(['Rust', "bad\u{0007}"]))->toBe([422, ['errors' => ['topics.1' => ['Must not hold control characters.']]]])
            ->and($this->topics->value(($this->post)(1)))->toBe(['Rust', 'Vue'])
            ->and(Tag::query()->where('type', 'team-10:topics')->count())->toBe(3);
    });

    it('keeps attached tags it does not show', function (): void {
        $hidden = Tag::query()->create(['name' => ['de' => 'Nur deutsch'], 'type' => 'team-10:topics']);
        ($this->post)(1)->tags()->attach($hidden->id);
        expect($this->topics->value(($this->post)(1)))->toBe(['Laravel', 'Rust']);
        $this->topics->save(Field::tags('topics'), ['topics' => ['Rust']], ($this->reach)(1));
        expect(($this->post)(1)->tags()->pluck('tags.id')->all())->toContain($hidden->id)
            ->and($this->topics->value(($this->post)(1)))->toBe(['Rust']);
    });
});

describe('Translatable', function (): void {
    beforeEach(function (): void {
        $this->app->register(TranslatableServiceProvider::class);
        $this->post = BridgePost::query()->create(['team_id' => 10, 'title' => ['en' => 'Hello', 'uk' => 'Привіт', 'de' => 'Hallo']]);
    });

    it('shows the field’s locales without fallback and applies sent translations', function (): void {
        $field = Field::text('title')->translatable(['en', 'uk', 'pl']);
        expect(json_decode((string) json_encode(Translatable::value($this->post, 'title', $field)), true))->toBe(['en' => 'Hello', 'uk' => 'Привіт', 'pl' => '']);
        Translatable::apply($this->post, 'title', Translations::sent($field, ['title' => (object) ['uk' => '', 'pl' => 'Cześć', 'de' => 'Ignored']]));
        $this->post->save();
        expect(BridgePost::query()->findOrFail($this->post->id)->getTranslations('title'))->toBe(['en' => 'Hello', 'de' => 'Hallo', 'pl' => 'Cześć']);
        // Not sent: nothing written.
        Translatable::apply($this->post, 'title', Translations::sent($field, []));
        expect($this->post->isDirty())->toBeFalse()
            ->and(fn () => Translatable::value(new BridgeUser, 'title', $field))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Translatable::apply($this->post, 'team_id', null))->toThrow(InvalidArgumentException::class);
    });
});
