# How to add a form field

1. Build it with a `Field` constructor in `src/Core/Form/Field.php` (`Field::text`,
   `Field::select`, `Field::asyncSelect`, `Field::money`, `Field::phone`, `Field::file`,
   `Field::group`, `Field::repeater` …) and add it to the form with `$form->field(...)`.
2. Gate it: `->can('items.internal.edit')` hides it from actors without the ability (absent from
   the schema, its value never loaded, a sent value ignored on save); `readonly` keeps it
   visible but unwritable. Authorize the form for the actor (`$form->authorize(...)`) before
   it is sent.
3. Load: `Forms::load($request, $scope)` reaches the record through the scope; set values with
   `$form->value(name, value)` for the fields the actor sees (a value of a gated field is
   never sent; masked values are never filled raw).
4. Save: read the body with `Forms::save($request)`, validate the visible, writable fields only,
   and write through the scope. Hidden and read-only fields keep their stored value.
5. Options (`asyncSelect`): serve `GET {endpoint}/options/{name}` with `Forms::options()` and
   `ModelOptions` (`src/Laravel/ModelOptions.php`); the same scope applies to the selected value
   on save.
6. Tests: a feature test that the field is absent for an actor without the ability, that a sent
   value for it is ignored, and that an out-of-scope option value is refused (`422`).

Secret-looking names (`password`, `token`, `api_key` …) fail the build unless the field is a
password field or masked; see `src/Core/Form/Field.php` and xitekit-spec `docs/security.md`.
