<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\DevMcp;

use Normalizer;

/**
 * The docs index of the development MCP server (D248 item 3): pages split at headings, the
 * ranked search of `search-docs` and the answer of `read-doc`, as the spec's `devDocsPage`,
 * `devSearch` and `devReadDoc` define them (vectors `fixtures/dev-docs/page` and `/search`).
 *
 * An index is `{source, version, pages: [{page, title, sections: [{heading, depth, text}]}]}`
 * as decoded associative arrays.
 *
 * @phpstan-type Section array{heading: string, depth: int, text: string}
 * @phpstan-type DocsPage array{page: string, title: string, sections: list<Section>}
 * @phpstan-type DocsIndex array{source: string, version: string, pages: list<DocsPage>}
 */
final class Docs
{
    /** Above this many code points `read-doc` answers the outline. */
    public const int READ_LIMIT = 200000;

    public const array SOURCES = ['spec', 'backend', 'renderer'];

    /** ECMAScript white space and line terminators (`\s` in a JavaScript pattern). */
    private const string ES_SPACE = '[\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    private function __construct() {}

    /**
     * One page from one Markdown file: ATX headings of depth 1 to 3 outside fenced code start
     * sections; text before the first heading belongs to the page title.
     *
     * @return DocsPage
     */
    public static function page(string $page, string $markdown, string $fallbackTitle): array
    {
        $lines = explode("\n", (string) preg_replace('/\r\n?/', "\n", $markdown));
        $sections = [];
        /** @var array{heading: string, depth: int}|null $current */
        $current = null;
        $fence = null;
        $title = null;
        $body = [];
        $flush = static function () use (&$sections, &$current, &$body): void {
            if ($current !== null) {
                $sections[] = [...$current, 'text' => self::trim(implode("\n", $body))];
            }
            $body = [];
        };
        foreach ($lines as $line) {
            // A fence closes only on the same character, at least as long, with no info string.
            $isFenceLine = false;
            if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/u', $line, $mark) === 1) {
                if ($fence === null && ! ($mark[1][0] === '`' && str_contains($mark[2], '`'))) {
                    $fence = $mark[1];
                    $isFenceLine = true;
                } elseif ($fence !== null && $mark[1][0] === $fence[0] && strlen($mark[1]) >= strlen($fence) && self::trim($mark[2]) === '') {
                    $fence = null;
                    $isFenceLine = true;
                }
            }
            $heading = null;
            if ($fence === null && ! $isFenceLine && preg_match('/^ {0,3}(#{1,3})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/u', $line, $match) === 1) {
                $heading = $match;
            }
            if ($heading !== null) {
                if ($current !== null || self::trim(implode('', $body)) !== '') {
                    $current ??= ['heading' => $fallbackTitle, 'depth' => 1];
                    $flush();
                }
                $current = ['heading' => self::trim($heading[2]), 'depth' => strlen($heading[1])];
                if ($title === null && $current['depth'] === 1) {
                    $title = $current['heading'];
                }
            } else {
                $body[] = $line;
            }
        }
        $current ??= ['heading' => $fallbackTitle, 'depth' => 1];
        $flush();

        return ['page' => $page, 'title' => $title ?? $fallbackTitle, 'sections' => $sections];
    }

    /**
     * The ranked matches of `search-docs` over `$indexes` in their order (spec, backend,
     * renderer): at most ten.
     *
     * @param  list<DocsIndex>  $indexes
     * @return list<array{page: string, title: string, heading: string, section: int, excerpt: string}>
     */
    public static function search(array $indexes, string $query, ?string $area = null): array
    {
        $tokens = array_values(array_unique(array_filter(
            (array) preg_split('/[^\p{L}\p{N}]+/u', self::fold($query)),
            static fn (mixed $token): bool => is_string($token) && $token !== '',
        )));
        if ($tokens === []) {
            return [];
        }
        $isSource = $area !== null && in_array($area, self::SOURCES, true);
        $hits = [];
        foreach ($indexes as $index) {
            if ($isSource && $index['source'] !== $area) {
                continue;
            }
            foreach ($index['pages'] as $page) {
                if ($area !== null && ! $isSource && ! str_starts_with($page['page'], $area)) {
                    continue;
                }
                foreach ($page['sections'] as $i => $section) {
                    $heading = self::fold($section['heading']);
                    $text = self::fold($section['text']);
                    $score = 0;
                    foreach ($tokens as $token) {
                        $inHeading = str_contains($heading, $token);
                        $inText = str_contains($text, $token);
                        if (! $inHeading && ! $inText) {
                            continue 2;
                        }
                        $score += ($inHeading ? 3 : 0) + ($inText ? 1 : 0);
                    }
                    $hits[] = ['score' => $score, 'order' => count($hits), 'page' => $page, 'section' => $section, 'index' => $i];
                }
            }
        }
        usort($hits, static fn (array $a, array $b): int => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);

        return array_map(static fn (array $hit): array => [
            'page' => $hit['page']['page'],
            'title' => $hit['page']['title'],
            'heading' => $hit['section']['heading'],
            'section' => $hit['index'],
            'excerpt' => self::excerpt($hit['section']['text'], $tokens),
        ], array_slice($hits, 0, 10));
    }

    /**
     * `read-doc`: the page, or one section with the sections under it; the outline when the
     * Markdown would be longer than {@see READ_LIMIT}. `null` for a section that does not exist.
     *
     * @param  DocsPage  $page
     * @return array<string, mixed>|null
     */
    public static function read(array $page, ?int $section = null): ?array
    {
        $sections = $page['sections'];
        if ($section !== null) {
            if ($section < 0 || $section >= count($sections)) {
                return null;
            }
            $end = $section + 1;
            while ($end < count($sections) && $sections[$end]['depth'] > $sections[$section]['depth']) {
                $end++;
            }
            $sections = array_slice($sections, $section, $end - $section);
        }
        $parts = array_map(
            static fn (array $s): string => self::trimEnd(str_repeat('#', $s['depth'])." {$s['heading']}\n\n{$s['text']}"),
            $sections,
        );
        $markdown = implode("\n\n", $parts)."\n";
        if (mb_strlen($markdown, 'UTF-8') <= self::READ_LIMIT) {
            return ['page' => $page['page'], 'title' => $page['title'], 'markdown' => $markdown];
        }
        $first = $section ?? 0;

        return [
            'page' => $page['page'],
            'title' => $page['title'],
            'outline' => array_map(
                static fn (array $s, int $i): array => ['section' => $first + $i, 'heading' => $s['heading'], 'depth' => $s['depth']],
                $sections,
                array_keys($sections),
            ),
        ];
    }

    /**
     * The index of every Markdown file under `$dir`, as `{source}/{path}` (lower-cased, without
     * `.md`), files in byte order of their paths.
     *
     * @return DocsIndex
     */
    public static function build(string $source, string $version, string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'md') {
                $files[] = substr($file->getPathname(), strlen($dir) + 1);
            }
        }
        sort($files, SORT_STRING);
        $pages = [];
        foreach ($files as $relative) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
            $id = strtolower(substr($relative, 0, -3));
            $markdown = (string) file_get_contents($dir.'/'.$relative);
            $pages[] = self::page("{$source}/{$id}", $markdown, basename($relative, '.md'));
        }

        return ['source' => $source, 'version' => $version, 'pages' => $pages];
    }

    /** NFKC, then lower case. */
    public static function fold(string $text): string
    {
        $normal = Normalizer::normalize($text, Normalizer::FORM_KC);

        return mb_strtolower(is_string($normal) ? $normal : $text, 'UTF-8');
    }

    /**
     * Up to 200 code points of the section's text, from 80 before the first token found in it.
     *
     * @param  list<string>  $tokens
     */
    private static function excerpt(string $original, array $tokens): string
    {
        $flat = self::trim((string) preg_replace('/'.self::ES_SPACE.'+/u', ' ', $original));
        $chars = mb_str_split($flat, 1, 'UTF-8');
        $lower = self::fold($flat);
        $at = -1;
        foreach ($tokens as $token) {
            $i = mb_strpos($lower, $token, 0, 'UTF-8');
            if ($i !== false && ($at === -1 || $i < $at)) {
                $at = $i;
            }
        }
        // Positions in the folded text can drift from the original after NFKC; clamp to it.
        $start = max(0, min($at === -1 ? 0 : $at - 80, count($chars)));
        $end = min(count($chars), $start + 200);

        return ($start > 0 ? '…' : '').implode('', array_slice($chars, $start, $end - $start)).($end < count($chars) ? '…' : '');
    }

    /** `String.prototype.trim`: ECMAScript white space at both ends. */
    private static function trim(string $text): string
    {
        return (string) preg_replace('/^'.self::ES_SPACE.'+|'.self::ES_SPACE.'+$/u', '', $text);
    }

    private static function trimEnd(string $text): string
    {
        return (string) preg_replace('/'.self::ES_SPACE.'+$/u', '', $text);
    }
}
