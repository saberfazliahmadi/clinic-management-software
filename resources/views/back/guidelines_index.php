<?php
use App\Services\AI\Tasks\GuidelineWords ;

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
        <p>Guidelines of your clinic. Only passages that a doctor of your clinic confirmed count.</p>
    </center>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;text-align:left;font-size:16px;overflow-wrap:break-word;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>

        <p><a href="'.route('guidelines.create').'" class="btn btn-success" ><i class="fa fa-plus" aria-hidden="true"></i> Add a Guideline</a>
        <a href="'.route('guidelines.ask').'" class="btn btn-primary" ><i class="fa fa-search" aria-hidden="true"></i> Ask the Guidelines</a></p>' ;

        if( $guidelines->isEmpty() )
        {
            echo '
        <h4>'.( $guidelines->total() === 0 ? 'Your clinic has no guidelines yet' : 'There are no guidelines on this page' ).'</h4>' ;
        }
        else
        {
            echo '
        <div class="table-responsive" >
            <table id="guidelines" class="table table-striped table-bordered" style="background-color:white;text-align:left;" >
                <thead>
                    <tr><th>Title</th><th>Year</th><th>Language</th><th>For</th><th>State</th></tr>
                </thead>
                <tbody>' ;
                foreach ( $guidelines as $guideline )
                {
                    $state = match ($guideline->status)
                    {
                        'extracted' => $guideline->pending_count.' of '.$guideline->entries_count.' passages are waiting for a review' ,
                        'refused'   => 'The file could not be read' ,
                        default     => 'Not read yet' ,
                    } ;
                    echo '
                    <tr>
                        <td><a href="'.route('guidelines.show' , $guideline->id).'" style="text-decoration:underline;" >'.e($guideline->title).'</a></td>
                        <td>'.e($guideline->publication_year).'</td>
                        <td>'.e(GuidelineWords::LANGUAGES[$guideline->language] ?? $guideline->language).'</td>
                        <td>'.e(GuidelineWords::POPULATIONS_OF_GUIDELINE[$guideline->population] ?? $guideline->population).'</td>
                        <td>'.e($state).'</td>
                    </tr>' ;
                }
                echo '
                </tbody>
            </table>
        </div>' ;
        }

        echo '
        <center>'.$guidelines->links().'</center>
    </div>
</div>
<!-- /page content -->' ;

// call the footer include.
include 'layout/footer.php' ;
