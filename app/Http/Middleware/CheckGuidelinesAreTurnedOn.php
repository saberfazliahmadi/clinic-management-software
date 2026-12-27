<?php
namespace App\Http\Middleware;

use App\Responses\Responses;
use App\Services\AI\AiSettings;
use Closure;
use Illuminate\Http\Request;

/** The guidelines need the same two switches as the other checks: AI_ENABLED and AI_CLINICAL_CHECKS **/
class CheckGuidelinesAreTurnedOn
{
    public function handle(Request $request, Closure $next)
    {
        return AiSettings::fromConfig()->allowsClinicalChecks() ? $next($request) : Responses::failed( 'home' , '' , 'The guidelines are turned off on this server.' ) ;
    }
}
