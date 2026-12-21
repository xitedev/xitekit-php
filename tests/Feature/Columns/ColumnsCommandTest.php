<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Xite\Xitekit\Tests\Support\ColumnsProduct;

/*
 * XIT-571: `xitekit:columns` writes a string-backed enum per model table, `--check` fails on
 * drift, `--force` keeps `#[Virtual]` cases. Each test uses its own namespace: an enum, once
 * loaded, stays loaded.
 */

beforeEach(function (): void {
    Schema::create('col_products', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('class')->nullable();
        $table->decimal('unit_price')->nullable();
        $table->timestamps();
    });
    $this->dir = sys_get_temp_dir().'/xk-columns-'.bin2hex(random_bytes(6));
    $this->namespace = 'XkColumns\\T'.bin2hex(random_bytes(6));
    config(['xitekit.columns.path' => $this->dir, 'xitekit.columns.namespace' => $this->namespace]);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    is_dir($this->dir) && rmdir($this->dir);
});

it('writes an enum with a case per column', function (): void {
    $this->artisan('xitekit:columns', ['models' => [ColumnsProduct::class]])->assertSuccessful();

    $source = (string) file_get_contents($this->dir.'/ColumnsProductColumn.php');
    expect($source)->toContain("namespace {$this->namespace};")
        ->toContain('#[ColumnsOf(\\Xite\\Xitekit\\Tests\\Support\\ColumnsProduct::class)]')
        ->toContain('enum ColumnsProductColumn: string')
        ->toContain("case Id = 'id';")
        ->toContain("case Name = 'name';")
        ->toContain("case ClassName = 'class';")
        ->toContain("case UnitPrice = 'unit_price';")
        ->toContain("case CreatedAt = 'created_at';");

    require $this->dir.'/ColumnsProductColumn.php';
    $enum = $this->namespace.'\\ColumnsProductColumn';
    expect(array_map(static fn (BackedEnum $case): string|int => $case->value, $enum::cases()))
        ->toBe(['id', 'name', 'class', 'unit_price', 'created_at', 'updated_at']);
});

it('refuses to replace an enum without --force', function (): void {
    $this->artisan('xitekit:columns', ['models' => [ColumnsProduct::class]])->assertSuccessful();
    $this->artisan('xitekit:columns', ['models' => [ColumnsProduct::class]])->assertFailed();
});

it('fails --check after a column is added, and passes after --force', function (): void {
    $this->artisan('xitekit:columns', ['models' => [ColumnsProduct::class]])->assertSuccessful();
    $this->artisan('xitekit:columns', ['models' => [ColumnsProduct::class], '--check' => true])->assertSuccessful();

    Schema::table('col_products', function (Blueprint $table): void {
        $table->string('sku')->nullable();
    });

    $this->artisan('xitekit:columns', ['--all' => true, '--check' => true])
        ->expectsOutputToContain('missing [sku]')
        ->assertFailed();
    $this->artisan('xitekit:columns', ['--all' => true, '--force' => true])->assertSuccessful();
    $this->artisan('xitekit:columns', ['--all' => true, '--check' => true])->assertSuccessful();
});

it('leaves a file that is no column enum alone, even with --force', function (): void {
    mkdir($this->dir);
    file_put_contents($this->dir.'/ColumnsProductColumn.php', "<?php\n\nfinal class ColumnsProductColumn {}\n");

    $this->artisan('xitekit:columns', ['models' => [ColumnsProduct::class], '--force' => true])->assertFailed();
    $this->artisan('xitekit:columns', ['--all' => true, '--check' => true])->assertFailed();
    expect(file_get_contents($this->dir.'/ColumnsProductColumn.php'))->toBe("<?php\n\nfinal class ColumnsProductColumn {}\n");
});

it('keeps virtual cases on --force and ignores them in --check', function (): void {
    mkdir($this->dir);
    file_put_contents($this->dir.'/ColumnsProductColumn.php', <<<PHP
        <?php

        namespace {$this->namespace};

        use Xite\\Xitekit\\Laravel\\Columns\\ColumnsOf;
        use Xite\\Xitekit\\Laravel\\Columns\\Virtual;
        use Xite\\Xitekit\\Tests\\Support\\ColumnsProduct;

        #[ColumnsOf(ColumnsProduct::class)]
        enum ColumnsProductColumn: string
        {
            case Id = 'id';
            case Gone = 'gone';

            #[Virtual]
            case FullName = 'full_name';

            #[Virtual]
            case Title = 'name';
        }
        PHP);

    $this->artisan('xitekit:columns', ['models' => [ColumnsProduct::class], '--check' => true])
        ->expectsOutputToContain('not columns [gone]')
        ->assertFailed();
    $this->artisan('xitekit:columns', ['--all' => true, '--force' => true])->assertSuccessful();

    $source = (string) file_get_contents($this->dir.'/ColumnsProductColumn.php');
    expect($source)->toContain("#[Virtual]\n    case FullName = 'full_name';")
        ->not->toContain("'gone'")
        ->not->toContain("case Name = 'name';")
        ->toContain("case Title = 'name';")
        ->toContain('#[ColumnsOf(\\Xite\\Xitekit\\Tests\\Support\\ColumnsProduct::class)]');
    $this->artisan('xitekit:columns', ['--all' => true, '--check' => true])->assertSuccessful();
});

it('fails --check for a model without an enum and for an unknown model', function (): void {
    $this->artisan('xitekit:columns', ['models' => [ColumnsProduct::class], '--check' => true])->assertFailed();
    $this->artisan('xitekit:columns', ['models' => ['NoSuchModel']])->assertFailed();
    $this->artisan('xitekit:columns')->assertFailed();
});
