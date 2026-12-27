<?php
use App\Services\AI\Tasks\PhotoWords;

// Add your custom css files here.
$extra_links_header = '' ;
// Add your custom js files here.
$extra_links_footer = '' ;
// Call the header
require_once '../resources/views/back/layout/header.php' ;

echo '
<div class="right_col" role="main" >
    <center>
        <h3>'.e($title_of_page).'</h3>
        <p>Patient: <strong>'.e($patient_name).'</strong>, <a href="'.e($address_of_photo).'" target="_blank" rel="noopener" >Photo #'.e($photo_id).'</a></p>
    </center>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;text-align:left;font-size:16px;overflow-wrap:break-word;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>' ;

if( $report === null )
{
    echo '
        <h4 id="check_outcome" >Nothing was checked</h4>
        <p>'.e($explanation).'</p>
        <p>The photo is not changed and can still be opened. All other pages of the clinic work without this check.</p>' ;
}
else
{
    [ $headline , $meaning ] = PhotoWords::DISPOSITIONS[$report['disposition']] ;
    echo '
        <h4 id="check_outcome" >'.e($headline).'</h4>
        <p>'.e($meaning).'</p>' ;
    if( $report['problem'] !== null )
    {
        echo '
        <p><strong>'.e(PhotoWords::PROBLEMS[$report['problem']]).'</strong></p>' ;
    }

    if( $report['reasons'] !== [] || $report['notes'] !== [] )
    {
        echo '
        <ul id="photo_reasons" >' ;
        foreach ( $report['reasons'] as $reason )
        {
            echo '
            <li><strong>'.e(PhotoWords::REASONS[$reason]).'</strong></li>' ;
        }
        foreach ( $report['notes'] as $note )
        {
            echo '
            <li>'.e(PhotoWords::NOTES[$note]).'</li>' ;
        }
        echo '
        </ul>' ;
    }
    echo '
        <p>This check only looks at the quality of the picture. It says nothing about a disease. Its limits were chosen with invented pictures and never compared with real photos.</p>' ;

    if( $report['region'] !== null )
    {
        $region = $report['region'] ;
        echo '
        <div id="photo_region" >
            <h4>'.e(PhotoWords::METHODS[$region['method']]).'</h4>
            <p>'.e($region['width']).' x '.e($region['height']).' of '.e($report['photo']['width']).' x '.e($report['photo']['height']).' pixels. This part was found by its color and brightness. It can be the wrong one, and an important detail can be outside of it.</p>
            <div style="display:flex;flex-wrap:wrap;gap:16px;" >
                <figure>
                    <img src="'.e($report['previews']['frame']).'" alt="The photo with everything outside of this part covered in grey" style="max-width:100%;border:1px solid #ddd;" >
                    <figcaption>Everything else is covered</figcaption>
                </figure>
                <figure>
                    <img src="'.e($report['previews']['region']).'" alt="Only this part of the photo" style="max-width:100%;border:1px solid #ddd;" >
                    <figcaption>Only this part</figcaption>
                </figure>
            </div>
            <p>The covered picture hides only what is outside of this part. It is not anonymous: nobody looked for faces or written names in it.</p>
            <p>A vision model would need about '.e($region['region_tokens']).' instead of '.e($region['frame_tokens']).' image tokens for this part ('.e(number_format($region['saved_permille'] / 10 , 1)).' % fewer). This is only an estimate, because no photo is sent to such a model.</p>
        </div>' ;
    }

    if( ($report['shape']['name'] ?? null) !== null )
    {
        $shape = $report['shape'] ;
        echo '
        <div id="photo_shape" >
            <h4>The shape model sees '.e(PhotoWords::SHAPES[$shape['name']]).'</h4>
            <p>It knows only four invented shapes and learned them from drawings that a computer made. The name of a shape has nothing to do with a disease, and the model never saw a photo of a patient. The scores are not the probability of a finding.</p>
            <ul>' ;
            foreach ( $shape['scores'] as $name => $score )
            {
                echo '
                <li>'.e(PhotoWords::SHAPES[$name]).': '.e(number_format($score * 100 , 1)).' %</li>' ;
            }
            echo '
            </ul>
            <figure>
                <img src="'.e($report['previews']['heatmap']).'" alt="This part of the photo with colors on it" style="max-width:100%;border:1px solid #ddd;" >
                <figcaption>Red places counted most for the name of the shape (Grad-CAM). They do not mark a finding.</figcaption>
            </figure>
        </div>' ;
    }

    if( $report['similar'] !== null )
    {
        $is_limited = $count_of_others === PhotoWords::SIMILAR['max_candidates'] ;
        echo '
        <div id="photo_similar" >
            <h4>Similar photos of this clinic</h4>' ;
        if( $count_of_others === 0 )
        {
            echo '
            <p>No other photo of this clinic can be compared yet. Only photos that were checked with this button and that the shape model knows can be found here.</p>' ;
        }
        else
        {
            echo '
            <p>The shape model compared this photo with '.e($is_limited ? 'the newest '.number_format($count_of_others).' photos' : $count_of_others.' other '.($count_of_others === 1 ? 'photo' : 'photos')).' of this clinic. Only photos that were checked with this button and that the model knows are among them.</p>' ;
            echo $report['similar'] === [] ? '
            <p>None of them is similar enough to be shown.</p>' : '
            <ul>' ;
            foreach ( $report['similar'] as $similar )
            {
                echo '
                <li><a href="'.e(route('ehr.photo' , encryptDecrypt('encrypt' , $similar['id']))).'" target="_blank" rel="noopener" style="text-decoration:underline;" >Photo #'.e($similar['id']).'</a>: '.e(number_format($similar['permille'] / 10 , 1)).' % similar</li>' ;
            }
            echo $report['similar'] === [] ? '' : '
            </ul>' ;
        }
        echo '
            <p>Similar means that this small model sees a similar shape. It says nothing about a disease, and it does not mean that two photos show the same finding or the same patient. Photos can be of other patients of this clinic.</p>
        </div>' ;
    }

    if( $report['measures'] !== null )
    {
        $measures = $report['measures'] ;
        $rows     =
        [
            'Share of the photo that shows something' => number_format($measures['content'] * 100 , 1).' %' ,
            'Width of the blur at a longest side of 1024 pixels' => $measures['blur'] === null ? 'not measured' : number_format($measures['blur'] , 1).' pixels (limit: '.PhotoWords::LIMITS['most_blur'].')' ,
            'Dark and bright end of the content, from 0 to 255'  => $measures['blur'] === null ? 'not measured' : $measures['shadow'].' and '.$measures['highlight'] ,
            'Almost black, almost white'              => number_format($measures['black'] * 100 , 1).' %, '.number_format($measures['white'] * 100 , 1).' %' ,
        ] ;
        echo '
        <h4>What was measured</h4>
        <div class="table-responsive" >
            <table id="photo_measures" class="table table-striped table-bordered" style="background-color:white;text-align:left;font-size:13px;" >
                <tbody>' ;
                foreach ( $rows as $name => $value )
                {
                    echo '
                    <tr><th scope="row" >'.e($name).'</th><td>'.e($value).'</td></tr>' ;
                }
                echo '
                </tbody>
            </table>
        </div>' ;
    }

    echo '
        <h4>How this answer was made</h4>
        <p>With fixed rules and no language model. '.e($report['shape'] === null ? 'The shape model was not asked.' : 'After them a small model for four invented shapes looked at the photo. It can only make the result stricter.').' This result is only shown here and not saved.'.e($report['similar'] === null ? '' : ' Only 128 numbers of the shape model are saved with the number of the photo, so that later checks in this clinic can find it. They are deleted together with the photo.').'</p>' ;
    $steps_of_trace = $report['steps'] ;
    include '../resources/views/back/layout/ai_audit_trace.php' ;
}

echo '
        <p>You can close this tab. The page you came from is still open.</p>
    </div>
</div>' ;

// Call the footer
require_once '../resources/views/back/layout/footer.php' ;
