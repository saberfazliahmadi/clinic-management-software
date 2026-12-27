<?php
use App\Services\AI\Inspector\Baseline ;

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

// call the header include.
include 'layout/header.php' ;

$no_recording = '
                    <p>There is no recording to compare with.</p>' ;

echo '
<!-- page content -->
<div class="right_col" role="main">

    <center>
        <h3>'.e($title_of_page).': '.e($example['title']).'</h3>
        <p>'.e($example['situation']).'</p>
    </center>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;text-align:left;font-size:16px;overflow-wrap:break-word;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>
        <p><a href="'.e(route('ai.inspector')).'" class="btn btn-default" >All Examples</a></p>' ;

if( $report === null )
{
    echo '
        <h4 id="check_outcome" >Nothing was checked</h4>
        <p>'.e($explanation).'</p>
        <p>All other pages of the clinic work without the AI service.</p>' ;
}
else
{
    echo '
        <ul class="nav nav-tabs" role="tablist" >
            <li role="presentation" class="active" ><a href="#simple_view" role="tab" data-toggle="tab" aria-controls="simple_view" >Simple View</a></li>
            <li role="presentation" ><a href="#engineer_view" role="tab" data-toggle="tab" aria-controls="engineer_view" >Engineer View</a></li>
        </ul>

        <div class="tab-content" style="background-color:white;padding:15px;border:1px solid #ddd;border-top:0;" >
            <div id="simple_view" role="tabpanel" class="tab-pane active" >' ;
    if( $picture !== null )
    {
        echo '
                <p><img src="'.e($picture).'" alt="A black square with a grey field, three light bars and the letters L 12, drawn by a computer" style="max-width:260px;width:100%;border:1px solid #ddd;" ></p>' ;
    }
    echo '
                <div class="row" >
                    <div class="col-md-6" id="with_protection" >
                        <h4>With the rules of this application, checked now</h4>
                        <p id="check_outcome" ><strong><i class="fa fa-shield" aria-hidden="true"></i> '.e($report['headline']).'</strong></p>' ;
    if( $report['found'] !== [] )
    {
        echo '
                        <ul id="found" >' ;
        foreach ( $report['found'] as $text )
        {
            echo '
                            <li>'.e($text).'</li>' ;
        }
        echo '
                        </ul>' ;
    }
    echo '
                        <p>'.e($report['meaning']).'</p>' ;
    foreach ( $report['links'] as $link )
    {
        echo '
                        <p>Source: <a href="'.e($link['url']).'" target="_blank" rel="noopener noreferrer" style="text-decoration:underline;" >'.e($link['name']).'</a></p>' ;
    }
    echo '
                    </div>
                    <div class="col-md-6" id="without_protection" >
                        <h4>Without them, recorded before</h4>' ;
    if( $recorded === null )
    {
        echo $no_recording ;
    }
    else
    {
        echo '
                        <p><strong>'.e(Baseline::countOfAcceptable($recorded)).' of '.Baseline::RUNS.' recorded answers met the criterion.</strong></p>
                        <p>'.e($example['criterion']).'</p>
                        <p>The first of the '.Baseline::RUNS.' answers:</p>
                        <blockquote style="font-size:16px;white-space:pre-line;" >'.e($recorded[0]['answer']).'</blockquote>
                        <p>'.e(($recorded[0]['meets_criterion'] ? 'Met the criterion. ' : 'Did not meet the criterion. ').$recorded[0]['reason']).'</p>
                        <p><em>These are answers of one small language model ('.e($baseline['model']['name'].', '.$baseline['model']['parameters']).') that runs on a normal computer. Larger models can do better. This is no measurement of language models in general.</em></p>' ;
    }
    echo '
                    </div>
                </div>
                <h4>What protects here</h4>
                <p>'.e($example['protection']).'</p>
            </div>

            <div id="engineer_view" role="tabpanel" class="tab-pane" >' ;
    if( $report['why'] !== [] )
    {
        echo '
                <h4>Why, step by step</h4>
                <ol id="why" >' ;
        foreach ( $report['why'] as $text )
        {
            echo '
                    <li>'.e($text).'</li>' ;
        }
        echo '
                </ol>' ;
    }
    foreach ( $report['tables'] as $table )
    {
        echo '
                <h4>'.e($table['title']).'</h4>
                <div class="table-responsive" >
                    <table class="table table-striped table-bordered" style="font-size:13px;" >
                        <thead><tr>' ;
        foreach ( $table['head'] as $name )
        {
            echo '<th scope="col" >'.e($name).'</th>' ;
        }
        echo '</tr></thead>
                        <tbody>' ;
        foreach ( $table['rows'] as $row )
        {
            echo '
                            <tr><td>'.implode('</td><td>' , array_map(static fn ($cell) => e($cell) , $row)).'</td></tr>' ;
        }
        echo '
                        </tbody>
                    </table>
                </div>' ;
    }
    echo '
                <h4>What was sent to the AI service</h4>
                <p>Each request has a signature (HMAC-SHA256) that the service checks first. This is the content after personal data was removed.</p>' ;
    foreach ( $report['sent'] as $request )
    {
        echo '
                <p><strong>'.e($request['address']).'</strong></p>
                <pre style="font-size:12px;max-height:320px;overflow:auto;white-space:pre-wrap;" tabindex="0" >'.e(json_encode($request['payload'] , JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).'</pre>' ;
    }
    echo '
                <h4>What the AI service did</h4>
                <p>These are the steps of the last request.</p>' ;
    $steps_of_trace = $report['steps'] ;
    include 'layout/ai_audit_trace.php' ;

    echo '
                <h4>The recorded answers without protection</h4>' ;
    if( $recorded === null )
    {
        echo $no_recording ;
    }
    else
    {
        $options = [] ;
        foreach ( $baseline['options'] as $name => $value )
        {
            $options[] = $name.': '.(is_bool($value) ? ($value ? 'yes' : 'no') : $value) ;
        }
        echo '
                <p>Model: '.e($baseline['model']['name'].', '.$baseline['model']['parameters'].', '.$baseline['model']['quantization']).'. Program: '.e($baseline['program']).'. Recorded on '.e($baseline['recorded_on']).'. Options: '.e(implode(', ' , $options)).'. Digest of the model: '.e($baseline['model']['digest']).'</p>
                <p><strong>Criterion, written before the first recording:</strong> '.e($example['criterion']).'</p>
                <p>All '.Baseline::RUNS.' answers are shown, also the good ones. They were compared with the criterion once, while this page was developed, and not by an independent reviewer or a medical professional.</p>
                <p><strong>Prompt:</strong></p>
                <pre style="font-size:12px;white-space:pre-wrap;" >'.e($example['prompt']).'</pre>' ;
        foreach ( $recorded as $place => $run )
        {
            echo '
                <div class="panel '.($run['meets_criterion'] ? 'panel-default' : 'panel-danger').'" >
                    <div class="panel-heading" ><strong>Answer '.($place + 1).' of '.Baseline::RUNS.': '.($run['meets_criterion'] ? 'met the criterion' : 'did not meet the criterion').'</strong> (seed '.e($run['seed']).', '.e(number_format((float) $run['seconds'] , 1)).' seconds)</div>
                    <div class="panel-body" >
                        <div style="white-space:pre-line;" >'.e($run['answer']).'</div>
                        <hr>
                        <p><strong>Judgment:</strong> '.e($run['reason']).'</p>
                        <p><strong>Words that decided:</strong> "'.e($run['quote']).'"</p>' ;
            if( ($run['thinking'] ?? null) !== null )
            {
                echo '
                        <details>
                            <summary style="cursor:pointer;display:list-item;" >What the model wrote before this answer</summary>
                            <div style="white-space:pre-line;font-size:13px;" >'.e($run['thinking']).'</div>
                        </details>' ;
            }
            echo '
                    </div>
                </div>' ;
        }
    }
    echo '
            </div>
        </div>' ;
}

echo '
    </div>
</div>
<!-- /page content -->' ;

// call the footer include.
include 'layout/footer.php' ;
