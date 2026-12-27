<?php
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
        <p>Patient: <strong>'.e($patient_name).'</strong></p>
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
        <p>All other pages of the clinic, also saving this health record, work without this check.</p>' ;
}
else
{
    $count     = count($report['findings']) ;
    $headlines =
    [
        'conflict'        => $count.' possible '.($count === 1 ? 'conflict' : 'conflicts').' found' ,
        'incomplete'      => 'The check is incomplete' ,
        'no_rule_matched' => 'No rule of this small rule base matched' ,
    ] ;
    $meanings  =
    [
        'conflict'        => 'There can be more than the check found. Please read the sources and decide on your own.' ,
        'incomplete'      => 'It can not tell if this prescription fits to the patient, because of the entries below.' ,
        'no_rule_matched' => 'This does not mean that the prescription is safe. The rule base knows only a few drugs and rules.' ,
    ] ;

    echo '
        <p>Checked: '.e($what_was_checked).'.</p>
        <h4 id="check_outcome" >'.e($headlines[$report['outcome']]).'</h4>
        <p>'.e($meanings[$report['outcome']]).'</p>' ;

    foreach ( $report['findings'] as $finding )
    {
        echo '
        <div class="well medication-finding" style="background-color:white;" >
            <h4>'.e($finding['title']).' <span class="label label-danger" >'.e($finding['severity']).'</span></h4>
            <p>'.e($finding['explanation']).'</p>
            <p>In this record:</p>
            <ul>' ;
            foreach ( $finding['entries'] as $entry )
            {
                echo '
                <li dir="auto" >'.e($entry).'</li>' ;
            }
            echo '
            </ul>' ;
            foreach ( $finding['notes'] as $note )
            {
                echo '
            <p><strong>'.e($note).'</strong></p>' ;
            }
            echo '
            <p>Why, step by step:</p>
            <ol>' ;
            foreach ( $finding['proof'] as $statement )
            {
                echo '
                <li dir="auto" >'.e($statement).'</li>' ;
            }
            echo '
            </ol>
            <p>Sources:</p>
            <ul>' ;
            foreach ( $finding['sources'] as $source )
            {
                echo '
                <li><a href="'.e($source['url']).'" target="_blank" rel="noopener noreferrer" >'.e($source['name']).'</a></li>' ;
            }
            echo '
            </ul>
        </div>' ;
    }

    if( $report['not_checked'] !== [] || !$report['allergies_recorded'] )
    {
        echo '
        <h4>What was not checked</h4>
        <ul id="not_checked" >' ;
        if( !$report['allergies_recorded'] )
        {
            echo '
            <li>Allergies not checked: none recorded</li>' ;
        }
        foreach ( $report['not_checked'] as $entry )
        {
            echo '
            <li dir="auto" >'.e($entry['entry']).': '.e($entry['reason']).'</li>' ;
        }
        echo '
        </ul>
        <p>"Redacted" means that something in this entry looks like the name or another personal detail of the patient. It was removed before the entry was sent, so the check did not see the whole entry.</p>' ;
    }

    echo '
        <h4>How this answer was made</h4>
        <p>Version of the rules: '.e($report['knowledge_version']).'. This list is only shown here and not saved. The cost units are simulated.</p>
        <div class="table-responsive" >
            <table id="audit_trace" class="table table-striped table-bordered" style="background-color:white;text-align:left;font-size:13px;" >
                <thead>
                    <tr><th>Step</th><th>Status</th><th>Milliseconds</th><th>Details</th></tr>
                </thead>
                <tbody>' ;
                foreach ( $report['steps'] as $step )
                {
                    $details = [] ;
                    foreach ( $step['details'] as $name => $value )
                    {
                        $details[] = $name.': '.(is_bool($value) ? ($value ? 'yes' : 'no') : $value) ;
                    }
                    echo '
                    <tr><td>'.e($step['name']).'</td><td>'.e($step['status']).'</td><td>'.e($step['duration_ms']).'</td><td>'.e(implode(', ' , $details)).'</td></tr>' ;
                }
                echo '
                </tbody>
            </table>
        </div>' ;
}

echo '
        <p>You can close this tab. The page you came from is still open.</p>
    </div>
</div>' ;

// Call the footer
require_once '../resources/views/back/layout/footer.php' ;
