<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Xite\Xitekit\Core\ErrorPage\ErrorProps;
use Xite\Xitekit\Core\Table\InvalidFilters;

/**
 * Invalid filter values of a plain-JSON table call (D48): rendered as a `422` validation-error
 * body, each `filter.<name>` key with its message, never stored in the session.
 */
final class InvalidTableQuery extends RuntimeException
{
    public function __construct(public readonly InvalidFilters $filters)
    {
        parent::__construct($filters->getMessage(), 0, $filters);
    }

    /** A client's mistake, not the server's: never logged. */
    public function report(): void {}

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => ErrorProps::genericMessage(422), 'errors' => (object) $this->filters->errors()], 422);
    }
}
