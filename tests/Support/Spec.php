<?php

declare(strict_types=1);

namespace Xite\Xitekit\Tests\Support;

use Opis\JsonSchema\CompliantValidator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use stdClass;

/** The vendored spec (`spec/`, see `spec.lock`) for the golden tests. Only tests read it. */
final class Spec
{
    /** @var array<string, string>|null */
    private static ?array $ids = null;

    private static ?CompliantValidator $validator = null;

    public static function dir(): string
    {
        return dirname(__DIR__, 2).'/spec';
    }

    public static function read(string $relative): string
    {
        $path = self::dir().'/'.$relative;
        $text = file_get_contents($path);
        if ($text === false) {
            throw new RuntimeException("cannot read {$path}");
        }

        return $text;
    }

    /** A spec JSON file with objects kept as `stdClass`. */
    public static function json(string $relative): mixed
    {
        return json_decode(self::read($relative), false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Every file under `$dir` (relative to the spec) with the extension `$extension`, sorted.
     *
     * @return list<string> paths relative to the spec
     */
    public static function files(string $dir, string $extension = 'json'): array
    {
        $root = self::dir().'/';
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.$dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === $extension) {
                $files[] = substr($file->getPathname(), strlen($root));
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * `$id` of each schema by its short name (`form` for `schema/form.schema.json`).
     *
     * @return array<string, string>
     */
    public static function schemaIds(): array
    {
        if (self::$ids === null) {
            self::$ids = [];
            foreach (self::files('schema') as $file) {
                $short = basename($file, '.schema.json');
                $schema = self::json($file);
                if (! is_object($schema) || ! isset($schema->{'$id'}) || ! is_string($schema->{'$id'})) {
                    throw new RuntimeException("{$file} has no \$id");
                }
                self::$ids[$short] = $schema->{'$id'};
            }
            ksort(self::$ids);
        }

        return self::$ids;
    }

    /**
     * Errors of `$value` against `$schema` (short name) or its `$defs/$def`; empty when valid.
     *
     * @return list<string>
     */
    public static function errors(string $schema, ?string $def, mixed $value): array
    {
        $id = self::schemaIds()[$schema] ?? throw new RuntimeException("no schema `{$schema}`");
        $uri = $def === null ? $id : $id.'#/$defs/'.$def;
        $result = self::validator()->validate($value, $uri);
        $error = $result->error();
        if ($error === null) {
            return [];
        }

        return [$error->keyword().' at /'.implode('/', $error->data()->fullPath()).': '.$error->message()];
    }

    /**
     * Every unit fixture (cases with a `case.json` and their files are not unit fixtures), as
     * `docs/fixtures.md` lays them out.
     *
     * @return list<array{rel: string, schema: string, def: string|null, valid: bool}>
     */
    public static function unitFixtures(): array
    {
        $out = [];
        foreach (self::files('fixtures') as $path) {
            $rel = substr($path, strlen('fixtures/'));
            $parts = explode('/', $rel);
            if (! isset(self::schemaIds()[$parts[0]])) {
                continue;
            }
            $fixture = static fn (?string $def, bool $valid): array => ['rel' => $rel, 'schema' => $parts[0], 'def' => $def, 'valid' => $valid];
            $entry = match (true) {
                count($parts) === 3 && $parts[1] === 'valid' => $fixture(null, true),
                count($parts) === 3 && $parts[1] === 'invalid' => $fixture(null, false),
                count($parts) === 5 && $parts[1] === 'defs' && $parts[3] === 'valid' => $fixture($parts[2], true),
                count($parts) === 5 && $parts[1] === 'defs' && $parts[3] === 'invalid' => $fixture($parts[2], false),
                count($parts) === 2 && str_starts_with($parts[1], 'valid') => $fixture(null, true),
                count($parts) === 2 && str_starts_with($parts[1], 'invalid') => $fixture(null, false),
                default => null,
            };
            if ($entry !== null) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    private static function validator(): CompliantValidator
    {
        if (self::$validator === null) {
            $validator = new CompliantValidator;
            $resolver = $validator->resolver() ?? throw new RuntimeException('opis validator has no resolver');
            foreach (self::schemaIds() as $short => $id) {
                $resolver->registerRaw(self::pcreSchema(self::json("schema/{$short}.schema.json")), $id);
            }
            self::$validator = $validator;
        }

        return self::$validator;
    }

    /**
     * `$schema` with every `pattern` and `patternProperties` key turned from an ECMAScript
     * regular expression (with the `u` flag, as the spec's checker runs them) into PCRE: `\uXXXX`
     * becomes `\x{XXXX}`, and `\s` / `\S` take the ECMAScript set (White_Space less U+0085,
     * plus U+FEFF), which PCRE's `\s` is not. `.` stays: the schemas use it only before ASCII.
     */
    private static function pcreSchema(mixed $schema): mixed
    {
        if (is_array($schema)) {
            return array_map(self::pcreSchema(...), $schema);
        }
        if (! $schema instanceof stdClass) {
            return $schema;
        }
        $out = new stdClass;
        foreach (get_object_vars($schema) as $key => $value) {
            $key = (string) $key;
            if ($key === 'pattern' && is_string($value)) {
                $out->{$key} = self::pcre($value);
            } elseif ($key === 'patternProperties' && $value instanceof stdClass) {
                $properties = new stdClass;
                foreach (get_object_vars($value) as $pattern => $sub) {
                    $properties->{self::pcre((string) $pattern)} = self::pcreSchema($sub);
                }
                $out->{$key} = $properties;
            } else {
                $out->{$key} = self::pcreSchema($value);
            }
        }

        return $out;
    }

    private static function pcre(string $pattern): string
    {
        $space = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
        // `[\s\S]` is any code point; PCRE's `\S` under `/u` leaves out more than ECMAScript's.
        $pattern = str_replace(['[\\s\\S]', '[\\S\\s]'], '[\\x{0}-\\x{10FFFF}]', $pattern);
        $out = '';
        $inClass = false;
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $next = $pattern[$i + 1];
                if ($next === 'u' && preg_match('/^\{([0-9A-Fa-f]+)\}/', substr($pattern, $i + 2), $m) === 1) {
                    $out .= '\\x{'.$m[1].'}';
                    $i += 1 + strlen($m[0]);
                } elseif ($next === 'u' && preg_match('/^[0-9A-Fa-f]{4}/', substr($pattern, $i + 2), $m) === 1) {
                    $out .= '\\x{'.$m[0].'}';
                    $i += 5;
                } elseif ($next === 's') {
                    $out .= $inClass ? $space : '['.$space.']';
                    $i++;
                } elseif ($next === 'S' && ! $inClass) {
                    $out .= '[^'.$space.']';
                    $i++;
                } elseif ($next === 'S') {
                    throw new RuntimeException("cannot translate \\S inside a class: {$pattern}");
                } else {
                    $out .= $char.$next;
                    $i++;
                }

                continue;
            }
            if ($char === '[' && ! $inClass) {
                $inClass = true;
            } elseif ($char === ']' && $inClass) {
                $inClass = false;
            }
            $out .= $char;
        }

        return $out;
    }
}
