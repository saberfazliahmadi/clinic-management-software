<?php

namespace App\Http\Middleware;

use App\Responses\Responses;
use Closure;
use Illuminate\Http\Request;

class CheckRegistrationIsOpen
{
    /**
     * Every registration makes a new clinic with its own SMS credit, so a public server can close it (ALLOW_REGISTRATION).
     */
    public function handle(Request $request, Closure $next)
    {
        if ( config('auth.allow_registration') )
        {
            return $next($request);
        }

        return Responses::forbidden( 'Registration is closed on this server. The owner of your clinic can add an account for you.' ) ;
    }
}
