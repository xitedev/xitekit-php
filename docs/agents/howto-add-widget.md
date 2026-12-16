# How to add a dashboard widget

1. Build it with `Widget::stat`, `Widget::chart`, `Widget::table`, `Widget::list`,
   `Widget::progress` or their lazy forms (`Widget::lazyStat` …) in
   `src/Core/Dashboard/Widget.php`, gate it with `->can('ability')` and add it with
   `$dashboard->widget(...)`. Authorize the dashboard for the actor before rendering.
2. Compute figures in the actor's scope. A widget whose figures read a column the actor may not
   see or that is masked is left out (D167).
3. A lazy widget's `url` is a `GET` route that checks the same ability (bare `403`), the scope,
   and answers through `Answers::widget()` (stats, charts: exactly `Cache-Control: no-store`,
   passive) or `Answers::tableWidget()` (`src/Laravel/Answers.php`).
4. List every refreshed widget URL in `xitekit.idle.passive_paths`, so a refresh never keeps
   an idle session alive (D161, D244).
5. Tests: the widget is absent for an actor without the ability, its lazy URL answers `403`
   without it and `400` without `X-Xitekit`, and figures stay inside the scope
   (`tests/Feature/Cases/DashboardCasesTest.php` shows the case form).
