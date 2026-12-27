<?php

declare(strict_types=1);

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Xite\Xitekit\Core\ChangeLog\Origin;
use Xite\Xitekit\Laravel\ChangeLog\Origins;
use Xite\Xitekit\Laravel\Http\Middleware\ChangeLogOrigin;
use Xite\Xitekit\Laravel\Http\Middleware\HandleXitekitRequests;
use Xite\Xitekit\Laravel\Spatie\ChangeLog;
use Xite\Xitekit\Tests\Support\BridgeUser;
use Xite\Xitekit\Tests\Support\LoggedItem;
use Xite\Xitekit\Tests\Support\LooseLoggedItem;
use Xite\Xitekit\Tests\Support\LoudLoggedItem;
use Xite\Xitekit\Tests\Support\NamedLoggedItem;
use Xite\Xitekit\Tests\Support\Spec;
use Xite\Xitekit\Tests\Support\UnmappedLoggedItem;

/*
 * D249 items 1, 3 and 5 on the raw `activity_log` row: the case DSL seeds entries, so the write
 * side is checked here.
 */

final class ChangeLogWriteJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        LoggedItem::query()->create(['name' => 'From job', 'team_id' => 1]);
    }
}

/** @return list<array<string, mixed>> every `activity_log` row, JSON columns decoded */
function clRows(): array
{
    return DB::table('activity_log')->orderBy('id')->get()->map(static function (object $row): array {
        $row = (array) $row;
        foreach (['attribute_changes', 'properties'] as $column) {
            $row[$column] = $row[$column] === null ? null : json_decode((string) $row[$column], true, 512, JSON_THROW_ON_ERROR);
        }

        return $row;
    })->all();
}

/** The stored row, as JSON objects, as the spec's change-log schema reads it. */
function clValid(array $row): void
{
    $raw = (array) DB::table('activity_log')->where('id', $row['id'])->first();
    $value = (object) [
        ...$raw,
        'subject_id' => (string) $raw['subject_id'],
        'causer_id' => $raw['causer_id'] === null ? null : (string) $raw['causer_id'],
        'attribute_changes' => json_decode((string) $raw['attribute_changes'], false, 512, JSON_THROW_ON_ERROR),
        'properties' => json_decode((string) $raw['properties'], false, 512, JSON_THROW_ON_ERROR),
        'created_at' => str_replace(' ', 'T', (string) $raw['created_at']).'Z',
        'updated_at' => $raw['updated_at'] === null ? null : str_replace(' ', 'T', (string) $raw['updated_at']).'Z',
    ];
    expect(Spec::errors('change-log', null, $value))->toBe([]);
}

beforeEach(function (): void {
    $this->app->register(ActivitylogServiceProvider::class);
    (require dirname(__DIR__, 3).'/vendor/spatie/laravel-activitylog/database/migrations/create_activity_log_table.php.stub')->up();
    Schema::create('logged_items', function (Blueprint $table): void {
        $table->id();
        $table->integer('team_id');
        $table->string('name');
        $table->string('api_token')->nullable();
        $table->string('vault_code')->nullable();
        $table->string('internal_note')->nullable();
        $table->text('sealed')->nullable();
        $table->text('sealed_list')->nullable();
        $table->text('sealed_items')->nullable();
        $table->string('access_code')->nullable();
        $table->json('settings')->nullable();
        $table->json('meta')->nullable();
        $table->boolean('active')->default(true);
        $table->integer('views')->default(0);
        $table->timestamps();
    });
    Relation::morphMap(['logged_item' => LoggedItem::class]);
});

afterEach(fn () => Relation::morphMap([], false));

it('writes a created row without secrets, with origin and scope', function (): void {
    $item = LoggedItem::query()->create([
        'team_id' => 10, 'name' => 'Alpha', 'api_token' => 'leak-token-one', 'vault_code' => 'leak-vault-one',
        'internal_note' => 'leak-note-one', 'sealed' => 'leak-sealed-one', 'views' => 3,
        'sealed_list' => ['leak-list-one'], 'sealed_items' => ['leak-items-one'], 'access_code' => 'leak-code-one',
        'settings' => ['b' => 2, 'password' => 'leak-pass-one', 'a' => ['token' => 'leak-token-two', 'z' => 1]],
        'meta' => ['x' => 1],
    ]);

    $rows = clRows();
    expect($rows)->toHaveCount(1);
    $row = $rows[0];
    clValid($row);
    expect(json_encode($row))->not->toContain('leak-')
        ->and(json_encode(DB::table('activity_log')->get()))->not->toContain('leak-')
        ->and($row['subject_type'])->toBe('logged_item')
        ->and((string) $row['subject_id'])->toBe((string) $item->getKey())
        ->and($row['event'])->toBe('created')
        ->and($row['description'])->toBe('created')
        ->and($row['attribute_changes'])->toBe(['attributes' => ['id' => $item->getKey(), 'team_id' => 10, 'name' => 'Alpha', 'settings' => '{"a":{"z":1},"b":2}', 'active' => true]])
        ->and($row['properties'])->toBe(['xitekit' => ['v' => 1, 'origin' => 'system', 'secretChanged' => ['access_code', 'api_token', 'internal_note', 'sealed', 'sealed_items', 'sealed_list', 'vault_code'], 'scope' => ['team_id' => 10]]]);
});

it('keeps only changed attributes and lists a changed secret by name', function (): void {
    $item = LoggedItem::query()->create(['team_id' => 1, 'name' => 'Alpha', 'api_token' => 'leak-a']);
    $item->update(['name' => 'Beta', 'api_token' => 'leak-b']);
    $item->update(['views' => 9]);
    $item->update(['meta' => ['y' => 2]]);
    $item->touch();
    $item->update(['api_token' => 'leak-c']);

    $rows = clRows();
    expect($rows)->toHaveCount(3)
        ->and(json_encode($rows))->not->toContain('leak-');
    foreach ($rows as $row) {
        clValid($row);
    }
    expect($rows[1]['attribute_changes'])->toBe(['attributes' => ['name' => 'Beta'], 'old' => ['name' => 'Alpha']])
        ->and($rows[1]['properties']['xitekit']['secretChanged'])->toBe(['api_token'])
        ->and($rows[2]['attribute_changes'])->toBe(['attributes' => [], 'old' => []])
        ->and($rows[2]['properties']['xitekit']['secretChanged'])->toBe(['api_token']);
});

it('writes a deleted row with the old values', function (): void {
    $item = LoggedItem::query()->create(['team_id' => 4, 'name' => 'Gone', 'vault_code' => 'leak-v']);
    $item->delete();

    $row = clRows()[1];
    clValid($row);
    expect($row['event'])->toBe('deleted')
        ->and($row['attribute_changes'])->toHaveKey('old')->not->toHaveKey('attributes')
        ->and($row['attribute_changes']['old']['name'])->toBe('Gone')
        ->and($row['properties']['xitekit']['secretChanged'])->toBe(['vault_code'])
        ->and($row['properties']['xitekit']['scope'])->toBe(['team_id' => 4])
        ->and(json_encode($row))->not->toContain('leak-');
});

it('writes nothing when the write rolls back, and fails the write when the row cannot be written', function (): void {
    expect(fn () => DB::transaction(function (): void {
        LoggedItem::query()->create(['team_id' => 1, 'name' => 'Alpha']);
        throw new RuntimeException('after the write');
    }))->toThrow(RuntimeException::class);
    expect(clRows())->toBe([])->and(LoggedItem::query()->count())->toBe(0);

    Schema::drop('activity_log');
    expect(fn () => DB::transaction(fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'Beta'])))->toThrow(Exception::class)
        ->and(fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'Unwrapped']))->toThrow(Exception::class);
    expect(LoggedItem::query()->count())->toBe(0);
});

it('takes the origin from the route, never from the request', function (): void {
    Route::middleware(HandleXitekitRequests::class)->post('/cl/ui', fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'Ui'])->getKey());
    Route::middleware(ChangeLogOrigin::class.':api')->post('/cl/api', fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'Api'])->getKey());
    Route::post('/cl/plain', fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'Plain'])->getKey());
    $spoof = ['X-Xitekit' => '1', 'X-Xitekit-Origin' => 'mcp', 'Origin' => 'mcp'];

    $this->post('/cl/ui', ['origin' => 'mcp', 'xitekit' => ['origin' => 'mcp']], $spoof)->assertOk();
    $this->postJson('/cl/api', ['origin' => 'mcp'], $spoof)->assertOk();
    $this->postJson('/cl/plain?origin=mcp', [], $spoof)->assertOk();

    expect(array_map(static fn (array $row): string => $row['properties']['xitekit']['origin'], clRows()))->toBe(['ui', 'api', 'system'])
        ->and(Origins::current())->toBe(Origin::System);
});

it('logs console writes as console and a queued job under its dispatcher', function (): void {
    Artisan::command('cl:write', function (): void {
        LoggedItem::query()->create(['team_id' => 1, 'name' => 'Console']);
    });
    // What `php artisan` does before running a command.
    app(Kernel::class)->rerouteSymfonyCommandEvents();
    Artisan::call('cl:write');
    config(['queue.default' => 'sync']);
    Origins::run(Origin::Api, function (): void {
        ChangeLogWriteJob::dispatch();
    });
    ChangeLogWriteJob::dispatch();
    Origins::run(Origin::Mcp, fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'Mcp']));

    expect(array_map(static fn (array $row): string => $row['properties']['xitekit']['origin'], clRows()))->toBe(['console', 'api', 'system', 'mcp'])
        ->and(Origins::current())->toBe(Origin::System);
});

it('reads an unknown carried origin as queue', function (): void {
    config(['queue.default' => 'sync']);
    Origins::run(Origin::Ui, function (): void {
        $event = new JobProcessing('sync', new class extends Job implements Illuminate\Contracts\Queue\Job
        {
            public function getJobId(): string
            {
                return 'j';
            }

            public function getRawBody(): string
            {
                return json_encode(['xitekitChangeLogOrigin' => 'admin']);
            }

            public function attempts(): int
            {
                return 1;
            }
        });
        event($event);
        LoggedItem::query()->create(['team_id' => 1, 'name' => 'Queued']);
        event(new JobProcessed('sync', $event->job));
        LoggedItem::query()->create(['team_id' => 1, 'name' => 'After']);
    });

    expect(array_map(static fn (array $row): string => $row['properties']['xitekit']['origin'], clRows()))->toBe(['queue', 'ui']);
});

it('records a write that bypassed the model by the same rules', function (): void {
    $row = ChangeLog::record(LoggedItem::class, 42, 'updated', ['name' => 'A', 'api_token' => 'leak-1', 'views' => 1, 'updated_at' => 'x'], ['name' => 'B', 'api_token' => 'leak-2', 'views' => 2, 'updated_at' => 'y'], ['team_id' => 3]);
    expect($row)->not->toBeNull()
        ->and(ChangeLog::record(LoggedItem::class, 42, 'updated', ['name' => 'B'], ['name' => 'B']))->toBeNull();

    $stored = clRows();
    expect($stored)->toHaveCount(1);
    clValid($stored[0]);
    expect($stored[0]['subject_type'])->toBe('logged_item')
        ->and((string) $stored[0]['subject_id'])->toBe('42')
        ->and($stored[0]['attribute_changes'])->toBe(['old' => ['name' => 'A'], 'attributes' => ['name' => 'B']])
        ->and($stored[0]['properties']['xitekit'])->toBe(['v' => 1, 'origin' => 'system', 'secretChanged' => ['api_token'], 'scope' => ['team_id' => 3]])
        ->and(fn () => ChangeLog::record(LoggedItem::class, 1, 'Put on sale', [], []))->toThrow(InvalidArgumentException::class, 'event name');
});

it('records a write of an existing record once, by its own rules', function (): void {
    $item = LoggedItem::query()->create(['team_id' => 5, 'name' => 'Alpha', 'api_token' => 'leak-x']);
    ChangeLog::record(LoggedItem::class, $item->getKey(), 'updated', ['name' => 'Alpha', 'api_token' => 'leak-x'], ['name' => 'Beta', 'api_token' => 'leak-y'], ['team_id' => 6]);

    $row = clRows()[1];
    clValid($row);
    expect($row['properties']['xitekit'])->toBe(['v' => 1, 'origin' => 'system', 'secretChanged' => ['api_token'], 'scope' => ['team_id' => 6]])
        ->and(json_encode($row))->not->toContain('leak-')
        ->and(fn () => ChangeLog::record(LoggedItem::class, 1, 'created', [], ['name' => 'Z'], ['team_id' => ['leak']]))->toThrow(InvalidArgumentException::class, 'scope');
});

it('stores the event as the description, whatever the model says', function (): void {
    Relation::morphMap(['loud_item' => LoudLoggedItem::class]);
    LoudLoggedItem::query()->create(['team_id' => 1, 'name' => 'A', 'api_token' => 'leak-desc']);

    expect(clRows()[0]['description'])->toBe('created')
        ->and(json_encode(clRows()))->not->toContain('leak-');
});

it('refuses a model outside the morph map and buffered writes', function (): void {
    expect(fn () => UnmappedLoggedItem::query()->create(['team_id' => 1, 'name' => 'X']))->toThrow(LogicException::class, 'morphMap');
    config(['activitylog.buffer.enabled' => true]);
    expect(fn () => DB::transaction(fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'Y'])))->toThrow(LogicException::class, 'buffer')
        ->and(LoggedItem::query()->count())->toBe(0)
        ->and(fn () => ChangeLog::record(LoggedItem::class, 1, 'created', [], ['name' => 'Z']))->toThrow(LogicException::class, 'buffer');
});

it('refuses a causer stored by class name and a forged carried origin', function (): void {
    $user = new BridgeUser(['name' => 'Ada']);
    $user->id = 7;
    expect(fn () => ChangeLog::withCauser($user, fn () => DB::transaction(fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'X']))))->toThrow(LogicException::class, 'morph name')
        ->and(LoggedItem::query()->count())->toBe(0);

    $forged = new class extends Job implements Illuminate\Contracts\Queue\Job
    {
        public function getJobId(): string
        {
            return 'j';
        }

        public function getRawBody(): string
        {
            return json_encode(['uuid' => 'u-1', 'xitekitChangeLogOrigin' => 'mcp.'.hash_hmac('sha256', 'mcp', 'guess')]);
        }

        public function attempts(): int
        {
            return 1;
        }
    };
    event(new JobProcessing('sync', $forged));
    LoggedItem::query()->create(['team_id' => 1, 'name' => 'Forged']);
    event(new JobProcessed('sync', $forged));

    expect(clRows()[0]['properties']['xitekit']['origin'])->toBe('queue');
});

it('records an own event with sides, a one-side change and a note', function (): void {
    $item = LoggedItem::query()->create(['team_id' => 10, 'name' => 'Alpha', 'api_token' => 'leak-tok']);
    ChangeLog::record(LoggedItem::class, $item->getKey(), 'published', ['name' => 'Alpha'], ['name' => 'Beta'], ['team_id' => 10]);
    ChangeLog::record(LoggedItem::class, $item->getKey(), 'listed', [], ['status' => 'listed'], ['team_id' => 10]);
    ChangeLog::record(LoggedItem::class, $item->getKey(), 'price_checked', [], [], ['team_id' => 10]);
    ChangeLog::record(LoggedItem::class, $item->getKey(), 'archived', [], ['meta' => ['x' => 1]], ['team_id' => 10]);
    ChangeLog::record(LoggedItem::class, $item->getKey(), 'key_rotated', ['api_token' => 'leak-a'], ['api_token' => 'leak-b'], ['team_id' => 10]);

    $rows = array_values(array_filter(clRows(), static fn (array $row): bool => $row['event'] !== 'created'));
    expect($rows)->toHaveCount(5);
    foreach ($rows as $row) {
        clValid($row);
        expect($row['description'])->toBe($row['event']);
    }
    expect(json_encode($rows))->not->toContain('leak-')
        ->and($rows[0]['event'])->toBe('published')
        ->and($rows[0]['attribute_changes'])->toBe(['old' => ['name' => 'Alpha'], 'attributes' => ['name' => 'Beta']])
        ->and($rows[1]['event'])->toBe('listed')
        ->and($rows[1]['attribute_changes'])->toBe(['attributes' => ['status' => 'listed']])
        ->and($rows[2]['event'])->toBe('price_checked')
        ->and($rows[2]['attribute_changes'])->toBe([])
        ->and($rows[3]['event'])->toBe('archived')
        ->and($rows[3]['attribute_changes'])->toBe([])
        ->and($rows[4]['event'])->toBe('key_rotated')
        ->and($rows[4]['attribute_changes'])->toBe([])
        ->and($rows[4]['properties']['xitekit']['secretChanged'])->toBe(['api_token']);
    foreach (['Put on sale', "published\n", 'Published', '', '1st'] as $event) {
        expect(fn () => ChangeLog::record(LoggedItem::class, 1, $event, [], []))->toThrow(InvalidArgumentException::class, 'event name');
    }
});

it('writes a named log and refuses a log name outside the pattern', function (): void {
    Relation::morphMap(['named_item' => NamedLoggedItem::class]);
    NamedLoggedItem::query()->create(['team_id' => 1, 'name' => 'Named']);
    ChangeLog::record(NamedLoggedItem::class, 9, 'published', [], [], ['team_id' => 1]);

    expect(array_column(clRows(), 'log_name'))->toBe(['items', 'items'])
        ->and(fn () => ChangeLog::declaration(LooseLoggedItem::class))->toThrow(InvalidArgumentException::class, 'log name')
        ->and(fn () => LooseLoggedItem::query()->create(['team_id' => 1, 'name' => 'Loose']))->toThrow(InvalidArgumentException::class, 'log name')
        ->and(NamedLoggedItem::query()->count())->toBe(1);
});

it('names the token user as causer only around the call', function (): void {
    $user = new BridgeUser(['name' => 'Ada']);
    $user->id = 7;
    Relation::morphMap(['logged_item' => LoggedItem::class, 'bridge_user' => BridgeUser::class]);
    ChangeLog::withCauser($user, fn () => LoggedItem::query()->create(['team_id' => 1, 'name' => 'Mcp']));
    LoggedItem::query()->create(['team_id' => 1, 'name' => 'Nobody']);

    $rows = clRows();
    expect([$rows[0]['causer_type'], (string) $rows[0]['causer_id']])->toBe(['bridge_user', '7'])
        ->and($rows[1]['causer_id'])->toBeNull();
});
