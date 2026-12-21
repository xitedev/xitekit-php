<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Columns;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * `php artisan xitekit:columns App\Models\Product`: writes `enum ProductColumn: string` with a
 * case per column of the model's table, so builders take `ProductColumn::Name` instead of
 * `'name'` (IDE completion, rename refactoring, static analysis). `--all` takes every model that
 * has an enum already, `--check` writes nothing and fails when an enum differs from its table,
 * `--force` replaces an existing enum and keeps its `#[Virtual]` cases.
 */
final class ColumnsCommand extends Command
{
    protected $signature = 'xitekit:columns {models?* : model classes (App\Models\ may be left out)}
        {--all : every model that has a column enum}
        {--check : fail when an enum differs from its table; write nothing}
        {--force : replace existing enums, keeping their #[Virtual] cases}';

    protected $description = 'Generate or check the column enums of models';

    /** @var list<string> files of the folder that are no `#[ColumnsOf]` enum */
    private array $skipped = [];

    public function handle(): int
    {
        $this->skipped = [];
        $path = Config::get('xitekit.columns.path');
        $directory = is_string($path) && $path !== '' ? $path : app_path('Xitekit/Columns');
        $configured = Config::get('xitekit.columns.namespace');
        $namespace = is_string($configured) && $configured !== '' ? $configured : 'App\\Xitekit\\Columns';
        try {
            $models = $this->models($directory, $namespace);
        } catch (InvalidArgumentException $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }
        foreach ($this->skipped as $file) {
            $this->components->warn("{$file} has no #[ColumnsOf(Model::class)] enum: skipped.");
        }
        if ($models === [] && $this->skipped === []) {
            $this->components->error('Name a model, or pass --all once an enum exists.');

            return self::FAILURE;
        }
        $failed = false;
        foreach ($models as $model) {
            try {
                $enum = ColumnEnum::of($model, $namespace, $directory);
            } catch (InvalidArgumentException $error) {
                $this->components->error($error->getMessage());
                $failed = true;

                continue;
            }
            $failed = ($this->option('check') ? ! $this->check($enum) : ! $this->write($enum)) || $failed;
        }

        return $failed || ($this->option('check') && $this->skipped !== []) ? self::FAILURE : self::SUCCESS;
    }

    private function check(ColumnEnum $enum): bool
    {
        if ($enum->written === null) {
            $this->components->error("{$enum->class}: no enum; run xitekit:columns {$enum->model}");

            return false;
        }
        [$missing, $stale] = $enum->drift();
        if ($missing === [] && $stale === []) {
            $this->components->info("{$enum->class} is current.");

            return true;
        }
        $this->components->error(sprintf(
            '%s differs from its table: missing [%s], not columns [%s]; run xitekit:columns --force %s',
            $enum->class,
            implode(', ', $missing),
            implode(', ', $stale),
            $enum->model,
        ));

        return false;
    }

    private function write(ColumnEnum $enum): bool
    {
        if ($enum->file && ! $this->option('force')) {
            $this->components->error("{$enum->path} exists; pass --force to replace it (#[Virtual] cases are kept).");

            return false;
        }
        if ($enum->file && $enum->written === null) {
            $this->components->error("{$enum->path} is not a column enum of {$enum->model} (#[ColumnsOf]); left untouched.");

            return false;
        }
        $directory = dirname($enum->path);
        if ((! is_dir($directory) && ! mkdir($directory, 0o755, true) && ! is_dir($directory))
            || file_put_contents($enum->path, $enum->source(), LOCK_EX) === false) {
            $this->components->error("{$enum->path} could not be written.");

            return false;
        }
        $this->components->info("{$enum->class} written.");

        return true;
    }

    /**
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private function models(string $directory, string $namespace): array
    {
        $models = [];
        if ($this->option('all')) {
            foreach (glob(rtrim($directory, '/').'/*Column.php') ?: [] as $file) {
                $model = ColumnEnum::modelOf($file);
                if ($model === null) {
                    // A file the command did not write: `--all --check` must not pass over it.
                    $this->skipped[] = $file;
                } else {
                    $models[] = $model;
                }
            }
        }
        foreach ($this->argument('models') as $name) {
            $name = ltrim($name, '\\');
            $class = class_exists($name) ? $name : 'App\\Models\\'.$name;
            if (! class_exists($class)) {
                throw new InvalidArgumentException("model `{$name}` not found");
            }
            $models[] = $class;
        }

        return array_values(array_unique($models));
    }
}
