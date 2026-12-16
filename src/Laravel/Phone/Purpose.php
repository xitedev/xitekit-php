<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Phone;

/** What a one-time code is for (D109 item 3: a code is bound to its purpose). */
enum Purpose: string
{
    case SignIn = 'sign_in';
    case SignUp = 'sign_up';
    case Reset = 'reset';
    case Change = 'change';

    /** The session key of this purpose's pending request (sign-in and sign-up share one). */
    public function sessionKey(): string
    {
        return match ($this) {
            self::SignIn, self::SignUp => '_xk_otp.code',
            self::Reset => '_xk_otp.reset',
            self::Change => '_xk_otp.change',
        };
    }
}
