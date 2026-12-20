<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use stdClass;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Laravel\DevMcp\DevMcpApp;
use Xite\Xitekit\Laravel\DevMcp\DevPage;
use Xite\Xitekit\Laravel\DevMcp\DevServer;
use Xite\Xitekit\Laravel\DevMcp\PageKind;
use Xite\Xitekit\Laravel\DevMcp\PageRun;

/**
 * The development MCP server's conformance over the access cases (D248 item 6 (a)): each
 * leading GET step of an actor whose expected body is `expected.<actor>*.schema.json` gives,
 * through `page-schema` with the step's URL as that actor, a `schema` equal to `devSchema` of
 * that file.
 *
 * A leading step comes before the first step of another method or one with `restart`, `as`,
 * `becomes`, `at` or `jarFrom`; a step with keys beyond `id`, `method` and `url` (headers, a
 * forged sender) is not one the server sends, so it is skipped.
 */
final class DevMcpCases
{
    private const array ENDS_LEAD = ['restart', 'as', 'becomes', 'at', 'jarFrom'];

    private function __construct() {}

    /**
     * Problems of the case at `$dir` replayed through the server; empty when it conforms.
     *
     * @param  Closure(CaseActor): ?Authenticatable  $userOf  the backend's user of an actor
     * @return list<string>
     */
    public static function problems(ResourceBackend $backend, string $dir, Closure $userOf): array
    {
        $meta = json_decode((string) @file_get_contents($dir.'/case.json'));
        // An auth case's actors come from its own flow, and a guest case has no user to run as.
        if (! $meta instanceof stdClass || ($meta->subject ?? null) === 'auth' || ($meta->session ?? null) === 'guest') {
            return [];
        }
        CaseFiles::assertValid($backend, $dir);
        $case = ResourceCase::load($dir);
        $problems = [];
        $before = Carbon::getTestNow();
        try {
            foreach ($case->running() as $actor) {
                $leading = self::leading($case, $case->expected($actor->nameInCase), $actor->nameInCase);
                if ($leading === []) {
                    continue;
                }
                $backend->start($case);
                $clock = $case->clock();
                Carbon::setTestNow(Carbon::instance($clock));
                CarbonImmutable::setTestNow(CarbonImmutable::instance($clock));
                $server = new DevServer(self::app(array_map(static fn (array $step): string => $step[0], $leading), $actor, $userOf));
                foreach ($leading as [$url, $id, $file]) {
                    [$ok, $answer] = $server->callForTests('page-schema', (object) ['route' => $url, 'as' => (string) $actor->id]);
                    if (! $ok) {
                        $problems[] = "{$actor->nameInCase}: {$id}: page-schema refused: {$answer}";
                    } elseif (! isset($answer->schema)) {
                        $problems[] = "{$actor->nameInCase}: {$id}: page-schema answered status ".json_encode($answer->status ?? null).' without a schema';
                    } else {
                        $got = CanonicalJson::encode($answer->schema);
                        $want = CanonicalJson::encode(DevServer::redaction()->redact($case->file($file)));
                        if ($got !== $want) {
                            $problems[] = "{$actor->nameInCase}: {$id}: page-schema {$got} is not devSchema of {$file}: {$want}";
                        }
                    }
                }
            }
        } finally {
            Carbon::setTestNow($before);
            CarbonImmutable::setTestNow($before);
        }

        return $problems;
    }

    /**
     * @param  list<stdClass>  $expected
     * @return list<array{0: string, 1: string, 2: string}> url, step id and body file of each leading step
     */
    private static function leading(ResourceCase $case, array $expected, string $actor): array
    {
        $out = [];
        foreach ($case->steps as $i => $step) {
            if (($step->method ?? 'GET') !== 'GET' || array_intersect(array_keys(get_object_vars($step)), self::ENDS_LEAD) !== []) {
                break;
            }
            if (array_diff(array_keys(get_object_vars($step)), ['id', 'method', 'url']) !== [] || ! is_string($step->url ?? null) || str_contains($step->url, '{{')) {
                continue;
            }
            $file = $expected[$i]->bodyFile ?? null;
            if (is_string($file) && str_starts_with($file, "expected.{$actor}") && str_ends_with($file, '.schema.json')) {
                $out[] = [$step->url, is_string($step->id ?? null) ? $step->id : (string) $i, $file];
            }
        }

        return $out;
    }

    /**
     * The pages of the steps, each listed by the route the router sends it to, and the actor as
     * the only user.
     *
     * @param  list<string>  $urls
     * @param  Closure(CaseActor): ?Authenticatable  $userOf
     */
    private static function app(array $urls, CaseActor $actor, Closure $userOf): DevMcpApp
    {
        $pages = [];
        $routes = Container::getInstance()->make('router')->getRoutes();
        foreach ($urls as $url) {
            try {
                $uri = '/'.ltrim($routes->match(PageRun::request($url))->uri(), '/');
            } catch (\Throwable) {
                continue;
            }
            if (! str_starts_with($uri, DevServer::PROTOCOL_PREFIX)) {
                $pages[$uri] = DevPage::at($uri, PageKind::Custom);
            }
        }

        return new readonly class(array_values($pages), $actor, $userOf) implements DevMcpApp
        {
            /**
             * @param  list<DevPage>  $pages
             * @param  Closure(CaseActor): ?Authenticatable  $userOf
             */
            public function __construct(private array $pages, private CaseActor $actor, private Closure $userOf) {}

            public function pages(): array
            {
                return $this->pages;
            }

            public function actAs(string $key): ?Authenticatable
            {
                return $key === (string) $this->actor->id ? ($this->userOf)($this->actor) : null;
            }
        };
    }
}
