<?php

declare(strict_types=1);

namespace Xite\Xitekit\Testing\Cases;

use stdClass;
use Xite\Xitekit\Core\Layout\DocumentTitle;
use Xite\Xitekit\Core\Layout\Head;

/**
 * The page checks of `auth` cases: `pageTitle` (D177) and `headAs` (D196).
 *
 * @internal
 */
final class AuthPages
{
    private function __construct() {}

    /**
     * D177: every non-empty source of the page's own title, cleaned as D125 item 2 (`head.title`,
     * the last shared, payload and form page breadcrumb, the payload title), is `$want`, so the
     * answer passes whichever source a renderer prefers.
     *
     * @return list<string>
     */
    public static function titleProblems(string $id, mixed $page, string $want): array
    {
        if (DocumentTitle::text($want, Head::MAX_TITLE) !== $want) {
            throw new MalformedCase("{$id}: `pageTitle` is a title cleaned as D125 item 2 says");
        }
        $text = static function (string $pointer) use ($page): ?string {
            [, $value] = Pointer::get($page, $pointer);

            return is_string($value) ? $value : null;
        };
        $last = static function (string $pointer) use ($page): ?string {
            [, $crumbs] = Pointer::get($page, $pointer);
            $crumb = is_array($crumbs) && $crumbs !== [] ? end($crumbs) : null;

            return $crumb instanceof stdClass && is_string($crumb->title ?? null) ? $crumb->title : null;
        };
        $problems = [];
        foreach ([
            'props.xk.head.title' => $text('/props/xk/head/title'),
            'props.xk.page.breadcrumbs' => $last('/props/xk/page/breadcrumbs'),
            'props.schema.breadcrumbs' => $last('/props/schema/breadcrumbs'),
            'props.schema.page.breadcrumbs' => $last('/props/schema/page/breadcrumbs'),
            'props.schema.title' => $text('/props/schema/title'),
        ] as $source => $value) {
            $title = $value === null ? null : DocumentTitle::text($value, Head::MAX_TITLE);
            if ($title !== null && $title !== $want) {
                $problems[] = sprintf('%s: the page title %s from %s is not %s (D177)', $id, JsonValue::show($title), $source, JsonValue::show($want));
            }
        }

        return $problems;
    }

    /**
     * D196: a challenge page visit's `props.xk.head` without `title` equals that of the login
     * page visit `$login`; a head missing on either side fails.
     *
     * @return list<string>
     */
    public static function headAsProblems(string $id, string $login, Answer $answer, ?Answer $theirs): array
    {
        if ($theirs === null) {
            return ["{$id}: headAs {$login} was not answered"];
        }
        $head = static function (Answer $answer): mixed {
            [, $head] = Pointer::get(AuthPairs::decode($answer->body), '/props/xk/head');
            if (! $head instanceof stdClass) {
                return null;
            }
            $head = clone $head;
            unset($head->title);

            return $head;
        };
        $mine = $head($answer);
        $loginHead = $head($theirs);
        if ($mine === null || $loginHead === null) {
            return ["{$id}: no props.xk.head to compare with {$login}'s (D196)"];
        }

        return JsonValue::equal($mine, $loginHead) ? [] : [sprintf("%s: head unlike %s's without its title (D196): %s against %s", $id, $login, JsonValue::show($mine), JsonValue::show($loginHead))];
    }
}
