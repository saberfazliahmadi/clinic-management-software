<?php
/** The Cancel or Restore button of the appointment in $appointment_of_button. A visited appointment has none.
The button sends the hidden form patch_form of header.php, because the lists of appointments are inside another form **/
if( $appointment_of_button->isWaiting() )
{
    echo '
    <button type="submit" form="patch_form" formaction="'.e(route('appointments.cancel' , [ 'appointment_id' => $appointment_of_button->appointment_id ])).'" style="color: white; font-size: 13px;background-color:#5A738E;border:1px solid #5A738E;" class="btn btn-success" title="Cancel This Appointment" onclick="return confirm(\'Are you sure to cancel this appointment?\')" >
        <i class="fa fa-ban" aria-hidden="true" ></i>
        Cancel
    </button>' ;
}
elseif( $appointment_of_button->isCanceled() )
{
    echo '
    <button type="submit" form="patch_form" formaction="'.e(route('appointments.restore' , [ 'appointment_id' => $appointment_of_button->appointment_id ])).'" style="color: white; font-size: 13px;background-color:#5A738E;border:1px solid #5A738E;" class="btn btn-success" title="Restore This Canceled Appointment" >
        <i class="fa fa-undo" aria-hidden="true" ></i>
        Restore
    </button>' ;
}
