<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

use InvalidArgumentException;
use Xite\Xitekit\Core\Text;

/**
 * The document head of a page (`shared-props.schema.json#/$defs/head`): title, app name, title
 * template, description, theme color and robots. Every text is 1 to its limit characters with
 * no control, line-separator or bidi character; the template holds `{title}` once and `{app}` at
 * most once. A page's head is laid `over()` the app's.
 */
final class Head
{
    public const string DEFAULT_TITLE_TEMPLATE = '{title} · {app}';

    public const int MAX_TITLE = 200;

    public const int MAX_APP_NAME = 100;

    public const int MAX_TEMPLATE = 100;

    public const int MAX_DESCRIPTION = 300;

    /** Characters a head text may not hold. */
    public const string UNSAFE = '\x{0}-\x{1F}\x{7F}-\x{9F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}';

    private ?string $title = null;

    private ?string $appName = null;

    private ?string $titleTemplate = null;

    private ?string $description = null;

    /** @var string|array{light: string, dark: string}|null */
    private string|array|null $themeColor = null;

    private ?Robots $robots = null;

    public static function make(): self
    {
        return new self;
    }

    /**
     * The head of a page object's `xk.head` (as sent), every member checked again.
     *
     * @param  array<array-key, mixed>  $head
     *
     * @throws InvalidArgumentException when a member breaks a rule or is unknown
     */
    public static function fromArray(array $head): self
    {
        $out = new self;
        foreach ($head as $key => $value) {
            match ($key) {
                'title' => is_string($value) ? $out->title($value) : throw new InvalidArgumentException('head.title is text'),
                'appName' => is_string($value) ? $out->appName($value) : throw new InvalidArgumentException('head.appName is text'),
                'titleTemplate' => is_string($value) ? $out->titleTemplate($value) : throw new InvalidArgumentException('head.titleTemplate is text'),
                'description' => is_string($value) ? $out->description($value) : throw new InvalidArgumentException('head.description is text'),
                'themeColor' => match (true) {
                    is_string($value) => $out->themeColor($value),
                    is_array($value) && count($value) === 2 && is_string($value['light'] ?? null) && is_string($value['dark'] ?? null) => $out->themeColor($value['light'], $value['dark']),
                    default => throw new InvalidArgumentException('head.themeColor is `#rrggbb` or {light, dark}'),
                },
                'robots' => is_string($value) && Robots::tryFrom($value) !== null ? $out->robots(Robots::from($value)) : throw new InvalidArgumentException('head.robots is noindex or index'),
                default => throw new InvalidArgumentException("head has no member `{$key}`"),
            };
        }

        return $out;
    }

    public function title(string $title): self
    {
        $this->title = self::text($title, self::MAX_TITLE, 'title');

        return $this;
    }

    public function appName(string $name): self
    {
        $this->appName = self::text($name, self::MAX_APP_NAME, 'appName');

        return $this;
    }

    public function titleTemplate(string $template): self
    {
        $problem = self::templateProblem($template);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
        $this->titleTemplate = $template;

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = self::text($description, self::MAX_DESCRIPTION, 'description');

        return $this;
    }

    /** One `#rrggbb` color, or one per color scheme. */
    public function themeColor(string $color, ?string $dark = null): self
    {
        foreach ([$color, $dark] as $value) {
            if ($value !== null && preg_match('/^#[0-9A-Fa-f]{6}$/D', $value) !== 1) {
                throw new InvalidArgumentException('head.themeColor is `#rrggbb`');
            }
        }
        $this->themeColor = $dark === null ? $color : ['light' => $color, 'dark' => $dark];

        return $this;
    }

    public function robots(Robots $robots): self
    {
        $this->robots = $robots;

        return $this;
    }

    /** This head with every unset member taken from `$base`. */
    public function over(self $base): self
    {
        $head = clone $this;
        $head->title ??= $base->title;
        $head->appName ??= $base->appName;
        $head->titleTemplate ??= $base->titleTemplate;
        $head->description ??= $base->description;
        $head->themeColor ??= $base->themeColor;
        $head->robots ??= $base->robots;

        return $head;
    }

    public function titleText(): ?string
    {
        return $this->title;
    }

    public function appNameText(): ?string
    {
        return $this->appName;
    }

    public function robotsValue(): ?Robots
    {
        return $this->robots;
    }

    public function template(): ?string
    {
        return $this->titleTemplate;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'title' => $this->title,
            'appName' => $this->appName,
            'titleTemplate' => $this->titleTemplate,
            'description' => $this->description,
            'themeColor' => $this->themeColor,
            'robots' => $this->robots?->value,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** Why a title template breaks the spec, if it does. */
    public static function templateProblem(string $template): ?string
    {
        if (! Text::isUtf8($template) || Text::length($template) > self::MAX_TEMPLATE) {
            return 'head.titleTemplate has at most '.self::MAX_TEMPLATE.' characters';
        }
        if (preg_match('/['.self::UNSAFE.']/u', $template) === 1) {
            return 'head.titleTemplate holds a control, line-separator or bidi character';
        }
        $rest = preg_replace('/\{title\}|\{app\}/', '', $template) ?? '';
        if (str_contains($rest, '{') || str_contains($rest, '}')) {
            return 'head.titleTemplate holds a brace outside `{title}` and `{app}`';
        }
        if (substr_count($template, '{title}') !== 1 || substr_count($template, '{app}') > 1) {
            return 'head.titleTemplate holds `{title}` exactly once and `{app}` at most once';
        }

        return null;
    }

    private static function text(string $value, int $max, string $name): string
    {
        if (! Text::isUtf8($value) || Text::length($value) < 1 || Text::length($value) > $max) {
            throw new InvalidArgumentException("head.{$name} has 1 to {$max} characters");
        }
        if (preg_match('/['.self::UNSAFE.']/u', $value) === 1) {
            throw new InvalidArgumentException("head.{$name} holds a control, line-separator or bidi character");
        }

        return $value;
    }
}
