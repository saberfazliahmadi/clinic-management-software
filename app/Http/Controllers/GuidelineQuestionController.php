<?php
namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\GuidelineEntry;
use App\Responses\Responses;
use App\Services\AI\AiNotice;
use App\Services\AI\Privacy\GuidelineIndex;
use App\Services\AI\Privacy\GuidelineQuestion;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Tasks\GuidelineSearch;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Questions to the confirmed passages of the clinic. A question is not saved, not logged and not linked to a patient.
 The answer is printed at once, because after a redirect the question would be in the session **/
class GuidelineQuestionController extends Controller
{
    private const REASONS =
    [
        AiResult::NO_PASSAGES    => 'Your clinic has no confirmed passages yet. Nothing was sent.' ,
        AiResult::TOO_LARGE      => 'The confirmed passages of your clinic have more text than the AI service can search (at most '.GuidelineIndex::MAX_ENTRIES.' passages and '.GuidelineIndex::MAX_LETTERS.' letters). Nothing was sent.' ,
        AiResult::NOT_SCRUBBED   => 'The question could not be checked for personal data, so it was not sent. Please write it in another way.' ,
        AiResult::BUSY           => 'The AI service is busy at the moment. Please try it again in a few seconds.' ,
        AiResult::REFUSED        => 'The AI service did not accept this question. If this happens every time, please tell the person who runs this server.' ,
        AiResult::INVALID_ANSWER => 'The answer of the AI service could not be used, so nothing is shown.' ,
        AiResult::INDEX_MISSING  => 'The AI service could not keep the passages of your clinic. Please try it again.' ,
        AiResult::CHANGED        => 'A passage was changed in the meantime, so nothing is shown. Please ask again.' ,
    ];

    // Opens the form. This never asks the AI service
    public function show()
    {
        return $this->showPage() ;
    }

    public function ask(Request $request , GuidelineSearch $search)
    {
        $question = $request->validate([ 'question' => [ 'required' , 'string' , 'max:'.GuidelineQuestion::MAX_LETTERS ] ])['question'] ;

        try
        {
            $result = $search->run($question) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'guidelines.ask' , '' , 'Can not search in the guidelines!' , $exception ) ;
        }
        if( !$result->isAvailable() )
        {
            return $this->showPage($question , AiNotice::explain($result , self::REASONS)) ;
        }
        // Who asked, but not what
        ActivityLog::record('guideline.ask' , (int) Auth::id()) ;
        return $this->showPage($question , null , $result->data()) ;
    }

    private function showPage(string $question = '' , ?string $explanation = null , ?array $report = null)
    {
        try
        {
            $count = GuidelineEntry::searchable()->where('clinic_id' , findAdminIdFromUsersTable())->count() ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not open the guidelines!' , $exception ) ;
        }
        return Responses::view('back.guidelines_ask' ,
        [
            'title_of_page'     => 'Ask the Guidelines' ,
            'notice'            => AiNotice::TEXT ,
            'count_of_passages' => $count ,
            'question'          => $question ,
            'explanation'       => $explanation ,
            'report'            => $report ,
        ]) ;
    }
}
