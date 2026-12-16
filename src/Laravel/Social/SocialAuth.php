<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Xite\Xitekit\Core\Auth\AuthForms;
use Xite\Xitekit\Core\Auth\AuthProvider;
use Xite\Xitekit\Core\Auth\Social;
use Xite\Xitekit\Core\Auth\SocialAction;
use Xite\Xitekit\Core\Auth\SocialProvider;
use Xite\Xitekit\Core\Auth\SocialResponse;
use Xite\Xitekit\Core\Auth\SocialState;
use Xite\Xitekit\Core\Check;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Notifications\ToastType;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;
use Xite\Xitekit\Laravel\Login;
use Xite\Xitekit\Laravel\PageFormAnswers;
use Xite\Xitekit\Laravel\Pages;
use Xite\Xitekit\Laravel\Sealing;
use Xite\Xitekit\Laravel\TwoFactor;

/**
 * Sign-in through an external identity provider and the `profile.social` settings (D215), a port
 * of xitekit-rs `social.rs`:
 *
 * - a **flow record** per start, in the cache under an opaque id the session holds, single use,
 *   at most {@see self::FLOW_SECONDS}; only the record sets the mode (sign-in or link), and the
 *   callback requires it;
 * - **one answer for every refusal** (a `303` to the login page with {@see self::PROVIDER_FAILED}
 *   under `email`, or to the settings page with a {@see self::LINK_FAILED} toast); a provider's
 *   error text goes to the log only, as a fixed reason code and a short detail;
 * - **claim checks** of the ID token (`iss`, `aud`/`azp`, `exp`, `iat`, `sub`; a nonce for
 *   Google, Telegram's signature against its keys);
 * - **no bypass**: a found actor goes through {@see TwoFactor::signIn()}, the second step after a
 *   password (D76 items 2 and 5, D215 item 4);
 * - the **`profile.social`** settings: link (after re-authentication, through a link intent bound
 *   to the actor and the login session) and unlink; both end the actor's other sessions.
 *
 * The application stores the links ({@see SocialAccounts}), chooses the providers
 * ({@see Provider}) and audits ({@see SocialAccounts::onEvent()}). Wiring:
 *
 *     GET  /auth/{provider}/redirect      start($request, $provider)            (web)
 *     GET  /auth/{provider}/callback      callback($request, $provider)         (web)
 *     GET  /profile/social                settingsForm($user)                   (signed in)
 *     POST /_xk/profile/social/{action}   action($request, $action)             (signed in)
 *     GET  /login                         AuthForms::login()->providers(...$social->providers())
 *
 * The callback route must be the one in `services.{id}.redirect`, the session cookie
 * `SameSite=Lax` (a `Strict` cookie never reaches the cross-site callback), and the cache a shared
 * store. Behind a proxy, configure `TrustProxies`: the throttles count `$request->ip()`.
 */
final class SocialAuth
{
    /** How long a flow record and a link intent live (D215 items 2 and 6: at most 10 minutes). */
    public const int FLOW_SECONDS = 10 * 60;

    /** Starts and callbacks per address per minute (D215 item 5, RECOMMENDED 10). */
    public const int PER_ADDRESS_PER_MINUTE = 10;

    /** Failed callbacks per provider and address per minute. */
    public const int FAILED_PER_MINUTE = 5;

    /** Every refused sign-in (`auth.login.provider_failed`), under `email`. */
    public const string PROVIDER_FAILED = "Couldn't sign in with {provider}. Sign in with your password, then connect {provider} in your profile.";

    /** A refused link (`auth.profile.social.failed`). */
    public const string LINK_FAILED = "Couldn't connect {provider}. Try again.";

    /** An identity linked to another actor (`auth.profile.social.taken`). */
    public const string LINK_TAKEN = 'This {provider} account is connected to another user.';

    /** A second identity of one provider (`auth.profile.social.already`). */
    public const string LINK_ALREADY = 'Disconnect {provider} first.';

    /** A stored link (`auth.profile.social.linked`). */
    public const string LINKED = '{account} on {provider} is connected.';

    /** Under `provider` for a link or unlink naming no offered provider. */
    public const string PROVIDER_UNKNOWN = 'The provider is invalid.';

    private const string SESSION_FLOW = '_xk_social.flow';

    private const string SESSION_INTENT = '_xk_social.intent';

    private const int DETAIL_LIMIT = 200;

    /** @var list<Provider> */
    private array $providers = [];

    private function __construct(
        private readonly SocialAccounts $accounts,
        private readonly TwoFactor $twoFactor,
        private readonly string $loginPage,
        private readonly string $settingsPage,
        private readonly string $home,
    ) {
        foreach ([$loginPage, $settingsPage, $home] as $page) {
            Check::localHref($page);
        }
    }

    /**
     * The flows over `$accounts`: refused sign-ins go back to `$loginPage`, link answers to
     * `$settingsPage` (the page of the `profile.social` form), and a signed-in actor without a
     * link intent, like a sign-in without an intended page, goes to `$home`. The instance is bound
     * in the container, so a password reset removes the links through it.
     */
    public static function make(SocialAccounts $accounts, TwoFactor $twoFactor, string $loginPage, string $settingsPage, string $home): self
    {
        $social = new self($accounts, $twoFactor, $loginPage, $settingsPage, $home);
        // The container instance is what a password reset removes the links through (D215 item 7).
        app()->instance(self::class, $social);

        return $social;
    }

    /** Offers `$provider` (in this order on the buttons and the settings page). */
    public function provider(Provider $provider): self
    {
        foreach ($this->providers as $known) {
            if ($known->id === $provider->id) {
                throw new InvalidArgumentException("provider `{$provider->id}` offered twice");
            }
        }
        if (count($this->providers) >= Social::MAX_PROVIDERS) {
            throw new InvalidArgumentException('at most '.Social::MAX_PROVIDERS.' providers');
        }
        $this->providers[] = $provider;

        return $this;
    }

    public function accounts(): SocialAccounts
    {
        return $this->accounts;
    }

    /**
     * Removes every link of `$user` and notifies (D215 item 7). The package calls it on a password
     * reset (when `SocialAuth` is bound in the container); call it on an administrator's reset of
     * two-factor, so an identity linked from a stolen session does not outlive the recovery. A
     * password change keeps the links.
     */
    public function forgetLinks(Authenticatable $user): void
    {
        if ($this->accounts->identities($user) === []) {
            return;
        }
        $this->accounts->unlinkAll($user);
        $this->notify($user, new SocialEvent(SocialEventType::LinksRemoved));
    }

    /**
     * The buttons of the login page (`auth.login` `providers`): the offered providers whose
     * client is configured; leave the key out when there is none.
     *
     * @return list<AuthProvider>
     */
    public function providers(): array
    {
        return array_map(static fn (Provider $provider): AuthProvider => $provider->button(), $this->configured());
    }

    // Start ---------------------------------------------------------------------------------

    /**
     * `GET` start endpoint of `$provider`: `404` when it is not offered or not configured, `429`
     * over {@see self::PER_ADDRESS_PER_MINUTE}; with a live link intent of this login session a
     * link flow, otherwise a sign-in flow for a guest (a signed-in actor goes home). Every query
     * parameter is ignored. An Inertia visit gets `409` with `X-Inertia-Location`.
     */
    public function start(Request $request, string $provider): Response
    {
        $config = $this->offered($provider);
        $client = $config?->client();
        if ($config === null || $client === null) {
            return self::notFound();
        }
        $wait = self::overLimit('xksoc:start:'.self::address($request), self::PER_ADDRESS_PER_MINUTE);
        if ($wait !== null) {
            return self::callbackHeaders(self::tooMany($wait));
        }
        $session = $request->session();
        $intentId = $session->pull(self::SESSION_INTENT);
        $intent = is_string($intentId) ? self::take(self::intentKey($intentId)) : null;
        $user = $this->guard()->user();
        $now = self::now();
        if ($user !== null) {
            $linking = $intent !== null
                && ($intent['provider'] ?? null) === $config->id
                && is_string($intent['actor'] ?? null) && hash_equals($intent['actor'], self::actorMark($user))
                && $this->twoFactor->sessionPassed($request, $user)
                && is_string($intent['login'] ?? null) && hash_equals($intent['login'], self::sessionMark($session->getId()))
                && self::fresh($intent['issued'] ?? null);
            if (! $linking) {
                return self::callbackHeaders(new RedirectResponse($this->home, 303));
            }
            $record = ['mode' => 'link', 'provider' => $config->id, 'actor' => $intent['actor'], 'login' => $intent['login'], 'issued' => $now];
        } else {
            $record = ['mode' => 'sign_in', 'provider' => $config->id, 'actor' => null, 'login' => null, 'issued' => $now];
        }
        [$login, $url] = OpenIdClient::begin($config, $client);
        $record['oauth'] = Crypt::encryptString((string) json_encode($login, JSON_THROW_ON_ERROR));
        $old = $session->pull(self::SESSION_FLOW);
        if (is_string($old)) {
            Cache::forget(self::flowKey($old));
        }
        $id = bin2hex(random_bytes(32));
        Cache::put(self::flowKey($id), $record, self::FLOW_SECONDS);
        $session->put(self::SESSION_FLOW, $id);

        return self::callbackHeaders(self::leaveFor($request, $url));
    }

    // Callback ------------------------------------------------------------------------------

    /**
     * `GET` callback of `$provider` (D215 items 2 to 5): always a `303` with `no-store` and
     * `no-referrer`; `404` only for a provider not offered or not configured.
     */
    public function callback(Request $request, string $provider): Response
    {
        $config = $this->offered($provider);
        $client = $config?->client();
        if ($config === null || $client === null) {
            return self::notFound();
        }

        return self::callbackHeaders($this->answerCallback($request, $config, $client));
    }

    private function answerCallback(Request $request, Provider $config, ProviderClient $client): Response
    {
        $session = $request->session();
        // Consumed on every outcome, a cancel included.
        $flowId = $session->pull(self::SESSION_FLOW);
        $record = is_string($flowId) ? self::take(self::flowKey($flowId)) : null;
        $signedIn = $this->guard()->user();
        $address = self::address($request);
        $mode = ($record['mode'] ?? null) === 'link' ? 'link' : 'sign_in';
        // Every callback counts, a refused one included, before any other work.
        $throttled = self::overLimit('xksoc:callback:'.self::address($request), self::PER_ADDRESS_PER_MINUTE) !== null
            || self::counted(Cache::get(self::failedKey($config->id, $address))) >= self::FAILED_PER_MINUTE;
        if ($throttled) {
            if ($record === null && $signedIn !== null) {
                return new RedirectResponse($this->home, 303);
            }

            return $this->refuse($request, $address, $mode, null, $config, RefusalReason::Throttled);
        }
        if ($record === null || ! self::fresh($record['issued'] ?? null)) {
            if ($signedIn !== null) {
                return new RedirectResponse($this->home, 303);
            }

            return $this->refuse($request, $address, 'sign_in', null, $config, RefusalReason::NoFlow);
        }
        if (($record['provider'] ?? null) !== $config->id) {
            return $this->refuse($request, $address, $mode, null, $config, RefusalReason::NoFlow, 'another provider');
        }
        // A sign-in refused before the code is exchanged.
        if ($mode === 'sign_in' && $signedIn !== null) {
            return $this->refuse($request, $address, $mode, null, $config, RefusalReason::SignedIn);
        }
        try {
            $vouched = OpenIdClient::finish($request, self::login($record['oauth'] ?? null), $config, $client, self::now());
        } catch (Unvouched $unvouched) {
            if ($unvouched->reason === null) {
                return new RedirectResponse($mode === 'sign_in' ? $this->loginPage : $this->settingsPage, 303);
            }

            return $this->refuse($request, $address, $mode, null, $config, $unvouched->reason, $unvouched->getMessage());
        }
        $identity = $this->identity($config, $vouched);
        if ($identity === null) {
            return $this->refuse($request, $address, $mode, null, $config, RefusalReason::Claims, 'no subject');
        }

        return $mode === 'sign_in'
            ? $this->signIn($request, $config, $identity, $address)
            : $this->finishLink($request, $config, $record, $identity, $signedIn, $address);
    }

    private function signIn(Request $request, Provider $config, SocialIdentity $identity, string $address): Response
    {
        $user = $this->accounts->find($identity->provider, $identity->subject);
        if ($user === null) {
            return $this->refuse($request, $address, 'sign_in', null, $config, RefusalReason::Unknown);
        }
        if (! $this->accounts->active($user) || ! $this->accounts->allows($user, $identity)) {
            return $this->refuse($request, $address, 'sign_in', $user, $config, RefusalReason::Inactive);
        }
        if ($config->needsTwoFactor() && $this->twoFactor->store()->enrollment($user) === null) {
            return $this->refuse($request, $address, 'sign_in', $user, $config, RefusalReason::TwoFactorRequired);
        }
        $response = $this->twoFactor->signIn($request, $user, false, $this->home);
        $challenged = $this->twoFactor->challengesAt((string) $response->headers->get('Location'));
        $this->notify($user, new SocialEvent($challenged ? SocialEventType::ChallengeOpened : SocialEventType::SignedIn, $config->id));

        return $response;
    }

    /** @param  array<array-key, mixed>  $record */
    private function finishLink(Request $request, Provider $config, array $record, SocialIdentity $identity, ?Authenticatable $user, string $address): Response
    {
        if ($user === null) {
            return $this->refuse($request, $address, 'link', null, $config, RefusalReason::SessionChanged);
        }
        $sameActor = is_string($record['actor'] ?? null) && hash_equals($record['actor'], self::actorMark($user));
        $sameSession = is_string($record['login'] ?? null) && hash_equals($record['login'], self::sessionMark($request->session()->getId()));
        // A session ended meanwhile (a reset, a factor change, another session's link) links nothing.
        if (! $sameActor || ! $sameSession || ! $this->twoFactor->sessionPassed($request, $user)) {
            return $this->refuse($request, $address, 'link', $user, $config, RefusalReason::SessionChanged);
        }
        if ($config->needsTwoFactor() && $this->twoFactor->store()->enrollment($user) === null) {
            return $this->refuse($request, $address, 'link', $user, $config, RefusalReason::TwoFactorRequired);
        }
        if (! $this->accounts->active($user) || ! $this->accounts->allows($user, $identity)) {
            return $this->refuse($request, $address, 'link', $user, $config, RefusalReason::Inactive);
        }

        return match ($this->accounts->link($user, $identity)) {
            LinkOutcome::Taken => $this->withToast($request, ToastType::Error, self::named(self::LINK_TAKEN, $config->label)),
            LinkOutcome::AlreadyLinked => $this->withToast($request, ToastType::Error, self::named(self::LINK_ALREADY, $config->label)),
            LinkOutcome::Linked => (function () use ($request, $user, $config, $identity): Response {
                $this->twoFactor->endOtherSessions($request, $user);
                $this->notify($user, new SocialEvent(SocialEventType::Linked, $config->id, account: $identity->display));

                return $this->withToast($request, ToastType::Success, str_replace('{account}', $identity->display, self::named(self::LINKED, $config->label)));
            })(),
        };
    }

    /** @param  array{id: string, nickname: ?string, verifiedEmail: ?string, hostedDomain: ?string}  $vouched */
    private function identity(Provider $config, array $vouched): ?SocialIdentity
    {
        $subject = trim($vouched['id']);
        if ($subject === '') {
            return null;
        }
        $display = match (true) {
            $vouched['verifiedEmail'] !== null => Claims::maskEmail($vouched['verifiedEmail']),
            $vouched['nickname'] !== null => '@'.$vouched['nickname'],
            default => null,
        };
        if ($display === null || ! Social::isDisplayAccount($display)) {
            $display = $config->label;
        }

        return new SocialIdentity($config->id, $subject, $display, $vouched['verifiedEmail'], $vouched['hostedDomain']);
    }

    private function refuse(Request $request, string $address, string $mode, ?Authenticatable $user, Provider $config, RefusalReason $reason, string $detail = ''): Response
    {
        if ($reason !== RefusalReason::Throttled) {
            self::hit(self::failedKey($config->id, $address), 60);
        }
        self::logRefusal($config->id, $reason, $detail);
        if ($mode === 'link') {
            return $this->withToast($request, ToastType::Error, self::named(self::LINK_FAILED, $config->label));
        }
        $this->notify($user, new SocialEvent(SocialEventType::SignInRefused, $config->id, $reason));

        return PageFormAnswers::back($request, $this->loginPage, ['email' => self::named(self::PROVIDER_FAILED, $config->label)]);
    }

    private function withToast(Request $request, ToastType $type, string $message): Response
    {
        Pages::flash($request, $type, $message);

        return new RedirectResponse($this->settingsPage, 303);
    }

    private function notify(?Authenticatable $user, SocialEvent $event): void
    {
        try {
            $this->accounts->onEvent($user, $event);
        } catch (Throwable) {
            Log::warning('xitekit: a social sign-in event hook failed', ['event' => $event->type->name]);
        }
    }

    // Settings ------------------------------------------------------------------------------

    /**
     * The `social` state of `$user`: every offered, configured provider, linked or not, with the
     * actions the policy allows now (no `unlink` of the last way to sign in, no `link` of a
     * provider that needs two-factor for an actor without it).
     */
    public function state(Authenticatable $user): SocialState
    {
        $identities = $this->accounts->identities($user);
        $enrolled = $this->twoFactor->store()->enrollment($user) !== null;
        $entries = [];
        foreach ($this->configured() as $config) {
            $linked = array_find($identities, static fn (LinkedIdentity $identity): bool => $identity->provider === $config->id);
            if ($linked === null) {
                $entries[] = SocialProvider::unlinked($config->id, $config->label, $enrolled || ! $config->needsTwoFactor());

                continue;
            }
            $entry = SocialProvider::linked($config->id, $config->label, $this->accounts->mayUnlink($user, $config->id));
            if (Social::isDisplayAccount($linked->account)) {
                $entry = $entry->account($linked->account);
            }
            $entries[] = $linked->linkedAt === null ? $entry : $entry->linkedAt($linked->linkedAt);
        }

        return SocialState::of(...$entries);
    }

    /**
     * The `profile.social` form of `$user`: re-authentication with the current password, or with
     * a `code` for an actor without a password who has two-factor. Null when no provider is
     * configured (no settings page then).
     */
    public function settingsForm(Authenticatable $user): ?Form
    {
        if ($this->configured() === []) {
            return null;
        }
        $state = $this->state($user);
        $password = $user->getAuthPassword();
        $withCode = (! is_string($password) || $password === '') && $this->twoFactor->store()->enrollment($user) !== null; // @phpstan-ignore function.alreadyNarrowedType

        return $withCode ? AuthForms::profileSocialWithCode($state) : AuthForms::profileSocial($state);
    }

    /**
     * `POST {endpoint}/{action}` of `profile.social` (`link` or `unlink`, D215 item 6): a
     * plain-JSON call (`X-Xitekit: 1`; `400` with `X-Inertia`) of a signed-in actor (`401`) with
     * `{values, provider}`; `422` under `provider` for a provider not offered, `403` for an action
     * the state does not offer, re-authentication as the two-factor settings (D76 item 3). Every
     * answer is `no-store`.
     */
    public function action(Request $request, string $action): Response
    {
        return ExactHeaderBag::cacheControl($this->answerAction($request, $action), 'no-store');
    }

    private function answerAction(Request $request, string $action): Response
    {
        if ($request->hasHeader('X-Inertia') || trim((string) $request->header('X-Xitekit')) !== '1') {
            return self::error(400, 'Bad Request');
        }
        $wanted = match ($action) {
            'link' => SocialAction::Link,
            'unlink' => SocialAction::Unlink,
            default => null,
        };
        if ($wanted === null) {
            return self::error(404, 'Not Found');
        }
        $user = $this->guard()->user();
        if ($user === null || ! $this->twoFactor->sessionPassed($request, $user)) {
            return self::error(401, 'Unauthenticated.');
        }
        $body = $request->isJson() ? $request->json()->all() : [];
        $provider = is_string($body['provider'] ?? null) ? $this->offered($body['provider']) : null;
        if ($provider === null || $provider->client() === null) {
            return new JsonResponse(ValidationError::of('provider', self::PROVIDER_UNKNOWN)->message(self::PROVIDER_UNKNOWN), 422);
        }
        if (! ($this->state($user)->provider($provider->id)?->offers($wanted) ?? false)) {
            return self::error(403, 'This action is unauthorized.');
        }
        $refused = $this->twoFactor->reauthentication($request, $user);
        if ($refused !== null) {
            return $refused;
        }
        $session = $request->session();
        if ($wanted === SocialAction::Link) {
            $old = $session->pull(self::SESSION_INTENT);
            if (is_string($old)) {
                Cache::forget(self::intentKey($old));
            }
            $id = bin2hex(random_bytes(32));
            Cache::put(self::intentKey($id), [
                'actor' => self::actorMark($user),
                'login' => self::sessionMark($session->getId()),
                'provider' => $provider->id,
                'issued' => self::now(),
            ], self::FLOW_SECONDS);
            $session->put(self::SESSION_INTENT, $id);

            return new JsonResponse(SocialResponse::redirectTo($provider->start)->toArray());
        }
        if ($this->accounts->unlink($user, $provider->id) !== UnlinkOutcome::Unlinked) {
            return self::error(403, 'This action is unauthorized.');
        }
        $this->twoFactor->endOtherSessions($request, $user);
        $this->notify($user, new SocialEvent(SocialEventType::Unlinked, $provider->id));

        return new JsonResponse(SocialResponse::unlinked()->toArray());
    }

    // Helpers -------------------------------------------------------------------------------

    /** @return list<Provider> */
    private function configured(): array
    {
        return array_values(array_filter($this->providers, static fn (Provider $provider): bool => $provider->client() !== null));
    }

    private function offered(string $id): ?Provider
    {
        return array_find($this->providers, static fn (Provider $provider): bool => $provider->id === $id);
    }

    private function guard(): SessionGuard
    {
        return Login::sessionGuard($this->twoFactor->guardName());
    }

    /** @return array<array-key, mixed>|null */
    private static function login(mixed $sealed): ?array
    {
        if (! is_string($sealed)) {
            return null;
        }
        try {
            $login = json_decode(Crypt::decryptString($sealed), true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($login) ? $login : null;
    }

    /**
     * Reads and ends a single-use cache entry: only the request that marked it used gets it (a
     * store's `forget()` may report true for an entry another request already removed).
     *
     * @return array<array-key, mixed>|null
     */
    private static function take(string $key): ?array
    {
        if (preg_match('/:[0-9a-f]{64}$/D', $key) !== 1) {
            return null;
        }
        $value = Cache::get($key);
        if (! is_array($value) || ! Cache::add($key.':used', 1, self::FLOW_SECONDS)) {
            return null;
        }
        Cache::forget($key);

        return $value;
    }

    /** Counts a hit under `$key` for a minute: the seconds left when over `$limit`. */
    private static function overLimit(string $key, int $limit): ?int
    {
        $now = self::now();
        Cache::add($key.':until', $now + 60, 60);
        $count = self::hit($key, 60);
        if ($count <= $limit) {
            return null;
        }
        $until = self::counted(Cache::get($key.':until'));

        return max(1, ($until > 0 ? $until : $now + 60) - $now);
    }

    private static function counted(mixed $value): int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }

    private static function fresh(mixed $issued): bool
    {
        if (! is_int($issued)) {
            return false;
        }
        $age = self::now() - $issued;

        return $age >= 0 && $age <= self::FLOW_SECONDS;
    }

    /**
     * The actor and its credentials as of the intent: a password write between the link request
     * and its callback (a reset that ended a stolen session) links nothing.
     */
    private static function actorMark(Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();
        $password = $user->getAuthPassword();

        return hash_hmac('sha256', Sealing::framed([
            'xitekit.social.actor',
            $user::class,
            is_int($id) || is_string($id) ? (string) $id : throw new LogicException('SocialAuth: an account id is an int or a string'),
            is_string($password) ? $password : '', // @phpstan-ignore function.alreadyNarrowedType
        ]), self::appKey());
    }

    private static function appKey(): string
    {
        $key = Crypt::getKey();

        return $key !== '' ? $key : throw new LogicException('SocialAuth needs APP_KEY');
    }

    /** Counts one hit under `$key` for `$seconds`; a counter that lost its lifetime gets it back. */
    private static function hit(string $key, int $seconds): int
    {
        Cache::add($key, 0, $seconds);
        $count = Cache::increment($key);
        if ($count === false) {
            Cache::add($key, 0, $seconds);
            $count = Cache::increment($key);
        }
        if (! is_int($count) || $count < 1) {
            throw new LogicException('SocialAuth: the cache counts nothing; use an atomic shared store');
        }
        if ($count === 1) {
            Cache::touch($key, $seconds);
        }

        return $count;
    }

    /** The keyed hash of a session id kept in a link intent or a flow record: the raw id never sits in the cache. */
    private static function sessionMark(string $id): string
    {
        return hash_hmac('sha256', Sealing::framed(['xitekit.social.session', $id]), self::appKey());
    }

    private static function named(string $template, string $label): string
    {
        return str_replace('{provider}', $label, $template);
    }

    private static function address(Request $request): string
    {
        return (string) $request->ip();
    }

    private static function logRefusal(string $provider, RefusalReason $reason, string $detail): void
    {
        $detail = mb_substr((string) preg_replace('/\p{Cc}/u', '', mb_scrub($detail, 'UTF-8')), 0, self::DETAIL_LIMIT);
        Log::info('xitekit: social sign-in refused', ['provider' => $provider, 'reason' => $reason->value, 'detail' => $detail]);
    }

    private static function flowKey(string $id): string
    {
        return 'xksoc:flow:'.$id;
    }

    private static function intentKey(string $id): string
    {
        return 'xksoc:intent:'.$id;
    }

    private static function failedKey(string $provider, string $address): string
    {
        return 'xksoc:failed:'.$provider.':'.hash('sha256', $address);
    }

    /** A redirect to a provider; an Inertia visit gets `409` with `X-Inertia-Location`, so the browser leaves with a full page load. */
    private static function leaveFor(Request $request, string $url): Response
    {
        if ($request->hasHeader('X-Inertia')) {
            return new Response('', 409, ['X-Inertia-Location' => $url]);
        }

        return new RedirectResponse($url, 302);
    }

    private static function notFound(): Response
    {
        return ExactHeaderBag::cacheControl(self::error(404, 'Not Found'), 'no-store');
    }

    private static function tooMany(int $seconds): Response
    {
        return new JsonResponse(['message' => PageFormAnswers::THROTTLE_BODY], 429, ['Retry-After' => (string) $seconds]);
    }

    /** `no-store` and `no-referrer` on start and callback answers (D215 item 5). */
    private static function callbackHeaders(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return ExactHeaderBag::cacheControl($response, 'no-store');
    }

    private static function error(int $status, string $message): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }

    private static function now(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
