<?php

namespace App\Http\Controllers\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\AuthorizationController;

/**
 * Passport's authorization endpoint, except that an earlier token never
 * skips the consent screen. Passport would approve any client that still
 * holds an unexpired token, including apps on a computer, which always ask,
 * and apps the person forgot. Only a remembered web app (McpApprovedApp)
 * skips it, in the authorization view (AppServiceProvider).
 */
class McpAuthorizationController extends AuthorizationController
{
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
