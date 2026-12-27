<?php
// Add your custom css files here.
$extra_links_header = '' ;
// Add your custom js files here.
$extra_links_footer = '' ;
// Call the header
require_once '../resources/views/back/layout/header.php' ;

?>
<style>
    /* The device with borders */
    .smartphone {
        position: relative;
        width: 360px;
        height: auto;
        margin: auto;
        border: 16px black solid;
        border-top-width: 60px;
        border-bottom-width: 60px;
        border-radius: 36px;
    }

    /* The horizontal line on the top of the device */
    .smartphone:before {
        content: '';
        display: block;
        width: 60px;
        height: 5px;
        position: absolute;
        top: -30px;
        left: 50%;
        transform: translate(-50%, -50%);
        background: #333;
        border-radius: 10px;
    }

    /* The circle on the bottom of the device */
    .smartphone:after {
        content: '';
        display: block;
        width: 35px;
        height: 35px;
        position: absolute;
        left: 50%;
        bottom: -65px;
        transform: translate(-50%, -50%);
        background: #333;
        border-radius: 50%;
    }

    /* The screen (or content) of the device */
    .smartphone .contentphone {
        width: auto;
        height: auto;
        background: white;
        padding-right:30px;
        padding-left:30px;
    }
</style>

<?php

$trick_of_is_photo_uploaded = '';
if( isset($is_photo_uploaded) && $is_photo_uploaded === 'true')
{
    $trick_of_is_photo_uploaded = 'Also, a photo of patient uploaded successfully';
}

echo '
<center>
        <div style="margin-top:0px;" class="col-md-12 col-sm-12 col-xs-12" align="center" >
            <h1 style="text-align:center;font-size:17pt;margin-top:10px;" align="center" >
                <div class="col-md-12 col-sm-12 col-xs-12" >
                    <span class="glyphicon glyphicon-ok" aria-hidden="true" style="color:green;"></span>
                    '.nl2br(e($title_of_page)).'
                    <br>
                    '.e($trick_of_is_photo_uploaded).'
                </div>
                <br>
                <br>
            </h1>
        </div>
</center>' ;

// The charts are only for the clinic, they are not part of the message of the patient
foreach ( $EHR_document_charts as $chart )
{
    echo '
<center>
    <div class="well col-md-12 col-sm-12 col-xs-12" style="font-size:17px;margin-bottom:5px;" >
        '.e($chart['title']).'
        <p class="ehr-chart" style="overflow-wrap: break-word; word-wrap: break-word; hyphens: auto;" >'.e($chart['value']).'</p>
    </div>
</center>' ;
}

if( $has_clinical_checks )
{
    echo '
<center>
    <form method="post" action="'.route('ehr.check_saved' , $encrypted_ehr_id).'" target="_blank" class="col-md-12 col-sm-12 col-xs-12" style="font-size:15px;" >
        <input type="hidden" name="_token" value="'.csrf_token().'" >
        <button type="submit" id="check_saved" class="btn btn-info" title="'.e(\App\Services\AI\AiNotice::TEXT).'" >
            Check the medications (research prototype)
        </button>
        <br>
        Opens a new tab and changes nothing. The texts go to the AI service without the known personal data of the patient.
    </form>
</center>' ;
}

echo '
<br>
<br>
<center>
    <div style="margin-top:15px;font-size:17px;" class="col-md-12 col-sm-12 col-xs-12" align="center" >
        <h1 style="text-align:center;font-size:17pt;margin-top:10px;" align="center" >
            Message for the patient
        </h1>
        <p>
            Nothing is sent automatically. The patient gets the text below only when you press one of the buttons.
        </p>
        <div class="smartphone">
            <div class="contentphone" style="overflow-wrap: break-word; word-wrap: break-word; hyphens: auto;" >
                <br>
                <div id="message_reminder" >'.nl2br(e($message_reminder)).'</div>
                <div id="message_with_medications" style="display:none;" >'.nl2br(e($message_with_medications)).'</div>
                <br>
            </div>
        </div>
        <br>
        <form method="post" action="'.route('ehr.send_message' , $encrypted_ehr_id).'" id="message_form" >
            <input type="hidden" name="_token" value="'.csrf_token().'" >
            <label style="cursor:pointer;" >
                <input type="checkbox" name="include_medications" value="1" id="include_medications" autocomplete="off" >
                Include the medications and the diet
            </label>
            <div class="alert alert-warning" role="alert" style="max-width:700px;" >
                SMS and standard email are not end-to-end encrypted: the providers, and everyone who can see the phone or the mailbox of the patient, can read the message.
                Include the medications only if the patient agrees.
                <br>
                Read the text before you send it. Every comma in the saved EHR starts a new line.
            </div>' ;

foreach ( $message_channels as $channel => $message_channel )
{
    $is_channel_usable = $message_channel['reason'] === null ;
    echo '
            <div id="channel_'.e($channel).'" style="margin-bottom:20px;" >
                <button type="submit" name="channel" value="'.e($channel).'" class="btn btn-success btn-lg" '.($is_channel_usable ? '' : 'disabled').' >
                    Send by '.e($message_channel['name']).'
                </button>
                <br>
                '.e($is_channel_usable ? 'To: '.$message_channel['address'] : $message_channel['reason']) ;
                if( $is_channel_usable && $message_channel['sms_credit'] !== null )
                {
                    echo '
                <br>
                SMS credit left: '.e($message_channel['sms_credit']) ;
                }
    echo '
            </div>' ;
}

echo '
        </form>
    </div>
</center>
</div>
<script>
    (function() {
        var form     = document.getElementById("message_form") ;
        var checkbox = document.getElementById("include_medications") ;
        var is_sent  = false ;

        function showChosenText()
        {
            document.getElementById("message_reminder").style.display         = checkbox.checked ? "none" : "" ;
            document.getElementById("message_with_medications").style.display = checkbox.checked ? "" : "none" ;
        }

        checkbox.addEventListener("change" , showChosenText) ;
        // Enter on the checkbox would press the first button of the form
        checkbox.addEventListener("keydown" , function(event)
        {
            if( event.key === "Enter" )
            {
                event.preventDefault() ;
            }
        }) ;
        // A double click. The server refuses the second message too
        form.addEventListener("submit" , function(event)
        {
            if( is_sent )
            {
                event.preventDefault() ;
            }
            is_sent = true ;
        }) ;
        // Also after the back button, which can show this page as it was left
        window.addEventListener("pageshow" , function()
        {
            is_sent = false ;
            showChosenText() ;
        }) ;
    })() ;
</script>' ;

// Call the footer
require_once '../resources/views/back/layout/footer.php' ;
?>


