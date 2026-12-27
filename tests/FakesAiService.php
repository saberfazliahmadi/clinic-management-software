<?php
namespace Tests;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * An AI service that answers inside of the test. It has its own copy of the signature on purpose, so that it does not
 * repeat a mistake of the application.
 */
trait FakesAiService
{
    protected const AI_SECRET = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1' ;

    /** @var Request[] */
    protected $ai_requests = [];

    protected function turnAiOn(array $changes = []): void
    {
        config([ 'services.ai' => $changes + [ 'enabled' => true , 'url' => 'http://127.0.0.1:8100' , 'secret' => self::AI_SECRET , 'key_id' => 'k1' ] ]);
    }

    /**
     * @param Closure|null $answer gets the request and gives the answer, without it the service works
     */
    protected function fakeAiService(?Closure $answer = null): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($answer)
        {
            // Laravel calls every fake for every request, also for those to other services
            if( !str_starts_with($request->url() , 'http://127.0.0.1:8100/') )
            {
                return null;
            }
            $this->ai_requests[] = $request;
            return $answer ? $answer($request) : $this->signedAnswer($request , $this->contentOfAnswer($request));
        });
    }

    protected function contentOfAnswer(Request $request, array $changes = []): array
    {
        if( str_ends_with($request->url() , '/v1/status') )
        {
            return array_replace_recursive([
                'contract_version' => '1' , 'service_version' => '0.1.0' , 'advisory' => true ,
                'provider' => [ 'name' => 'offline' , 'mode' => 'offline' , 'model' => null , 'ready' => true , 'problem' => null ] ,
                'tasks'    => [ 'connection-test' ] ,
            ] , $changes);
        }

        $sent = json_decode($request->body() , true);
        return array_replace_recursive([
            'contract_version' => '1' , 'request_id' => $sent['request_id'] , 'task' => 'connection-test' , 'advisory' => true ,
            'result' => [
                'texts_sha256'            => array_map(static function ($text) { return hash('sha256' , $text); } , $sent['payload']['clinical_texts']) ,
                'second_layer_redactions' => 0 ,
                'provider_reply'          => 'ready' ,
            ] ,
            'trace' => [ 'steps' => [ [ 'name' => 'verify_signature' , 'status' => 'ok' , 'duration_ms' => 0.1 , 'details' => [] ] ] ] ,
        ] , $changes);
    }

    protected function signedAnswer(Request $request, array|string $content, int $status = 200, array $changes = [])
    {
        $body   = is_array($content) ? json_encode($content) : $content;
        $values = $changes + [ 'key_id' => 'k1' , 'nonce' => $request->header('X-Matabe-Nonce')[0] , 'status' => $status , 'secret' => self::AI_SECRET ];
        $text   = implode("\n" , [ 'matabe-ai-response-v1' , $values['key_id'] , $values['nonce'] , $values['status'] , hash('sha256' , $body) ]);

        return Http::response($body , $status , [
            'Content-Type'       => 'application/json' ,
            'X-Matabe-Key-Id'    => $values['key_id'] ,
            'X-Matabe-Signature' => hash_hmac('sha256' , $text , hex2bin($values['secret'])) ,
        ]);
    }

    protected function assertRequestIsSigned(Request $request, int $clinic_id): void
    {
        $header = static function (string $name) use ($request) { return implode(',' , $request->header('X-Matabe-'.$name)); };
        $text   = implode("\n" , [
            'matabe-ai-request-v1' , 'k1' , $request->method() , parse_url($request->url() , PHP_URL_PATH) , $header('Timestamp') , $header('Nonce') , $clinic_id , hash('sha256' , $request->body()) ,
        ]);

        $this->assertSame('k1' , $header('Key-Id'));
        $this->assertSame((string) $clinic_id , $header('Clinic-Id'));
        $this->assertSame((string) now()->timestamp , $header('Timestamp'));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/' , $header('Nonce'));
        $this->assertSame(hash_hmac('sha256' , $text , hex2bin(self::AI_SECRET)) , $header('Signature'));
    }
}
