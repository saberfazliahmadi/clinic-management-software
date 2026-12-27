<?php
namespace App\LogTypes;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** The log says who did what to which record, and nothing more.
 Never pass request input, a message shown to the user or the message of an exception to this class,
 because all of them can contain patient data (the message of a QueryException contains the SQL with its values) **/
class LogTypes
{
    public static function runNormalLog($type_of_action , array $extra_data = [])
    {
        Log::alert($type_of_action , self::prepareActorAndAction() + $extra_data ) ;
    }

    public static function runExceptionLog(Throwable $exception)
    {
        Log::error('Exception' , self::prepareActorAndAction() +
        [
            'Exception'         => get_class($exception) ,
            'Code'              => $exception->getCode() ,
            'Thrown At'         => self::prepareLocation($exception->getFile() , $exception->getLine()) ,
            'Application Frame' => self::prepareApplicationFrame($exception)
        ] ) ;
    }

    private static function prepareActorAndAction()
    {
        try
        {
            $route = request()->route() ;
            return
            [
                'User Id'     => Auth::id() ?? 'Unknown user ID' ,
                'Route Name'  => $route ? $route->getName() : null ,
                'Action Name' => $route ? $route->getActionName() : null ,
                'Entity Ids'  => $route ? self::prepareEntityIds($route) : []
            ] ;
        }
        catch (Throwable $exception)
        {
            // Auth::id() can need the database, and an error of the database should still be logged
            return [ 'User Id' => 'Unknown user ID' ] ;
        }
    }

    // Other route parameters are left out, for example "encrypted_patient_name" can be decrypted by anyone who knows the clinic id
    private static function prepareEntityIds($route)
    {
        $entity_ids =
        [
            'patient_id'     => encryptDecrypt('decrypt' , (string) $route->parameter('encrypted_patient_id')) ,
            'ehr_id'         => encryptDecrypt('decrypt' , (string) $route->parameter('encrypted_ehr_id')) ,
            'appointment_id' => $route->parameter('appointment_id') ,
            'financial_id'   => $route->parameter('financial_id') ,
            // Only the addresses of the guidelines use these two names
            'guideline_id'       => $route->parameter('id') ,
            'guideline_entry_id' => $route->parameter('entry')
        ] ;
        return array_map('intval' , array_filter($entity_ids , static function ($entity_id)
        {
            return ctype_digit((string) $entity_id) ;
        })) ;
    }

    // The first place in our own code, because most of exceptions are thrown inside the vendor folder
    private static function prepareApplicationFrame(Throwable $exception)
    {
        $frames = array_merge([ [ 'file' => $exception->getFile() , 'line' => $exception->getLine() ] ] , $exception->getTrace()) ;
        foreach ($frames as $frame)
        {
            if( isset($frame['file']) && Str::startsWith($frame['file'] , base_path()) && !Str::startsWith($frame['file'] , base_path('vendor')) )
            {
                return self::prepareLocation($frame['file'] , $frame['line']) ;
            }
        }
        return null ;
    }

    private static function prepareLocation($file , $line)
    {
        return Str::after($file , base_path().DIRECTORY_SEPARATOR).':'.$line ;
    }
}
