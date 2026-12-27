<?php

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

// call the header include.
include 'layout/header.php' ;

$provider = $service['provider'] ?? [] ;
$places   = [ 'offline' => 'Offline: fixed rules without a language model' , 'local' => 'A language model on a server of the private network' , 'remote' => 'A language model on a server outside of the private network' ] ;

if( $state !== 'ready' )
{
    $headline = $explanation ;
}
else
{
    $headline = $provider['ready'] ? 'The AI service is ready.' : 'The AI service answers, but its language model can not be used. Please tell the person who runs this server.' ;
}

echo '
<!-- page content -->
<div class="right_col" role="main">

    <div style="width: 100%;padding: 10px 0;" >
      <center>
         <h3 style="text-align:center;">
             '.e($title_of_page).'
         </h3>
         <p>
             '.e($has_clinical_checks
                ? 'The medication check, the schedule check, the guidelines and the photo check are turned on for this server. When a doctor presses the button of the medication check on the page of a health record, the medications, the allergies and the history of that patient are sent to the AI service, without the known personal data of the patient. Names of other people in these texts can stay. The schedule check sends only clock times, lengths and the numbers of the steps. The file of a guideline is sent without any change when somebody presses the button to read it. For a question to the guidelines, the question without phone numbers and similar data is sent, and the passages that doctors of the clinic confirmed. A name in a question can not be recognized. A photo of a patient is sent without any change when somebody presses its button, but only if the AI service runs on this computer or in its private network. This page itself sends only an invented text.'
                : 'The medication check, the schedule check, the guidelines and the photo check are turned off on this server, so no data of your patients is sent. This page only checks the connection.').'
         </p>
      </center>
    </div>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>

        <h4 id="ai_state">'.e($headline).'</h4>
        <p>All other pages of the clinic work without this service.</p>' ;

        if( $state === 'ready' )
        {
            echo '
        <div class="table-responsive" >
            <table class="table table-striped table-bordered" style="background-color:white;text-align:left;" >
                <tbody>
                    <tr><th>Answers come from</th><td>'.e($places[$provider['mode']]).'</td></tr>
                    <tr><th>Language model</th><td>'.e($provider['model'] ?? 'None').'</td></tr>
                    <tr><th>Version of the service</th><td>'.e($service['service_version']).'</td></tr>
                </tbody>
            </table>
        </div>' ;
        }

        if( $state !== \App\Services\AI\Results\AiResult::DISABLED )
        {
            echo '
        <form method="post" action="'.route('ai.connection_test').'" >
            '.csrf_field().'
            <button type="submit" class="btn btn-primary" >Test the connection with an invented text</button>
        </form>' ;
        }

    echo '
    </div>
</div>
<!-- /page content -->' ;

include 'layout/footer.php' ;
