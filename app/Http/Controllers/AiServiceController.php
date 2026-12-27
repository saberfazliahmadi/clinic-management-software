<?php
namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Responses\Responses;
use App\Services\AI\AiNotice;
use App\Services\AI\AiSettings;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Tasks\ConnectionTest;
use Illuminate\Support\Facades\Auth;

class AiServiceController extends Controller
{
    public function showStatus(AiClient $client)
    {
        $status = $client->status() ;
        return Responses::view('back.ai_status' ,
        [
            'title_of_page'       => 'AI Status' ,
            'notice'              => AiNotice::TEXT ,
            'has_clinical_checks' => AiSettings::fromConfig()->allowsClinicalChecks() ,
            'state'               => $status->isAvailable() ? 'ready' : $status->reason() ,
            'explanation'         => $status->isAvailable() ? null : AiNotice::explain($status) ,
            'service'             => $status->data() ,
        ]) ;
    }

    public function testConnection(ConnectionTest $connection_test)
    {
        $result = $connection_test->run() ;
        if( !$result->isAvailable() )
        {
            return Responses::failed('ai.status' , '' , "The connection test did not work\n".AiNotice::explain($result)) ;
        }

        ActivityLog::record('ai.connection_test' , Auth::id()) ;
        return Responses::success('ai.status' , '' , "The connection to the AI service works\nAn invented text arrived without its personal data, and the answer has a valid signature") ;
    }
}
