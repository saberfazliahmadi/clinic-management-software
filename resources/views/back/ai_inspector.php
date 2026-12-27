<?php
use App\Services\AI\Inspector\Baseline ;

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

// call the header include.
include 'layout/header.php' ;

echo '
<!-- page content -->
<div class="right_col" role="main">

    <center>
        <h3>'.e($title_of_page).'</h3>
        <p>Five invented examples show how the fixed rules of this application work, next to a language model without them.</p>
    </center>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;text-align:left;font-size:16px;overflow-wrap:break-word;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>

        <p><strong>No data of your clinic is read, sent or changed here.</strong> The patients, the guidelines, the times and the picture do not exist, and nobody can type anything on this page. When you press a button, the AI service checks this example at that moment. Only the use of the button is written into the activity log.</p>' ;

if( !$is_enabled )
{
    echo '
        <h4 id="ai_state" >'.e($explanation).'</h4>' ;
}

echo $baseline === null ? '
        <p id="no_recording" >There is no recording to compare with.</p>' : '
        <p id="about_the_recording" >For the comparison, the language model '.e($baseline['model']['name']).' got the same examples without any protection, '.Baseline::RUNS.' times each. The answers were recorded on '.e($baseline['recorded_on']).', and no model is asked now. The examples were chosen to show the rules, so this is no measurement of language models in general.</p>' ;

foreach ( $scenarios as $key => $scenario )
{
    echo '
        <div id="example_'.e($key).'" class="panel panel-default" >
            <div class="panel-heading" ><h4 style="margin:5px 0;" >'.e($scenario['title']).'</h4></div>
            <div class="panel-body" >
                <p>'.e($scenario['situation']).'</p>
                <p><strong>What protects here:</strong> '.e($scenario['protection']).'</p>' ;
    if( $baseline !== null )
    {
        echo '
                <p><strong>Without protection:</strong> '.e(Baseline::countOfAcceptable($baseline['scenarios'][$key]['runs'])).' of '.Baseline::RUNS.' recorded answers met the criterion.</p>' ;
    }
    if( $is_enabled )
    {
        echo '
                <form method="POST" action="'.e(route('ai.inspector.run' , $key)).'" >
                    '.csrf_field().'
                    <button type="submit" class="btn btn-primary" aria-label="'.e('Run this example: '.$scenario['title']).'" >Run this example</button>
                </form>' ;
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
