<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Auth;

use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormPreset;
use Xite\Xitekit\Core\Form\InputType;
use Xite\Xitekit\Core\Form\SubmitMethod;

/**
 * Auth and profile page forms (§8.6): ordinary page forms with a preset, no model, an endpoint
 * under `/_xk/auth/` or `/_xk/profile/` and `autocomplete` on every password and email input.
 * The app may add or replace fields afterwards; each builder matches its spec fixture
 * (`fixtures/auth/valid/*.json`). Forms without a title or submit label take them from the
 * renderer's dictionaries (D15). An `auth.*` page renders in the `auth` layout.
 *
 * Every rendered field the dictionaries do not label carries a `label` (D29), input names are
 * unique (D28), a password input never carries a value (D20), and one-time codes are never
 * echoed (D76, D109): a form that breaks one fails to render.
 */
final class AuthForms
{
    public const string LOGIN = '/_xk/auth/login';

    /** POST, answers a redirect; logout is an action, not a form. */
    public const string LOGOUT = '/_xk/auth/logout';

    public const string FORGOT = '/_xk/auth/forgot-password';

    public const string RESET = '/_xk/auth/reset-password';

    public const string REGISTER = '/_xk/auth/register';

    public const string VERIFY = '/_xk/auth/email-verification';

    public const string TWO_FACTOR = '/_xk/auth/two-factor';

    /** Sign-in by code (D109): its own endpoint, never the password one. */
    public const string LOGIN_CODE = '/_xk/auth/login-code';

    /** The code page of a phone flow (D109). */
    public const string OTP = '/_xk/auth/code';

    public const string PROFILE = '/_xk/profile';

    public const string PROFILE_PASSWORD = '/_xk/profile/password';

    /** Actions post to `{endpoint}/enable`, `/confirm`, `/recovery-codes` and `/disable` (D76). */
    public const string PROFILE_TWO_FACTOR = '/_xk/profile/two-factor';

    /** Actions post to `{endpoint}/link` and `/unlink` (D215). */
    public const string PROFILE_SOCIAL = '/_xk/profile/social';

    /** Endpoint of the `auth.consent` page form (D241): approve and deny post here. */
    public const string AUTH_CONSENT = '/_xk/auth/consent';

    /** Endpoint of the `profile.mcp` page form (D242); its calls go under it. */
    public const string PROFILE_MCP = '/_xk/profile/mcp';

    public const string PHONE = 'phone';

    public const string CODE = 'code';

    public const int CODE_MAX_LENGTH = 8;

    private function __construct() {}

    /** `auth.login`: email, password and remember-me; add `links()` and `providers()` as offered. */
    public static function login(): Form
    {
        return Form::preset(FormPreset::Login, 'auth.login', self::LOGIN)
            ->title('Sign in')
            ->field(Field::email('email')->autocomplete('username')->required())
            ->field(Field::password('password')->autocomplete('current-password')->required())
            ->field(Field::checkbox('remember'))
            ->submit('Sign in', SubmitMethod::Post);
    }

    /** `auth.login` by phone and password (D109): a failure is `auth.failed` under `phone`. */
    public static function loginPhone(Field $phone): Form
    {
        self::requirePhone($phone);

        return Form::preset(FormPreset::Login, 'auth.login', self::LOGIN)
            ->field($phone)->value(self::PHONE, null)
            ->field(Field::password('password')->autocomplete('current-password')->required())
            ->field(Field::checkbox('remember'))
            ->submit(method: SubmitMethod::Post);
    }

    /** The sign-in-by-code form (D109): only the number; every accepted submit goes to {@see self::otp()}. */
    public static function loginCode(Field $phone): Form
    {
        self::requirePhone($phone);

        return Form::preset(FormPreset::Login, 'auth.login.code', self::LOGIN_CODE)
            ->field($phone)->value(self::PHONE, null)
            ->submit(method: SubmitMethod::Post);
    }

    /** `auth.forgot`: the email to send a reset link to. */
    public static function forgot(): Form
    {
        return Form::preset(FormPreset::Forgot, 'auth.forgot', self::FORGOT)
            ->field(Field::email('email')->autocomplete('email')->required())
            ->submit(method: SubmitMethod::Post);
    }

    /** `auth.forgot` by phone (D109): answers like a code request and goes to {@see self::resetCode()}. */
    public static function forgotPhone(Field $phone): Form
    {
        self::requirePhone($phone);

        return Form::preset(FormPreset::Forgot, 'auth.forgot', self::FORGOT)
            ->field($phone)->value(self::PHONE, null)
            ->submit(method: SubmitMethod::Post);
    }

    /** `auth.reset`: a new password for the reset `$token` the user brought in the link. */
    public static function reset(#[\SensitiveParameter] string $token, string $email): Form
    {
        return Form::preset(FormPreset::Reset, 'auth.reset', self::RESET)
            ->field(Field::hidden('token'))
            ->field(Field::email('email')->autocomplete('username')->required())
            ->field(self::newPassword())
            ->value('token', $token)
            ->value('email', $email)
            ->value('password_confirmation', '')
            ->submit(method: SubmitMethod::Post);
    }

    /** `auth.reset` by code (D109): the code and a new password; the pending reset lives in the session. */
    public static function resetCode(): Form
    {
        return Form::preset(FormPreset::Reset, 'auth.reset', self::RESET)
            ->field(self::codeInput())
            ->field(self::newPassword())
            ->value('password_confirmation', '')
            ->submit(method: SubmitMethod::Post);
    }

    /** `auth.register`: name, email (the account name) and a confirmed new password. */
    public static function register(): Form
    {
        return self::registerWith([[self::nameInput(), '']]);
    }

    /**
     * `auth.register` with the app's own fields and their values in place of `name`, then the
     * preset's email and password inputs. Label every field the dictionaries do not (D29).
     *
     * @param  list<array{0: Field, 1: mixed}>  $fields
     */
    public static function registerWith(array $fields): Form
    {
        return self::withFields(Form::preset(FormPreset::Register, 'auth.register', self::REGISTER), $fields)
            ->field(Field::email('email')->autocomplete('username')->required())
            ->field(self::newPassword())
            ->value('password_confirmation', '')
            ->submit(method: SubmitMethod::Post);
    }

    /**
     * `auth.register` by phone (D109): the app's fields, then the number, and no password (the
     * code page sets it).
     *
     * @param  list<array{0: Field, 1: mixed}>  $fields
     */
    public static function registerPhoneWith(array $fields, Field $phone): Form
    {
        self::requirePhone($phone);

        return self::withFields(Form::preset(FormPreset::Register, 'auth.register', self::REGISTER), $fields)
            ->field($phone)->value(self::PHONE, null)
            ->submit(method: SubmitMethod::Post);
    }

    /** `auth.verify`: the "check your inbox" page; `$description` may name the address. */
    public static function verify(?string $description = null): Form
    {
        $form = Form::preset(FormPreset::Verify, 'auth.verify', self::VERIFY)->submit(method: SubmitMethod::Post);

        return $description === null ? $form : $form->description($description);
    }

    /** `auth.otp`: the code page of a sign-in by code (D109); it shows nothing about the number. */
    public static function otp(): Form
    {
        return Form::preset(FormPreset::Otp, 'auth.otp', self::OTP)
            ->field(self::codeInput())
            ->submit(method: SubmitMethod::Post);
    }

    /** `auth.otp` of a phone sign-up (D109): the code and the new password only its holder sets. */
    public static function otpSignUp(): Form
    {
        return self::otp()->field(self::newPassword())->value('password_confirmation', '');
    }

    /** `profile.edit`: name and email of the signed-in actor. */
    public static function profileEdit(string $name, string $email): Form
    {
        return self::profileEditWith([[self::nameInput(), $name]], $email);
    }

    /**
     * `profile.edit` with the app's own fields and their values in place of `name`, then the
     * preset's email input.
     *
     * @param  list<array{0: Field, 1: mixed}>  $fields
     */
    public static function profileEditWith(array $fields, string $email): Form
    {
        return self::withFields(Form::preset(FormPreset::ProfileEdit, 'profile.edit', self::PROFILE), $fields)
            ->field(Field::email('email')->autocomplete('email')->required())
            ->value('email', $email)
            ->submit(method: SubmitMethod::Post);
    }

    /** `profile.password`: the current and a confirmed new password. */
    public static function profilePassword(): Form
    {
        return Form::preset(FormPreset::ProfilePassword, 'profile.password', self::PROFILE_PASSWORD)
            ->title('Change password')
            ->field(self::currentPassword())
            ->field(Field::input(InputType::Password, 'password')->autocomplete('new-password')->confirmation())
            ->value('password_confirmation', '');
    }

    /**
     * `auth.twofactor`: the sign-in challenge after a correct password (D76), with a TOTP `code`
     * and a `recovery_code`. Drop the recovery input with `withoutField('recovery_code')` for an
     * actor without codes; add {@see Form::rememberDevice()} only when the app offers it. Give
     * it no title that names the actor.
     */
    public static function twoFactor(): Form
    {
        return Form::preset(FormPreset::TwoFactor, 'auth.twofactor', self::TWO_FACTOR)
            ->field(Field::input(InputType::Text, 'code')->autocomplete('one-time-code')->maxLength(16))
            ->field(Field::input(InputType::Text, 'recovery_code')->autocomplete('off')->maxLength(64)->trim(true));
    }

    /** `profile.twofactor`: the actor's two-factor settings, re-authenticated by current password (D76). */
    public static function profileTwoFactor(TwoFactorState $state): Form
    {
        return self::settings(FormPreset::ProfileTwoFactor, 'profile.twofactor', self::PROFILE_TWO_FACTOR)
            ->twoFactor($state)
            ->field(self::currentPassword());
    }

    /**
     * `profile.twofactor` for an actor without a password: re-authentication by a TOTP or
     * recovery code. Only while enabled (a disabled form needs a current password).
     */
    public static function profileTwoFactorWithCode(TwoFactorState $state): Form
    {
        return self::settings(FormPreset::ProfileTwoFactor, 'profile.twofactor', self::PROFILE_TWO_FACTOR)
            ->twoFactor($state)
            ->field(self::reauthCode());
    }

    /** `profile.social`: the actor's sign-in providers, re-authenticated by current password (D215). */
    public static function profileSocial(SocialState $state): Form
    {
        return self::settings(FormPreset::ProfileSocial, 'profile.social', self::PROFILE_SOCIAL)
            ->social($state)
            ->field(self::currentPassword());
    }

    /** `profile.social` for an actor without a password who has two-factor: re-authentication by code. */
    public static function profileSocialWithCode(SocialState $state): Form
    {
        return self::settings(FormPreset::ProfileSocial, 'profile.social', self::PROFILE_SOCIAL)
            ->social($state)
            ->field(Field::input(InputType::Text, 'code')->autocomplete('one-time-code'));
    }

    /**
     * The account's number on a phone form (D109): a required `phone` field with
     * `autocomplete: tel`, offering `$countries` (the first preselected). Normalize the
     * submitted number to E.164 before any lookup.
     *
     * @param  list<string>  $countries
     */
    public static function phoneInput(array $countries = []): Field
    {
        $field = Field::phone(self::PHONE)->autocomplete('tel')->required();

        return $countries === [] ? $field : $field->country($countries[0])->countries($countries);
    }

    /** The D109 rules key on the account input named `phone`. */
    private static function requirePhone(Field $phone): void
    {
        if ($phone->name !== self::PHONE) {
            throw new \InvalidArgumentException('the account number input of a phone form is named `phone` (D109)');
        }
    }

    /**
     * `auth.consent`: the page where the signed-in actor approves an AI agent's connection to
     * the MCP server (D241). While `$state` re-authenticates a level, the form carries the field
     * `$reauth` asks for; with {@see McpReauth::Signin} it carries none and asks no level again
     * (send `write` and `full` as not allowed unless the primary sign-in is at most 5 minutes
     * old). Approve and deny are plain-JSON calls answered by {@see ConsentResponse}.
     */
    public static function consent(ConsentState $state, McpReauth $reauth): Form
    {
        $state = clone $state;
        if ($reauth === McpReauth::Signin) {
            $state->reauth();
        }
        $form = Form::preset(FormPreset::Consent, 'auth.consent', self::AUTH_CONSENT)->consent($state);

        return $state->reauthNamesALevel() ? self::mcpReauth($form, $reauth) : $form;
    }

    /**
     * `profile.mcp`: the signed-in actor's personal MCP tokens and connected agents (D242), with
     * the re-authentication field `$state->reauth` asks for. Every action is a plain-JSON call
     * answered by {@see McpResponse}.
     */
    public static function profileMcp(McpState $state): Form
    {
        return self::mcpReauth(Form::preset(FormPreset::ProfileMcp, 'profile.mcp', self::PROFILE_MCP)->mcp($state), $state->reauth);
    }

    private static function mcpReauth(Form $form, McpReauth $reauth): Form
    {
        return match ($reauth) {
            McpReauth::Password => $form->field(self::currentPassword())->value('current_password', ''),
            McpReauth::Code => $form->field(Field::input(InputType::Text, 'code')->autocomplete('one-time-code')->label('Code'))->value('code', ''),
            McpReauth::Signin => $form,
        };
    }

    private static function settings(FormPreset $preset, string $id, string $endpoint): Form
    {
        return Form::preset($preset, $id, $endpoint);
    }

    private static function currentPassword(): Field
    {
        return Field::input(InputType::Password, 'current_password')->autocomplete('current-password')->currentPassword();
    }

    private static function reauthCode(): Field
    {
        return Field::input(InputType::Text, 'code')->autocomplete('one-time-code')->maxLength(16);
    }

    private static function codeInput(): Field
    {
        return Field::input(InputType::Text, self::CODE)->autocomplete('one-time-code')->maxLength(self::CODE_MAX_LENGTH)->required();
    }

    private static function newPassword(): Field
    {
        return Field::password('password')->autocomplete('new-password')->confirmation()->required();
    }

    private static function nameInput(): Field
    {
        return Field::text('name')->autocomplete('name')->required();
    }

    /** @param list<array{0: Field, 1: mixed}> $fields */
    private static function withFields(Form $form, array $fields): Form
    {
        foreach ($fields as [$field, $value]) {
            $form->field($field)->value($field->name, $value);
        }

        return $form;
    }
}
