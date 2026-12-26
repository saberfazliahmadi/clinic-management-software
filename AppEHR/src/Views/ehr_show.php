<?php
use Illuminate\Support\Facades\Auth;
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

$cms_menu_title = explode("," , Auth::user()->cms_menu_title)  ;
$telegram_text_content = '' ;
if( strlen((string) $EHR_document_prescribed_common_drug) > 0 )
{
    $telegram_text_content .= $cms_menu_title[4].":\n".str_replace( "," , "\n" , $EHR_document_prescribed_common_drug ) ;
}

if( strlen((string) $EHR_document_prescribed_common_diet) > 0 )
{
    $telegram_text_content .= "\n".$cms_menu_title[3].":\n".str_replace( "," , "\n" , $EHR_document_prescribed_common_diet ) ;
}

if( strlen((string) $EHR_document_prescribed_next_appointment) > 0 )
{
    $common_return_date_text = str_replace( "," , "\n" , $EHR_document_prescribed_next_appointment ) 			 ;
    $telegram_text_content  .= "\n".$cms_menu_title[2].":\n".$common_return_date_text ;
}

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

echo '
<br>
<br>
<center>
    <div style="margin-top:15px;" class="col-md-12 col-sm-12 col-xs-12" align="center" >
        <h1 style="text-align:center;font-size:17pt;margin-top:10px;" align="center" >
            <div class="col-md-12 col-sm-12 col-xs-12" >
                The information mentioned below<br>
                will be sent to the Smartphone of the patient<br>
                by BOT automatically<br>
                <br>
                <div class="smartphone">
                    <div class="contentphone" style="overflow-wrap: break-word; word-wrap: break-word; hyphens: auto;" >
                        <br>
                        In the name of God
                        <br>
                        <br>
                        '.nl2br(e($telegram_text_content)).'
                        <br>
                        Your health is our wish
                        <br>
                        This message was sent to you on date '.date("Y/m/d").'
                    </div>
                </div>
            </div>
            <br>
            <br>
        </h1>
    </div>
</center>
</div>' ;

// Call the footer
require_once '../resources/views/back/layout/footer.php' ;
?>


