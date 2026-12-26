<?php
namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\IfUserClickOnButtonOfSendPatientToDoctorRoomRequest;
use App\Models\ActivityLog;
use App\Models\financial_transaction;
use App\Models\patients_appointment;
use App\Responses\Responses;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;

class HeaderController extends Controller
{
    public function ifUserClickOnButtonSendPatientToDoctorRoom(IfUserClickOnButtonOfSendPatientToDoctorRoomRequest $request)
    {
        $request_validated = $request->validated();
        try
        {
            $show_all_appointments_on_this_date  = now()->toDateString();
            $admin_id_from_users_table           = findAdminIdFromUsersTable();
            $money_receive_header_console        = $this->prepareMoneyReceivedVariable($request_validated);

            if( !patients_appointment::updateThisAppointmentFromWatingStatusToDoneStatus($request_validated['appointment_id'] , $admin_id_from_users_table , $money_receive_header_console ) )
            {
                if( patients_appointment::isThisAppointmentCanceledNow($request_validated['appointment_id']) )
                {
                    return Responses::failed( 'back_to_previous_page' , '' , "The Patient Was NOT Sent to Doctors Room, Because This Appointment Is Canceled\nRestore the appointment first and then send the patient again" ) ;
                }
                return Responses::failed( 'back_to_previous_page' , '' , 'This Patient Was Already Sent to Doctors Room, So Nothing Was Recorded Again' ) ;
            }

            if( $money_receive_header_console !== '' )
            {
                $this->storeNewFinancialTransactionForThisAppointment($show_all_appointments_on_this_date , $admin_id_from_users_table , $request_validated['appointment_id'] , $money_receive_header_console ) ;
            }
            ActivityLog::record('appointment.send' , (int) $request_validated['appointment_id']) ;
            return Responses::success( 'back_to_previous_page' , '' , 'The Patient Successfully Sent to Doctors Room' ) ;
        }
        catch(\Exception $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'We have an error to send this patient to doctors room' , $exception ) ;
        }
    }

    public function provideHeaderDataAndShareItOnView()
    {
        $show_all_appointments_on_this_date  = now()->toDateString();
        try
        {
            $admin_id_from_users_table  = findAdminIdFromUsersTable();
            $today_appointments         = patients_appointment::allAppointmentsOnThisDate($admin_id_from_users_table , $show_all_appointments_on_this_date ) ;
            $count_of_today_appointment = $today_appointments->count();

            $count_of_today_waiting_appointments = 0;
            $financial_management_data_in_header = '';
            if( $count_of_today_appointment > 0 )
            {
                $count_of_today_waiting_appointments = patients_appointment::countAppointmentsOnThisDateWhichAreOnWaitingStatus($admin_id_from_users_table , $show_all_appointments_on_this_date ) ;
                $financial_management_data_in_header = $this->prepareVariableOfFinancialManagementDataForHeader() ;
            }

            View::share([
            'result_middleware_provide_header_appointments_data_on_today'      => $today_appointments ,
            'count_of_appointment_in_header'                                   => $count_of_today_appointment ,
            'count_of_appointment_in_header_for_patients_on_waiting_situation' => $count_of_today_waiting_appointments ,
            'financial_management_data_in_header'                              => $financial_management_data_in_header ,
            'cms_menu_title_data_from_middleware'                              => explode(",", Auth::user()->cms_menu_title)
            ]) ;
        }
        catch(\Exception $exception)
        {
            return Responses::FailedAndLogout( 'We have an error to show List of Appointments time on Date '.$show_all_appointments_on_this_date ) ;
        }
    }

    public function prepareMoneyReceivedVariable($request_validated)
    {
        $money_receive_header_console = '' ;
        $options_for_user             = Auth::user()->options_for_user ;
        // The form sends the selected amounts of all patients, so take only the amounts of the chosen appointment
        $amounts_of_this_appointment  = $request_validated['money_receive'][(int) $request_validated['appointment_id']] ?? [] ;
        /** If the feature of money was activated from the Admin Panel for this user id
        and if the user selected an amount of money which the patient had already paid */
        if( $amounts_of_this_appointment !== [] && $options_for_user[14] === 't' )
        {
            $money_receive_header_console = array_sum($amounts_of_this_appointment) ;
        }
        return $money_receive_header_console ;
    }

    // Do not catch exceptions here: the caller needs them to roll back the change of the appointment too
    public function storeNewFinancialTransactionForThisAppointment($show_all_appointments_on_this_date , $admin_id_from_users_table , $request_appointment_id , $money_receive_header_console )
    {
        $appointment = patients_appointment::fetchAppointmentData($request_appointment_id , $admin_id_from_users_table )->first() ;

        /** The service type and the name of doctor SHOULD NOT BE NULL
        Because we use them in financial transaction reporting page
        So, if they do not exist in the database, equals them to empty **/
        financial_transaction::storeNewFinancialTransactionForThisAppointment(
        $admin_id_from_users_table,
        $appointment->appointment_patient_related_id,
        $request_appointment_id,
        $show_all_appointments_on_this_date,
        now()->toTimeString(),
        $appointment->appointment_service_type ?? '',
        $money_receive_header_console,
        $appointment->appointment_child_dr_related_name ?? '') ;
    }

    public function prepareVariableOfFinancialManagementDataForHeader()
    {
        $auth_financial_management = Auth::user()->financial_management ;
        $financial_management_data_in_header = '' ;
        if($auth_financial_management !== '')
        {
            $financial_management_data_in_header = $auth_financial_management ;
        }
        return $financial_management_data_in_header ;
    }
}