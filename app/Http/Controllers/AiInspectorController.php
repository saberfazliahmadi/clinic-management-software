<?php
namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Responses\Responses;
use App\Services\AI\AiNotice;
use App\Services\AI\AiSettings;
use App\Services\AI\Inspector\Baseline;
use App\Services\AI\Inspector\InspectorRunner;
use App\Services\AI\Inspector\Scenarios;
use App\Services\AI\Results\AiResult;
use Illuminate\Support\Facades\Auth;

/** Five invented examples, run live with the rules of this application, next to recorded answers of a language model without them.
 The name of the example in the address is the only thing that comes from the browser **/
class AiInspectorController extends Controller
{
    private const REASONS =
    [
        AiResult::INVALID_ANSWER => 'The answer of the AI service could not be used, because it does not fit to this example.' ,
        AiResult::NOT_SCRUBBED   => 'The example could not be prepared.' ,
    ];

    // This never asks the AI service
    public function index(Baseline $baseline)
    {
        return Responses::view('back.ai_inspector' ,
        [
            'title_of_page' => 'AI Inspector' ,
            'notice'        => AiNotice::TEXT ,
            'is_enabled'    => !AiSettings::fromConfig()->isDisabled() ,
            'explanation'   => AiNotice::explain(AiResult::unavailable(AiResult::DISABLED)) ,
            'scenarios'     => Scenarios::all() ,
            'baseline'      => $baseline->read() ,
        ]) ;
    }

    public function run(InspectorRunner $runner , Baseline $baseline , string $scenario)
    {
        $result = $runner->run($scenario) ;
        if( $result->isAvailable() )
        {
            ActivityLog::record('ai.inspect' , Auth::id()) ;
        }

        $recording = $baseline->read() ;
        return Responses::view('back.ai_inspector_result' ,
        [
            'title_of_page' => 'AI Inspector' ,
            'notice'        => AiNotice::TEXT ,
            'example'       => Scenarios::of($scenario) ,
            'picture'       => $scenario === 'photo' ? 'data:image/jpeg;base64,'.base64_encode(Scenarios::picture()) : null ,
            'explanation'   => $result->isAvailable() ? null : AiNotice::explain($result , self::REASONS) ,
            'report'        => $result->isAvailable() ? $result->data() : null ,
            'baseline'      => $recording ,
            'recorded'      => $recording['scenarios'][$scenario]['runs'] ?? null ,
        ]) ;
    }
}
