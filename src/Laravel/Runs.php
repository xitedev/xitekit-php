<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use LogicException;
use Xite\Xitekit\Core\Table\RunId;
use Xite\Xitekit\Core\Table\RunProgress;

/**
 * The runs of bulk actions, bound to the actor and the login session that started them (D82,
 * D132): kept in the session with the actor (guard user class and auth identifier), so a poll
 * or a channel of another actor, another login session or an unknown id finds nothing. Answer
 * that alike: a bare `404` on the poll and a bare `403` on the channel. The provider forgets
 * every run at each sign-in and sign-out, so a login session never inherits runs of an earlier
 * one on the same cookie. At most {@see MAX} runs are kept; the oldest goes first.
 *
 * A foreground run keeps its progress here. A queued run cannot write the user's session: keep
 * its progress in the app's own store by run id, and use {@see owns()} as the gate in front of
 * it.
 *
 * ```php
 * // POST {endpoint}/actions/{key}, after the run:
 * $id = Runs::start($request, 'items', RunProgress::of($done, $total, $failed, true));
 * // GET {endpoint}/actions/runs/{runId}:
 * $progress = Runs::progress($request, 'items', Calls::runId($request, $table, $run)) ?? abort(404);
 * // the broadcasting auth route, behind the `xitekit.run-channels` middleware:
 * Broadcast::routes(['middleware' => ['web', 'auth', 'xitekit.run-channels']]);
 * Broadcast::channel('xk.run.{run}', fn ($user, string $run) => Runs::ownsChannel(request(), (string) request()->input('channel_name')));
 * ```
 *
 * Always check the wire name (`channel_name` as sent): Laravel's broadcaster strips
 * `presence-`, `private-` and `private-encrypted-` before it matches `xk.run.{run}`.
 */
final class Runs
{
    public const int MAX = 32;

    private const string SESSION = 'xitekit.runs';

    private function __construct() {}

    /**
     * A new run of table `$table` with a fresh random id, kept for the signed-in actor in this
     * login session.
     *
     * @throws LogicException without a session or a signed-in actor
     */
    public static function start(Request $request, string $table, RunProgress $progress): RunId
    {
        $id = RunId::random();
        self::keep($request, $table, $id, $progress);

        return $id;
    }

    /**
     * Updates the progress of a run this actor started in this login session.
     *
     * @throws LogicException without a session or a signed-in actor, or for a run that is not theirs
     */
    public static function update(Request $request, string $table, RunId $id, RunProgress $progress): void
    {
        if (self::progress($request, $table, $id) === null) {
            throw new LogicException('not a run of this actor in this session');
        }
        self::keep($request, $table, $id, $progress);
    }

    /** The progress of run `$id` of table `$table`, when this actor started it in this login session. */
    public static function progress(Request $request, string $table, RunId $id): ?RunProgress
    {
        $run = self::find($request, $id);
        if ($run === null || $run['table'] !== $table) {
            return null;
        }

        return RunProgress::of($run['done'], $run['total'], $run['failed'], $run['finished']);
    }

    /** Whether this actor started run `$id` in this login session (of any table). */
    public static function owns(Request $request, RunId $id): bool
    {
        return self::find($request, $id) !== null;
    }

    /**
     * Whether the wire channel name `$channel` is exactly `private-xk.run.{runId}` of a run
     * this actor started in this login session: every other name (`presence-`, public, a
     * suffix, an unknown id, someone else's run) is refused. `$stillAllowed` is asked only
     * after that holds (D82 item 4: the run not expired, its table still allowed).
     *
     * @param  (Closure(RunId): bool)|null  $stillAllowed
     */
    public static function ownsChannel(Request $request, string $channel, ?Closure $stillAllowed = null): bool
    {
        $id = RunId::fromChannel($channel);

        return $id !== null && self::owns($request, $id) && ($stillAllowed === null || $stillAllowed($id) === true);
    }

    /** Forgets run `$id` of this actor, or every run of this session without an id. */
    public static function forget(Request $request, ?RunId $id = null): void
    {
        if (! $request->hasSession()) {
            return;
        }
        if ($id === null) {
            $request->session()->forget(self::SESSION);

            return;
        }
        if (self::owns($request, $id)) {
            $runs = self::all($request);
            unset($runs[$id->value]);
            $request->session()->put(self::SESSION, $runs);
        }
    }

    /**
     * Forgets every run of the session (the provider calls it at each sign-in and sign-out).
     *
     * @internal
     */
    public static function forgetAll(Session $session): void
    {
        $session->forget(self::SESSION);
    }

    private static function keep(Request $request, string $table, RunId $id, RunProgress $progress): void
    {
        $actor = self::actor($request) ?? throw new LogicException('a run needs a signed-in actor');
        if (! $request->hasSession()) {
            throw new LogicException('a run needs a session');
        }
        $runs = self::all($request);
        unset($runs[$id->value]);
        $runs[$id->value] = ['actor' => $actor, 'table' => $table, ...$progress->jsonSerialize()];
        $request->session()->put(self::SESSION, array_slice($runs, -self::MAX, null, true));
    }

    /** @return array<string, mixed> */
    private static function all(Request $request): array
    {
        $runs = $request->session()->get(self::SESSION);

        return is_array($runs) ? array_filter($runs, static fn (mixed $key): bool => is_string($key), ARRAY_FILTER_USE_KEY) : [];
    }

    /** @return array{actor: string, table: string, done: int, total: int, failed: int, finished: bool}|null */
    private static function find(Request $request, RunId $id): ?array
    {
        $actor = self::actor($request);
        if ($actor === null || ! $request->hasSession()) {
            return null;
        }
        $run = self::all($request)[$id->value] ?? null;
        if (! is_array($run) || ($run['actor'] ?? null) !== $actor || ! is_string($run['table'] ?? null)) {
            return null;
        }
        foreach (['done', 'total', 'failed'] as $count) {
            if (! is_int($run[$count] ?? null)) {
                return null;
            }
        }
        if (! is_bool($run['finished'] ?? null)) {
            return null;
        }

        /** @var array{actor: string, table: string, done: int, total: int, failed: int, finished: bool} $run */
        return $run;
    }

    /**
     * The signed-in actor as text: its class and auth identifier, typed so `1` and `"1"` differ
     * and users of two providers sharing a session never match.
     */
    private static function actor(Request $request): ?string
    {
        $user = $request->user();
        if ($user === null) {
            return null;
        }
        $id = $user->getAuthIdentifier();

        return is_int($id) ? $user::class.'#i:'.$id : (is_string($id) ? $user::class.'#s:'.$id : null);
    }
}
