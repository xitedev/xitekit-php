<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\ChangeLog;

use Closure;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Xite\Xitekit\Core\ChangeLog\Origin;

/**
 * The origin of the writes running now (D249 item 5): set by the code that runs them, never by
 * a request. Page routes and `/_xk/` calls run as `ui` (`HandleXitekitRequests`), routes behind
 * `xitekit.change-log-origin:api` as `api`, the MCP server as `mcp`, Artisan commands as
 * `console`, a queued job as the origin of the code that dispatched it (sealed with the app
 * key; `queue` without one), anything else as `system`. The innermost one wins. Work that runs
 * after the route returns (`dispatchAfterResponse`, `defer()`, streamed bodies, `terminate()`)
 * runs as `system`, and `Event::fake()` silences the job and command listeners.
 */
final class Origins
{
    /** The payload member a queued job carries its dispatcher's origin in. */
    public const string PAYLOAD_KEY = 'xitekitChangeLogOrigin';

    /** @var list<Origin> */
    private static array $stack = [];

    /** @var list<array{string, int}> who entered, and the stack depth before it */
    private static array $marks = [];

    private function __construct() {}

    public static function current(): Origin
    {
        return self::$stack === [] ? Origin::System : self::$stack[array_key_last(self::$stack)];
    }

    /**
     * Run `$run` with its writes logged under `$origin`.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function run(Origin $origin, Closure $run): mixed
    {
        $depth = count(self::$stack);
        self::$stack[] = $origin;
        try {
            return $run();
        } finally {
            self::$stack = array_slice(self::$stack, 0, $depth);
        }
    }

    /** @internal registered by the service provider */
    public static function listen(): void
    {
        Queue::createPayloadUsing(static function (?string $connection, ?string $queue, array $payload): array {
            $origin = self::current()->value;

            return [self::PAYLOAD_KEY => $origin.'.'.self::seal($origin, $payload['uuid'] ?? null)];
        });
        Event::listen(JobProcessing::class, static function (JobProcessing $event): void {
            self::enter(self::jobMark($event->job), self::carried($event->job->payload()));
        });
        // A worker between jobs runs under no job's origin, even when a job's end was missed.
        Queue::looping(static function (): void {
            while (self::$marks !== [] && str_starts_with(self::$marks[array_key_last(self::$marks)][0], 'job:')) {
                self::leave(self::$marks[array_key_last(self::$marks)][0]);
            }
        });
        Event::listen([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class], static function (JobProcessed|JobFailed|JobExceptionOccurred $event): void {
            self::leave(self::jobMark($event->job));
        });
        Event::listen(CommandStarting::class, static fn (CommandStarting $event) => self::enter('command:'.$event->command, Origin::Console));
        Event::listen(CommandFinished::class, static fn (CommandFinished $event) => self::leave('command:'.$event->command));
    }

    /**
     * The origin a job carries, when its seal holds (a value put in the queue by anything but
     * this application's dispatch reads as `queue`).
     *
     * @param  array<array-key, mixed>  $payload
     */
    private static function carried(array $payload): Origin
    {
        $carried = $payload[self::PAYLOAD_KEY] ?? null;
        if (! is_string($carried) || substr_count($carried, '.') !== 1) {
            return Origin::Queue;
        }
        [$origin, $seal] = explode('.', $carried);
        $uuid = $payload['uuid'] ?? null;
        if (! hash_equals(self::seal($origin, $uuid), $seal)) {
            return Origin::Queue;
        }

        return Origin::tryFrom($origin) ?? Origin::Queue;
    }

    private static function seal(string $origin, mixed $uuid): string
    {
        $key = config('app.key');

        return hash_hmac('sha256', 'xitekit.change-log-origin'."\0".$origin."\0".(is_string($uuid) ? $uuid : ''), is_string($key) ? $key : '');
    }

    private static function jobMark(Job $job): string
    {
        return 'job:'.spl_object_id($job);
    }

    private static function enter(string $who, Origin $origin): void
    {
        self::$marks[] = [$who, count(self::$stack)];
        self::$stack[] = $origin;
    }

    /** Leaves what `$who` entered, once: a job that both fails and throws leaves one level. */
    private static function leave(string $who): void
    {
        $last = array_key_last(self::$marks);
        if ($last === null || self::$marks[$last][0] !== $who) {
            return;
        }
        $depth = self::$marks[$last][1];
        array_pop(self::$marks);
        self::$stack = array_slice(self::$stack, 0, $depth);
    }
}
