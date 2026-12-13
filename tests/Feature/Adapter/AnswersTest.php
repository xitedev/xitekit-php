<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\User;
use Xite\Xitekit\Core\Chart\ChartData;
use Xite\Xitekit\Core\Chart\ChartKind;
use Xite\Xitekit\Core\Chart\ChartWidgetResponse;
use Xite\Xitekit\Core\Dashboard\StatContent;
use Xite\Xitekit\Core\Dashboard\TableWidgetResponse;
use Xite\Xitekit\Core\Table\Cell;
use Xite\Xitekit\Core\Table\Column;
use Xite\Xitekit\Core\Table\Row;
use Xite\Xitekit\Core\Table\Table;
use Xite\Xitekit\Core\Table\TableData;
use Xite\Xitekit\Core\Table\TableQuery;
use Xite\Xitekit\Laravel\Answers;
use Xite\Xitekit\Tests\Support\AdapterApp;

beforeEach(function (): void {
    // No passive path listed: only the answer itself keeps the session idle.
    config()->set('xitekit.idle', ['minutes' => 30, 'login' => '/login', 'passive_paths' => []]);
    AdapterApp::install();
    Route::middleware('web')->get('/sign-in', function () {
        Auth::login((new User)->forceFill(['id' => 1]));

        return response('signed in');
    });
    Route::middleware('web')->get('/_xk/stat', fn (Request $request) => Answers::widget($request, StatContent::number(4)));
    Route::middleware('web')->get('/_xk/chart', fn (Request $request) => Answers::widget($request, ChartWidgetResponse::of(
        ChartKind::Bar, ChartData::categories(['draft'])->values('items', 'Items', [4]),
    )));
    Route::middleware('web')->get('/_xk/recent', function () {
        $table = Table::make('admin.dashboard.recent')->endpoint('/_xk/table/admin.dashboard.recent')->column(Column::text('name'))->perPage(5);

        return Answers::tableWidget(TableWidgetResponse::of($table, TableData::of([Row::of(7)->cell('name', Cell::of('Theta Rig'))], TableQuery::firstPage($table)->meta(1))));
    });
    Route::middleware('web')->get('/refused', fn () => Answers::refusal(404));
    Route::middleware('web')->get('/forbidden', fn () => Answers::refusal(403));
    Route::middleware('web')->post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();

        return Answers::signedOut('/login');
    });
    $this->json = ['X-Xitekit' => '1', 'Accept' => 'application/json'];
    $this->travelTo('2026-01-05 10:00:00');
    $this->get('/sign-in')->assertOk();
});

it('answers widget figures exactly no-store and passive', function (): void {
    $this->travel(20)->minutes();
    $this->get('/_xk/stat', $this->json)->assertOk()->assertExactJson(['value' => 4])->assertHeader('Cache-Control', 'no-store');
    $this->get('/_xk/chart', $this->json)->assertOk()->assertHeader('Cache-Control', 'no-store')
        ->assertExactJson(['labels' => ['draft'], 'series' => [['key' => 'items', 'label' => 'Items', 'values' => [4]]]]);
    // 31 minutes after the sign-in the refreshes above did not keep the session.
    $this->travel(11)->minutes();
    $this->get('/_xk/stat', $this->json)->assertUnauthorized();
});

it('answers a table widget no-store and not passive', function (): void {
    $this->travel(20)->minutes();
    $answer = $this->get('/_xk/recent', $this->json)->assertOk()->assertHeader('Cache-Control', 'no-store');
    expect($answer->json('data.rows.0'))->toBe(['key' => 7, 'cells' => ['name' => ['v' => 'Theta Rig']]])
        ->and($answer->json('table.id'))->toBe('admin.dashboard.recent');
    // Paging a table is the actor's own action: it keeps the session.
    $this->travel(20)->minutes();
    $this->get('/_xk/recent', $this->json)->assertOk();
});

it('refuses bare: no body, no type, exactly no-store', function (): void {
    $answer = $this->get('/refused')->assertNotFound()->assertHeader('Cache-Control', 'no-store')->assertHeaderMissing('Content-Type');
    $this->get('/forbidden')->assertForbidden()->assertHeader('Cache-Control', 'no-store')->assertHeaderMissing('Content-Type');
    expect($answer->getContent())->toBe('')
        ->and(fn () => Answers::refusal(500))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Answers::refusal(404)->setContent('{"message":"Not Found"}'))->toThrow(InvalidArgumentException::class);
});

it('signs out with a cleared cache and history, never to another origin', function (): void {
    $this->post('/logout', [], ['X-Inertia' => 'true', 'Sec-Fetch-Site' => 'same-origin'])
        ->assertStatus(303)->assertHeader('Location', '/login')->assertHeader('Clear-Site-Data', '"cache"');
    expect(session('inertia.clear_history'))->toBeTrue();
    foreach (['https://evil.example/login', '//evil.example', '/a/../b', 'login'] as $target) {
        expect(fn () => Answers::signedOut($target))->toThrow(InvalidArgumentException::class);
    }
});
