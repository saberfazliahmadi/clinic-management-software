<?php
namespace App\Services\AI\Inspector;

/** The five invented examples of the inspector. Their inputs are only in this file of the project: never add a parameter for them,
 because the inspector runs without AI_CLINICAL_CHECKS **/
final class Scenarios
{
    public const KEYS = [ 'medication' , 'schedule' , 'injection' , 'guidelines' , 'photo' ] ;

    private const FOLDER = 'ai-inspector/' ;
    private const FILE   = 'scenarios_v1.json' ;

    /** @param string $key one of KEYS
     @return array{title: string , situation: string , protection: string , input: array , prompt: string , criterion: string} **/
    public static function of(string $key) : array
    {
        return self::all()[$key] ;
    }

    public static function all() : array
    {
        return json_decode(self::read(self::FILE) , true , 512 , JSON_THROW_ON_ERROR)['scenarios'] ;
    }

    public static function picture() : string
    {
        return self::read(self::of('photo')['input']['picture']) ;
    }

    private static function read(string $name) : string
    {
        return file_get_contents(resource_path(self::FOLDER.$name)) ;
    }
}
