<?php

namespace App\Http\Middleware;

use App\Responses\Responses;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CheckUserIsClinicOwner
{
    /**
     * A staff account can have the level of an owner in the database, but its id is not the id of a clinic.
     */
    public function handle(Request $request, Closure $next)
    {
        if ( Auth::user()->isClinicOwner() )
        {
            return $next($request);
        }

        return Responses::forbidden( 'Only the owner of the clinic can add staff' ) ;
    }
}
