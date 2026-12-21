# Typed column names

Builders take names as text: `Column::text('name')`. A typo or a renamed column surfaces only at
run time. Every name parameter also takes a case of a string-backed enum, which the IDE completes
and renames with the column and static analysis follows. The wire is the same: the builder sends
the case's value, and every check (`see`, masking, `sensitive`, secret names) runs as for text.

## Generate the enums

```sh
php artisan xitekit:columns App\\Models\\Product        # writes app/Xitekit/Columns/ProductColumn.php
php artisan xitekit:columns Product Order              # App\Models\ may be left out
```

```php
#[ColumnsOf(Product::class)]
enum ProductColumn: string
{
    case Id = 'id';
    case Name = 'name';
    case UnitPrice = 'unit_price';

    #[Virtual]
    case FullName = 'full_name';
}
```

Cases come from the columns of the model's table, in table order, named in PascalCase
(`class` becomes `ClassName`). Add hand-written names that are not columns (computed or relation
cells) as cases marked `#[Virtual]`.

```php
Table::make('products')
    ->column(Column::text(ProductColumn::Name)->sortable(), Column::text(ProductColumn::UnitPrice))
    ->filter(Filter::text(ProductColumn::Name))
    ->sort('-created_at', ProductColumn::Name, ProductColumn::CreatedAt);
```

Text keeps working everywhere. Enum cases and text can be mixed. A sort default given as a case
sorts by it ascending. Write `'-name'` for descending.

## Keep them current

- `--check` writes nothing and fails when an enum misses a column or lists a value that is no
  longer one (`#[Virtual]` cases are ignored).
- `--all` takes every model that has an enum in the folder (use it with `--check` or
  `--force`). A `*Column.php` file there without `#[ColumnsOf(Model::class)]` fails `--check`.
- `--force` replaces an enum and keeps its `#[Virtual]` cases; any other hand edit (methods,
  docblocks, unmarked cases) is replaced. A file that is no column enum is never replaced.
- Without `--force`, an existing file is not touched.
- The files are parsed, never loaded, so a check right after `--force` reads the new file.

Run the check in a test, after the migrations:

```php
it('keeps the column enums current', function (): void {
    $this->artisan('xitekit:columns', ['--all' => true, '--check' => true])->assertSuccessful();
});
```

Configure the folder and namespace in `config/xitekit.php` (`columns.path`, default
`app/Xitekit/Columns`; `columns.namespace`, default `App\Xitekit\Columns`). Keep them in step
with your autoloader: the namespace must be the one Composer maps to the folder.

## Limits

- Only columns whose names are xitekit names (`^[A-Za-z_][A-Za-z0-9_]*$`) get a case.
- There is no PHPStan rule for string literals: the builders do not know the model of a table,
  so the enums are the checked path.
