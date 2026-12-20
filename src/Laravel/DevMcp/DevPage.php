<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\DevMcp;

use Xite\Xitekit\Core\Text;

/**
 * One page the development MCP server lists (D248 `list-pages`): its GET route template, kind,
 * name, menu path and the ability that opens it. The application lists its pages in
 * {@see DevMcpApp::pages()}; only listed pages and GET endpoints under the protocol prefix run.
 */
final class DevPage
{
    private ?string $name = null;

    /** @var list<string> */
    private array $menu = [];

    private ?string $ability = null;

    private function __construct(public readonly string $route, public readonly PageKind $kind) {}

    /** A page at `$route`, the template with its parameters in braces: `/items/{item}`. */
    public static function at(string $route, PageKind $kind): self
    {
        if (! str_starts_with($route, '/') || Text::hasForbidden($route, '?#\\') || strlen($route) > 2048
            || preg_match('#\{(?![a-zA-Z_][a-zA-Z0-9_]*\??\})#', $route) === 1) {
            throw new \InvalidArgumentException('a page route is a path template starting with /, without query, fragment, spaces, control characters or backslashes, its parameters `{name}`');
        }

        return new self($route, $kind);
    }

    /** The route's name; the path stands in for it otherwise. */
    public function named(string $name): self
    {
        $copy = clone $this;
        $copy->name = $name;

        return $copy;
    }

    /** The menu entry that opens the page: its groups' titles, outermost first, then its own. */
    public function menu(string ...$titles): self
    {
        $copy = clone $this;
        $copy->menu = array_values($titles);

        return $copy;
    }

    /** The ability the page checks before it opens. */
    public function ability(string $ability): self
    {
        $copy = clone $this;
        $copy->ability = $ability;

        return $copy;
    }

    /** Whether `$path` (without query) fills this page's template. */
    public function matches(string $path): bool
    {
        $pattern = preg_replace_callback(
            '/\{[^}\/]+\}|[^{]+/',
            static fn (array $m): string => str_starts_with($m[0], '{') ? '[^/\x00-\x20\x7f]+' : preg_quote($m[0], '#'),
            $this->route,
        );

        return preg_match('#^'.$pattern.'$#D', $path) === 1;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $page = ['route' => $this->route, 'kind' => $this->kind->value, 'name' => self::cut($this->name ?? $this->route, 200)];
        if ($this->menu !== []) {
            $page['menu'] = array_map(static fn (string $title): string => self::cut($title, 200), array_slice($this->menu, 0, 10));
        }
        if ($this->ability !== null) {
            $page['ability'] = self::cut($this->ability, 200);
        }

        return $page;
    }

    private static function cut(string $text, int $max): string
    {
        return mb_substr($text, 0, $max, 'UTF-8');
    }
}
