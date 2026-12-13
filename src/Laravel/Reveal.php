<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use RuntimeException;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Key;
use Xite\Xitekit\Core\Money\Money;
use Xite\Xitekit\Core\Phone;
use Xite\Xitekit\Core\Table\AuditEntry;
use Xite\Xitekit\Core\Table\RevealRequest;
use Xite\Xitekit\Core\Table\RevealResponse;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * A reveal {@see Calls::reveal()} checked, of a row the actor's scope reached. Pass
 * `Calls::reveal()` the table as declared for the resource, the column masked and `revealable`
 * whoever asks: a table built for the actor drops the target for an actor who sees the value
 * unmasked (a `404` where the spec answers it) and turns the missing right into a `404`, not
 * the `403`. The handler
 * checks the reveal right (`403`), reads the raw value from {@see $row} and answers with
 * {@see answer()}.
 *
 * ```php
 * $reveal = Calls::reveal($request, $table, $scope);
 * abort_unless($request->user()->can('items.phone.reveal'), 403);
 *
 * return $reveal->answer($request->user()->getKey(), 'items', Phone::fromWire(...),
 *     fn (AuditEntry $entry) => AuditLog::create($entry->toArray()));
 * ```
 *
 * @template T
 */
final readonly class Reveal
{
    /** @param Reached<T> $row */
    private function __construct(public RevealRequest $request, public Reached $row) {}

    /**
     * @param  Reached<R>  $row
     * @return self<R>
     *
     * @template R
     *
     * @internal only {@see Calls::reveal()} checks a reveal
     */
    public static function of(RevealRequest $request, Reached $row): self
    {
        return new self($request, $row);
    }

    /**
     * Checks and encodes `$value`, writes the audit entry of this reveal through `$audit`, then
     * answers `{value}` with `Cache-Control: no-store`. An invalid value or entry throws before
     * anything is audited; `$audit` must throw or return `false` when the entry is not written,
     * and either is a `500` without the value.
     *
     * @param  Closure(AuditEntry): mixed  $audit
     * @param  string|null  $at  the UTC instant of the entry; now by default
     *
     * @throws RuntimeException when `$audit` returns `false`
     */
    public function answer(int|string|Key $actor, string $resource, #[\SensitiveParameter] Money|Phone|string|int|bool|null $value, Closure $audit, ?string $at = null): JsonResponse
    {
        // Encoding checks the value: one that cannot go out fails before anything is audited.
        $answer = new JsonResponse(RevealResponse::of($value)->toArray());
        ExactHeaderBag::cacheControl($answer, 'no-store');
        $entry = AuditEntry::reveal($actor, $resource, $this->request, $at ?? Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z'));
        if ($audit($entry) === false) {
            throw new RuntimeException('reveal: the audit entry was not written');
        }

        return $answer;
    }
}
