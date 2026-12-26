<?php
namespace Tests;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;
    use RefreshDatabase;

    /**
     * The migrations ask for this MySQL collation and Laravel passes it on to SQLite, which does not know it.
     * Texts are compared byte by byte, as SQLite does by default.
     */
    protected function beforeRefreshingDatabase()
    {
        $this->app['db']->connection()->getPdo()->sqliteCreateCollation('utf8_general_ci' , 'strcmp');
    }

    /**
     * One clinic is one owner account. The factory gives the owner the super admin level.
     */
    protected function createClinicOwner(array $attributes = []): User
    {
        // fresh() loads the column defaults (menu titles, gap time, ...) which the views need
        return User::factory()->create($attributes)->fresh();
    }

    protected function createStaffOf(User $clinic_owner, string $user_level): User
    {
        return $this->createClinicOwner([ 'parent_id' => $clinic_owner->id , 'user_level' => $user_level ]);
    }

    protected function createPatientOf(User $clinic_owner, array $attributes = []): patients_general_info
    {
        return patients_general_info::factory()->create($attributes + [ 'patient_dr_related_id' => $clinic_owner->id ]);
    }

    /**
     * An appointment for today on the waiting list.
     */
    protected function createAppointmentOf(patients_general_info $patient, array $attributes = []): patients_appointment
    {
        return patients_appointment::factory()->create($attributes + [
            'appointment_dr_related_id'      => $patient->patient_dr_related_id ,
            'appointment_patient_related_id' => $patient->patient_id ,
        ])->fresh();
    }

    /**
     * The whole patient form, with every optional field left empty as the browser sends it.
     */
    protected static function patientForm(array $attributes = []): array
    {
        return $attributes + [
            'patient_first_name'            => 'Mary' ,
            'patient_last_name'             => 'Smith' ,
            'patient_mobile_number'         => '09121112233' ,
            'patient_nationality_number'    => '' ,
            'patient_last_appointment_date' => '' ,
            'patient_birth_day'             => '' ,
            'patient_address'               => '' ,
            'patient_phone_number'          => '' ,
            'patient_email_address'         => '' ,
            'patient_relationship_status'   => '' ,
            'patient_gender'                => '' ,
            'patient_surgery_history'       => '' ,
            'patient_disease_background'    => '' ,
            'patient_medication_history'    => '' ,
            'patient_allergies_history'     => '' ,
            'patient_more_description'      => '' ,
        ];
    }
}
