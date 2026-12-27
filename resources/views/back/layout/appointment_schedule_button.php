<?php
/** The link to the schedule check of the appointment in $appointment_of_button. Without the AI service there is no link **/
if( $appointment_of_button->isWaiting() && \App\Services\AI\AiSettings::fromConfig()->allowsClinicalChecks() )
{
    echo '
    <a href="'.e(route('appointments.schedule_check' , [ 'appointment_id' => $appointment_of_button->appointment_id ])).'" style="color: white; font-size: 13px;background-color:#5A738E;border:1px solid #5A738E;margin:5px 0;" class="btn btn-success" title="Check if the Steps Around This Appointment Fit Together" >
        <i class="fa fa-clock-o" aria-hidden="true" ></i>
        Schedule Check
    </a>' ;
}
