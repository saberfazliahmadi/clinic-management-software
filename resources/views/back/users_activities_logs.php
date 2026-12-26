<?php

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

// call the header include.
include 'layout/header.php' ;

echo '
<!-- page content -->
<div class="right_col" role="main">

    <div style="width: 100%;padding: 10px 0;" >
      <center>
         <h3 style="text-align:center;">
             '.e($title_of_page).'
         </h3>
         <p>
             What you and your staff did in this clinic, newest first. Records are shown only with their number.
         </p>
      </center>
    </div>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;" >' ;

        if( $activity_logs->isEmpty() )
        {
            echo '
        <center><h4>'.( $activity_logs->total() === 0 ? 'No activity has been recorded yet' : 'There are no entries on this page' ).'</h4></center>' ;
        }
        else
        {
            echo '
        <div class="table-responsive" >
            <table id="activity_log" class="table table-striped table-bordered" style="background-color:white;text-align:left;" >
                <thead>
                    <tr>
                        <th> Date and Time </th>
                        <th> User </th>
                        <th> Activity </th>
                        <th> Record </th>
                    </tr>
                </thead>
                <tbody>' ;

                foreach( $activity_logs as $activity_log )
                {
                    echo '
                    <tr>
                        <td> '.e($activity_log->created_at->format('Y-m-d H:i:s')).' </td>
                        <td> '.e($activity_log->nameOfActor()).' </td>
                        <td> '.e($activity_log->description()).' </td>
                        <td> '.e($activity_log->entity_type.' #'.$activity_log->entity_id).' </td>
                    </tr>' ;
                }

                echo '
                </tbody>
            </table>
        </div>' ;
        }

        echo '
        <center>'.$activity_logs->links().'</center>
    </div>
</div>
<!-- /page content -->' ;

// call the footer include.
include 'layout/footer.php' ;
