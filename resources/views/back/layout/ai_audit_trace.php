<?php
/** What the AI service did, step by step. $steps_of_trace holds only names, numbers and codes **/
echo '
        <div class="table-responsive" >
            <table id="audit_trace" class="table table-striped table-bordered" style="background-color:white;text-align:left;font-size:13px;" >
                <thead>
                    <tr><th>Step</th><th>Status</th><th>Milliseconds</th><th>Details</th></tr>
                </thead>
                <tbody>' ;
                foreach ( $steps_of_trace as $step_of_trace )
                {
                    $details_of_step = [] ;
                    foreach ( $step_of_trace['details'] as $name => $value )
                    {
                        $details_of_step[] = $name.': '.(is_bool($value) ? ($value ? 'yes' : 'no') : $value) ;
                    }
                    echo '
                    <tr><td>'.e($step_of_trace['name']).'</td><td>'.e($step_of_trace['status']).'</td><td>'.e($step_of_trace['duration_ms']).'</td><td>'.e(implode(', ' , $details_of_step)).'</td></tr>' ;
                }
                echo '
                </tbody>
            </table>
        </div>' ;
