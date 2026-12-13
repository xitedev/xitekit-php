<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use JsonException;
use stdClass;
use Xite\Xitekit\Core\Spec;

/** The checks of a case's files before anything runs (D139). */
final class CaseFiles
{
    /** The schema of each case file; `expected.<actor>.protocol.json` is matched apart. */
    private const array FILES = [
        'case.json' => 'case.schema.json',
        'input.json' => 'case-input.schema.json',
        'actor.json' => 'case-actors.schema.json',
        'request.json' => 'case-request.schema.json',
    ];

    private const string PROTOCOL = 'case-protocol.schema.json';

    private function __construct() {}

    /**
     * Every problem of the case files in `$dir`: each file valid against its schema, an expected
     * file for every actor `case.json` lists and none for another, and the steps of each aligned
     * one to one by `id` with `request.json`.
     *
     * @return list<string>
     */
    public static function problems(CaseChecks $checks, string $dir): array
    {
        $problems = [];
        $files = [];
        foreach (self::FILES as $name => $schema) {
            $files[$name] = self::valid($checks, $dir, $name, $schema, $problems);
        }
        $files = array_map(static fn (array $file): mixed => $file[1], $files);
        $actors = [];
        $case = $files['case.json'];
        if ($case instanceof stdClass && is_array($case->actors ?? null)) {
            $actors = array_values(array_filter($case->actors, is_string(...)));
        }
        $requestIds = self::ids($files['request.json']);
        foreach ($actors as $actor) {
            $name = "expected.{$actor}.protocol.json";
            [$read, $expected] = self::valid($checks, $dir, $name, self::PROTOCOL, $problems);
            if ($read) {
                $ids = self::ids($expected);
                if (json_encode($ids) !== json_encode($requestIds)) {
                    $problems[] = sprintf(
                        '%s: the steps %s do not align with request.json %s',
                        $name,
                        json_encode($ids, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                        json_encode($requestIds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                    );
                }
            }
        }
        $entries = is_dir($dir) ? scandir($dir) : false;
        foreach ($entries === false ? [] : $entries as $file) {
            if (preg_match('/^expected\.(.*)\.protocol\.json$/Ds', $file, $m) === 1 && ! in_array($m[1], $actors, true)) {
                $problems[] = "{$file}: `{$m[1]}` is not an actor of case.json";
            }
        }

        return $problems;
    }

    /**
     * The validator must know the case schemas and keep their objects closed: one that accepts
     * what it does not know would make the file checks vacuous (D139).
     *
     * @return list<string>
     */
    public static function validatorProblems(CaseChecks $checks): array
    {
        $probe = (object) ['xkUnknownKey' => true];
        $problems = [];
        foreach ([...array_values(self::FILES), self::PROTOCOL] as $schema) {
            if ($checks->validate($schema, $probe) === null) {
                $problems[] = "the backend's validate accepts an unknown key against {$schema}";
            }
        }

        return $problems;
    }

    /**
     * Throws {@see MalformedCase} with every problem of the validator and the case files: a
     * broken case never runs, and never passes.
     */
    public static function assertValid(CaseChecks $checks, string $dir): void
    {
        $problems = [...self::validatorProblems($checks), ...self::problems($checks, $dir)];
        if ($problems === []) {
            return;
        }
        $case = self::read($dir.'/case.json');
        $since = $case instanceof stdClass && is_string($case->since ?? null) ? $case->since : '?';

        throw new MalformedCase(sprintf(
            "%s (since %s; spec %s): the case files are not valid:\n%s",
            $dir,
            $since,
            Spec::VERSION,
            implode("\n", $problems),
        ));
    }

    /**
     * The failure report of a case (D139): the case, the spec minor it is required `since`, the
     * spec version the runner runs, then every problem, each led by its actor and step.
     *
     * @param  list<string>  $problems
     */
    public static function report(string $id, stdClass $case, array $problems): string
    {
        $since = is_string($case->since ?? null) ? $case->since : '?';

        return sprintf("%s (since %s; spec %s):\n%s", $id, $since, Spec::VERSION, implode("\n", $problems));
    }

    /**
     * The case file `$name` of `$dir`, with its problems against `$schema` added to `$problems`.
     *
     * @param  list<string>  $problems
     * @return array{bool, mixed} whether the file was read as JSON, and its value
     */
    private static function valid(CaseChecks $checks, string $dir, string $name, string $schema, array &$problems): array
    {
        $path = $dir.'/'.$name;
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            $problems[] = "{$name} is missing";

            return [false, null];
        }
        try {
            $value = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $problems[] = "{$name} is not JSON";

            return [false, null];
        }
        $error = $checks->validate($schema, $value);
        if ($error !== null) {
            $problems[] = "{$name} is not valid against {$schema}: {$error}";
        }

        return [true, $value];
    }

    /** @return list<mixed> the `id` of each step of a request or expected file */
    private static function ids(mixed $file): array
    {
        if (! $file instanceof stdClass || ! is_array($file->steps ?? null)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $step): mixed => $step instanceof stdClass ? ($step->id ?? null) : null,
            $file->steps,
        ));
    }

    private static function read(string $path): mixed
    {
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            return null;
        }
        try {
            return json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }
}
