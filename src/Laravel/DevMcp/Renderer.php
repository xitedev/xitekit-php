<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

use Xite\Xitekit\Core\DevMcp\Docs;

/**
 * The renderer package installed beside the application (`node_modules/@xitedev/xitekit`): the
 * spec version it was built for (`package.json` `xitekit.spec`) and its docs index
 * (`docs.json`, D248 item 3), read when asked.
 *
 * @phpstan-import-type DocsIndex from Docs
 */
final class Renderer
{
    /** The largest `docs.json` read. */
    private const int MAX_DOCS_BYTES = 16 * 1024 * 1024;

    private const int MAX_PACKAGE_BYTES = 1024 * 1024;

    /** `dev-mcp.schema.json#/$defs/docsIndex` page ids. */
    private const string PAGE_ID = '#^renderer(/[a-z0-9][a-z0-9._-]*)+$#D';

    /** @param  DocsIndex|null  $docs */
    private function __construct(public readonly ?string $spec, public readonly ?array $docs) {}

    public static function installed(): ?self
    {
        $root = base_path('node_modules/@xitedev/xitekit');
        $package = self::read($root.'/package.json', self::MAX_PACKAGE_BYTES);
        if (! is_array($package)) {
            return null;
        }
        $xitekit = $package['xitekit'] ?? null;
        $spec = is_array($xitekit) && is_string($xitekit['spec'] ?? null) ? $xitekit['spec'] : null;

        return new self($spec, self::docs(self::read($root.'/docs.json', self::MAX_DOCS_BYTES)));
    }

    /** @return DocsIndex|null an index only of renderer pages, in the shape the schema gives */
    private static function docs(mixed $index): ?array
    {
        if (! is_array($index) || ($index['source'] ?? null) !== 'renderer' || ! self::text($index['version'] ?? null, 100)
            || ! is_array($index['pages'] ?? null) || ! array_is_list($index['pages'])) {
            return null;
        }
        $pages = [];
        foreach ($index['pages'] as $page) {
            if (! is_array($page) || ! self::text($page['page'] ?? null, 200) || preg_match(self::PAGE_ID, $page['page']) !== 1
                || ! self::text($page['title'] ?? null, 200) || ! is_array($page['sections'] ?? null)
                || $page['sections'] === [] || ! array_is_list($page['sections'])) {
                return null;
            }
            $sections = [];
            foreach ($page['sections'] as $section) {
                $depth = is_array($section) ? ($section['depth'] ?? null) : null;
                if (! is_array($section) || ! self::text($section['heading'] ?? null, 200) || ! is_int($depth) || $depth < 1 || $depth > 3
                    || ! is_string($section['text'] ?? null) || mb_strlen($section['text'], 'UTF-8') > Docs::READ_LIMIT) {
                    return null;
                }
                $sections[] = ['heading' => $section['heading'], 'depth' => $depth, 'text' => $section['text']];
            }
            $pages[] = ['page' => $page['page'], 'title' => $page['title'], 'sections' => $sections];
        }

        return ['source' => 'renderer', 'version' => $index['version'], 'pages' => $pages];
    }

    /** @phpstan-assert-if-true non-empty-string $value */
    private static function text(mixed $value, int $max): bool
    {
        return is_string($value) && $value !== '' && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= $max;
    }

    /** @param  positive-int  $max */
    private static function read(string $path, int $max): mixed
    {
        if (! is_file($path)) {
            return null;
        }
        $text = @file_get_contents($path, false, null, 0, $max + 1);
        if ($text === false || strlen($text) > $max) {
            return null;
        }
        try {
            return json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
