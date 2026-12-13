<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xite\Xitekit\Core\Access\Reached;
use Xite\Xitekit\Core\Access\Scope;
use Xite\Xitekit\Core\Form\ConflictResponse;
use Xite\Xitekit\Core\Form\Field;
use Xite\Xitekit\Core\Form\Form;
use Xite\Xitekit\Core\Form\GenerateRequest;
use Xite\Xitekit\Core\Form\GenerateResponse;
use Xite\Xitekit\Core\Form\LoadRequest;
use Xite\Xitekit\Core\Form\OptionsRequest;
use Xite\Xitekit\Core\Form\ResolveRequest;
use Xite\Xitekit\Core\Form\SaveRequest;
use Xite\Xitekit\Core\Form\SaveResponse;
use Xite\Xitekit\Core\Form\ValidateRefusal;
use Xite\Xitekit\Core\Form\ValidateRequest;
use Xite\Xitekit\Core\Form\ValidateResponse;
use Xite\Xitekit\Core\Table\QueryString;
use Xite\Xitekit\Core\ValidationError;
use Xite\Xitekit\Laravel\Http\ExactHeaderBag;

/**
 * The readers and answers of the form calls under the protocol prefix (D59, D70, D81, D94,
 * D102), each reaching a sent `key` through the actor's {@see Scope} before anything else: the
 * `X-Xitekit` header (`400`), the body (`400` with the call's fixed message, never the body),
 * then the key (`404`, the same answer for a key that breaks the key rule and one outside the
 * scope; never a create). The handler then checks the form's ability (`403`) for the reached
 * record, builds the form for this actor and record, and only then looks at fields.
 */
final class Forms
{
    public const string CONFLICT_MESSAGE = 'Someone else changed this record. Reload the page to see the current version.';

    private function __construct() {}

    /**
     * `GET {formRef.endpoint}?key=&fill[name]=` of a modal form (D59); a malformed or repeated
     * `key` is `404`. A form that only creates
     * passes a scope that reaches nothing, so any `key` is `404`. Then check the ability, keep
     * only `LoadRequest::fillFor()` of the fill values and answer {@see answer()}: `model`
     * exactly when the record is reached.
     *
     * @param  Scope<T>  $scope
     * @return array{LoadRequest, Reached<T>|null}
     *
     * @template T
     */
    public static function load(Request $request, Scope $scope): array
    {
        self::requireHeader($request);
        $query = self::query($request);
        $load = LoadRequest::parse($query);
        // A repeated `key` is ambiguous: refused like a bad one (stricter than the reference).
        if (count(array_filter(QueryString::pairs($query), static fn (array $pair): bool => $pair[0] === 'key')) > 1) {
            throw new NotFoundHttpException;
        }
        if ($load->key !== null) {
            return [$load, Records::reach($scope, $load->key)];
        }
        if (LoadRequest::sentKey($query)) {
            throw new NotFoundHttpException;
        }

        return [$load, null];
    }

    /**
     * {@see load()} for a form that cannot edit a record (a create form, one that creates a
     * secret): `key` is ignored and the blank form answered (D213), never a record's values.
     */
    public static function loadCreate(Request $request): LoadRequest
    {
        self::requireHeader($request);

        return LoadRequest::parse(self::query($request))->withoutKey();
    }

    /**
     * The owner of an owner-scoped form (D95, D147): its endpoint `/_xk/form/{form}/{owner}`
     * names the owner (a team, a tenant) the created record belongs to. Call it first in EVERY
     * call of the form (load, options, resolve, validate, generate, upload, save), before the
     * form's ability: the `X-Xitekit` header (`400`), then route parameter `$param` through
     * `$owners` (`404`, for a malformed id such as `010` or `1e1` too, so an actor without the
     * ability cannot tell owners apart). Store the reached owner's key; never take the owner
     * from the values or the query.
     *
     * @param  Scope<T>  $owners  the owners the actor may create for
     * @return Reached<T>
     *
     * @template T
     */
    public static function owner(Request $request, string $param, Scope $owners): Reached
    {
        self::requireHeader($request);

        return Records::reachParam($request, $param, $owners);
    }

    /**
     * `GET {endpoint}/options/{name}?..&key=` of an edit form (D94, D102): the record of a sent
     * `key` through the scope (`404`, also for a malformed or repeated one). Then check the
     * form's ability (`403`), then `Form::optionsField()` (`404`, after the ability so an actor
     * without it cannot enumerate fields), and answer through the field's options scope with
     * `OptionsRequest::forField()` of the query: dependency values are the field's own only.
     * A form that cannot edit a record uses {@see createOptions()}, which ignores `key`.
     *
     * @param  Scope<T>  $scope
     * @return array{OptionsRequest, Reached<T>|null}
     *
     * @template T
     */
    public static function options(Request $request, Scope $scope): array
    {
        self::requireHeader($request);
        $query = OptionsRequest::parse(self::query($request));
        if ($query->keyRefused()) {
            throw new NotFoundHttpException;
        }

        return [$query, $query->key === null ? null : Records::reach($scope, $query->key)];
    }

    /**
     * The answer of an options call: `$options` (built over the actor's scope) for `$query`,
     * `OptionsRequest::forField()` of the field it serves, never the request as sent.
     */
    public static function optionsAnswer(ModelOptions $options, OptionsRequest $query): JsonResponse
    {
        return new JsonResponse($options->answer($query));
    }

    /** {@see options()} for a form that cannot edit a record: `key` is ignored (D94 item 5). */
    public static function createOptions(Request $request): OptionsRequest
    {
        self::requireHeader($request);

        return OptionsRequest::parse(self::query($request))->withoutKey();
    }

    /**
     * `POST {endpoint}/validate` (D70): the body (`400` 'The validation request is invalid.'),
     * the record of its `key` (`404`). Then the ability (`403`) before any rule runs; answer
     * {@see validateAnswer()} for `ValidateRequest::target()`, or `{errors: {}}` without one.
     *
     * @param  Scope<T>  $scope
     * @return array{ValidateRequest, Reached<T>|null}
     *
     * @template T
     */
    public static function validate(Request $request, Scope $scope): array
    {
        $live = self::read($request, ValidateRequest::read(...), 'The validation request is invalid.');

        return [$live, $live->key === null ? null : Records::reach($scope, $live->key)];
    }

    /** {@see validate()} for a form that cannot edit a record: `key` is ignored (D70 item 4). */
    public static function validateCreate(Request $request): ValidateRequest
    {
        return self::read($request, ValidateRequest::readIgnoringKey(...), 'The validation request is invalid.');
    }

    /**
     * The answer of a live validation (D70, D102): `200` `{errors: {}}` when `$errors` holds
     * nothing for `$field` (or `field.*`), else `422` with exactly `{errors}` for that field,
     * never a top-level `message` nor another field's verdict. `no-store`. Errors that break the
     * `422` body are the rules' mistake: a `500`.
     */
    public static function validateAnswer(string $field, ValidationError $errors): JsonResponse
    {
        $kept = new ValidationError;
        foreach ((array) ValidateResponse::forField($field, $errors)->toArray()['errors'] as $key => $messages) {
            foreach (is_array($messages) ? $messages : [] as $message) {
                if (is_string($message) && $message !== '') {
                    $kept->error((string) $key, $message);
                }
            }
        }
        if (! $kept->isEmpty() && $kept->problem() !== null) {
            throw new HttpException(500, 'Server Error');
        }
        $response = new JsonResponse(ValidateResponse::forField($field, $kept), $kept->isEmpty() ? 200 : 422);
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }

    /**
     * `POST {endpoint}/resolve` (D94, D103), read like {@see validate()} ('The resolve request is
     * invalid.'). Then the ability (`403`); answer `ResolveRequest::answer()`.
     *
     * @param  Scope<T>  $scope
     * @return array{ResolveRequest, Reached<T>|null}
     *
     * @template T
     */
    public static function resolve(Request $request, Scope $scope): array
    {
        $resolve = self::read($request, ResolveRequest::read(...), 'The resolve request is invalid.');

        return [$resolve, $resolve->key === null ? null : Records::reach($scope, $resolve->key)];
    }

    /** {@see resolve()} for a form that cannot edit a record: `key` is ignored (D94 item 5). */
    public static function resolveCreate(Request $request): ResolveRequest
    {
        return self::read($request, ResolveRequest::readIgnoringKey(...), 'The resolve request is invalid.');
    }

    /**
     * `POST {endpoint}/generate/{name}` (D81), read like {@see validate()} ('The generate
     * request is invalid.'). Then the save ability (`403`), `GenerateRequest::target()` (`404`),
     * the generator's input (a missing one: {@see generateInvalid()}), and {@see generateAnswer()}.
     *
     * @param  Scope<T>  $scope
     * @return array{GenerateRequest, Reached<T>|null}
     *
     * @template T
     */
    public static function generate(Request $request, Scope $scope): array
    {
        $generate = self::read($request, GenerateRequest::read(...), 'The generate request is invalid.');

        return [$generate, $generate->key === null ? null : Records::reach($scope, $generate->key)];
    }

    /** {@see generate()} for a form that cannot edit a record: a sent `key` names nothing (`404`). */
    public static function generateCreate(Request $request): GenerateRequest
    {
        $generate = self::read($request, GenerateRequest::read(...), 'The generate request is invalid.');
        if ($generate->key !== null) {
            throw new NotFoundHttpException;
        }

        return $generate;
    }

    /** The `422` of a generate call without its input (D146): exactly `{errors}` under `$input`. */
    public static function generateInvalid(string $input, ValidationError $errors): JsonResponse
    {
        $answer = self::validateAnswer($input, $errors);
        if ($answer->getStatusCode() !== 422) {
            throw new HttpException(500, 'Server Error');
        }

        return $answer;
    }

    /** The `200` of a generate call (D81 item 3): `{value}`, `no-store`; a value the field cannot take is a `500`. */
    public static function generateAnswer(Field $field, string $value): JsonResponse
    {
        try {
            $answer = GenerateResponse::forField($field, $value);
        } catch (InvalidArgumentException) {
            throw new HttpException(500, 'Server Error');
        }
        $response = new JsonResponse($answer);
        ExactHeaderBag::cacheControl($response, 'no-store');

        return $response;
    }

    /**
     * The lock and values a save sent (`updatedAt`, `version`, `locked`, D66, D67), read from
     * the body as sent, behind {@see Http\Middleware\FormValues} or not. Nothing fails here
     * ({@see SaveRequest::read()}): reach the record (`Records::reachParam`), check the save
     * ability, compare `SaveRequest::conflicts()`, then write only
     * `SaveRequest::valuesToWrite()`. JSON bodies only: a form-encoded save carries no values,
     * so refuse a save whose content type is not JSON before writing anything.
     */
    public static function save(Request $request): SaveRequest
    {
        try {
            $body = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = null;
        }

        return SaveRequest::read($body);
    }

    /**
     * The answer of an update whose lock does not match (D67): a JSON client gets `409` with
     * the `conflictResponse` body, never the current values; an Inertia visit behind
     * {@see Http\Middleware\PageForm} gets the `303` of D20 back to its page with the message
     * (the conflict's own, else {@see CONFLICT_MESSAGE}) flashed under `$key` (D67 item 5). An
     * Inertia visit outside a page form, or a `$key` that is no dotted input name, is a `500`.
     */
    public static function conflict(Request $request, ConflictResponse $conflict, string $key = 'updatedAt'): Response
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]*(\.[A-Za-z0-9_-]+)*$/D', $key) !== 1) {
            throw new HttpException(500, 'Server Error');
        }
        if (Client::of($request) === Client::Inertia) {
            $page = Http\Middleware\PageForm::of($request)['page'] ?? null;
            if (! is_string($page)) {
                throw new HttpException(500, 'Server Error');
            }
            $message = $conflict->toArray()['message'] ?? null;

            return PageFormAnswers::back($request, $page, [$key => is_string($message) && trim($message) !== '' ? $message : self::CONFLICT_MESSAGE]);
        }

        return new JsonResponse($conflict, 409);
    }

    /**
     * The save of a form that creates a secret (an API key, a signing secret; D74, D160, D197):
     * only a plain-JSON client (`X-Xitekit: 1`, no `X-Inertia`) may send it, since only a modal
     * or drawer form shows the secret once. An Inertia submit (with or without `X-Xitekit`) or a
     * document request is a bare `400`. Call it first in the save handler, after the session and
     * CSRF checks, before the ability and before any key or row is made; then read the body as
     * {@see save()} does.
     *
     * @throws BadRequestHttpException
     */
    public static function secretSave(Request $request): SaveRequest
    {
        if (Client::of($request) !== Client::Json) {
            throw new BadRequestHttpException('Bad Request');
        }

        return self::save($request);
    }

    /**
     * The answer of a save: a JSON client gets `200` with `saveResponse` (`no-store` when it
     * carries a created secret, D135); an Inertia visit gets `303` to its redirect, else the
     * page form's page. A created secret to any client but plain JSON is a `500`, a last line of defence
     * only: by then the secret exists. A form that creates a secret refuses an Inertia submit
     * with `400` before its ability and before creating anything: {@see secretSave()} (D197).
     */
    public static function saveAnswer(Request $request, SaveResponse $answer): Response
    {
        // A created secret goes to a plain-JSON client only (D74, D197): any other is a `500`.
        if ($answer->hasSecret() && Client::of($request) !== Client::Json) {
            throw new HttpException(500, 'Server Error');
        }
        if (Client::of($request) === Client::Inertia) {
            if ($answer->hasSecret()) {
                throw new HttpException(500, 'Server Error');
            }
            $redirect = $answer->toArray()['redirect'] ?? null;
            $page = Http\Middleware\PageForm::of($request)['page'] ?? null;
            $to = is_string($redirect) ? $redirect : (is_string($page) ? $page : null);
            if ($to === null) {
                throw new HttpException(500, 'Server Error');
            }

            return new RedirectResponse($to, 303);
        }
        $response = new JsonResponse($answer->toArray());
        if ($answer->hasSecret()) {
            ExactHeaderBag::cacheControl($response, 'no-store');
        }

        return $response;
    }

    /** The answer of a modal form load (D59): `200` with the bare form, never a page. */
    public static function answer(Form $form): JsonResponse
    {
        return new JsonResponse($form);
    }

    /**
     * @template R
     *
     * @param  callable(string): (R|ValidateRefusal)  $read
     * @return R
     */
    private static function read(Request $request, callable $read, string $message): mixed
    {
        self::requireHeader($request);
        $live = $read($request->getContent());
        if ($live === ValidateRefusal::UnknownRecord) {
            throw new NotFoundHttpException;
        }
        if ($live instanceof ValidateRefusal) {
            throw new BadRequestHttpException($message);
        }

        return $live;
    }

    /** The raw query string as sent (never PHP's parsed `$_GET`). */
    private static function query(Request $request): string
    {
        return Tables::raw($request);
    }

    private static function requireHeader(Request $request): void
    {
        if (trim((string) $request->headers->get(Protocol::HEADER), " \t") !== '1') {
            throw new BadRequestHttpException('Bad Request');
        }
    }
}
