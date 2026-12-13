<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use InvalidArgumentException;
use Xite\Xitekit\Core\Layout\DocumentTitle;
use Xite\Xitekit\Core\Layout\Head;
use Xite\Xitekit\Core\Layout\LayoutKind;
use Xite\Xitekit\Core\Layout\Robots;
use Xite\Xitekit\Core\Page;

/**
 * D125 for the first visit's HTML: the Blade directive `@xitekitHead` (in the root view's
 * `<head>`, in place of its `<title>`) renders `<title data-xk-default="…">` with the document
 * title of the page's `xk.head` and, after it, the head's tags marked `data-xk-head`:
 * `description`, `theme-color` (two with `media` for a pair), `robots` (`noindex, nofollow`) on
 * `app` and `auth` pages and on `guest` pages with `robots: noindex`, and Open Graph on `guest`
 * pages with `robots: index`. Every value is escaped; nothing else is added, no script.
 * A page without `head` gets `<title data-xk-default="…">` holding the application name.
 * {@see Http\Middleware\RobotsTag} sends the matching `X-Robots-Tag`.
 */
final readonly class DocumentHead
{
    public const string NOINDEX = 'noindex, nofollow';

    private function __construct(
        public LayoutKind $kind,
        public ?Head $head,
        private ?string $breadcrumb,
        private ?string $payloadTitle,
        private ?string $dictionaryTitle,
        private ?string $brandTitle,
    ) {}

    /**
     * What a page object says about its head; null for one without `xk` (a partial reload).
     *
     * @param  array<array-key, mixed>  $page
     *
     * @throws InvalidArgumentException when the head breaks a rule (D125)
     */
    public static function of(array $page): ?self
    {
        $props = is_array($page['props'] ?? null) ? $page['props'] : [];
        $xk = $props['xk'] ?? null;
        if (! is_array($xk)) {
            return null;
        }
        $schema = ($page['component'] ?? null) === Page::COMPONENT && is_array($props['schema'] ?? null) ? $props['schema'] : [];
        $preset = is_string($schema['preset'] ?? null) ? $schema['preset'] : '';
        $layout = self::at($xk, 'layout', 'kind');
        $kind = match (true) {
            str_starts_with($preset, 'auth.') => LayoutKind::Auth,
            str_starts_with($preset, 'profile.') => LayoutKind::App,
            $layout === 'app' => LayoutKind::App,
            $layout === 'auth' => LayoutKind::Auth,
            default => LayoutKind::Guest,
        };
        $head = is_array($xk['head'] ?? null) ? Head::fromArray($xk['head']) : null;
        if ($head?->robotsValue() === Robots::Index && ($kind !== LayoutKind::Guest || $layout !== 'guest')) {
            throw new InvalidArgumentException('xk.head.robots `index` on a page whose layout is not `guest` (D125)');
        }
        $payloadTitle = is_string($schema['title'] ?? null) ? $schema['title'] : null;
        $kindName = is_string($schema['kind'] ?? null) ? $schema['kind'] : '';
        $key = DocumentTitle::titleKey($kindName, $preset === '' ? null : $preset, $payloadTitle !== null);
        $dictionary = null;
        if ($key !== null) {
            $own = self::at($xk, 'i18n', $key);
            $locale = self::at($xk, 'locale');
            $dictionary = is_string($own) ? $own : DocumentTitle::dictionaryTitle($key, is_string($locale) ? $locale : '');
        }
        $brand = self::at($xk, 'layout', 'brand', 'title');

        return new self(
            $kind,
            $head,
            self::lastCrumb(self::at($xk, 'page', 'breadcrumbs')) ?? self::lastCrumb($schema['breadcrumbs'] ?? null) ?? self::lastCrumb(self::at($schema, 'page', 'breadcrumbs')),
            $payloadTitle,
            $dictionary,
            is_string($brand) ? $brand : null,
        );
    }

    /** Whether the answer carries `X-Robots-Tag: noindex, nofollow`. */
    public function noindex(): bool
    {
        return $this->kind !== LayoutKind::Guest || $this->head?->robotsValue() === Robots::Noindex;
    }

    /**
     * The `<title>` and tags for the root view.
     *
     * @param  array<array-key, mixed>  $page
     */
    public static function html(array $page): string
    {
        // The view's page holds objects (`{}` props); read it as the client does, from JSON.
        $decoded = json_decode((string) json_encode($page, JSON_THROW_ON_ERROR), true);
        $head = self::of(is_array($decoded) ? $decoded : []);
        if ($head === null) {
            return '<title></title>';
        }
        $default = DocumentTitle::applicationName($head->head, $head->brandTitle) ?? '';
        $title = $head->head === null
            ? $default
            : DocumentTitle::of($head->head, $head->breadcrumb, $head->payloadTitle, $head->dictionaryTitle, $head->brandTitle, $default);

        return '<title data-xk-default="'.self::e($default).'">'.self::e($title).'</title>'.$head->tags();
    }

    private function tags(): string
    {
        if ($this->head === null) {
            return '';
        }
        $wire = $this->head->toArray();
        $tags = '';
        $meta = static function (string $attribute, string $name, string $content, ?string $media = null) use (&$tags): void {
            $tags .= "\n<meta {$attribute}=\"{$name}\" content=\"".self::e($content).'"'
                .($media === null ? '' : " media=\"{$media}\"").' data-xk-head>';
        };
        $description = is_string($wire['description'] ?? null) ? $wire['description'] : null;
        if ($description !== null) {
            $meta('name', 'description', $description);
        }
        $color = $wire['themeColor'] ?? null;
        if (is_string($color)) {
            $meta('name', 'theme-color', $color);
        } elseif (is_array($color) && is_string($color['light'] ?? null) && is_string($color['dark'] ?? null)) {
            $meta('name', 'theme-color', $color['light'], '(prefers-color-scheme: light)');
            $meta('name', 'theme-color', $color['dark'], '(prefers-color-scheme: dark)');
        }
        if ($this->noindex()) {
            $meta('name', 'robots', self::NOINDEX);
        } elseif ($this->head->robotsValue() === Robots::Index) {
            $app = DocumentTitle::applicationName($this->head, $this->brandTitle);
            $ogTitle = DocumentTitle::pageTitle($this->head, $this->breadcrumb, $this->payloadTitle, $this->dictionaryTitle) ?? $app ?? '';
            if ($ogTitle !== '') {
                $meta('property', 'og:title', $ogTitle);
            }
            if ($app !== null) {
                $meta('property', 'og:site_name', $app);
            }
            if ($description !== null) {
                $meta('property', 'og:description', $description);
            }
            $meta('property', 'og:type', 'website');
        }

        return $tags;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function lastCrumb(mixed $crumbs): ?string
    {
        if (! is_array($crumbs) || $crumbs === []) {
            return null;
        }
        $last = end($crumbs);

        return is_array($last) && is_string($last['title'] ?? null) ? $last['title'] : null;
    }

    private static function at(mixed $value, string ...$path): mixed
    {
        foreach ($path as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
