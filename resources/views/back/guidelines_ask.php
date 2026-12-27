<?php
use App\Services\AI\Privacy\GuidelineQuestion ;
use App\Services\AI\Results\GuidelineDecision ;
use App\Services\AI\Results\GuidelineReport ;
use App\Services\AI\Tasks\GuidelineWords ;

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

$decision   = $report['decision'] ?? null ;
$is_written = ($decision['answer'] ?? null) !== null ;

// call the header include.
include 'layout/header.php' ;

echo '
<!-- page content -->
<div class="right_col" role="main">

    <center>
        <h3>'.e($title_of_page).'</h3>
        <p>Finds the passages of your guidelines that fit a question. '.( $is_written ? 'One box on this page was written by a language model.' : 'No text on this page was written by the AI service.' ).'</p>
    </center>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;text-align:left;font-size:16px;overflow-wrap:break-word;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>

        <p><strong>In an emergency, call your local emergency number. Do not wait for this page.</strong></p>
        <p><a href="'.route('guidelines.index').'" class="btn btn-default" >All Guidelines</a></p>' ;

if( $count_of_passages === 0 )
{
    echo '
        <h4 id="why_no_form" >Your clinic has no confirmed passages yet</h4>
        <p>Add a guideline, let the service read it and confirm the passages that your clinic wants to use.</p>' ;
}
else
{
    echo '
        <form method="POST" action="'.route('guidelines.ask.run').'" >
            <input type="hidden" name="_token" value="'.csrf_token().'" >
            <label for="question" >Your question in German or English</label>
            <textarea id="question" name="question" rows="2" required maxlength="'.GuidelineQuestion::MAX_LETTERS.'" class="form-control" aria-describedby="question_help" >'."\n".e($question).'</textarea>
            <p id="question_help" style="color:#a94442;" >
                <strong>Do not type the name or other data of a patient.</strong> Phone numbers, email addresses, dates and similar numbers are removed before the question is sent, but a name can not be recognized.
            </p>
            <p>The search uses the '.e($count_of_passages).' confirmed passages of your clinic. Your question is not saved.</p>
            <button type="submit" class="btn btn-primary" >Find passages</button>
        </form>' ;
}

if( $explanation !== null )
{
    echo '
        <h4 id="answer_state" >'.e($explanation).'</h4>' ;
}

if( $report !== null )
{
    $retrieval = $report['retrieval'] ;
    $was_found = $report['passages'] !== [] ;

    $sources   = [] ;
    foreach ( $report['passages'] as $passage )
    {
        $sources[$passage['id']] = implode(' | ' , array_filter([ $passage['title'] , $passage['year'] , $passage['page'] === null ? null : 'Page '.$passage['page'] , $passage['section'] ])) ;
    }
    // The number of each passage in the list
    $places = array_map(static fn (int $place) => $place + 1 , array_flip(array_keys($sources))) ;
    // An emergency is shown above, and the rest of the page stays as without it
    [ $headline , $explanation_of_state ] = match (true)
    {
        in_array('unsafe_question' , $decision['reasons'] , true)       => [ 'This question was not searched' , 'It looks like an instruction to the computer and not like a question to your guidelines. Please ask only about the medical topic, in other words.' ] ,
        in_array('other_patients_only' , $decision['reasons'] , true)   => [ 'Your guidelines have only passages for other patients' , 'Passages for children are not shown for adults, and the other way round. Look into the guidelines, or ask a responsible clinician.' ] ,
        in_array('instruction_like_only' , $decision['reasons'] , true) => [ 'The passages that fit look like instructions to a computer' , 'They are not shown. Please check them in the review of your guidelines.' ] ,
        !$was_found                                                     => [ 'No confirmed passage fits this question well enough' , 'This does not mean that your guidelines say nothing about it. Try other words, or look into the guidelines.' ] ,
        $decision['disposition'] === 'ESCALATE'                         => [ 'Please ask a responsible clinician' , 'A language model wrote an answer, but it is not shown: '.implode(', ' , array_intersect_key(GuidelineDecision::DOUBTS , array_flip($decision['reasons']))).'. Nobody was informed by this page, so please ask yourself. The confirmed passages are below.' ] ,
        $decision['conflicts'] !== []                                   => [ 'Your guidelines disagree' , 'This page does not choose one of them. Check which guideline is valid, or ask a responsible clinician. The newer one is first, but newer does not always mean valid.' ] ,
        default                                                         => [ 'Passages that fit best' , '"Verified" means here that every text is supported by the text of a confirmed passage, not that it is medically correct.' ] ,
    } ;

    echo '
        <hr>' ;
    if( $decision['disposition'] === 'EMERGENCY' )
    {
        echo '
        <div id="emergency" class="alert alert-danger" role="alert" style="color:#fff;background-color:#a02622;text-shadow:none;" >
            <h4 style="color:#fff;" ><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> This can be an emergency</h4>
            <p><strong>If a person is in danger now, call your local emergency number first.</strong></p>
            <p>Signs in the question: '.e(implode(', ' , array_intersect_key(GuidelineDecision::RED_FLAGS , array_flip($decision['red_flags'])))).'. Fixed words found them, and other emergencies can be missed.</p>
        </div>' ;
    }
    echo '
        <h4 id="answer_state" >'.e($headline).'</h4>' ;
    if( $decision['conflicts'] !== [] )
    {
        echo '
        <div id="conflicts" class="alert alert-warning" role="alert" style="color:#333;text-shadow:none;" >
            <p><strong>These confirmed passages say different things:</strong></p>
            <ul>' ;
        foreach ( $decision['conflicts'] as $conflict )
        {
            echo '
                <li>
                    <a href="#passage_'.e($conflict['first']).'" style="color:#333;text-decoration:underline;" >'.e($places[$conflict['first']].'. '.$sources[$conflict['first']]).'</a><br>
                    and <a href="#passage_'.e($conflict['second']).'" style="color:#333;text-decoration:underline;" >'.e($places[$conflict['second']].'. '.$sources[$conflict['second']]).'</a>: '.e(GuidelineDecision::CONFLICTS[$conflict['kind']]).'
                </li>' ;
        }
        echo '
            </ul>
        </div>' ;
    }
    echo '
        <p id="explanation_of_state" >'.e($explanation_of_state).'</p>' ;
    if( $report['removed_parts'] > 0 )
    {
        echo '
        <p id="removed_parts" >Parts of your question that looked like personal data and were not sent: '.e($report['removed_parts']).'</p>' ;
    }
    if( $report['unknown_words'] !== [] )
    {
        echo '
        <p id="unknown_words" style="color:#a94442;" ><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> No confirmed passage contains: '.e(implode(', ' , $report['unknown_words'])).'</p>' ;
    }
    if( $was_found && in_array($decision['patients'] , [ 'both' , 'not_stated' ] , true) )
    {
        echo '
        <p id="patients" style="color:#a94442;" >The question '.( $decision['patients'] === 'both' ? 'is about adults and children' : 'does not say whether it is about adults or children' ).', so passages for both can be in the list. Look at the patients of each passage.</p>' ;
    }
    foreach ( [ 'other_patients' => 'Passages for other patients that were left out' , 'instruction_like' => 'Passages that look like instructions to a computer and were left out' ] as $name => $text )
    {
        if( $decision['left_out'][$name] > 0 )
        {
            echo '
        <p>'.$text.': '.e($decision['left_out'][$name]).'</p>' ;
        }
    }
    if( $is_written )
    {
        echo '
        <div id="written_answer" class="panel panel-warning" >
            <div class="panel-heading" ><strong>Short answer, written by a language model</strong></div>
            <div class="panel-body" >' ;
        foreach ( $decision['answer'] as $sentence )
        {
            echo '
                <p>'.e($sentence['text']).' <a href="#passage_'.e($sentence['passage']).'" style="text-decoration:underline;" >['.e($sources[$sentence['passage']]).']</a></p>' ;
        }
        echo '
                <p><em>Fixed rules compared every sentence with its passage. They can miss a mistake: only the passages below are the text of your guidelines.</em></p>
            </div>
        </div>' ;
    }
    if( $was_found )
    {
        echo '
        <p>These are the exact texts that doctors of your clinic confirmed, and not an answer to your question. Other passages can be important too. Passages can contradict each other: compare their years and sources.</p>' ;
    }

    foreach ( $report['passages'] as $place => $passage )
    {
        echo '
        <div id="passage_'.e($passage['id']).'" class="panel panel-default" >
            <div class="panel-heading" >
                <strong>'.e(($place + 1).'. '.(GuidelineWords::KINDS[$passage['kind']] ?? $passage['kind'])).'</strong>
                | Patients: '.e(GuidelineWords::POPULATIONS[$passage['population']] ?? $passage['population']).'
                | Confirmed by '.e(count($passage['doctors']).': '.implode(', ' , $passage['doctors'])).'
            </div>
            <div class="panel-body" >
                <blockquote style="font-size:18px;" ><span class="text" >'.nl2br(e($passage['text'])).'</span></blockquote>' ;
        if( $passage['quote'] !== null )
        {
            echo '
                <p>Your clinic changed this text. <em>Quote of the file:</em> <span class="quote" >'.e($passage['quote']).'</span></p>' ;
        }
        if( $passage['has_negation'] )
        {
            echo '
                <p style="color:#a94442;" ><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> This passage contains a negation. Please read it exactly.</p>' ;
        }
        echo '
                <p class="source" ><a href="'.route('guidelines.show' , [ $passage['guideline_id'] , 'status' => 'confirmed' ]).'" style="text-decoration:underline;" >'.e($sources[$passage['id']]).'</a></p>
            </div>
        </div>' ;
    }

    // Numbers of the search, for everybody who wants to check why these passages came first
    $number = static fn ( $value , int $digits = 2 ) : string => e(number_format((float) $value , $digits)) ;
    echo '
        <details id="why" >
            <summary style="cursor:pointer;display:list-item;" ><strong>Why this answer?</strong></summary>
            <p id="decision" >Decision: '.e($decision['disposition']).'. '.e(implode(' ' , array_intersect_key(GuidelineDecision::REASONS , array_flip($decision['reasons'])))).( $decision['check'] === null ? '' : ' Check of the written answer: '.$number($decision['check']['score']).', difference after swapping the choices: '.$number($decision['check']['order_difference']).'. The scale of this number was only set with invented data, so it can stop an answer and never prove one.' ).'</p>' ;
    if( $retrieval !== null )
    {
        echo '
            <p>Fixed rules look for the words of the question, for similar pieces of words and for '.( $retrieval['concepts'] === [] ? 'concepts. No concept was recognized' : 'these concepts: '.e(str_replace('_' , ' ' , implode(', ' , $retrieval['concepts']))) ).'. Words that count: '.e($retrieval['words']).', of them German compounds: '.e($retrieval['compounds']).'. The numbers are no probabilities and do not say that a passage is right.</p>' ;
        if( $was_found )
        {
            echo '
            <div class="table-responsive" >
                <table id="features" class="table table-striped table-bordered" style="background-color:white;" >
                    <thead><tr><th>Passage</th><th>Score</th>' ;
            foreach ( GuidelineReport::FEATURES as $text )
            {
                echo '<th>'.e($text).'</th>' ;
            }
            echo '</tr></thead>
                    <tbody>' ;
            foreach ( $report['passages'] as $place => $passage )
            {
                echo '
                    <tr><td>'.($place + 1).' (#'.e($passage['id']).')</td><td>'.$number($passage['score']).'</td>' ;
                foreach ( array_keys(GuidelineReport::FEATURES) as $name )
                {
                    echo '<td>'.$number($passage['features'][$name]).'</td>' ;
                }
                echo '</tr>' ;
            }
            echo '
                    </tbody>
                </table>
            </div>' ;
        }
        echo '
            <div class="table-responsive" >
                <table id="stages" class="table table-striped table-bordered" style="background-color:white;" >
                    <thead><tr><th>Stage</th><th>Time</th><th>First passages with their scores</th></tr></thead>
                    <tbody>' ;
        foreach ( $retrieval['stages'] as $stage )
        {
            $hits = array_map(static fn (array $hit) => $hit['rank'].'. #'.$hit['id'].' ('.number_format((float) $hit['score'] , 3).')' , array_slice($stage['hits'] , 0 , GuidelineReport::MAX_PASSAGES)) ;
            echo '
                    <tr><td>'.e(GuidelineReport::STAGES[$stage['name']]).'</td><td>'.$number($stage['duration_ms']).' ms</td><td>'.( $hits === [] ? 'None' : e(implode(' , ' , $hits)) ).'</td></tr>' ;
        }
        echo '
                    </tbody>
                </table>
            </div>' ;
    }
    echo '
            <p>Steps of the service: ' ;
    echo e(implode(', ' , array_map(static fn (array $step) => $step['name'].' ('.$step['status'].(isset($step['details']['reason']) ? ': '.$step['details']['reason'] : '').')' , $report['steps']))).'</p>
        </details>' ;
}

echo '
    </div>
</div>
<!-- /page content -->' ;

// call the footer include.
include 'layout/footer.php' ;
