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
        if (! is_array($index) || ($index['source'] ?? null) !== 'renderer' || ! is_string($index['version'] ?? null) || ! is_array($index['pages'] ?? null)) {
            return null;
        }
        $pages = [];
        foreach ($index['pages'] as $page) {
            if (! is_array($page) || ! is_string($page['page'] ?? null) || ! str_starts_with($page['page'], 'renderer/')
                || ! is_string($page['title'] ?? null) || ! is_array($page['sections'] ?? null)) {
                return null;
            }
            $sections = [];
            foreach ($page['sections'] as $section) {
                if (! is_array($section) || ! is_string($section['heading'] ?? null) || ! is_int($section['depth'] ?? null) || ! is_string($section['text'] ?? null)) {
                    return null;
                }
                $sections[] = ['heading' => $section['heading'], 'depth' => $section['depth'], 'text' => $section['text']];
            }
            $pages[] = ['page' => $page['page'], 'title' => $page['title'], 'sections' => $sections];
        }

        return ['source' => 'renderer', 'version' => $index['version'], 'pages' => $pages];
    }

    private static function read(string $path, int $max): mixed
    {
        if (! is_file($path) || (int) filesize($path) > $max) {
            return null;
        }
        $text = file_get_contents($path);

        return $text === false ? null : json_decode($text, true);
    }
}
