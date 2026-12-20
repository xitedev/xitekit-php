<?php

declare(strict_types=1);

namespace Xite\Xitekit\Core\Mcp\OAuth;

/**
 * An authorization request's client id and redirect URI after the redirect URI matched one the
 * client registered: built only by {@see Authorize::match()}, so stage 2 cannot run, and no
 * code or error can be redirected, before that check.
 */
final readonly class MatchedRedirect
{
    private function __construct(public string $clientId, public Redirect $redirect) {}

    /**
     * @param  list<string>  $registered
     *
     * @see Authorize::match()
     */
    public static function match(ClientAndRedirect $request, array $registered): self|PageError
    {
        foreach ($registered as $uri) {
            if (Uri::redirectMatches($uri, $request->redirect->text())) {
                return new self($request->clientId, $request->redirect);
            }
        }

        return PageError::UnregisteredRedirect;
    }
}
