<?php
namespace Tests\Feature;

use App\Console\Commands\InstallDemo;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use App\Rules\CheckMobileNumberLengthRule;
use App\Rules\CheckPatientNameRule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class InstallDemoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([ 'app.demo' => true ]);
    }

    public static function valuesThatDoNotTurnTheDemoOn(): array
    {
        return [ 'not set' => [ null ] , 'empty' => [ '' ] , 'false' => [ 'false' ] , 'zero' => [ '0' ] , 'unclear' => [ 'maybe' ] ];
    }

    #[DataProvider('valuesThatDoNotTurnTheDemoOn')]
    public function test_the_demo_is_off_without_a_clear_yes(?string $value): void
    {
        $this->assertFalse($this->demoSettingWith($value));
    }

    public function test_a_clear_yes_turns_the_demo_on(): void
    {
        $this->assertTrue($this->demoSettingWith('true'));
    }

    public function test_it_refuses_without_the_demo_setting(): void
    {
        config([ 'app.demo' => false ]);

        $this->assertSame(InstallDemo::FAILURE , Artisan::call('demo:install'));

        $this->assertStringContainsString('DEMO_MODE' , Artisan::output());
        $this->assertDatabaseCount('users' , 0);
    }

    public function test_it_refuses_in_production_even_with_the_demo_setting(): void
    {
        $this->app['env'] = 'production';

        $this->assertSame(InstallDemo::FAILURE , Artisan::call('demo:install'));

        $this->assertStringContainsString('production' , Artisan::output());
        $this->assertDatabaseCount('users' , 0);
    }

    public function test_it_refuses_when_any_table_has_a_row(): void
    {
        // The rows belong to nobody. SQLite checks this only when the transaction of the test ends, and that is a rollback
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $tables = array_diff(Schema::getTableListing('main' , false) , [ 'migrations' ]);
        // The list comes from the database, so a table of a later migration is tested too
        $this->assertGreaterThanOrEqual(14 , count($tables));

        foreach ( $tables as $table )
        {
            DB::table($table)->insert($this->smallestRowOf($table));

            $this->assertSame(InstallDemo::DATABASE_NOT_EMPTY , Artisan::call('demo:install') , $table);

            $this->assertStringContainsString('"'.$table.'"' , Artisan::output());
            $this->assertSame([ $table => 1 ] , $this->rowsOf($tables) , 'Nothing may be written next to the row in '.$table);
            DB::table($table)->delete();
        }
    }

    public function test_a_deleted_patient_is_a_row_too(): void
    {
        $owner = $this->createClinicOwner();
        $this->createPatientOf($owner)->delete();
        $owner->delete();

        $this->assertSame(InstallDemo::DATABASE_NOT_EMPTY , Artisan::call('demo:install'));

        $this->assertSame(1 , User::withTrashed()->count());
    }

    public function test_tables_of_another_database_on_the_same_server_do_not_count(): void
    {
        // An own connection, because SQLite can not attach a database inside the transaction of the test
        $default = config('database.default');
        config([ 'database.connections.demo' => config('database.connections.'.$default) ]);
        $connection = DB::connection('demo');
        $connection->getPdo()->sqliteCreateCollation('utf8_general_ci' , 'strcmp');
        try
        {
            DB::setDefaultConnection('demo');
            Artisan::call('migrate' , [ '--force' => true ]);
            $connection->statement("ATTACH DATABASE ':memory:' AS other_clinic");
            // The second table exists only there, so its name alone finds the row of the other database
            foreach ( [ 'users' , 'invoices' ] as $table )
            {
                $connection->statement('CREATE TABLE other_clinic.'.$table.' (id INTEGER)');
                $connection->statement('INSERT INTO other_clinic.'.$table.' VALUES (1)');
            }

            $this->assertSame(InstallDemo::SUCCESS , Artisan::call('demo:install'));

            $this->assertSame(3 , $connection->table('main.users')->count());
            $this->assertSame(1 , (int) $connection->selectOne('SELECT COUNT(*) AS rows_of_table FROM other_clinic.users')->rows_of_table);
        }
        finally
        {
            DB::setDefaultConnection($default);
            DB::purge('demo');
        }
    }

    public function test_it_creates_one_clinic_with_an_owner_and_staff(): void
    {
        $this->install();

        $owner = User::whereNull('parent_id')->sole();
        $this->assertTrue($owner->isClinicOwner());
        $this->assertEquals(config('global.super_admin_level') , $owner->user_level);
        $staff = User::where('parent_id' , $owner->id)->orderBy('user_level')->get();
        $this->assertEquals([ config('global.user_level') , config('global.admin_level') ] , $staff->pluck('user_level')->all());
        $this->assertSame([ $owner->common_drug ] , $staff->pluck('common_drug')->unique()->all());
        $this->assertSame(3 , User::count());
    }

    public function test_the_patients_and_appointments_belong_to_the_demo_clinic(): void
    {
        $this->install();

        $owner = User::whereNull('parent_id')->sole();
        $this->assertGreaterThanOrEqual(5 , patients_general_info::count());
        $this->assertSame([ $owner->id ] , patients_general_info::pluck('patient_dr_related_id')->unique()->values()->all());
        $this->assertSame([ $owner->id ] , patients_appointment::pluck('appointment_dr_related_id')->unique()->values()->all());
        $this->assertSame([] , patients_appointment::pluck('appointment_patient_related_id')->diff(patients_general_info::pluck('patient_id'))->all());
        $this->assertGreaterThanOrEqual(3 , patients_appointment::where('appointment_date' , now()->format('Y-m-d'))->count());
        $this->assertSame(0 , patients_appointment::where('appointment_date' , '<' , now()->format('Y-m-d'))->count());
        // The same values as from the form, otherwise the payment of the appointment finds no price
        $this->assertSame([] , patients_appointment::pluck('appointment_service_type')->diff(explode(',' , $owner->financial_management))->all());
        $this->assertSame([] , patients_appointment::pluck('appointment_child_dr_related_name')->diff(explode(',' , $owner->clinic_doctors_name))->all());
        foreach ( patients_appointment::pluck('appointment_time') as $time )
        {
            $this->assertMatchesRegularExpression('/\A([01][0-9]|2[0-3]):[0-5][0-9]\z/' , $time);
        }
    }

    public function test_nobody_in_the_demo_can_be_a_real_person(): void
    {
        $this->install();

        $emails = User::pluck('email')->merge(patients_general_info::pluck('patient_email_address'));
        // example.com is reserved for examples, and the numbers 202-555-0100 to 0199 are never given to anybody
        $this->assertSame([] , $emails->reject(fn (string $email) => str_ends_with($email , '@example.com'))->all());
        $numbers = User::pluck('phone')->merge(User::pluck('phone_number'))->merge(User::pluck('mobile_number'))->merge(patients_general_info::pluck('patient_mobile_number'));
        $this->assertSame([] , $numbers->reject(fn (?string $number) => preg_match('/\A\+120255501[0-9]{2}\z/' , (string) $number) === 1)->all());
        foreach ( patients_general_info::all() as $patient )
        {
            // Otherwise the form of the patient could not be saved again
            $this->assertTrue(validator([ 'first' => $patient->patient_first_name , 'last' => $patient->patient_last_name , 'mobile' => $patient->patient_mobile_number ] ,
                [ 'first' => new CheckPatientNameRule() , 'last' => new CheckPatientNameRule() , 'mobile' => new CheckMobileNumberLengthRule() ])->passes());
            $this->assertStringContainsString('invented' , $patient->patient_more_description);
        }
        $this->assertSame(patients_general_info::count() , patients_general_info::distinct()->count('patient_mobile_number'));
        $this->assertEquals([ 0 ] , User::pluck('notif_sms_credit')->unique()->all());
    }

    public function test_the_medication_check_has_a_conflict_to_find(): void
    {
        $this->install();

        $this->assertContains('Fampridine' , explode(',' , User::whereNull('parent_id')->sole()->common_drug));
        $this->assertTrue(patients_general_info::where('patient_disease_background' , 'like' , '%Epilepsy%')->exists());
    }

    public function test_every_account_can_sign_in_and_sees_the_patients_of_today(): void
    {
        $this->install();
        $names = patients_general_info::whereIn('patient_id' , patients_appointment::where('appointment_date' , now()->format('Y-m-d'))->pluck('appointment_patient_related_id'))->pluck('patient_last_name');

        foreach ( InstallDemo::ACCOUNTS as $account )
        {
            $this->post('/login' , [ 'email' => $account['email'] , 'password' => InstallDemo::PASSWORD ])->assertRedirect('/home');
            $this->assertAuthenticatedAs(User::where('email' , $account['email'])->sole());
            $this->get('/home')->assertOk()->assertSeeInOrder($names->take(1)->all());
            auth()->logout();
            auth()->forgetGuards();
        }
    }

    public function test_it_prints_the_accounts_and_says_that_they_are_only_for_the_demo(): void
    {
        $output = $this->install();

        foreach ( [ ...array_column(InstallDemo::ACCOUNTS , 'email') , InstallDemo::PASSWORD , 'Demo only' , 'Never use them for a real clinic' ] as $text )
        {
            $this->assertStringContainsString($text , $output);
        }
        $this->assertStringContainsString('demo-only' , InstallDemo::PASSWORD);
        $this->assertGuest();
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->install();
        $before = $this->rowsOf(Schema::getTableListing('main' , false));

        $this->assertSame(InstallDemo::DATABASE_NOT_EMPTY , Artisan::call('demo:install'));

        $this->assertSame($before , $this->rowsOf(Schema::getTableListing('main' , false)));
    }

    public function test_an_error_in_the_middle_leaves_nothing_behind(): void
    {
        patients_appointment::creating(fn () => throw new RuntimeException('The database is gone'));

        try
        {
            Artisan::call('demo:install');
            $this->fail('The error has to stop the start of the demo');
        }
        catch ( RuntimeException $exception )
        {
            $this->assertSame('The database is gone' , $exception->getMessage());
        }

        $this->assertDatabaseCount('users' , 0);
        $this->assertDatabaseCount('patients_general_infos' , 0);
    }

    private function install(): string
    {
        $exit_code = Artisan::call('demo:install');
        // Reading the output empties it
        $output = Artisan::output();
        $this->assertSame(InstallDemo::SUCCESS , $exit_code , $output);

        return $output;
    }

    private function demoSettingWith(?string $value): bool
    {
        // The value of the .env file is in all three places
        $before = [ $_SERVER , $_ENV , getenv('DEMO_MODE') ];
        try
        {
            unset($_SERVER['DEMO_MODE'] , $_ENV['DEMO_MODE']);
            putenv('DEMO_MODE');
            $this->assertNull(env('DEMO_MODE'));
            if( $value !== null )
            {
                $_SERVER['DEMO_MODE'] = $value;
            }
            return (require config_path('app.php'))['demo'];
        }
        finally
        {
            [ $_SERVER , $_ENV , $value_of_putenv ] = $before;
            putenv($value_of_putenv === false ? 'DEMO_MODE' : 'DEMO_MODE='.$value_of_putenv);
        }
    }

    // Only the columns that need a value
    private function smallestRowOf(string $table): array
    {
        $needed = array_filter(Schema::getColumns($table) , fn (array $column) => !$column['nullable'] && $column['default'] === null && !$column['auto_increment']);

        return array_fill_keys(array_column($needed , 'name') , 1) ?: [ Schema::getColumnListing($table)[0] => 1 ];
    }

    private function rowsOf(array $tables): array
    {
        $rows = [];
        foreach ( array_diff($tables , [ 'migrations' ]) as $table )
        {
            $rows[$table] = DB::table($table)->count();
        }

        return array_filter($rows);
    }
}
