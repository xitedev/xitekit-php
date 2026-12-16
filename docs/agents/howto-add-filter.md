# How to add a table filter

1. Build it with `Filter::text`, `Filter::select` (`->option(value, label)`),
   `Filter::selectEnum`, `Filter::boolean`, `Filter::dateRange`, `Filter::numberRange` …
   (`src/Core/Table/Filter.php`) and add it with `$table->filter(...)`.
2. A filter over a column the actor may not see, or over a masked column, is left out:
   gate it with `->can(...)` like its column; `Table::authorize()` resolves both.
3. Read the request with `Tables::query($request, $table)` (`src/Laravel/Tables.php`): it parses
   `filter[...]` against the filters this actor has, ignores unknown ones (reported in
   `meta.ignored`), and throws `InvalidTableQuery` (`422` to JSON clients) for invalid values
   (D41, D48).
4. Apply `TableQuery::filters` to the query with bound values, after the actor's scope. A
   `select` filter lists only values from the actor's own rows.
5. Tests: the typed state in `meta.filters`, the `422` of an invalid value, and that the filter
   is absent (and its parameter ignored) for an actor without the column.
