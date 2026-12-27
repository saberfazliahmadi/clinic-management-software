<?php
namespace Tests\Feature;

use App\Http\Controllers\PatientsPhotoController;
use App\Models\ActivityLog;
use App\Models\patients_general_info;
use App\Models\patients_photo;
use App\Models\PhotoEmbedding;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesAiService;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * Similar photos of the same clinic: what is saved, what is sent and what is shown.
 */
class SimilarPhotosTest extends TestCase
{
    use FakesAiService;
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;
    /** @var User */
    private $other_owner ;
    /** @var patients_general_info */
    private $patient ;
    /** @var string */
    private $working_directory ;
    /** @var array */
    private $log = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->working_directory = getcwd();
        chdir(public_path());
        Storage::fake('ehr_photos' , config('filesystems.disks.ehr_photos'));
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->clinic_owner = $this->createClinicOwner([ 'id' => 11 ]);
        $this->other_owner  = $this->createClinicOwner([ 'id' => 20 ]);
        $this->patient      = $this->createPatientOf($this->clinic_owner , [ 'patient_id' => 101 , 'patient_first_name' => 'Mary' , 'patient_last_name' => 'Zimmermann' ]);
        $this->actingAs($this->createClinicOwner([ 'id' => 12 , 'parent_id' => 11 , 'user_level' => '2' ]));
        Event::listen(MessageLogged::class , function (MessageLogged $log) { $this->log[] = [ $log->message , $log->context ]; });
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);
        File::deleteDirectory(storage_path('framework/testing/disks/ehr_photos'));

        parent::tearDown();
    }

    private function createPhotoOf(patients_general_info $patient , int $id , string $name = 'ring.jpg'): patients_photo
    {
        $photo = patients_photo::forceCreate([
            'patients_photos_id'                 => $id ,
            'patients_photos_file_name'          => 'random'.$id.'.jpg' ,
            'patients_photos_file_description'   => 'Knee of '.$patient->patient_last_name ,
            'patients_photos_patient_related_id' => $patient->patient_id ,
            'patients_photos_dr_related_id'      => $patient->patient_dr_related_id ,
        ]);
        $this->replaceFileOf($photo , $name);

        return $photo;
    }

    private function replaceFileOf(patients_photo $photo , string $name): void
    {
        Storage::disk(PatientsPhotoController::DISK)->put($photo->pathOfFile() , file_get_contents(self::inventedPhoto($name)));
    }

    /**
     * A photo that was checked before.
     */
    private function createCheckedPhotoOf(patients_general_info $patient , int $id , array $changes = []): patients_photo
    {
        $photo = $this->createPhotoOf($patient , $id);
        DB::table('photo_embeddings')->insert($changes + [
            'clinic_id'     => $patient->patient_dr_related_id ,
            'photo_id'      => $id ,
            'model_version' => 'shapes-v1' ,
            'photo_sha256'  => str_repeat('a' , 64) ,
            'embedding'     => self::embeddingOf('ring.jpg') ,
        ]);

        return $photo;
    }

    private function check(int $id = 701): TestResponse
    {
        return $this->post('/ehr/photo/'.encryptDecrypt('encrypt' , $id).'/check');
    }

    private function savedPhotos(): array
    {
        return DB::table('photo_embeddings')->orderBy('photo_id')->pluck('photo_id')->all();
    }

    private function sentPhotos(int $request = 0): array
    {
        return array_column(json_decode($this->ai_requests[$request]->body() , true)['payload']['candidates'] , 'id');
    }

    public function test_the_numbers_of_a_photo_that_the_model_knows_are_saved(): void
    {
        $this->createPhotoOf($this->patient , 701);

        $this->check()->assertOk()->assertSee('one ring');

        $row = (array) DB::table('photo_embeddings')->sole();
        $this->assertSame([
            'clinic_id'     => 11 ,
            'photo_id'      => 701 ,
            'model_version' => 'shapes-v1' ,
            'photo_sha256'  => hash_file('sha256' , self::inventedPhoto('ring.jpg')) ,
            'embedding'     => self::embeddingOf('ring.jpg') ,
        ] , array_diff_key($row , [ 'id' => 1 , 'created_at' => 1 , 'updated_at' => 1 ]));
        $this->assertSame(128 , strlen($row['embedding']));
        // No column can hold a text about the patient
        $this->assertSame([ 'id' , 'clinic_id' , 'photo_id' , 'model_version' , 'photo_sha256' , 'embedding' , 'created_at' , 'updated_at' ] , Schema::getColumnListing('photo_embeddings'));
    }

    public static function photosThatAreNotCompared(): array
    {
        return [ 'page' => [ 'page.png' ] , 'radiograph' => [ 'film.jpg' ] , 'blurry' => [ 'blurred.jpg' ] , 'dark' => [ 'dark.jpg' ] ];
    }

    #[DataProvider('photosThatAreNotCompared')]
    public function test_for_other_photos_nothing_is_saved_and_nothing_is_similar(string $name): void
    {
        $this->createCheckedPhotoOf($this->patient , 700);
        $this->createPhotoOf($this->patient , 701 , $name);

        $this->check()->assertOk()->assertDontSee('id="photo_similar"' , false)->assertDontSee('Photo #700')->assertDontSee('Nothing was checked');

        $this->assertSame([ 700 ] , $this->savedPhotos());
    }

    public function test_a_file_that_is_no_photo_is_not_saved(): void
    {
        $photo = $this->createPhotoOf($this->patient , 701);
        Storage::disk('ehr_photos')->put($photo->pathOfFile() , '<svg/>');

        $this->check()->assertOk()->assertSee('This photo was not checked')->assertDontSee('id="photo_similar"' , false);

        $this->assertSame([] , $this->savedPhotos());
    }

    public function test_a_second_check_replaces_the_numbers(): void
    {
        $photo = $this->createCheckedPhotoOf($this->patient , 701 , [ 'model_version' => 'shapes-v0' , 'embedding' => self::embeddingOf('spot.jpg') ]);

        $this->check()->assertSee('one ring');
        $this->assertSame([ [ 'shapes-v1' , self::embeddingOf('ring.jpg') ] ] , DB::table('photo_embeddings')->get()->map(static function ($row) { return [ $row->model_version , $row->embedding ]; })->all());

        $this->replaceFileOf($photo , 'spot.jpg');
        $this->check()->assertSee('one round spot');
        $this->assertSame([ [ hash_file('sha256' , self::inventedPhoto('spot.jpg')) , self::embeddingOf('spot.jpg') ] ] , DB::table('photo_embeddings')->get()->map(static function ($row) { return [ $row->photo_sha256 , $row->embedding ]; })->all());
    }

    /** Otherwise other photos would still be compared with a photo that the last check did not accept **/
    #[DataProvider('photosThatAreNotCompared')]
    public function test_a_photo_that_is_not_accepted_any_more_loses_its_numbers(string $name): void
    {
        $this->createCheckedPhotoOf($this->patient , 700);
        $this->replaceFileOf($this->createCheckedPhotoOf($this->patient , 701) , $name);

        $this->check()->assertOk()->assertDontSee('Nothing was checked');

        $this->assertSame([ 700 ] , $this->savedPhotos());
    }

    public function test_similar_photos_of_the_clinic_are_shown_without_any_name(): void
    {
        $this->createCheckedPhotoOf($this->createPatientOf($this->clinic_owner , [ 'patient_id' => 102 , 'patient_first_name' => 'Karl' , 'patient_last_name' => 'Brandt' ]) , 700);
        $this->createCheckedPhotoOf($this->patient , 690 , [ 'embedding' => self::embeddingOf('spot.jpg') ]);
        $this->createPhotoOf($this->patient , 701);

        $page  = $this->check()->assertOk();
        $dom   = $this->parsePage($page);
        $links = $dom->query('//*[@id="photo_similar"]//a');

        $this->assertSame(1 , $links->length);
        $this->assertSame('Photo #700' , $links->item(0)->textContent);
        $this->assertStringContainsString('100.0 %' , $links->item(0)->parentNode->textContent);
        $this->get($links->item(0)->getAttribute('href'))->assertOk()->assertHeader('Content-Type' , 'image/jpeg');
        $text = $dom->query('//*[@id="photo_similar"]')->item(0)->textContent;
        foreach ( [ '2 other photos of this clinic' , 'nothing about a disease' ] as $expected )
        {
            $this->assertStringContainsString($expected , $text);
        }
        foreach ( [ 'Karl' , 'Brandt' , 'Knee' , 'Photo #690' , 'random700' ] as $private )
        {
            $page->assertDontSee($private);
        }
        $this->assertStringNotContainsString('Zimmermann' , $text);
    }

    public function test_the_page_says_when_there_is_nothing_similar(): void
    {
        $this->createPhotoOf($this->patient , 701);
        $this->check()->assertSee('No other photo of this clinic can be compared yet');

        $this->createCheckedPhotoOf($this->patient , 700 , [ 'embedding' => self::embeddingOf('spot.jpg') ]);
        $this->check()->assertSee('1 other photo of this clinic')->assertSee('None of them is similar enough')->assertDontSee('Photo #700');
    }

    public function test_a_photo_is_never_compared_with_itself(): void
    {
        $this->createPhotoOf($this->patient , 701);

        $this->check()->assertOk();
        $this->check()->assertOk()->assertSee('No other photo of this clinic can be compared yet');

        $this->assertSame([ [] , [] ] , [ $this->sentPhotos(0) , $this->sentPhotos(1) ]);
    }

    public function test_only_photos_that_the_user_can_open_are_sent(): void
    {
        $gone     = $this->createPatientOf($this->clinic_owner , [ 'patient_id' => 103 ]);
        $stranger = $this->createPatientOf($this->other_owner , [ 'patient_id' => 200 ]);
        $this->createCheckedPhotoOf($this->patient , 601);
        $this->createCheckedPhotoOf($this->patient , 602 , [ 'model_version' => 'shapes-v0' ]);
        $this->createCheckedPhotoOf($gone , 603);
        $this->createCheckedPhotoOf($this->patient , 604);
        $this->createCheckedPhotoOf($stranger , 605);
        // The clinic of the row and the one of the photo have to be right
        $this->createCheckedPhotoOf($stranger , 606 , [ 'clinic_id' => 11 ]);
        $this->createCheckedPhotoOf($this->patient , 607 , [ 'clinic_id' => 20 ]);
        $this->createCheckedPhotoOf($this->patient , 608);
        // Without the model, so its numbers are still there
        DB::table('patients_photos')->where('patients_photos_id' , 604)->update([ 'deleted_at' => now() ]);
        $gone->delete();
        $this->createPhotoOf($this->patient , 701);

        $this->check()->assertOk()->assertSee('Photo #601')->assertSee('Photo #608');

        $this->assertSame([ 608 , 601 ] , $this->sentPhotos());
        $sent = json_decode($this->ai_requests[0]->body() , true)['payload']['candidates'][0];
        $this->assertSame([ 'id' => 608 , 'embedding' => base64_encode(self::embeddingOf('ring.jpg')) ] , $sent);
    }

    public function test_two_clinics_with_the_same_photo_never_see_each_other(): void
    {
        $this->createPhotoOf($this->patient , 701);
        $this->createPhotoOf($this->createPatientOf($this->other_owner , [ 'patient_id' => 200 ]) , 801);

        $this->check(701)->assertOk()->assertSee('No other photo of this clinic can be compared yet');
        $this->actingAs($this->other_owner);
        $this->check(801)->assertOk()->assertSee('No other photo of this clinic can be compared yet')->assertDontSee('Photo #701');

        $this->assertSame([ [] , [] ] , [ $this->sentPhotos(0) , $this->sentPhotos(1) ]);
        $this->assertSame([ 11 , 20 ] , DB::table('photo_embeddings')->orderBy('photo_id')->pluck('clinic_id')->all());
    }

    public function test_only_the_newest_photos_are_sent(): void
    {
        $photo = [ 'patients_photos_file_name' => 'x.jpg' , 'patients_photos_patient_related_id' => 101 , 'patients_photos_dr_related_id' => 11 ];
        $row   = [ 'clinic_id' => 11 , 'model_version' => 'shapes-v1' , 'photo_sha256' => str_repeat('a' , 64) , 'embedding' => self::embeddingOf('ring.jpg') ];
        foreach ( array_chunk(range(1001 , 3002) , 500) as $ids )
        {
            DB::table('patients_photos')->insert(array_map(static function ($id) use ($photo) { return $photo + [ 'patients_photos_id' => $id ]; } , $ids));
            DB::table('photo_embeddings')->insert(array_map(static function ($id) use ($row) { return $row + [ 'photo_id' => $id ]; } , $ids));
        }
        $this->createPhotoOf($this->patient , 701);

        $page = $this->check()->assertOk()->assertSee('the newest 2,000 photos of this clinic');

        $this->assertSame(range(3002 , 1003) , $this->sentPhotos());
        $this->assertSame([ 'Photo #3002' , 'Photo #3001' , 'Photo #3000' , 'Photo #2999' , 'Photo #2998' ] , array_map(static function ($link) { return $link->textContent; } , iterator_to_array($this->parsePage($page)->query('//*[@id="photo_similar"]//a'))));
    }

    public static function tamperedAnswers(): array
    {
        return [ 'photo of another clinic' => [ 801 ] , 'the photo itself' => [ 701 ] , 'photo that does not exist' => [ 999 ] ];
    }

    #[DataProvider('tamperedAnswers')]
    public function test_an_answer_with_another_photo_is_not_used(int $id): void
    {
        $this->createCheckedPhotoOf($this->createPatientOf($this->other_owner , [ 'patient_id' => 200 ]) , 801);
        $this->createCheckedPhotoOf($this->patient , 700);
        $this->createPhotoOf($this->patient , 701);
        Http::swap(new Factory());
        $this->fakeAiService(function (Request $request) use ($id)
        {
            return $this->signedAnswer($request , $this->contentOfAnswer($request , [ 'result' => [ 'similar' => [ [ 'id' => $id ] ] ] ]));
        });

        $this->check()->assertOk()->assertSee('Nothing was checked')->assertSee('does not fit to this photo')->assertDontSee('Photo #'.($id === 701 ? 700 : $id));

        $this->assertSame([ 700 , 801 ] , $this->savedPhotos());
        $this->assertSame(0 , ActivityLog::count());
    }

    public function test_without_an_answer_the_saved_numbers_stay(): void
    {
        $this->createCheckedPhotoOf($this->patient , 701);
        Http::swap(new Factory());
        $this->fakeAiService(static function (Request $request) { return Http::failedConnection()($request); });

        $this->check()->assertOk()->assertSee('Nothing was checked');

        $this->assertSame([ 701 ] , $this->savedPhotos());
    }

    public function test_the_numbers_are_deleted_with_the_photo(): void
    {
        $this->createCheckedPhotoOf($this->patient , 700);
        $deleted = $this->createCheckedPhotoOf($this->patient , 701);
        $removed = $this->createCheckedPhotoOf($this->patient , 702);
        $this->createCheckedPhotoOf($this->patient , 703);

        $deleted->delete();
        $this->assertSame([ 700 , 702 , 703 ] , $this->savedPhotos());
        $removed->forceDelete();
        $this->assertSame([ 700 , 703 ] , $this->savedPhotos());
        // By the database itself, also when somebody deletes the row by hand
        DB::table('patients_photos')->where('patients_photos_id' , 703)->delete();
        $this->assertSame([ 700 ] , $this->savedPhotos());
    }

    public static function queriesThatFail(): array
    {
        return [ 'saving' => [ 'INSERT' , 'ring.jpg' , 'one ring' ] , 'removing' => [ 'DELETE' , 'blurred.jpg' , 'The photo is blurry.' ] ];
    }

    #[DataProvider('queriesThatFail')]
    public function test_an_error_of_this_table_does_not_hide_the_result(string $kind , string $name , string $text): void
    {
        $kind === 'INSERT' ? $this->createPhotoOf($this->patient , 701 , $name) : $this->replaceFileOf($this->createCheckedPhotoOf($this->patient , 701) , $name);
        DB::unprepared("CREATE TRIGGER refuse_queries BEFORE $kind ON photo_embeddings BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->check()->assertOk()->assertSee($text);

        $this->assertSame([ 'Exception' , 'Success Action' ] , array_column($this->log , 0));
    }

    public function test_the_log_holds_no_numbers_of_a_photo(): void
    {
        $this->createCheckedPhotoOf($this->patient , 700);
        $this->createPhotoOf($this->patient , 701);
        DB::unprepared("CREATE TRIGGER refuse_queries BEFORE INSERT ON photo_embeddings BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->check()->assertOk();

        $log = json_encode($this->log , JSON_INVALID_UTF8_SUBSTITUTE).json_encode(DB::table('activity_logs')->get());
        $this->assertStringContainsString('ehr.check_photo' , $log);
        foreach ( [ base64_encode(self::embeddingOf('ring.jpg')) , 'embedding =' , 'insert into' , hash_file('sha256' , self::inventedPhoto('ring.jpg')) , 'Zimmermann' ] as $private )
        {
            $this->assertStringNotContainsString($private , $log);
        }
    }

    public function test_the_numbers_never_leave_a_model_as_json(): void
    {
        $this->createCheckedPhotoOf($this->patient , 700);

        $this->assertArrayNotHasKey('embedding' , PhotoEmbedding::sole()->toArray());
    }

    public function test_the_migration_can_be_undone_and_repeated(): void
    {
        $this->createCheckedPhotoOf($this->patient , 700);
        $migration = require database_path('migrations/2026_12_27_000003_create_photo_embeddings_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('photo_embeddings'));
        $this->assertSame(1 , DB::table('patients_photos')->count());

        $migration->up();
        $this->assertSame([] , $this->savedPhotos());
    }
}
