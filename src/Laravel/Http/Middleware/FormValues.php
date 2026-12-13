<?php

declare(strict_types=1);

namespace Xite\Xitekit\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware that accepts the xitekit save body (`form.schema.json#/$defs/saveRequest`):
 * the renderer posts `{values: {..}, updatedAt?, version?, locked?}`; the keys of `values` move
 * to the top level, so validation errors use the field names the form declared (§5, Q7). A key
 * of `values` replaces a top-level key of the same name. The save lock is kept aside first
 * under {@see self::LOCK_KEY}, so a field of the same name cannot replace it; a client-sent
 * {@see self::LOCK_KEY} is always dropped. Bodies without a
 * `values` object pass unchanged.
 */
final class FormValues
{
    public const string LOCK_KEY = '_xk_lock';

    private const array LOCK = ['updatedAt', 'version', 'locked'];

    public function handle(Request $request, Closure $next): Response
    {
        $bag = $request->isJson() ? $request->json() : $request->request;
        $input = $bag->all();
        $values = $input['values'] ?? null;
        $forged = array_key_exists(self::LOCK_KEY, $input);
        unset($input[self::LOCK_KEY]);
        if (is_array($values) && ($values === [] || ! array_is_list($values))) {
            $lock = [];
            foreach (self::LOCK as $key) {
                if (array_key_exists($key, $input)) {
                    $lock[$key] = $input[$key];
                }
            }
            unset($input['values']);
            foreach ($values as $key => $value) {
                $input[(string) $key] = $value;
            }
            $input[self::LOCK_KEY] = $lock;
            $bag->replace($input);
        } elseif ($forged) {
            $bag->replace($input);
        }
        $response = $next($request);
        assert($response instanceof Response);

        return $response;
    }
}
