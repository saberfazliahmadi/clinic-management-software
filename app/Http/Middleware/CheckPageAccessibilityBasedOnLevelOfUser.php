<?php
namespace App\Http\Middleware;

use App\Responses\Responses;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CheckPageAccessibilityBasedOnLevelOfUser
{
    public function handle(Request $request, Closure $next , string $LevelOfUser = 'Guest' )
    {
        if ( isset(Auth::user()->user_level) && Auth::user()->user_level >= $this->prepareLevelOfUser($LevelOfUser) )
        {
            return $next($request);
        }

        return Responses::forbidden( 'You are not eligible to access this page!' ) ;
    }

    public function prepareLevelOfUser(string $LevelOfUser)
    {
        if($LevelOfUser === 'User')
        {
            $LevelOfUser = config('global.user_level') ;
        }
        elseif($LevelOfUser === 'Admin')
        {
            $LevelOfUser = config('global.admin_level') ;
        }
        elseif($LevelOfUser === 'SuperAdmin')
        {
            $LevelOfUser = config('global.super_admin_level') ;
        }
        else
        {
            $LevelOfUser = config('global.guest_level') ;
        }
        return $LevelOfUser ;
    }
}
