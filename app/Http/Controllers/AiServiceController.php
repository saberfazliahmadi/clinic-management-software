<?php
namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Responses\Responses;
use App\Services\AI\AiNotice;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Tasks\ConnectionTest;
use Illuminate\Support\Facades\Auth;

class AiServiceController extends Controller
{
    // The owner of a clinic is usually not the person who runs the server, so there are no technical details here
    private const REASONS =
    [
        AiResult::DISABLED      => 'The AI service is turned off on this server.' ,
        AiResult::MISCONFIGURED => 'The AI service is turned on, but its settings are not complete. Please tell the person who runs this server.' ,
        AiResult::REFUSED       => 'The AI service does not accept our requests. Please tell the person who runs this server.' ,
    ];
    private const NO_ANSWER = 'The AI service does not answer at the moment. We ask it again after 30 seconds.' ;

    public function showStatus(AiClient $client)
    {
        $status = $client->status() ;
        return Responses::view('back.ai_status' ,
        [
            'title_of_page' => 'AI Status' ,
            'notice'        => AiNotice::TEXT ,
            'state'         => $status->isAvailable() ? 'ready' : $status->reason() ,
            'explanation'   => $status->isAvailable() ? null : $this->explain($status) ,
            'service'       => $status->data() ,
        ]) ;
    }

    public function testConnection(ConnectionTest $connection_test)
    {
        $result = $connection_test->run() ;
        if( !$result->isAvailable() )
        {
            return Responses::failed('ai.status' , '' , "The connection test did not work\n".$this->explain($result)) ;
        }

        ActivityLog::record('ai.connection_test' , Auth::id()) ;
        return Responses::success('ai.status' , '' , "The connection to the AI service works\nAn invented text arrived without its personal data, and the answer has a valid signature") ;
    }

    private function explain(AiResult $result) : string
    {
        return self::REASONS[$result->reason()] ?? self::NO_ANSWER ;
    }
}
