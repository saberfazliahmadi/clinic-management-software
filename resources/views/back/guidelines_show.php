<?php
use App\Models\Guideline ;
use App\Models\GuidelineEntry ;
use App\Services\AI\Tasks\GuidelineWords ;

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

// call the header include.
include 'layout/header.php' ;

$options = static function (array $choices , string $selected) : string
{
    $html = '' ;
    foreach ( $choices as $value => $text )
    {
        $html .= '<option value="'.e($value).'"'.($value === $selected ? ' selected' : '').' >'.e($text).'</option>' ;
    }
    return $html ;
} ;

echo '
<!-- page content -->
<div class="right_col" role="main">

    <center>
        <h3>'.e($guideline->title).'</h3>
        <p>
            '.e($guideline->publication_year.' | '.(GuidelineWords::LANGUAGES[$guideline->language] ?? $guideline->language).' | '.(GuidelineWords::POPULATIONS_OF_GUIDELINE[$guideline->population] ?? $guideline->population)).'
        </p>
    </center>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;text-align:left;font-size:16px;overflow-wrap:break-word;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>

        <p>
            <a href="'.route('guidelines.index').'" class="btn btn-default" >All Guidelines</a>
            <a href="'.route('guidelines.file' , $guideline->id).'" class="btn btn-default" ><i class="fa fa-download" aria-hidden="true"></i> Download the File</a>
            <button type="submit" form="delete_form" formaction="'.route('guidelines.destroy' , $guideline->id).'" class="btn btn-danger" onclick="return confirm(\'Delete this guideline with its file and all reviews?\')" >
                <i class="fa fa-trash-o" aria-hidden="true"></i> Delete the Guideline
            </button>
        </p>' ;

if( $guideline->status !== Guideline::EXTRACTED )
{
    $was_refused = $guideline->status === Guideline::REFUSED ;
    echo '
        <h4 id="guideline_state" >'.( $was_refused ? 'This file could not be read' : 'This file was not read yet' ).'</h4>' ;
    if( $was_refused )
    {
        echo '
        <p>'.e(GuidelineWords::PROBLEMS[$guideline->problem] ?? '').'</p>' ;
    }
    echo '
        <p>The AI service looks for sentences with recommendations, doses and warnings. It copies them and writes no text of its own. No language model is used. This can take up to 10 seconds.</p>
        <form method="POST" action="'.route('guidelines.extract' , $guideline->id).'" >
            <input type="hidden" name="_token" value="'.csrf_token().'" >
            <button type="submit" class="btn btn-primary" >'.( $was_refused ? 'Read the file again' : 'Read the file' ).'</button>
        </form>' ;
}
else
{
    // Every gap is named, because a missing passage could be the important one
    $gaps = [] ;
    if( $guideline->pages_not_read )
    {
        $gaps[] = 'Pages that were not or only partly read: '.implode(', ' , $guideline->pages_not_read) ;
    }
    foreach ( $guideline->parts_not_read ?? [] as $part )
    {
        $gaps[] = 'Not read: '.(GuidelineWords::PARTS_NOT_READ[$part] ?? $part) ;
    }
    if( $guideline->sentences_without_cue > 0 )
    {
        $gaps[] = $guideline->sentences_without_cue.' sentences without a sign of a recommendation, a dose or a warning are not in the list' ;
    }
    if( $guideline->sentences_too_long > 0 )
    {
        $gaps[] = $guideline->sentences_too_long.' passages were too long and are not in the list' ;
    }
    if( $guideline->entries_left_out > 0 )
    {
        $gaps[] = $guideline->entries_left_out.' more passages were left out, because a guideline can have at most '.GuidelineWords::MAX_ENTRIES ;
    }

    echo '
        <h4>What is missing in this list</h4>
        <ul id="gaps" >' ;
    foreach ( $gaps as $gap )
    {
        echo '
            <li>'.e($gap).'</li>' ;
    }
    echo '
            <li>The program finds passages by fixed words and can miss some. Please compare with the file.</li>
        </ul>

        <p id="filter" >' ;
    foreach ( [ 'pending' => 'Waiting' , 'confirmed' => 'Confirmed' , 'rejected' => 'Rejected' , 'all' => 'All' ] as $choice => $text )
    {
        echo '
            <a href="'.e(route('guidelines.show' , [ $guideline->id , 'status' => $choice ])).'" class="btn '.( $choice === $status ? 'btn-primary' : 'btn-default' ).'" >'.$text.' ('.e($counts[$choice]).')</a>' ;
    }
    echo '
        </p>' ;

    if( $entries->isEmpty() )
    {
        echo '
        <h4>'.( $entries->total() === 0 ? 'There are no passages in this list' : 'There are no passages on this page. <a href="'.e($entries->url(1)).'" style="text-decoration:underline;" >Go to the first page</a>' ).'</h4>' ;
    }

    foreach ( $entries as $entry )
    {
        $address = [ $guideline->id , $entry->id ] ;
        $places  = array_filter([ $entry->page === null ? null : 'Page '.$entry->page , $entry->section , $entry->source === 'table' ? 'Row of a table' : null ]) ;
        $names   = $entry->namesOfConfirmingDoctors() ;
        $state   = match ($entry->status)
        {
            GuidelineEntry::CONFIRMED => 'Confirmed by: '.implode(', ' , $names) ,
            GuidelineEntry::REJECTED  => 'Rejected' ,
            default                   => 'Waiting for a review' ,
        } ;
        echo '
        <div id="passage_'.$entry->id.'" class="panel panel-default" >
            <div class="panel-heading" >
                <strong>'.e($entry->position.'. '.(GuidelineWords::KINDS[$entry->kind] ?? $entry->kind)).'</strong>
                | Patients: '.e(GuidelineWords::POPULATIONS[$entry->population] ?? $entry->population).'
                | '.e($state).'
            </div>
            <div class="panel-body" >
                <p style="color:#555;" >'.e(implode(' | ' , $places)).'</p>
                <p><em>Quote of the file:</em> <span class="quote" >'.e($entry->original_text).'</span></p>' ;
        if( $entry->refined_text !== null )
        {
            echo '
                <p><em>Text of your clinic:</em> <strong class="refined" >'.nl2br(e($entry->refined_text)).'</strong></p>' ;
        }
        if( $entry->instruction_like )
        {
            echo '
                <p class="instruction_like" style="color:#a94442;" ><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> <strong>This passage looks like an instruction to a computer.</strong> Compare it with the file and reject it if it does not belong there. Even after a confirmation it will not be shown as an answer, unless your clinic changes this text.</p>' ;
        }
        if( $entry->has_negation )
        {
            echo '
                <p style="color:#a94442;" ><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> This passage contains a negation. Please read it exactly.</p>' ;
        }
        echo '
                <button type="submit" form="patch_form" formaction="'.route('guidelines.entries.confirm' , $address).'" name="review_round" value="'.$entry->review_round.'" class="btn btn-success" >Confirm</button>
                <button type="submit" form="patch_form" formaction="'.route('guidelines.entries.reject' , $address).'" name="review_round" value="'.$entry->review_round.'" class="btn btn-default" >Reject</button>
                <details style="margin-top:10px;" >
                    <summary style="cursor:pointer;display:list-item;" >Change and confirm</summary>
                    <form method="POST" action="'.route('guidelines.entries.refine' , $address).'" >
                        <input type="hidden" name="_token" value="'.csrf_token().'" >
                        <input type="hidden" name="_method" value="patch" >
                        <input type="hidden" name="review_round" value="'.$entry->review_round.'" >
                        <textarea name="text" rows="3" required maxlength="'.GuidelineWords::MAX_LETTERS.'" class="form-control" aria-label="Text of passage '.$entry->position.'" >'."\n".e($entry->text()).'</textarea>
                        <select name="kind" class="form-control" style="display:inline-block;width:auto;" aria-label="Kind of passage '.$entry->position.'" >'.$options(GuidelineWords::KINDS , $entry->kind).'</select>
                        <select name="population" class="form-control" style="display:inline-block;width:auto;" aria-label="Patients of passage '.$entry->position.'" >'.$options(GuidelineWords::POPULATIONS , $entry->population).'</select>
                        <button type="submit" class="btn btn-primary" >Save and confirm</button>
                    </form>
                </details>
            </div>
        </div>' ;
    }

    echo '
        <center>'.$entries->links().'</center>' ;
}

echo '
    </div>
</div>
<!-- /page content -->' ;

// call the footer include.
include 'layout/footer.php' ;
