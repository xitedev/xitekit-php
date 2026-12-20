<?php

declare(strict_types=1);

use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\AuthLinks;
use Xite\Xitekit\Core\Auth\AuthProvider;
use Xite\Xitekit\Core\Auth\AuthResponse;
use Xite\Xitekit\Core\Auth\RecoveryCodes;
use Xite\Xitekit\Core\Auth\Social;
use Xite\Xitekit\Core\Auth\SocialAction;
use Xite\Xitekit\Core\Auth\SocialProvider;
use Xite\Xitekit\Core\Auth\SocialResponse;
use Xite\Xitekit\Core\Auth\SocialState;
use Xite\Xitekit\Core\Auth\TwoFactorAction;
use Xite\Xitekit\Core\Auth\TwoFactorResponse;
use Xite\Xitekit\Core\Auth\TwoFactorState;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\FormModel;
use Xite\Xitekit\Core\Form\FormPreset;
use Xite\Xitekit\Core\Form\FormStep;
use Xite\Xitekit\Core\Form\GenerateRequest;
use Xite\Xitekit\Core\Form\InputType;
use Xite\Xitekit\Core\Form\SubmitMethod;
use Xite\Xitekit\Core\InvalidPayload;
use Xite\Xitekit\Core\Json\CanonicalJson;
use Xite\Xitekit\Tests\Support\Spec;

function auWire(array $payload, string $schema, ?string $def = null): mixed
{
    $wire = CanonicalJson::decode(CanonicalJson::encode($payload));
    expect(Spec::errors($schema, $def, $wire))->toBe([]);

    return $wire;
}

function auLinks(): AuthLinks
{
    return AuthLinks::make()->forgot('/forgot-password')->register('/register');
}

function auSocial(bool $mayUnlink = true): SocialState
{
    return SocialState::of(
        SocialProvider::linked('google', 'Google', $mayUnlink)->account('s•••@gmail.com')->linkedAt('2026-12-11T10:00:00Z'),
        SocialProvider::unlinked('telegram', 'Telegram', true),
    );
}

function auTryForm(Form $form): ?string
{
    try {
        $form->toArray();

        return null;
    } catch (InvalidPayload $error) {
        return $error->getMessage();
    }
}

describe('auth forms', function (): void {
    it('rebuilds the auth fixtures', function (string $file, Closure $build): void {
        $form = $build();

        expect(auWire($form->toArray(), 'auth'))->toEqual(Spec::json("fixtures/auth/valid/{$file}.json"));
    })->with([
        'login' => ['login', fn (): Form => AuthForms::login()->links(auLinks())],
        'login without links' => ['login-without-links', fn (): Form => AuthForms::login()],
        'login without remember' => ['login-without-remember', fn (): Form => AuthForms::login()->links(auLinks())->withoutRemember()],
        'registration disabled' => ['login-registration-disabled', fn (): Form => AuthForms::login()->links(AuthLinks::make()->forgot('/forgot-password'))],
        'external register' => ['login-external-register', fn (): Form => AuthForms::login()->links(AuthLinks::make()->forgot('/forgot-password')->register('https://id.example.com/register'))],
        'providers' => ['login-providers', fn (): Form => AuthForms::login()->links(auLinks())->providers(
            AuthProvider::make('google', 'Continue with Google', '/auth/google/redirect'),
            AuthProvider::make('telegram', 'Continue with Telegram', '/auth/telegram/redirect'),
            AuthProvider::make('corp-sso', 'Continue with Corp', '/auth/corp-sso/redirect')->icon('i-lucide-building'),
        )],
        'login phone' => ['login-phone', fn (): Form => AuthForms::loginPhone(AuthForms::phoneInput(['UA']))->withoutRemember()],
        'login code' => ['login-phone-code', fn (): Form => AuthForms::loginCode(AuthForms::phoneInput(['UA']))],
        'forgot' => ['forgot', fn (): Form => AuthForms::forgot()],
        'forgot phone' => ['forgot-phone', fn (): Form => AuthForms::forgotPhone(AuthForms::phoneInput(['UA']))],
        'reset' => ['reset', fn (): Form => AuthForms::reset('example-reset-token', 'user@example.com')],
        'reset code' => ['reset-phone-code', fn (): Form => AuthForms::resetCode()],
        'register' => ['register', fn (): Form => AuthForms::register()],
        'register phone' => ['register-phone', fn (): Form => AuthForms::registerPhoneWith([[Field::text('name')->autocomplete('name')->required(), '']], AuthForms::phoneInput(['UA']))],
        'register invitation' => ['register-invitation-code', fn (): Form => AuthForms::register()->field(Field::hidden('code'))->value('code', 'invite-7Q2X')],
        'register contact phone' => ['register-email-with-contact-phone', fn (): Form => Form::preset(FormPreset::Register, 'auth.register', AuthForms::REGISTER)
            ->field(Field::text('name')->autocomplete('name')->required())
            ->field(Field::email('email')->autocomplete('username')->required())
            ->field(Field::phone('phone')->autocomplete('tel')->label('Contact phone'))
            ->field(Field::password('password')->autocomplete('new-password')->confirmation()->required())
            ->value('password_confirmation', '')
            ->submit(method: SubmitMethod::Post)],
        'verify' => ['verify', fn (): Form => AuthForms::verify('We sent a verification link to user@example.com.')],
        'otp' => ['otp', fn (): Form => AuthForms::otp()],
        'otp sign-up' => ['otp-sign-up-password', fn (): Form => AuthForms::otpSignUp()],
        'two-factor' => ['twofactor', fn (): Form => AuthForms::twoFactor()->withoutField('recovery_code')->withFieldReplaced(Field::input(InputType::Text, 'code')->autocomplete('one-time-code')->maxLength(6))],
        'two-factor remember' => ['twofactor-recovery-remember', fn (): Form => AuthForms::twoFactor()->rememberDevice()],
        'profile edit' => ['profile-edit', fn (): Form => AuthForms::profileEdit('Example User', 'user@example.com')],
        'profile edit app field' => ['profile-edit-application-field', fn (): Form => AuthForms::profileEditWith([
            [Field::text('first_name')->label('First name')->autocomplete('given-name')->required(), 'Example'],
            [Field::text('name')->autocomplete('name')->required(), 'Example User'],
        ], 'user@example.test')],
        'profile password' => ['profile-password', fn (): Form => AuthForms::profilePassword()],
        'two-factor disabled' => ['profile-twofactor-disabled', fn (): Form => AuthForms::profileTwoFactor(TwoFactorState::disabled())],
        'two-factor enabled' => ['profile-twofactor-enabled', fn (): Form => AuthForms::profileTwoFactor(TwoFactorState::enabled(7, true))],
        'two-factor required' => ['profile-twofactor-required', fn (): Form => AuthForms::profileTwoFactor(TwoFactorState::enabled(2, false))],
        'two-factor by code' => ['profile-twofactor-code-reauth', fn (): Form => AuthForms::profileTwoFactorWithCode(TwoFactorState::enabled(10, true, false))],
        'social' => ['profile-social', fn (): Form => AuthForms::profileSocial(auSocial())],
        'social by code' => ['profile-social-code-reauth', fn (): Form => AuthForms::profileSocialWithCode(auSocial(false))],
    ]);

    it('rebuilds the auth answers', function (): void {
        $codes = ['k7m2q-x9p4t', 'b3n8r-w5c2h', 'd4f6j-t8v3m', 'g2h5k-p9q7r', 'm8n3p-c4x6w', 'r5t7v-h2j8k', 'w9x4y-f3g6n', 'z2c8d-m5b7q'];
        $setup = Spec::json('fixtures/auth/defs/twoFactorResponse/valid/setup.json')->setup;

        expect(auWire(AuthResponse::redirectTo('/admin')->message('Welcome back.')->toArray(), 'auth', 'response'))->toEqual(Spec::json('fixtures/auth/defs/response/valid/redirect.json'))
            ->and(auWire(SocialResponse::redirectTo('/auth/telegram/redirect')->toArray(), 'auth', 'socialResponse'))->toEqual(Spec::json('fixtures/auth/defs/socialResponse/valid/redirect.json'))
            ->and(auWire(SocialResponse::unlinked()->toArray(), 'auth', 'socialResponse'))->toEqual(Spec::json('fixtures/auth/defs/socialResponse/valid/unlinked.json'))
            ->and(auWire(TwoFactorResponse::disabled()->toArray(), 'auth', 'twoFactorResponse'))->toEqual(Spec::json('fixtures/auth/defs/twoFactorResponse/valid/disabled.json'))
            ->and(auWire(TwoFactorResponse::recoveryCodes($codes)->toArray(), 'auth', 'twoFactorResponse'))->toEqual(Spec::json('fixtures/auth/defs/twoFactorResponse/valid/recovery-codes.json'))
            ->and(auWire(TwoFactorResponse::setup($setup->secret, $setup->otpauthUri)->toArray(), 'auth', 'twoFactorResponse'))->toEqual(Spec::json('fixtures/auth/defs/twoFactorResponse/valid/setup.json'));
        foreach (['setup-sha256', 'setup-sha512'] as $file) {
            $setup = Spec::json("fixtures/auth/defs/twoFactorResponse/valid/{$file}.json")->setup;
            expect(TwoFactorResponse::setup($setup->secret, $setup->otpauthUri)->toArray()['setup']['secret'])->toBe($setup->secret);
        }
    });

    it('never dumps a secret or recovery codes', function (): void {
        $setup = Spec::json('fixtures/auth/defs/twoFactorResponse/valid/setup.json')->setup;
        $dump = print_r(TwoFactorResponse::setup($setup->secret, $setup->otpauthUri), true);

        expect($dump)->not->toContain($setup->secret)
            ->and(fn () => serialize(TwoFactorResponse::disabled()))->toThrow(LogicException::class)
            ->and(print_r(AuthForms::otp()->value('code', '482913'), true))->not->toContain('482913')
            ->and(print_r(AuthForms::twoFactor()->value('recovery_code', 'k7m2q-x9p4t'), true))->not->toContain('k7m2q')
            ->and(print_r(AuthForms::reset('example-reset-token', 'a@example.test'), true))->not->toContain('example-reset-token')
            ->and(print_r(TwoFactorResponse::recoveryCodes(['k7m2q-x9p4t', 'b3n8r-w5c2h', 'd4f6j-t8v3m', 'g2h5k-p9q7r', 'm8n3p-c4x6w', 'r5t7v-h2j8k', 'w9x4y-f3g6n', 'z2c8d-m5b7q']), true))->not->toContain('k7m2q');
    });

    it('refuses a two-factor setup the spec refuses', function (string $secret, string $uri): void {
        expect(TwoFactorResponse::setupProblem($secret, $uri))->not->toBeNull()
            ->and(fn () => TwoFactorResponse::setup($secret, $uri))->toThrow(InvalidArgumentException::class);
    })->with([
        'short secret' => ['JBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?secret=JBSWY3DPEHPK3PXP'],
        'lower case' => [strtolower('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'otpauth://totp/A:b?secret=jbswy3dpehpk3pxpjbswy3dpehpk3pxp'],
        'not whole' => [str_repeat('A', 33), 'otpauth://totp/A:b?secret='.str_repeat('A', 33)],
        'hotp' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://hotp/A:b?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'],
        'other secret' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?secret=KBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'],
        'no secret' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?issuer=A'],
        'image' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&image=https%3A%2F%2Fexample.test%2Fa.png'],
        'md5' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&algorithm=MD5'],
        'period' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&period=60'],
        'twice' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&SECRET=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'],
        'bad escape' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=%G1'],
        'space' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A b?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'],
        'fragment' => ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/A:b?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP#x'],
    ]);

    it('refuses weak or repeated recovery codes', function (array $codes): void {
        expect(RecoveryCodes::problem($codes))->not->toBeNull()
            ->and(fn () => TwoFactorResponse::recoveryCodes($codes))->toThrow(InvalidArgumentException::class);
    })->with([
        'too few' => [['k7m2q-x9p4t']],
        'too many' => [array_map(fn (int $n): string => sprintf('abcd%02d-x9p4t', $n), range(1, 17))],
        'digits only' => [['12345-67890', 'b3n8r-w5c2h', 'd4f6j-t8v3m', 'g2h5k-p9q7r', 'm8n3p-c4x6w', 'r5t7v-h2j8k', 'w9x4y-f3g6n', 'z2c8d-m5b7q']],
        'short group' => [['k7m-2qx9p4t', 'b3n8r-w5c2h', 'd4f6j-t8v3m', 'g2h5k-p9q7r', 'm8n3p-c4x6w', 'r5t7v-h2j8k', 'w9x4y-f3g6n', 'z2c8d-m5b7q']],
        'repeat after case' => [['K7M2Q-X9P4T', 'k7m2q-x9p4t', 'd4f6j-t8v3m', 'g2h5k-p9q7r', 'm8n3p-c4x6w', 'r5t7v-h2j8k', 'w9x4y-f3g6n', 'z2c8d-m5b7q']],
        'keyed' => [['a' => 'k7m2q-x9p4t', 'b' => 'b3n8r-w5c2h', 'c' => 'd4f6j-t8v3m', 'd' => 'g2h5k-p9q7r', 'e' => 'm8n3p-c4x6w', 'f' => 'r5t7v-h2j8k', 'g' => 'w9x4y-f3g6n', 'h' => 'z2c8d-m5b7q']],
        'not strings' => [[1, 2, 3, 4, 5, 6, 7, 8]],
        'repeat after hyphens' => [['k7m2qx9p4t', 'k7m2q-x9p4t', 'd4f6j-t8v3m', 'g2h5k-p9q7r', 'm8n3p-c4x6w', 'r5t7v-h2j8k', 'w9x4y-f3g6n', 'z2c8d-m5b7q']],
    ]);

    it('normalizes recovery codes', function (): void {
        expect(RecoveryCodes::normalize(" K7M2Q-x9p4t\t"))->toBe('k7m2qx9p4t');
    });

    it('keeps the two-factor and social state honest', function (): void {
        expect(TwoFactorState::disabled()->offers(TwoFactorAction::Enable))->toBeTrue()
            ->and(TwoFactorState::enabled(3, false)->offers(TwoFactorAction::Disable))->toBeFalse()
            ->and(TwoFactorState::disabledWithoutActions()->toArray())->toBe(['status' => 'disabled', 'actions' => []])
            ->and(fn () => TwoFactorState::enabled(17, true))->toThrow(InvalidArgumentException::class)
            ->and(fn () => TwoFactorState::enabled(-1, true))->toThrow(InvalidArgumentException::class)
            ->and(auSocial()->provider('google')?->offers(SocialAction::Unlink))->toBeTrue()
            ->and(auSocial()->provider('github'))->toBeNull();
    });

    it('refuses social parts the spec refuses', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'account subject' => [fn () => SocialProvider::linked('google', 'Google', true)->account('108234567890123456789')],
        'account url' => [fn () => SocialProvider::linked('google', 'Google', true)->account('https://t.me/someone')],
        'account token' => [fn () => SocialProvider::linked('google', 'Google', true)->account('eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiIxIn0.c2ln')],
        'blank account' => [fn () => SocialProvider::linked('google', 'Google', true)->account('   ')],
        'account when unlinked' => [fn () => SocialProvider::unlinked('google', 'Google', true)->account('Jane')],
        'linked at when unlinked' => [fn () => SocialProvider::unlinked('google', 'Google', true)->linkedAt('2026-12-11T10:00:00Z')],
        'bad id' => [fn () => SocialProvider::linked('Google', 'Google', true)],
        'blank label' => [fn () => SocialProvider::linked('google', ' ', true)],
        'long label' => [fn () => AuthProvider::make('google', str_repeat('x', 81), '/auth/google')],
        'duplicate id' => [fn () => SocialState::of(SocialProvider::linked('google', 'Google', true), SocialProvider::unlinked('google', 'Google', true))],
        'no providers' => [fn () => SocialState::of()],
        'href absolute' => [fn () => AuthProvider::make('google', 'Google', 'https://accounts.google.com/o/oauth2/v2/auth')],
        'href query' => [fn () => AuthProvider::make('google', 'Google', '/auth/google?next=/x')],
        'href fragment' => [fn () => AuthProvider::make('google', 'Google', '/auth/google#a')],
        'href xk' => [fn () => AuthProvider::make('google', 'Google', '/_xk/auth/logout')],
        'href protocol relative' => [fn () => AuthProvider::make('google', 'Google', '//evil.example/start')],
        'nine providers' => [fn () => AuthForms::login()->providers(...array_map(fn (int $n): AuthProvider => AuthProvider::make("p{$n}", 'P', "/auth/p{$n}"), range(1, 9)))],
        'duplicate button' => [fn () => AuthForms::login()->providers(AuthProvider::make('google', 'G', '/auth/g'), AuthProvider::make('google', 'G', '/auth/h'))],
        'link answer to xk' => [fn () => SocialResponse::redirectTo('/_xk/profile/social')],
        'link http' => [fn () => AuthLinks::make()->register('http://id.example.com/register')],
        'link script' => [fn () => AuthLinks::make()->forgot('javascript:alert(1)')],
        'link protocol relative' => [fn () => AuthLinks::make()->forgot('//evil.example/forgot')],
        'account newline' => [fn () => SocialProvider::linked('google', 'Google', true)->account("Jane\nDoe")],
        'account bidi' => [fn () => SocialProvider::linked('google', 'Google', true)->account("Jane\u{202E}Doe")],
        'account digits with space' => [fn () => SocialProvider::linked('google', 'Google', true)->account('108234567890 ')],
        'label bidi' => [fn () => AuthProvider::make('google', "Google\u{202E}", '/auth/google')],
        'phone named otherwise' => [fn () => AuthForms::loginCode(Field::phone('mobile')->autocomplete('tel'))],
        'response absolute' => [fn () => AuthResponse::redirectTo('https://evil.example/')],
    ]);

    it('accepts display accounts and start endpoints', function (): void {
        expect(Social::isDisplayAccount('@someone'))->toBeTrue()
            ->and(Social::isDisplayAccount('j.doe'))->toBeTrue()
            ->and(Social::isDisplayAccount('Jane Doe'))->toBeTrue()
            ->and(Social::isStartHref('/auth/google/redirect'))->toBeTrue()
            ->and(Social::isStartHref('/_xk'))->toBeFalse();
    });

    it('refuses preset forms that break the preset rules', function (Closure $build, string $problem): void {
        expect(auTryForm($build()))->toContain($problem);
    })->with([
        'links off auth' => [fn () => AuthForms::profileEdit('A', 'a@example.test')->links(auLinks()), '`links`'],
        'links on a plain form' => [fn () => Form::make('people', '/admin/people')->links(auLinks()), '`links`'],
        'providers off login' => [fn () => AuthForms::register()->providers(AuthProvider::make('google', 'Google', '/auth/google')), '`providers`'],
        'two-factor state elsewhere' => [fn () => AuthForms::profilePassword()->twoFactor(TwoFactorState::disabled()), '`twoFactor`'],
        'social state elsewhere' => [fn () => AuthForms::profilePassword()->social(auSocial()), '`social`'],
        'two-factor without state' => [fn () => Form::preset(FormPreset::ProfileTwoFactor, 'profile.twofactor', AuthForms::PROFILE_TWO_FACTOR)->field(Field::password('current_password')), 'needs `twoFactor`'],
        'social without state' => [fn () => Form::preset(FormPreset::ProfileSocial, 'profile.social', AuthForms::PROFILE_SOCIAL)->field(Field::password('current_password')), 'needs `social`'],
        'two-factor without reauth' => [fn () => AuthForms::profileTwoFactor(TwoFactorState::enabled(5, true))->withoutField('current_password'), 'current-password input or a `code`'],
        'disabled by code' => [fn () => AuthForms::profileTwoFactorWithCode(TwoFactorState::disabled()), 'disabled'],
        'social without reauth' => [fn () => AuthForms::profileSocial(auSocial())->withoutField('current_password'), 'current-password input or a `code`'],
        'two-factor on auth endpoint' => [fn () => Form::preset(FormPreset::ProfileTwoFactor, 'profile.twofactor', '/_xk/auth/two-factor')->twoFactor(TwoFactorState::disabled())->field(Field::password('current_password')), '/_xk/profile/'],
        'foreign endpoint' => [fn () => Form::preset(FormPreset::Login, 'auth.login', '/login')->field(Field::email('email')->autocomplete('username')), 'presetRules'],
        'modal' => [fn () => AuthForms::forgot()->modal(), 'page form'],
        'model' => [fn () => AuthForms::profileEdit('A', 'a@example.test')->model(FormModel::of(1)), 'page form'],
        'email without autocomplete' => [fn () => AuthForms::register()->withFieldReplaced(Field::email('email')->required()), 'autocomplete'],
        'unlabelled field' => [fn () => AuthForms::register()->field(Field::text('company')), 'D29'],
        'blank label' => [fn () => AuthForms::register()->field(Field::text('company')->label('  ')), 'D29'],
        'code autocomplete' => [fn () => AuthForms::twoFactor()->withFieldReplaced(Field::input(InputType::Text, 'code')->autocomplete('off')), 'D112'],
        'recovery autocomplete' => [fn () => AuthForms::twoFactor()->withFieldReplaced(Field::input(InputType::Text, 'recovery_code')->autocomplete('one-time-code')), 'D112'],
        'two-factor code value' => [fn () => AuthForms::twoFactor()->value('code', '123456'), 'never echoed'],
        'recovery value' => [fn () => AuthForms::twoFactor()->value('recovery_code', 'k7m2q-x9p4t'), 'never echoed'],
        'otp value' => [fn () => AuthForms::otp()->value('code', '123456'), 'never echoed'],
        'reset code value' => [fn () => AuthForms::resetCode()->value('code', '12345678'), 'never echoed'],
        'reauth code value' => [fn () => AuthForms::profileTwoFactorWithCode(TwoFactorState::enabled(5, true))->value('code', '123456'), 'never echoed'],
        'password value' => [fn () => AuthForms::profilePassword()->value('current_password', 'hunter2'), 'D20'],
        'login email and phone' => [fn () => AuthForms::login()->field(AuthForms::phoneInput(['UA'])), 'D109'],
        'phone sign-up password' => [fn () => AuthForms::registerPhoneWith([], AuthForms::phoneInput(['UA']))->field(Field::password('password')->autocomplete('new-password')), 'D109'],
        'otp with phone' => [fn () => AuthForms::otp()->field(AuthForms::phoneInput(['UA'])), 'D109'],
        'non-geographic' => [fn () => AuthForms::loginCode(AuthForms::phoneInput(['UA'])->nonGeographic()), 'D114'],
        'consent without state' => [fn () => Form::preset(FormPreset::Consent, 'auth.consent', '/_xk/auth/consent')->field(Field::password('current_password')), 'needs `consent`'],
        'profile mcp without state' => [fn () => Form::preset(FormPreset::ProfileMcp, 'profile.mcp', '/_xk/profile/mcp')->field(Field::password('current_password')), 'needs `mcp`'],
        'steps' => [fn () => AuthForms::register()->step(FormStep::of('one', 'One', ['name', 'email']))->step(FormStep::of('two', 'Two', ['password'])), 'steps'],
    ]);

    it('lets the reset token travel but no other secret', function (): void {
        expect(AuthForms::reset('example-reset-token', 'a@example.test')->toArray()['values']->token)->toBe('example-reset-token')
            ->and(auTryForm(AuthForms::profileEdit('A', 'a@example.test')->field(Field::hidden('token')->label('Token'))->value('token', 'example-token')))->toContain('token')
            ->and(auTryForm(Form::make('people', '/admin/people')->field(Field::hidden('token'))->value('token', 'example-token')))->toContain('token');
    });

    it('never generates on guest forms (D81)', function (): void {
        $form = AuthForms::register()->field(Field::text('handle')->label('Handle')->generator('slug'));

        expect(GenerateRequest::read('{"values":{}}')->target($form, 'handle'))->toBeNull()
            ->and(GenerateRequest::read('{"values":{}}')->target(Form::make('people', '/admin/people')->field(Field::text('handle')->generator('slug')), 'handle')?->name)->toBe('handle')
            ->and(GenerateRequest::read('{"values":{}}')->target(AuthForms::profileEdit('A', 'a@example.test')->field(Field::text('handle')->label('Handle')->generator('slug')), 'handle')?->name)->toBe('handle');
    });

    it('clears one-time codes when a form is shown again', function (): void {
        expect(AuthForms::otp()->value('code', '482913')->withoutPasswordValues()->toArray()['values']->code)->toBe('')
            ->and(AuthForms::resetCode()->value('code', '48291355')->value('password', 'x')->withoutPasswordValues()->toArray()['values']->code)->toBe('');
    });

    it('labels dictionary fields', function (): void {
        expect(Form::dictionaryLabels(Field::email('email')))->toBeTrue()
            ->and(Form::dictionaryLabels(Field::password('pin')->autocomplete('new-password')))->toBeTrue()
            ->and(Form::dictionaryLabels(Field::password('current_password')))->toBeTrue()
            ->and(Form::dictionaryLabels(Field::text('first_name')))->toBeFalse()
            ->and(AuthForms::login()->presetKind())->toBe(FormPreset::Login)
            ->and(AuthForms::login()->isAuthPreset())->toBeTrue()
            ->and(AuthForms::profilePassword()->isProfilePreset())->toBeTrue();
    });
});
