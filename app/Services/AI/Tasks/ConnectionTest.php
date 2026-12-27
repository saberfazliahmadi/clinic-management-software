<?php
namespace App\Services\AI\Tasks;

use App\LogTypes\LogTypes;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Privacy\PatientIdentifiers;
use App\Services\AI\Privacy\ScrubbedPayload;
use App\Services\AI\Results\AiResult;

/** Sends an invented text through the whole way: scrubbing, signature, second scrubbing, provider and signed answer.
 It never reads a patient of the clinic **/
class ConnectionTest
{
    private const TASK = 'connection-test' ;
    // Nobody has this name or these numbers
    private const NOTE = "Erika Musterfrau, 0912 000 0000, erika@example.com, کد ملی ۰۰۱۲۳۴۵۶۷۸\nPenicillin-Allergie seit 02.03.2019. Metformin 500 mg 1-0-1.\nحساسیت به پنی‌سیلین، هر ۸ ساعت ۱ قرص" ;

    public function __construct(private AiClient $client)
    {
    }

    public function run() : AiResult
    {
        $payload = ScrubbedPayload::of([ 'note' => self::NOTE ] , new PatientIdentifiers(first_name: 'Erika' , last_name: 'Musterfrau')) ;
        $answer  = $this->client->runTask(self::TASK , $payload) ;
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }

        $expected_result =
        [
            'texts_sha256'            => array_map(static fn ($text) => hash('sha256' , $text) , $payload->clinicalTexts()) ,
            // The second layer finds something only if the first one missed it
            'second_layer_redactions' => 0 ,
            'provider_reply'          => 'ready' ,
        ] ;
        if( $answer->data()['result'] !== $expected_result )
        {
            LogTypes::runNormalLog('AI Service Unavailable' , [ 'Reason' => AiResult::INVALID_ANSWER ]) ;
            return AiResult::unavailable(AiResult::INVALID_ANSWER) ;
        }
        return $answer ;
    }
}
