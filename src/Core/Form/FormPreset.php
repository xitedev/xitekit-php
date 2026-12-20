<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Form;

use Xite\Xitekit\Core\Auth\AuthForms;

/**
 * The preset of an auth or profile page form (§8.6). It names the default fields, titles and
 * buttons the server started from; the wire stays `kind: "form"`. Build preset forms with
 * {@see AuthForms}.
 */
enum FormPreset: string
{
    case Login = 'auth.login';
    case Register = 'auth.register';
    case Forgot = 'auth.forgot';
    case Reset = 'auth.reset';
    case Verify = 'auth.verify';
    case Otp = 'auth.otp';
    case TwoFactor = 'auth.twofactor';
    case ProfileEdit = 'profile.edit';
    case ProfilePassword = 'profile.password';
    case ProfileTwoFactor = 'profile.twofactor';
    case ProfileSocial = 'profile.social';
    case Consent = 'auth.consent';
    case ProfileMcp = 'profile.mcp';

    public function isAuth(): bool
    {
        return str_starts_with($this->value, 'auth.');
    }

    public function isProfile(): bool
    {
        return str_starts_with($this->value, 'profile.');
    }

    /** A preset whose one-time inputs are two-factor codes (D76, D215, D241, D242). */
    public function isTwoFactor(): bool
    {
        return in_array($this, [self::TwoFactor, self::ProfileTwoFactor, self::ProfileSocial, self::Consent, self::ProfileMcp], true);
    }
}
