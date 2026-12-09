<?php

namespace App\Http\Controllers\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's authorization endpoint, except that an earlier token never
 * skips the consent screen. Passport would approve any client that still
 * holds an unexpired token, including apps on a computer, which always ask,
 * and apps the person forgot. Only a remembered web app (McpApprovedApp)
 * skips it, in the authorization view (AppServiceProvider).
 */
class McpAuthorizationController extends AuthorizationController
{
    public function authorize(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
        AuthorizationViewResponse $viewResponse
    ): Response|AuthorizationViewResponse {
        // Each parameter takes one value; a list such as prompt[]= would fail later as a server error
        foreach ($request->query() as $name => $value) {
            abort_unless($value === null || is_scalar($value), 400, "The {$name} parameter takes one value.");
        }

        return parent::authorize($psrRequest, $request, $psrResponse, $viewResponse);
    }

    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
