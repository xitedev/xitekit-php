<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Social;

use InvalidArgumentException;
use Xite\Xitekit\Core\Auth\AuthProvider;
use Xite\Xitekit\Core\Auth\Social;

/**
 * A provider the application offers (D215). Its client comes from `services.{id}`:
 * `client_id`, `client_secret` and `redirect`, the absolute callback URL registered with the
 * provider (`https://`, or `http://` only in the `local` and `testing` environments). A provider
 * without all three is not offered: no button, its start and callback answer `404`.
 */
final class Provider
{
    /**
     * Parameters the flow sets itself or that would change how the answer comes back:
     * {@see self::parameter()} refuses them (any case).
     */
    private const array RESERVED = [
        'client_id', 'client_secret', 'redirect_uri', 'response_type', 'response_mode', 'scope',
        'state', 'nonce', 'code', 'code_challenge', 'code_challenge_method', 'code_verifier',
        'request', 'request_uri',
    ];

    private ?string $icon = null;

    /** @var array<string, string> */
    private array $parameters = [];

    private function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $start,
        private bool $requiresTwoFactor,
        public readonly ProviderKind $kind,
    ) {
        if (! Social::isStartHref($start)) {
            throw new InvalidArgumentException("`{$start}` is not a start endpoint (D215)");
        }
    }

    /**
     * Google (OpenID Connect): `prompt=select_account`, so every start shows the account
     * choice, PKCE S256 and a nonce, and the D215 item 3 claim checks of the ID token, which comes
     * straight from Google's token endpoint over TLS. `$start` is the application's start
     * endpoint, such as `/auth/google/redirect`.
     */
    public static function google(string $start): self
    {
        $provider = new self('google', 'Google', $start, false, ProviderKind::Google);
        $provider->parameters['prompt'] = 'select_account';

        return $provider;
    }

    /**
     * Telegram (OpenID Connect at `oauth.telegram.org`, HTTP Basic client authentication):
     * scopes `openid profile` only, the ID token checked against Telegram's keys (RS256 or
     * ES256) and the D215 item 3 claims, and two-factor required for sign-in and linking (D215
     * item 7). `services.telegram.client_id` is the bot's id from BotFather; the callback URL is
     * an allowed URL there.
     */
    public static function telegram(string $start): self
    {
        return new self('telegram', 'Telegram', $start, true, ProviderKind::Telegram);
    }

    /** The button's icon from the built-in set. */
    public function icon(string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    /** Sign in and link only actors with confirmed two-factor (D215 item 7; Telegram's default). */
    public function requiresTwoFactor(): self
    {
        $this->requiresTwoFactor = true;

        return $this;
    }

    /**
     * An authorization parameter, such as `hl`.
     *
     * @throws InvalidArgumentException for a parameter the flow sets itself or one that changes how the answer comes back
     */
    public function parameter(string $name, string $value): self
    {
        if (in_array(strtolower($name), self::RESERVED, true) || ($this->kind === ProviderKind::Google && strtolower($name) === 'prompt')) {
            throw new InvalidArgumentException("the flow sets the `{$name}` parameter itself");
        }
        $this->parameters[$name] = $value;

        return $this;
    }

    /** @return array<string, string> */
    public function parameters(): array
    {
        return $this->parameters;
    }

    public function needsTwoFactor(): bool
    {
        return $this->requiresTwoFactor;
    }

    /** The client id, secret and absolute callback URL, or null when the provider is not configured. */
    public function client(): ?ProviderClient
    {
        $config = config("services.{$this->id}");
        if (! is_array($config)) {
            return null;
        }
        $id = is_string($config['client_id'] ?? null) ? trim($config['client_id']) : '';
        $secret = is_string($config['client_secret'] ?? null) ? trim($config['client_secret']) : '';
        $redirect = is_string($config['redirect'] ?? null) ? trim($config['redirect']) : '';
        $plainHttp = in_array(app()->environment(), ['local', 'testing'], true);
        $absolute = str_starts_with($redirect, 'https://') || ($plainHttp && str_starts_with($redirect, 'http://'));
        if ($id === '' || $secret === '' || ! $absolute || preg_match('/[\s#]/', $redirect) === 1) {
            return null;
        }

        return new ProviderClient($id, $secret, $redirect);
    }

    /** The login page button. */
    public function button(): AuthProvider
    {
        $button = AuthProvider::make($this->id, "Continue with {$this->label}", $this->start);

        return $this->icon === null ? $button : $button->icon($this->icon);
    }
}
