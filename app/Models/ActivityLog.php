<?php
namespace App\Models;

use App\LogTypes\LogTypes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** The activity log of each clinic: who did what to which record, and nothing more.
 Do not add a parameter or a column for a text here. The numbers and the fixed texts below are the reason
 why no patient data can get into this table **/
class ActivityLog extends Model
{
    // Entries are never changed
    const UPDATED_AT = null ;

    // The only actions which can be recorded, with the kind of their record and the text for the owner of the clinic
    const ACTIONS =
    [
        'patient.create'      => [ 'Patient'     , 'Added a patient' ] ,
        'patient.update'      => [ 'Patient'     , 'Changed a patient' ] ,
        'patient.delete'      => [ 'Patient'     , 'Deleted a patient' ] ,
        'appointment.create'  => [ 'Appointment' , 'Booked an appointment' ] ,
        'appointment.delete'  => [ 'Appointment' , 'Deleted an appointment' ] ,
        'appointment.cancel'  => [ 'Appointment' , 'Canceled an appointment' ] ,
        'appointment.restore' => [ 'Appointment' , 'Restored an appointment' ] ,
        'appointment.send'    => [ 'Appointment' , 'Sent a patient to the doctor\'s room' ] ,
        'appointment.check_schedule' => [ 'Appointment' , 'Checked the schedule of an appointment' ] ,
        'payment.create'      => [ 'Payment'     , 'Added a payment' ] ,
        'payment.delete'      => [ 'Payment'     , 'Deleted a payment' ] ,
        'ehr.open'            => [ 'Patient'     , 'Opened the health records of a patient' ] ,
        'ehr.create'          => [ 'EHR'         , 'Saved a new health record' ] ,
        'ehr.view'            => [ 'EHR'         , 'Opened a saved health record' ] ,
        'ehr.send_message'    => [ 'EHR'         , 'Sent a message to a patient' ] ,
        'ehr.check_draft'     => [ 'Patient'     , 'Checked the medications of a patient before saving' ] ,
        'ehr.check_saved'     => [ 'EHR'         , 'Checked the medications of a saved health record' ] ,
        'ehr.check_photo'     => [ 'Photo'       , 'Checked the quality of a photo' ] ,
        'guideline.upload'       => [ 'Guideline' , 'Uploaded a guideline' ] ,
        'guideline.extract'      => [ 'Guideline' , 'Let the AI service look for the passages of a guideline' ] ,
        'guideline.view_file'    => [ 'Guideline' , 'Downloaded the file of a guideline' ] ,
        'guideline.delete'       => [ 'Guideline' , 'Deleted a guideline' ] ,
        'guideline.ask'          => [ 'User'      , 'Asked the guidelines a question' ] ,
        'guideline_entry.confirm' => [ 'Guideline passage' , 'Confirmed a passage of a guideline' ] ,
        'guideline_entry.refine'  => [ 'Guideline passage' , 'Changed and confirmed a passage of a guideline' ] ,
        'guideline_entry.reject'  => [ 'Guideline passage' , 'Rejected a passage of a guideline' ] ,
        'staff.create'        => [ 'User'        , 'Added a staff member' ] ,
        'staff.update'        => [ 'User'        , 'Changed a staff member' ] ,
        'settings.update'     => [ 'User'        , 'Changed their own settings' ] ,
        'password.change'     => [ 'User'        , 'Changed their own password' ] ,
        'user.sign_in'        => [ 'User'        , 'Signed in' ] ,
        'ai.connection_test'  => [ 'User'        , 'Tested the connection to the AI service' ] ,
        'ai.inspect'          => [ 'User'        , 'Ran an invented example of the AI inspector' ] ,
    ];

    protected $fillable = [ 'clinic_id' , 'actor_user_id' , 'action' , 'route_name' , 'method' , 'entity_type' , 'entity_id' ] ;

    public function actor()
    {
        return $this->belongsTo(User::class , 'actor_user_id') ;
    }

    /** Call this after the database confirmed the change. Inside a transaction the entry waits for the commit,
     so an action that is rolled back leaves no entry, and an error of this table can not undo the action.
     If the entry can not be saved, the action of the clinic still succeeds and the error goes to the log file **/
    public static function record(string $action , int $entity_id) : void
    {
        DB::afterCommit(static function () use ($action , $entity_id)
        {
            try
            {
                if( !isset(self::ACTIONS[$action]) )
                {
                    throw new InvalidArgumentException('This action is not in the list of the activity log') ;
                }

                self::create([
                    'clinic_id'     => findAdminIdFromUsersTable() ,
                    'actor_user_id' => Auth::id() ,
                    'action'        => $action ,
                    'route_name'    => request()->route()?->getName() ,
                    'method'        => request()->method() ,
                    'entity_type'   => self::ACTIONS[$action][0] ,
                    'entity_id'     => $entity_id ,
                ]) ;
            }
            catch (Throwable $exception)
            {
                LogTypes::runExceptionLog($exception) ;
            }
        }) ;
    }

    public static function newestOfThisClinic()
    {
        return self::
        with('actor:id,name')
        ->where('clinic_id' , findAdminIdFromUsersTable())
        ->latest('id')
        ->paginate(50) ;
    }

    public function description() : string
    {
        return self::ACTIONS[$this->action][1] ?? $this->action ;
    }

    public function nameOfActor() : string
    {
        return $this->actor->name ?? 'Deleted user #'.$this->actor_user_id ;
    }
}
