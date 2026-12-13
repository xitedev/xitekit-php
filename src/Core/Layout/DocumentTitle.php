<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Layout;

/**
 * The document `<title>` a server renders for the first response, the same way the renderer
 * does (D125): the page title is the first usable of head.title, the last breadcrumb, the
 * payload title and the dictionary title; the app name is head.appName or the brand title;
 * both go through the title template.
 */
final class DocumentTitle
{
    private const string WHITE_SPACE = '\x{9}-\x{D}\x{20}\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    private const array DICTIONARY = [
        'auth.login.title' => ['Sign in', 'Вхід'],
        'auth.register.title' => ['Create account', 'Створити обліковий запис'],
        'auth.forgot.title' => ['Forgot your password?', 'Забули пароль?'],
        'auth.reset.title' => ['Reset password', 'Скидання пароля'],
        'auth.verify.title' => ['Verify your email', 'Підтвердіть email'],
        'auth.otp.title' => ['Enter the code', 'Введіть код'],
        'auth.twofactor.title' => ['Two-factor authentication', 'Двофакторна автентифікація'],
        'auth.profile.twofactor' => ['Two-factor authentication', 'Двофакторна автентифікація'],
        'auth.profile.title' => ['Profile', 'Профіль'],
        'auth.profile.password' => ['Change password', 'Змінити пароль'],
        'ui.dashboard.title' => ['Dashboard', 'Панель керування'],
    ];

    private function __construct() {}

    /** The dictionary key of a page's default title, if it has one. */
    public static function titleKey(string $kind, ?string $preset, bool $hasTitle): ?string
    {
        return match (true) {
            $preset === 'profile.edit' => 'auth.profile.title',
            $preset === 'profile.password' => 'auth.profile.password',
            $preset === 'profile.twofactor' => 'auth.profile.twofactor',
            $preset === 'profile.social' => 'auth.profile.social',
            $preset !== null && str_starts_with($preset, 'auth.') => "{$preset}.title",
            $preset !== null => null,
            default => $kind === 'dashboard' && ! $hasTitle ? 'ui.dashboard.title' : null,
        };
    }

    /** The built-in English or Ukrainian text of a title key. */
    public static function dictionaryTitle(string $key, string $locale): ?string
    {
        $texts = self::DICTIONARY[$key] ?? null;
        if ($texts === null) {
            return null;
        }
        if ($locale === 'uk' || str_starts_with($locale, 'uk-')) {
            return $texts[1];
        }

        return $locale === 'en' || str_starts_with($locale, 'en-') ? $texts[0] : null;
    }

    public static function applicationName(?Head $head, ?string $brandTitle): ?string
    {
        foreach ([$head?->appNameText(), $brandTitle] as $value) {
            $text = $value === null ? null : self::text($value, Head::MAX_APP_NAME);
            if ($text !== null) {
                return $text;
            }
        }

        return null;
    }

    public static function pageTitle(?Head $head, ?string $breadcrumb = null, ?string $payloadTitle = null, ?string $dictionaryTitle = null): ?string
    {
        foreach ([$head?->titleText(), $breadcrumb, $payloadTitle, $dictionaryTitle] as $value) {
            $text = $value === null ? null : self::text($value, Head::MAX_TITLE);
            if ($text !== null) {
                return $text;
            }
        }

        return null;
    }

    public static function of(?Head $head, ?string $breadcrumb, ?string $payloadTitle, ?string $dictionaryTitle, ?string $brandTitle, string $default): string
    {
        $page = self::pageTitle($head, $breadcrumb, $payloadTitle, $dictionaryTitle);
        $app = self::applicationName($head, $brandTitle);
        if ($page !== null && $app !== null) {
            return strtr($head?->template() ?? Head::DEFAULT_TITLE_TEMPLATE, ['{title}' => $page, '{app}' => $app]);
        }

        return $page ?? $app ?? $default;
    }

    /** Unsafe characters and white space folded to one space, trimmed, cut to `$limit`. */
    public static function text(string $value, int $limit): ?string
    {
        $text = preg_replace('/['.Head::UNSAFE.self::WHITE_SPACE.']+/u', ' ', $value);
        if ($text === null) {
            return null;
        }
        $text = preg_replace('/^[ \x{FEFF}]+|[ \x{FEFF}]+$/u', '', $text) ?? '';
        if ($text === '') {
            return null;
        }
        $cut = mb_substr($text, 0, $limit);

        return preg_replace('/[ \x{FEFF}]+$/u', '', $cut);
    }
}
