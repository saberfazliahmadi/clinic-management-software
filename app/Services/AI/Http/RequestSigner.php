<?php
namespace App\Services\AI\Http;

/** The signature of requests and answers. ai-service/contracts/hmac_v1.json holds examples that both sides check **/
final class RequestSigner
{
    private const REQUEST_CONTEXT = 'matabe-ai-request-v1' ;
    private const ANSWER_CONTEXT  = 'matabe-ai-response-v1' ;

    // The values are joined with line breaks, so a value with a line break could move text from one field to the next.
    // "\z" is needed: "$" would accept a line break at the end
    private const FORMATS =
    [
        'key_id'    => '/\A[A-Za-z0-9_-]{1,32}\z/' ,
        'method'    => '/\A[A-Z]{3,7}\z/' ,
        'path'      => '~\A/v1(?:/[a-z0-9]+(?:-[a-z0-9]+)*)+\z~' ,
        'timestamp' => '/\A[1-9][0-9]{9}\z/' ,
        'nonce'     => '/\A[0-9a-f]{32}\z/' ,
        'clinic_id' => '/\A[1-9][0-9]{0,18}\z/' ,
    ];

    public static function isValid(string $field , string $value) : bool
    {
        return preg_match(self::FORMATS[$field] , $value) === 1 ;
    }

    public static function textOfRequest(string $key_id , string $method , string $path , string $timestamp , string $nonce , string $clinic_id , string $body) : string
    {
        $fields = compact('key_id' , 'method' , 'path' , 'timestamp' , 'nonce' , 'clinic_id') ;
        foreach ($fields as $field => $value)
        {
            if( !self::isValid($field , $value) )
            {
                throw new MalformedRequestException('The field "'.$field.'" of the request has a wrong format') ;
            }
        }

        return implode("\n" , [ self::REQUEST_CONTEXT , ...array_values($fields) , hash('sha256' , $body) ]) ;
    }

    /** With the nonce of the request, so that an old answer does not fit a new request **/
    public static function textOfAnswer(string $key_id , string $nonce , int $status , string $body) : string
    {
        return implode("\n" , [ self::ANSWER_CONTEXT , $key_id , $nonce , $status , hash('sha256' , $body) ]) ;
    }

    public static function sign(string $text , #[\SensitiveParameter] string $key) : string
    {
        return hash_hmac('sha256' , $text , $key) ;
    }
}
