<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Scope;

/**
 * Always shows the consent screen. Passport skips it when the user already holds an
 * active token for the client, but the workspace and access level are picked on that
 * screen, so skipping it would issue a token bound to no workspace.
 */
class AuthorizationController extends PassportAuthorizationController
{
    /**
     * @param  array<int, Scope>  $scopes
     */
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
