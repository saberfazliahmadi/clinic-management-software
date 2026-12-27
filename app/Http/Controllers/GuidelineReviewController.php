<?php
namespace App\Http\Controllers;

use App\Http\Requests\GuidelineReviewRequest;
use App\Models\ActivityLog;
use App\Models\GuidelineEntry;
use App\Models\GuidelineReview;
use App\Responses\Responses;
use Illuminate\Support\Facades\Auth;
use Throwable;

/** The decisions of the doctors about the passages of a guideline. There is no button for many passages at once on purpose **/
class GuidelineReviewController extends Controller
{
    private const DONE      =
    [
        GuidelineReview::CONFIRM => 'The passage was confirmed.' ,
        GuidelineReview::REFINE  => 'The passage was changed and confirmed.' ,
        GuidelineReview::REJECT  => 'The passage was rejected.' ,
    ];
    private const UNCHANGED =
    [
        GuidelineReview::CONFIRM => 'You already confirmed this passage, so nothing was changed.' ,
        GuidelineReview::REFINE  => 'Text, kind and population are the same as before, so nothing was changed.' ,
        GuidelineReview::REJECT  => 'This passage is already rejected, so nothing was changed.' ,
    ];

    public function confirm(GuidelineReviewRequest $request , $id , $entry)
    {
        return $this->save($request , GuidelineReview::CONFIRM , (int) $id , (int) $entry) ;
    }

    public function refine(GuidelineReviewRequest $request , $id , $entry)
    {
        return $this->save($request , GuidelineReview::REFINE , (int) $id , (int) $entry) ;
    }

    public function reject(GuidelineReviewRequest $request , $id , $entry)
    {
        return $this->save($request , GuidelineReview::REJECT , (int) $id , (int) $entry) ;
    }

    private function save(GuidelineReviewRequest $request , string $decision , int $guideline_id , int $entry_id)
    {
        try
        {
            $outcome = GuidelineEntry::review($guideline_id , $entry_id , $decision , Auth::id() , (int) $request->validated('review_round') , $request->safe([ 'text' , 'kind' , 'population' ])) ;
        }
        catch (Throwable $exception)
        {
            return Responses::failedWithException( 'back_to_previous_page' , '' , 'We have an error to save this review!' , $exception ) ;
        }

        if( $outcome !== GuidelineEntry::SAVED )
        {
            return match ($outcome)
            {
                GuidelineEntry::NOT_FOUND => Responses::failed( 'guidelines.index' , '' , 'The requested passage does not exist!' ) ,
                GuidelineEntry::CHANGED   => Responses::failed( 'back_to_previous_page' , '' , 'Somebody else reviewed this passage in the meantime, so nothing was changed. Please read it again.' ) ,
                GuidelineEntry::UNCHANGED => Responses::failed( 'back_to_previous_page' , '' , self::UNCHANGED[$decision] ) ,
            } ;
        }
        ActivityLog::record('guideline_entry.'.$decision , $entry_id) ;
        return Responses::success( 'back_to_previous_page' , '' , self::DONE[$decision] ) ;
    }
}
