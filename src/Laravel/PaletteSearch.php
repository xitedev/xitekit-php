<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use LogicException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Xite\Xitekit\Core\Palette\PaletteModule;
use Xite\Xitekit\Core\Palette\PaletteRequest;
use Xite\Xitekit\Core\Palette\PaletteResponse;
use Xite\Xitekit\Core\Palette\PaletteSettings;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * The server search of the command palette, `GET /_xk/palette?q=&module=&cursor=` (D79, D148,
 * D161), read with {@see self::request()} and answered with {@see answer()}.
 *
 * A next-page cursor is the handler's own offset or keyset value, sealed with AES-256-GCM under
 * a key bound to the signed-in actor and the login session, with the module and the term as
 * associated data and its issue time under the MAC: it opens only for the same actor, login
 * session, module and term, within its lifetime, and the client never sees the value in clear.
 * A cursor never widens what the actor may see: scope the next page again.
 *
 * Without a per-login secret (minted at sign-in, see {@see Sealing}) modules answer their first
 * page only. The palette never mints the secret, so concurrent type-ahead calls cannot race a
 * page load into replacing it.
 */
final readonly class PaletteSearch
{
    private const string PURPOSE = 'xitekit palette cursor v2';

    private function __construct(
        #[\SensitiveParameter] private string $q,
        private ?string $module,
        #[\SensitiveParameter] private ?string $cursor,
        private ?string $key,
        private CursorLifetime $lifetime,
    ) {}

    /**
     * The palette call in the spec's order:
     *
     * 1. without `X-Xitekit: 1`, or with `X-Inertia` (the call is plain JSON), it is `400`;
     * 2. a call outside the contract (no `q`, a term too short for `$settings` or over 200
     *    code points, a control character, `module` without `cursor` or the reverse), a cursor
     *    that does not open for this actor, login session, module and term (expired, forged,
     *    issued for another term), and any call while `$settings` turns search off are null:
     *    answer {@see empty()}, never a 4xx.
     *
     * Authorize the palette before this call (`403` when the actor may not use it) and throttle
     * per actor; the library cannot enforce that order. Route it behind authentication: a call
     * inside the contract without a signed-in actor is a server error.
     * Then search only modules the actor may open, inside the actor's scope, matching only
     * values the actor sees unmasked.
     *
     * @throws BadRequestHttpException
     * @throws LogicException without a signed-in actor, a session or `APP_KEY`
     */
    public static function request(Request $request, PaletteSettings $settings, ?CursorLifetime $lifetime = null): ?self
    {
        if (trim((string) $request->headers->get(Protocol::HEADER), " \t") !== '1' || $request->headers->has('X-Inertia')) {
            throw new BadRequestHttpException('Bad Request');
        }
        if (! $settings->search) {
            return null;
        }
        $parsed = PaletteRequest::parse(Tables::raw($request), $settings->effectiveMinLength());
        if ($parsed === null) {
            return null;
        }
        $lifetime ??= CursorLifetime::default();
        $actor = Sealing::actorOf($request) ?? throw new LogicException('the palette needs a signed-in actor with an int or string auth identifier');
        $secret = Sealing::loginSecret($request, false);
        // Without the secret a key is still derived, so a cursor costs one decryption either way.
        $key = Sealing::key(self::PURPOSE, $actor, $secret ?? Sealing::NO_SECRET);
        $cursor = null;
        if ($parsed->module !== null && $parsed->cursor !== null) {
            $cursor = $lifetime->open($key, self::aad($parsed->module, $parsed->q), $parsed->cursor, true, Date::now()->getTimestamp());
            if ($cursor === null || $cursor === '' || $secret === null) {
                return null;
            }
        }

        return new self($parsed->q, $parsed->module, $cursor, $secret === null ? null : $key, $lifetime);
    }

    /** The `200` answer with no modules (`{modules: []}`), exactly `Cache-Control: no-store`. */
    public static function empty(): JsonResponse
    {
        return self::json(PaletteResponse::empty()->toArray());
    }

    /** The trimmed term (D79 item 2). It may hold personal data: keep it out of logs. */
    public function q(): string
    {
        return $this->q;
    }

    /** Whether to search `$module` in this call: every module on a first page, only the asked one on a next page. */
    public function wants(string $module): bool
    {
        return $this->module === null || $this->module === $module;
    }

    /**
     * Where the asked page of `$module` starts: null for a first page, else the value the
     * handler passed to {@see nextPage()} (only for the module whose next page was asked).
     */
    public function after(string $module): ?string
    {
        return $this->module === $module ? $this->cursor : null;
    }

    /**
     * `$module` with a cursor for its next page: `$after` (the handler's own offset or keyset
     * value, at most about 340 bytes) sealed for this actor, login session, module and term.
     * Without a per-login secret the module goes out without a cursor.
     *
     * @throws LogicException for an empty `$after` or one too long once sealed
     */
    public function nextPage(PaletteModule $module, #[\SensitiveParameter] string $after): PaletteModule
    {
        if ($after === '') {
            throw new LogicException('palette cursor: empty');
        }
        if ($this->key === null) {
            return $module;
        }
        $sealed = CursorLifetime::seal($this->key, self::aad($module->id, $this->q), $after, Date::now()->getTimestamp());
        if (! PaletteRequest::isCursor($sealed)) {
            throw new LogicException('palette cursor: over 512 characters once sealed; shorten the cursor');
        }

        return $module->cursor($sealed);
    }

    /**
     * The `200` answer (D79 item 3, D105): bare JSON with exactly `Cache-Control: no-store`,
     * modules without results left out; on a next-page call only the asked module is kept.
     * Every cursor must come from {@see nextPage()} of this search.
     *
     * @throws LogicException for a cursor this search did not seal (nothing is sent)
     */
    public function answer(PaletteResponse $answer): JsonResponse
    {
        $wire = $answer->toArray();
        if ($this->module !== null) {
            $wire['modules'] = array_values(array_filter($wire['modules'], fn (array $module): bool => $module['id'] === $this->module));
        }
        foreach ($wire['modules'] as $module) {
            $cursor = $module['cursor'] ?? null;
            if (! is_string($cursor)) {
                continue;
            }
            $sealedHere = $this->key !== null && is_string($module['id'])
                && $this->lifetime->open($this->key, self::aad($module['id'], $this->q), $cursor, true, Date::now()->getTimestamp()) !== null;
            if (! $sealedHere) {
                throw new LogicException('palette cursor: not sealed by PaletteSearch::nextPage()');
            }
        }

        return self::json($wire);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['q' => '<redacted>', 'module' => (string) $this->module];
    }

    private static function aad(string $module, string $q): string
    {
        return Sealing::framed([self::PURPOSE, $module, $q]);
    }

    /** @param  array<string, mixed>  $wire */
    private static function json(array $wire): JsonResponse
    {
        $response = new JsonResponse($wire);
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }
}
