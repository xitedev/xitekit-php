<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

use Xite\Xitekit\Core\Check;

/** The pages of the phone flows (local hrefs). */
final readonly class PhonePages
{
    /**
     * @param  string  $login  the login page a reset ends at
     * @param  string  $signIn  the sign-in-by-code page; a code page without a pending request goes back there
     * @param  string  $code  the `auth.otp` code page
     * @param  string  $forgot  the forgot page (asks for the number)
     * @param  string  $reset  the reset-by-code page
     * @param  string  $change  the page that confirms a number change
     */
    public function __construct(
        public string $login,
        public string $signIn,
        public string $code,
        public string $forgot,
        public string $reset,
        public string $change,
    ) {
        foreach ([$login, $signIn, $code, $forgot, $reset, $change] as $page) {
            Check::localHref($page);
        }
    }
}
