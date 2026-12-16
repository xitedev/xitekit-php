<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Workbench\App\Models\User;
use Xite\Xitekit\Laravel\Phone\OtpLimits;
use Xite\Xitekit\Laravel\Phone\OtpMessage;
use Xite\Xitekit\Laravel\Phone\OtpSender;
use Xite\Xitekit\Laravel\Phone\PhoneAccounts;
use Xite\Xitekit\Laravel\Phone\PhoneAuth;
use Xite\Xitekit\Laravel\Phone\PhoneNumber;
use Xite\Xitekit\Laravel\Phone\PhonePages;
use Xite\Xitekit\Laravel\Phone\Purpose;
use Xite\Xitekit\Tests\Support\AdapterApp;
use Xite\Xitekit\Tests\Support\EnforcedCsrf;

const MEMBER_NUMBER = '+380501234567';
const OTHER_NUMBER = '+380501112233';
const FREE_NUMBER = '+380507654321';
const REFUSED_NUMBER = '+380509990000';

beforeEach(function (): void {
    config(['auth.providers.users.model' => User::class, 'session.driver' => 'array']);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('phone')->nullable();
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });
    DB::table('users')->insert([
        ['id' => 3, 'name' => 'Member User', 'email' => 'member@example.test', 'phone' => MEMBER_NUMBER, 'password' => Hash::make('Synthetic-Pass-4821')],
        ['id' => 4, 'name' => 'Other User', 'email' => 'other@example.test', 'phone' => OTHER_NUMBER, 'password' => Hash::make('Synthetic-Pass-4821')],
        ['id' => 5, 'name' => 'Refused User', 'email' => 'refused@example.test', 'phone' => REFUSED_NUMBER, 'password' => Hash::make('Synthetic-Pass-4821')],
    ]);
    AdapterApp::install();
    $this->sent = new ArrayObject;
    $this->failing = new ArrayObject;
    $sender = new class($this->sent, $this->failing) implements OtpSender
    {
        public function __construct(private ArrayObject $sent, private ArrayObject $failing) {}

        public function send(OtpMessage $message): void
        {
            if (count($this->failing) > 0) {
                throw new RuntimeException("provider refused {$message->number}");
            }
            $this->sent->append($message);
        }
    };
    $accounts = new class extends PhoneAccounts
    {
        public function accepts(PhoneNumber $number): bool
        {
            return str_starts_with($number->e164, '+380') && $number->e164 !== REFUSED_NUMBER;
        }

        public function find(PhoneNumber $number): ?Authenticatable
        {
            return User::query()->where('phone', $number->e164)->first();
        }

        public function create(PhoneNumber $number, array $fields, #[SensitiveParameter] ?string $password): ?Authenticatable
        {
            if ($this->find($number) !== null) {
                return null;
            }
            $id = DB::table('users')->insertGetId(['name' => (string) ($fields['name'] ?? ''), 'email' => 'new@example.test', 'phone' => $number->e164, 'password' => Hash::make((string) $password)]);

            return User::query()->find($id);
        }

        public function resetPassword(Authenticatable $user, #[SensitiveParameter] string $password): void
        {
            DB::table('users')->where('id', $user->getAuthIdentifier())->update(['password' => Hash::make($password)]);
        }

        public function changeNumber(Authenticatable $user, PhoneNumber $to): bool
        {
            return $this->find($to) === null
                && DB::table('users')->where('id', $user->getAuthIdentifier())->update(['phone' => $to->e164]) === 1;
        }
    };
    $pages = new PhonePages('/login', '/login/code-request', '/login/code', '/forgot-password', '/reset-password', '/profile/phone');
    $phone = PhoneAuth::make($accounts, $sender, $pages, ['UA'])->limits(new OtpLimits(numbersPerSession: 2));
    $current = static fn (): ?PhoneNumber => PhoneNumber::stored((string) DB::table('users')->where('id', Auth::id())->value('phone'), 'UA');
    Route::middleware('web')->group(function () use ($phone, $current): void {
        Route::post('/phone/code-login', fn (Request $request) => $phone->requestCode($request, Purpose::SignIn));
        Route::post('/phone/register', fn (Request $request) => $phone->requestCode($request, Purpose::SignUp, ['name' => 'New User']));
        Route::post('/phone/forgot', fn (Request $request) => $phone->requestCode($request, Purpose::Reset));
        Route::post('/phone/code', function (Request $request) use ($phone) {
            $verified = $phone->verify($request);

            return ['user' => $verified->user->getAuthIdentifier(), 'signedUp' => $verified->signedUp];
        });
        Route::post('/phone/reset', fn (Request $request) => $phone->reset($request));
        Route::post('/phone/change', fn (Request $request) => $phone->requestChange($request, Auth::user(), $current()));
        Route::post('/phone/change/confirm', fn (Request $request) => ['phone' => $phone->confirmChange($request, Auth::user(), $current())->e164]);
    });
    $this->withoutMiddleware(EnforcedCsrf::class);
});

$number = fn (string $e164): array => ['values' => ['phone' => ['number' => $e164, 'country' => 'UA']]];
$code = fn (string $code, array $more = []): array => ['values' => ['code' => $code, ...$more]];
$password = ['password' => 'fresh-pass-word-one', 'password_confirmation' => 'fresh-pass-word-one'];

/** @return list<array{string, ?string, string}> */
function sentOf(ArrayObject $sent): array
{
    return array_map(fn (OtpMessage $m): array => [$m->number, $m->code, $m->purpose->value], $sent->getArrayCopy());
}

it('answers a known and an unknown number alike and sends only to the account', function () use ($number): void {
    $known = $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    $unknown = $this->postJson('/phone/code-login', $number(FREE_NUMBER))->assertOk();
    expect($known->json())->toBe($unknown->json())->toBe(['redirect' => '/login/code', 'message' => PhoneAuth::SENT])
        ->and(sentOf($this->sent))->toHaveCount(1)
        ->and($this->sent[0]->number)->toBe(MEMBER_NUMBER)
        ->and($this->sent[0]->code)->toMatch('/^\d{6}$/');
    $this->postJson('/phone/code-login', $number('380501234567'))->assertStatus(422)->assertJsonPath('errors.phone', [PhoneAuth::PHONE_INVALID]);
});

it('signs in with the sent code once', function () use ($number, $code): void {
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    $sent = (string) $this->sent[0]->code;
    $this->postJson('/phone/code', $code('000000'))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
    $this->postJson('/phone/code', $code($sent))->assertOk()->assertExactJson(['user' => 3, 'signedUp' => false]);
    $this->postJson('/phone/code', $code($sent))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
});

it('voids a code after three wrong tries', function () use ($number, $code): void {
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    $sent = (string) $this->sent[0]->code;
    foreach (range(1, 3) as $_) {
        $this->postJson('/phone/code', $code('000000'))->assertStatus(422);
    }
    $this->postJson('/phone/code', $code($sent))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
});

it('sends one code a minute and caps the numbers of a session', function () use ($number): void {
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    expect(sentOf($this->sent))->toHaveCount(1);
    $this->travel(61)->seconds();
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    expect(sentOf($this->sent))->toHaveCount(2);
    $this->postJson('/phone/code-login', $number(OTHER_NUMBER))->assertOk();
    $this->postJson('/phone/code-login', $number(FREE_NUMBER))->assertStatus(429);
    expect(sentOf($this->sent))->toHaveCount(3);
});

it('resets the password with an 8-digit code and never signs in', function () use ($number, $code, $password): void {
    $this->postJson('/phone/forgot', $number(MEMBER_NUMBER))->assertOk()->assertJsonPath('redirect', '/reset-password');
    $sent = (string) $this->sent[0]->code;
    expect($sent)->toMatch('/^\d{8}$/')->and($this->sent[0]->purpose)->toBe(Purpose::Reset);
    $this->postJson('/phone/reset', $code('00000000', $password))->assertStatus(422);
    $this->postJson('/phone/reset', $code($sent, $password))->assertOk()->assertJsonPath('redirect', '/login');
    expect(Auth::check())->toBeFalse()
        ->and(Hash::check('fresh-pass-word-one', (string) DB::table('users')->where('id', 3)->value('password')))->toBeTrue();
    $this->postJson('/phone/reset', $code($sent, $password))->assertStatus(422);
});

it('changes the number only to a free one, with a notice to the old number', function () use ($number, $code): void {
    Auth::login(User::query()->findOrFail(3));
    $taken = $this->postJson('/phone/change', $number(OTHER_NUMBER))->assertOk();
    expect(sentOf($this->sent))->toBe([]);
    $this->travel(61)->seconds();
    $free = $this->postJson('/phone/change', $number(FREE_NUMBER))->assertOk();
    expect($taken->json())->toBe($free->json())
        ->and(sentOf($this->sent))->toHaveCount(2)
        ->and([$this->sent[0]->number, $this->sent[0]->purpose])->toBe([FREE_NUMBER, Purpose::Change])
        ->and([$this->sent[1]->number, $this->sent[1]->code])->toBe([MEMBER_NUMBER, null]);
    $sent = (string) $this->sent[0]->code;
    Auth::login(User::query()->findOrFail(4));
    $this->postJson('/phone/change/confirm', $code($sent))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
    Auth::login(User::query()->findOrFail(3));
    $this->postJson('/phone/change/confirm', $code($sent))->assertOk()->assertExactJson(['phone' => FREE_NUMBER]);
    expect(DB::table('users')->where('id', 3)->value('phone'))->toBe(FREE_NUMBER)
        ->and(DB::table('users')->where('id', 4)->value('phone'))->toBe(OTHER_NUMBER);
});

it('sends nothing for a request refused by the CSRF check', function () use ($number): void {
    $this->withMiddleware(EnforcedCsrf::class);
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertStatus(419);
    expect(sentOf($this->sent))->toBe([]);
});

it('reads numbers as E.164 of an offered country and never a non-geographic one', function (): void {
    $read = fn (string $n, mixed $country = 'UA'): ?string => PhoneNumber::parse(['number' => $n, 'country' => $country], ['UA', 'PL'])?->e164;
    expect($read('+380 50 123-45-67', 'ua'))->toBe(MEMBER_NUMBER)
        ->and($read('+48 (12) 345.67.89', 'PL'))->toBe('+48123456789')
        ->and($read('380501234567'))->toBeNull()
        ->and($read('+0501234567'))->toBeNull()
        ->and($read('+38050'))->toBeNull()
        ->and($read('+3805012345678901'))->toBeNull()
        ->and($read('+38050123456a'))->toBeNull()
        ->and($read(MEMBER_NUMBER, 'DE'))->toBeNull()
        ->and($read('+80012345678'))->toBeNull()
        ->and($read('+979 1234 5678'))->toBeNull()
        ->and($read('+80012345678', null))->toBeNull()
        ->and(PhoneNumber::parse(MEMBER_NUMBER, ['UA']))->toBeNull()
        ->and(PhoneNumber::stored('+88212345678', 'UA'))->toBeNull()
        ->and(PhoneNumber::stored('80012345678', 'UA'))->toBeNull()
        ->and(PhoneNumber::stored(MEMBER_NUMBER, 'ua'))->toBeNull()
        ->and(PhoneNumber::stored(MEMBER_NUMBER, 'UA')?->e164)->toBe(MEMBER_NUMBER)
        ->and(print_r(PhoneNumber::stored(MEMBER_NUMBER, 'UA'), true))->not->toContain('1234567')
        ->and(print_r(new OtpMessage(MEMBER_NUMBER, '123456', Purpose::SignIn, 'en'), true))->not->toContain('123456');
});

it('keeps D109 limits and never sends all zeros', function (): void {
    expect((new OtpLimits)->withinD109())->toBeTrue()
        ->and(fn () => new OtpLimits(triesPerCode: 5))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new OtpLimits(digits: 4))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new OtpLimits(codeSeconds: 3600))->toThrow(InvalidArgumentException::class);
    $generate = (new ReflectionMethod(PhoneAuth::class, 'generateCode'))->getClosure();
    foreach (range(1, 200) as $_) {
        expect($generate(1))->not->toBe('0');
    }
    expect($generate(8))->toMatch('/^\d{8}$/')
        ->and(array_unique(array_map(fn () => $generate(8), range(1, 50))))->toHaveCount(50);
});

it('signs up a free number once, checking the password before the code', function () use ($number, $code, $password): void {
    $taken = $this->postJson('/phone/register', $number(MEMBER_NUMBER))->assertOk();
    $this->travel(61)->seconds();
    $free = $this->postJson('/phone/register', $number(FREE_NUMBER))->assertOk();
    expect($taken->json())->toBe($free->json())->and(sentOf($this->sent))->toHaveCount(1)
        ->and([$this->sent[0]->number, $this->sent[0]->purpose])->toBe([FREE_NUMBER, Purpose::SignUp]);
    $sent = (string) $this->sent[0]->code;
    $this->postJson('/phone/code', $code($sent, ['password' => 'fresh-pass-word-one', 'password_confirmation' => 'other']))->assertStatus(422)->assertJsonMissingPath('errors.code');
    $this->postJson('/phone/code', $code($sent, $password))->assertOk()->assertJsonPath('signedUp', true);
    expect(DB::table('users')->where('phone', FREE_NUMBER)->value('name'))->toBe('New User');
});

it('refuses a sign-up code for a number taken meanwhile', function () use ($number, $code, $password): void {
    $this->postJson('/phone/register', $number(FREE_NUMBER))->assertOk();
    DB::table('users')->insert(['name' => 'Fast User', 'email' => 'fast@example.test', 'phone' => FREE_NUMBER, 'password' => 'x']);
    $this->postJson('/phone/code', $code((string) $this->sent[0]->code, $password))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
    expect(DB::table('users')->where('phone', FREE_NUMBER)->count())->toBe(1);
});

it('locks a number after its failure budget, even for the right code', function () use ($number, $code): void {
    foreach (range(1, 4) as $round) {
        $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
        foreach (range(1, $round === 4 ? 1 : 3) as $_) {
            $this->postJson('/phone/code', $code('000000'))->assertStatus(422);
        }
        $this->travel(61)->seconds();
    }
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    expect(sentOf($this->sent))->toHaveCount(5);
    $this->postJson('/phone/code', $code((string) $this->sent[4]->code))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
});

it('binds a code to its purpose, its session and its lifetime', function () use ($number, $code, $password): void {
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    $sent = (string) $this->sent[0]->code;
    $this->postJson('/phone/reset', $code($sent, $password))->assertStatus(422);
    $this->travel(601)->seconds();
    $this->postJson('/phone/code', $code($sent))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    $this->flushSession();
    $this->postJson('/phone/code', $code((string) $this->sent[1]->code))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
});

it('voids a pending sign-in code when the password is reset', function () use ($number, $code, $password): void {
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk();
    $this->travel(61)->seconds();
    $this->postJson('/phone/forgot', $number(MEMBER_NUMBER))->assertOk();
    $this->postJson('/phone/reset', $code((string) $this->sent[1]->code, $password))->assertOk();
    $this->postJson('/phone/code', $code((string) $this->sent[0]->code))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
});

it('answers a refused number and a failed delivery like any other', function () use ($number): void {
    $this->postJson('/phone/code-login', $number(REFUSED_NUMBER))->assertOk()->assertJsonPath('message', PhoneAuth::SENT);
    expect(sentOf($this->sent))->toBe([]);
    $this->failing->append(true);
    Log::spy();
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER))->assertOk()->assertJsonPath('message', PhoneAuth::SENT);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['purpose' => Purpose::SignIn->value] && ! str_contains($message, '1234567'));
    $this->postJson('/phone/code-login', $number(MEMBER_NUMBER), ['X-Inertia' => 'true'])->assertStatus(303)->assertHeader('Location', '/login/code');
});

it('sends nothing for a change to the same number and refuses a change taken meanwhile', function () use ($number, $code): void {
    Auth::login(User::query()->findOrFail(3));
    $this->postJson('/phone/change', $number(MEMBER_NUMBER))->assertOk();
    expect(sentOf($this->sent))->toBe([]);
    $this->postJson('/phone/change', $number(FREE_NUMBER))->assertOk();
    DB::table('users')->where('id', 4)->update(['phone' => FREE_NUMBER]);
    $this->postJson('/phone/change/confirm', $code((string) $this->sent[0]->code))->assertStatus(422)->assertJsonPath('errors.code', [PhoneAuth::INVALID]);
});

it('refuses limits looser than D109 and reads numeric counters from any store', function (): void {
    expect(fn () => new OtpLimits(resetDigits: 6))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new OtpLimits(prefixLength: 9))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new OtpLimits(numberLockMaxSeconds: 60))->toThrow(InvalidArgumentException::class);
    $counted = (new ReflectionMethod(PhoneAuth::class, 'counted'))->getClosure();
    expect($counted('7'))->toBe(7)->and($counted(7))->toBe(7)->and($counted(null))->toBe(0)->and($counted('x'))->toBe(0);
});
