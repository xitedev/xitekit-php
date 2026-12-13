<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Table\Command;
use Xite\Xitekit\Core\Table\CommandResponse;
use Xite\Xitekit\Core\ValidationError;

/**
 * A row or global `action` call {@see Calls::button()} resolved (D39), with the answers D40
 * gives it per client. For a row command the handler checks the command's ability and row
 * policy against {@see $row} (`forbidden()`), runs it, then answers with `answer()`.
 *
 * ```php
 * $button = Calls::button($request, $table, $key, '/items', $scope);
 * if (! $request->user()->can('items.publish') || $button->row?->record->status !== 'draft') {
 *     $button->forbidden();
 * }
 * $button->row->record->update(['status' => 'published']);
 *
 * return $button->answer(CommandResponse::make());
 * ```
 *
 * @template T
 */
final readonly class Button
{
    /**
     * @param  Reached<T>|null  $row  the row of a row command, through the actor's scope; null for a global command
     * @param  string  $location  where an Inertia visit lands: the body's `return` on the table page, else the page
     *
     * @internal
     */
    public function __construct(
        public Command $command,
        public ?Reached $row,
        public string $location,
        private Client $client,
    ) {}

    /**
     * Success: a JSON client gets `200` with `buttonResponse`, or `204` without a body for no
     * answer; an Inertia visit gets `303` to the answer's `redirect`, else to {@see $location}.
     * Toasts on an Inertia visit are refused (a `LogicException`) until the adapter flashes
     * them into the next visit's `xk.notify`: they would be lost.
     */
    public function answer(?CommandResponse $answer = null): Response
    {
        if ($this->client === Client::Inertia) {
            if ($answer !== null && $answer->toasts() !== []) {
                throw new LogicException('toasts of an Inertia command call are not flashed yet');
            }

            return new RedirectResponse($answer?->landsAt() ?? $this->location, 303);
        }

        return $answer === null ? new Response('', 204) : new JsonResponse($answer);
    }

    /**
     * A refusal the user reads, such as a domain rule (D40): a JSON client gets `422` with the
     * message under the command key; an Inertia visit gets `303` to {@see $location} with the
     * message in the next visit's `errors`. Never put submitted input in the message.
     */
    public function refuse(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($this->client === Client::Inertia) {
            return PageFormAnswers::back($request, $this->location, [$this->command->key => $message]);
        }

        return new JsonResponse(ValidationError::of($this->command->key, $message)->message($message), 422);
    }

    /** A conflict (D40): a JSON client gets `409` with `{message}`; an Inertia visit is answered as {@see refuse()}. */
    public function conflict(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($this->client === Client::Inertia) {
            return $this->refuse($request, $message);
        }

        return new JsonResponse(['message' => $message], 409);
    }

    /** `403` `{message}` for every client, an Inertia visit included: never a redirect (D40). */
    public function forbidden(): never
    {
        throw new AccessDeniedHttpException;
    }

    /** `404` `{message}` for every client (D40). */
    public function notFound(): never
    {
        throw new NotFoundHttpException;
    }
}
