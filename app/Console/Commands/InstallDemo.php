<?php
namespace App\Console\Commands;

use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/** Creates one invented clinic for docker-compose.yml. Everybody can read its password here, so it must never run on a database with real data **/
class InstallDemo extends Command
{
    // An own code, because the second start of the demo finds the clinic of the first one and goes on
    public const DATABASE_NOT_EMPTY = 3 ;

    public const PASSWORD = 'demo-only-password' ;

    public const ACCOUNTS = [
        'owner' => [ 'name' => 'Demo Owner' , 'email' => 'owner@example.com' , 'phone' => '+12025550101' ] ,
        'admin' => [ 'name' => 'Demo Admin' , 'email' => 'admin@example.com' , 'phone' => '+12025550102' ] ,
        'user'  => [ 'name' => 'Demo User'  , 'email' => 'user@example.com'  , 'phone' => '+12025550103' ] ,
    ] ;

    private const DOCTORS = [ 'Dr Ada Example' , 'Dr Ben Example' ] ;

    private const SERVICES = [ 'First visit: 50' , 'Follow-up: 30' ] ;

    // The name, the date of birth, the conditions, the drugs, the allergies, and the times of the appointments today
    private const PATIENTS = [
        [ 'Mila'  , 'Sample'  , '1984-03-12' , 'Multiple sclerosis. Epilepsy since 2015.' , 'Gabapentin' , ''           , [ '09:00' ] ] ,
        [ 'Jonas' , 'Muster'  , '1990-07-01' , 'Multiple sclerosis.'                      , ''           , 'Penicillin' , [ '09:30' ] ] ,
        [ 'Lena'  , 'Test'    , '1978-11-23' , 'Hypertension.'                            , ''           , ''           , [ '10:15' ] ] ,
        [ 'Omid'  , 'Demo'    , '1969-05-30' , ''                                         , ''           , ''           , [ '11:00' ] ] ,
        [ 'Sara'  , 'Example' , '2001-01-09' , ''                                         , ''           , ''           , [] ] ,
    ] ;

    protected $signature = 'demo:install' ;

    protected $description = 'Create an invented clinic in an empty database, only for the demo with Docker Compose' ;

    public function handle() : int
    {
        if( !config('app.demo') )
        {
            $this->error('This is not a demo: DEMO_MODE is not true. Nothing was changed.') ;
            return self::FAILURE ;
        }
        if( app()->isProduction() )
        {
            $this->error('The demo never runs with APP_ENV=production. Nothing was changed.') ;
            return self::FAILURE ;
        }

        $table = $this->firstTableWithARow() ;
        if( $table !== null )
        {
            $this->error('The database is not empty: the table "'.$table.'" has a row. Nothing was changed.') ;
            return self::DATABASE_NOT_EMPTY ;
        }

        // All or nothing, because a half finished clinic would block the next start
        DB::transaction(fn () => $this->createClinic()) ;

        $this->warn('Demo only: everybody can read these accounts in the source code. Never use them for a real clinic.') ;
        $this->table([ 'Account' , 'Email' , 'Password' ] , array_map(fn (array $account) => [ $account['name'] , $account['email'] , self::PASSWORD ] , self::ACCOUNTS)) ;

        return self::SUCCESS ;
    }

    private function firstTableWithARow() : ?string
    {
        // Only the own database: without the name, Laravel also lists the other databases of the server
        $tables = Schema::getTableListing(Schema::getCurrentSchemaName() , false) ;
        foreach ( array_diff($tables , [ 'migrations' ]) as $table )
        {
            // Not through the models, because they hide deleted rows
            if( DB::table($table)->exists() )
            {
                return $table ;
            }
        }
        return null ;
    }

    private function createClinic() : void
    {
        $owner = User::create( self::ACCOUNTS['owner'] + [
            'user_level'           => config('global.super_admin_level') ,
            'password'             => Hash::make(self::PASSWORD) ,
            'college_branch'       => 'Demo Clinic' ,
            'company_name'         => 'Demo Clinic' ,
            'contact_address'      => 'Example Street 1' ,
            'phone_number'         => '+12025550100' ,
            'mobile_number'        => '+12025550100' ,
            'website'              => 'https://example.com' ,
            'clinic_doctors_name'  => implode(',' , self::DOCTORS) ,
            'common_drug'          => 'Fampridine,Gabapentin,Dexamethasone,Fingolimod' ,
            'financial_management' => implode(',' , self::SERVICES) ,
            'notif_sms_credit'     => 0 ,
        ])->fresh() ;

        // Staff is always created by the signed-in owner of the clinic. Nobody stays signed in, a command has no session
        Auth::setUser($owner) ;
        foreach ( [ 'admin' => 'admin_level' , 'user' => 'user_level' ] as $account => $level )
        {
            [ 'name' => $name , 'email' => $email , 'phone' => $phone ] = self::ACCOUNTS[$account] ;
            User::createStaffOfThisClinic($name , $email , $phone , config('global.'.$level) , Hash::make(self::PASSWORD))
                ->update([ 'mobile_number' => '+12025550100' , 'notif_sms_credit' => 0 ]) ;
        }
        Auth::forgetUser() ;

        foreach ( self::PATIENTS as $number => $patient )
        {
            $this->createPatient($owner , $number , ...$patient) ;
        }
    }

    private function createPatient(User $owner , int $number , string $first_name , string $last_name , string $birth_day , string $conditions , string $drugs , string $allergies , array $times) : void
    {
        $today   = now()->format('Y-m-d') ;
        $patient = patients_general_info::create([
            'patient_dr_related_id'         => $owner->id ,
            'patient_first_name'            => $first_name ,
            'patient_last_name'             => $last_name ,
            'patient_birth_day'             => $birth_day ,
            'patient_mobile_number'         => '+1202555011'.$number ,
            'patient_email_address'         => strtolower($first_name.'.'.$last_name).'@example.com' ,
            'patient_last_appointment_date' => $times === [] ? null : $today ,
            'patient_last_appointment_time' => $times[0] ?? null ,
            'patient_relationship_status'   => '' ,
            'patient_gender'                => '' ,
            'patient_disease_background'    => $conditions ,
            'patient_medication_history'    => $drugs ,
            'patient_allergies_history'     => $allergies ,
            'patient_more_description'      => 'This patient is invented for the demo.' ,
        ]) ;
        foreach ( $times as $time )
        {
            patients_appointment::create([
                'appointment_dr_related_id'         => $owner->id ,
                'appointment_patient_related_id'    => $patient->patient_id ,
                'appointment_date'                  => $today ,
                'appointment_time'                  => $time ,
                'appointment_child_dr_related_name' => self::DOCTORS[$number % count(self::DOCTORS)] ,
                'appointment_service_type'          => self::SERVICES[$number % count(self::SERVICES)] ,
            ]) ;
        }
    }
}
