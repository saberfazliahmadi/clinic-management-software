<?php
namespace App\Services\AI\Http;

use App\LogTypes\LogTypes;
use App\Services\AI\AiSettings;
use App\Services\AI\Privacy\AiPayload;
use App\Services\AI\Results\AiResult;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** The only way to the AI service. It never throws, never repeats a request and never waits longer than the seconds below.
 It takes no array and no text, only a payload that was already scrubbed **/
class AiClient
{
    private const CONTRACT_VERSION   = '1' ;
    private const SECONDS_TO_CONNECT = 1 ;
    private const SECONDS_FOR_STATUS = 2 ;
    private const SECONDS_FOR_TASK   = 10 ;
    // Without a pause, every page would wait for a service that is not there
    private const SECONDS_OF_PAUSE   = 30 ;
    private const PAUSE              = 'ai_service_has_a_pause' ;

    public function status() : AiResult
    {
        return $this->request('GET' , '/v1/status' , '' , self::SECONDS_FOR_STATUS , static fn (array $answer) =>
            is_string($answer['service_version'] ?? null) &&
            is_bool($answer['provider']['ready'] ?? null) &&
            is_string($answer['provider']['model'] ?? '') &&
            in_array($answer['provider']['mode'] ?? null , [ 'offline' , 'local' , 'remote' ] , true)
        ) ;
    }

    public function runTask(string $task , AiPayload $payload) : AiResult
    {
        $request_id = (string) Str::uuid() ;
        $body       = json_encode([
            'contract_version' => self::CONTRACT_VERSION ,
            'request_id'       => $request_id ,
            'payload'          => $payload->toArray() ,
        ] , JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ;

        return $this->request('POST' , '/v1/'.$task , $body , self::SECONDS_FOR_TASK , static fn (array $answer) =>
            ($answer['request_id'] ?? null) === $request_id && ($answer['task'] ?? null) === $task && is_array($answer['result'] ?? null)
        ) ;
    }

    private function request(string $method , string $path , string $body , int $seconds , Closure $is_expected_answer) : AiResult
    {
        $settings = AiSettings::fromConfig() ;
        if( !$settings->isReady() )
        {
            return AiResult::unavailable($settings->isDisabled() ? AiResult::DISABLED : AiResult::MISCONFIGURED) ;
        }

        try
        {
            if( Cache::has(self::PAUSE) )
            {
                return AiResult::unavailable(AiResult::PAUSED) ;
            }

            $nonce    = bin2hex(random_bytes(16)) ;
            $response = $this->send($settings , $method , $path , $body , $nonce , $seconds) ;
            $result   = $this->read($settings , $response , $nonce , $is_expected_answer) ;
        }
        catch (ConnectionException $exception)
        {
            $result = AiResult::unavailable(AiResult::UNREACHABLE) ;
        }
        catch (Throwable $exception)
        {
            LogTypes::runExceptionLog($exception) ;
            return AiResult::unavailable(AiResult::FAILED) ;
        }

        if( !$result->isAvailable() )
        {
            LogTypes::runNormalLog('AI Service Unavailable' , [ 'Reason' => $result->reason() ]) ;
            $this->pauseAfter($result->reason()) ;
        }
        return $result ;
    }

    private function send(AiSettings $settings , string $method , string $path , string $body , string $nonce , int $seconds) : Response
    {
        $timestamp = (string) now()->timestamp ;
        // From the signed-in user and never from the request
        $clinic_id = (string) findAdminIdFromUsersTable() ;
        $text      = RequestSigner::textOfRequest($settings->keyId() , $method , $path , $timestamp , $nonce , $clinic_id , $body) ;

        $request = Http::withHeaders([
            'X-Matabe-Key-Id'    => $settings->keyId() ,
            'X-Matabe-Timestamp' => $timestamp ,
            'X-Matabe-Nonce'     => $nonce ,
            'X-Matabe-Clinic-Id' => $clinic_id ,
            'X-Matabe-Signature' => RequestSigner::sign($text , $settings->key()) ,
        ])
        ->acceptJson()
        ->connectTimeout(self::SECONDS_TO_CONNECT)
        ->timeout($seconds)
        ->withoutRedirecting()
        // A proxy in the environment of the server would read the texts
        ->withOptions([ 'proxy' => '' ]) ;

        if( $body !== '' )
        {
            $request->withBody($body , 'application/json') ;
        }
        return $request->send($method , $settings->url().$path) ;
    }

    private function read(AiSettings $settings , Response $response , string $nonce , Closure $is_expected_answer) : AiResult
    {
        $text = RequestSigner::textOfAnswer($settings->keyId() , $nonce , $response->status() , $response->body()) ;
        if( !hash_equals(RequestSigner::sign($text , $settings->key()) , $response->header('X-Matabe-Signature')) )
        {
            return AiResult::unavailable(AiResult::NOT_AUTHENTICATED) ;
        }
        if( $response->status() !== 200 )
        {
            return AiResult::unavailable(match (true)
            {
                $response->serverError()    => AiResult::FAILED ,
                $response->status() === 429 => AiResult::BUSY ,
                default                     => AiResult::REFUSED ,
            }) ;
        }

        $answer = json_decode($response->body() , true) ;
        if( !is_array($answer) || ($answer['contract_version'] ?? null) !== self::CONTRACT_VERSION || ($answer['advisory'] ?? null) !== true || !$is_expected_answer($answer) )
        {
            return AiResult::unavailable(AiResult::INVALID_ANSWER) ;
        }
        return AiResult::available($answer) ;
    }

    private function pauseAfter(string $reason) : void
    {
        if( !in_array($reason , [ AiResult::UNREACHABLE , AiResult::NOT_AUTHENTICATED , AiResult::FAILED ] , true) )
        {
            return ;
        }

        try
        {
            Cache::put(self::PAUSE , true , self::SECONDS_OF_PAUSE) ;
        }
        catch (Throwable $exception)
        {
            LogTypes::runExceptionLog($exception) ;
        }
    }
}
