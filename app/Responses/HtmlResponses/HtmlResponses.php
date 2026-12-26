<?php
namespace App\Responses\HtmlResponses;
use App\LogTypes\LogTypes;
use Illuminate\Support\Facades\Auth;

class HtmlResponses
{
    public static function view($view,$data)
    {
        LogTypes::runNormalLog('Success Action' , [ 'View' => $view ]) ;
        return view($view,$data) ;
    }

    public static function redirectToPreviousPage($Message)
    {
        return redirect()->back()->with( [ 'success_message' => $Message ] ) ;
    }

    public static function success($RouteName,$RouteParameters,$Message)
    {
        LogTypes::runNormalLog('Success Action') ;

        if($RouteName === 'back_to_previous_page')
        {
           return self::redirectToPreviousPage($Message) ;
        }

        return redirect(route($RouteName , $RouteParameters ))
        ->with( [ 'success_message' => $Message ] ) ;
    }

    public static function failed($RouteName,$RouteParameters,$Message)
    {
        LogTypes::runNormalLog('Failed Action') ;

        if( $RouteName === 'back_to_previous_page' )
        {
            return self::redirectToPreviousPage($Message) ;
        }
        return redirect(route($RouteName,$RouteParameters))
        ->with( [ 'success_message' => $Message ] ) ;
    }

    // The $Exception Parameter will use for DB::Transaction on middleware => TransactionOnDatabaseToRollbackWhenExceptionsHappen
    public static function failedWithException($RouteName , $RouteParameters , $Message, $Exception)
    {
        LogTypes::runExceptionLog($Exception) ;

        if($RouteName === 'back_to_previous_page')
        {
            return self::redirectToPreviousPage($Message)
            ->withException($Exception);
        }

        return redirect(route($RouteName,$RouteParameters))
        ->with( [ 'success_message' => $Message ] )
        ->withException($Exception);
    }

    public static function forbidden($Message)
    {
        LogTypes::runNormalLog('Forbidden Action') ;
        abort(403 , $Message) ;
    }

    public static function FailedAndLogout($Message)
    {
        LogTypes::runNormalLog('Failed Action And Logout') ;
        Auth::logout();

        return redirect(route('login'))
        ->with( [ 'success_message' => $Message ] ) ;
    }
}