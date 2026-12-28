<?php
namespace Tests\Feature;

use App\Http\Controllers\PatientsPhotoController;
use App\Models\ActivityLog;
use App\Models\patients_general_info;
use App\Models\patients_photo;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesAiService;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * The photo check: it advises and nothing more. The tests with the real service are in tests/Bridge.
 */
class PhotoCheckTest extends TestCase
{
    use FakesAiService;
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;
    /** @var User */
    private $admin ;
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
        $this->admin        = $this->createClinicOwner([ 'id' => 12 , 'parent_id' => 11 , 'user_level' => '2' ]);
        $this->patient      = $this->createPatientOf($this->clinic_owner , [ 'patient_id' => 101 , 'patient_first_name' => 'Mary' , 'patient_last_name' => 'Zimmermann' ]);
        $this->actingAs($this->admin);
        Event::listen(MessageLogged::class , function (MessageLogged $log) { $this->log[] = [ $log->message , $log->context ]; });
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);
        File::deleteDirectory(storage_path('framework/testing/disks/ehr_photos'));

        parent::tearDown();
    }

    private function createPhotoOf(patients_general_info $patient , string $content , int $id = 701): patients_photo
    {
        $photo = patients_photo::forceCreate([
            'patients_photos_id'                 => $id ,
            'patients_photos_file_name'          => 'random'.$id.'.jpg' ,
            'patients_photos_file_description'   => 'Knee of Zimmermann' ,
            'patients_photos_patient_related_id' => $patient->patient_id ,
            'patients_photos_dr_related_id'      => $patient->patient_dr_related_id ,
        ]);
        Storage::disk(PatientsPhotoController::DISK)->put($photo->pathOfFile() , $content);

        return $photo;
    }

    private function check(int $id = 701): TestResponse
    {
        return $this->post('/ehr/photo/'.encryptDecrypt('encrypt' , $id).'/check');
    }

    private function openForm(): TestResponse
    {
        return $this->get(route('ehr.create' , encryptDecrypt('encrypt' , 101)))->assertOk();
    }

    public static function realAnswers(): array
    {
        return [
            'good photo'      => [ 'spot.jpg'    , [ 'No quality problem was found' , 'The part that stands out' , '93.4 %' , 'an estimate' , 'one round spot' ] , 3 ] ,
            'learned shape'   => [ 'ring.jpg'    , [ 'No quality problem was found' , 'one ring' , 'It knows only four invented shapes' , 'has nothing to do with a disease' ] , 3 ] ,
            'radiograph'      => [ 'film.jpg'    , [ 'No quality problem was found, but the shape model does not know such pictures' , 'almost black or almost white' , 'The part that stands out' , 'This is expected for most real photos' ] , 2 ] ,
            'page'            => [ 'page.png'    , [ 'No quality problem was found, but the shape model does not know such pictures' ] , 2 ] ,
            'blurry photo'    => [ 'blurred.jpg' , [ 'Take this photo again or look at it closely' , 'The photo is blurry.' ] , 0 ] ,
            'dark photo'      => [ 'dark.jpg'    , [ 'Take this photo again or look at it closely' , 'The photo is too dark.' ] , 0 ] ,
        ];
    }

    #[DataProvider('realAnswers')]
    public function test_the_page_shows_the_result(string $name , array $texts , int $previews): void
    {
        $this->createPhotoOf($this->patient , file_get_contents(self::inventedPhoto($name)));

        $response = $this->check()->assertOk();

        foreach ( [ 'It is not a certified medical device' , 'Photo #701' , 'Mary Zimmermann' , 'It says nothing about a disease' , ...$texts ] as $text )
        {
            $response->assertSee($text);
        }
        $this->assertSame($previews , $this->parsePage($response)->query('//*[@role="main"]//img[starts-with(@src , "data:image/jpeg;base64,/9j/")]')->length);
        // Nobody looked for names in the picture
        $previews === 0 ? $response->assertDontSee('id="photo_region"' , false) : $response->assertSee('It is not anonymous');
        $this->assertStringContainsString('no-store' , $response->headers->get('Cache-Control'));
        $this->assertSame([ [ 'ehr.check_photo' , 701 , 'Photo' ] ] , ActivityLog::get()->map(static function ($entry) { return [ $entry->action , $entry->entity_id , $entry->entity_type ]; })->all());
    }

    /** A name or a picture of a guess would be read as a finding **/
    public function test_a_strange_picture_gets_no_name_and_no_heatmap(): void
    {
        $this->createPhotoOf($this->patient , file_get_contents(self::inventedPhoto('film.jpg')));

        $response = $this->check()->assertOk();

        foreach ( [ 'id="photo_shape"' , 'one line' , 'one ring' , 'one round spot' , 'no single shape' , 'counted most' ] as $hidden )
        {
            $response->assertDontSee($hidden , false);
        }
    }

    public function test_the_shape_model_is_not_mentioned_for_a_bad_photo(): void
    {
        $this->createPhotoOf($this->patient , file_get_contents(self::inventedPhoto('blurred.jpg')));

        $this->check()->assertOk()->assertDontSee('id="photo_shape"' , false)->assertSee('The shape model was not asked');
    }

    public function test_an_old_svg_file_is_refused_and_never_shown(): void
    {
        $this->createPhotoOf($this->patient , '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $response = $this->check()->assertOk()->assertSee('This photo was not checked')->assertSee('not a JPEG, PNG or GIF photo');

        $this->assertStringNotContainsString('alert(1)' , $response->getContent());
    }

    public function test_only_the_photo_is_sent(): void
    {
        $content = file_get_contents(self::inventedPhoto('spot.jpg'));
        $photo   = $this->createPhotoOf($this->patient , $content);

        $this->check();

        $this->assertCount(1 , $this->ai_requests);
        $this->assertSame('http://127.0.0.1:8100/v1/photo-check' , $this->ai_requests[0]->url());
        $sent = json_decode($this->ai_requests[0]->body() , true);
        // The clinic has no other photo to compare with, see SimilarPhotosTest
        $this->assertSame([ 'content_base64' => base64_encode($content) , 'sha256' => hash('sha256' , $content) , 'candidates' => [] ] , $sent['payload']);
        $this->assertSame([ '11' ] , $this->ai_requests[0]->header('X-Matabe-Clinic-Id'));
        foreach ( [ 'Zimmermann' , 'Knee' , $photo->patients_photos_file_name ] as $private )
        {
            $this->assertStringNotContainsString($private , $this->ai_requests[0]->body());
        }
    }

    public function test_no_file_is_written_and_the_photo_stays_as_it_is(): void
    {
        $content = file_get_contents(self::inventedPhoto('spot.jpg'));
        $photo   = $this->createPhotoOf($this->patient , $content);
        $row     = (array) DB::table('patients_photos')->first();
        $public  = count(File::allFiles(public_path()));

        $this->check()->assertSee('id="photo_region"' , false);

        $this->assertSame([ $photo->pathOfFile() ] , Storage::disk('ehr_photos')->allFiles());
        $this->assertSame($content , Storage::disk('ehr_photos')->get($photo->pathOfFile()));
        $this->assertSame($row , (array) DB::table('patients_photos')->first());
        $this->assertCount($public , File::allFiles(public_path()));
    }

    public function test_the_button_sends_neither_the_form_nor_its_texts(): void
    {
        $this->checkCsrfTokens();
        $this->createPhotoOf($this->patient , file_get_contents(self::inventedPhoto('spot.jpg')));
        $page   = $this->openForm();
        $this->assertSame([] , $this->ai_requests , 'Nothing is checked while a page loads');
        $button = '//button[contains(@formaction , "/check") and contains(@formaction , "/ehr/photo/")]';
        $dom    = $this->parsePage($page);

        $this->assertSame(1 , $dom->query($button)->length);
        // The check saves numbers of a photo that the shape model knows, so the text next to the button has to say it
        $caption = $dom->query($button)->item(0)->parentNode->textContent;
        $this->assertStringContainsString('if the shape model knows it, 128 numbers are saved to find similar photos of this clinic' , $caption);
        $this->assertStringNotContainsString('saves nothing' , $caption);
        $form = $dom->query('//form[@id="'.$dom->query($button)->item(0)->getAttribute('form').'"]')->item(0);
        $this->assertSame('_blank' , $form->getAttribute('target'));
        $this->assertSame([ '_token' ] , array_map(static function ($field) { return $field->getAttribute('name'); } , iterator_to_array($dom->query('.//input|.//textarea|.//select' , $form))));
        $this->pressButton($page , $button)->assertOk()->assertSee('Photo #701');
    }

    public static function settingsWithoutCheck(): array
    {
        return [
            'AI off'                       => [ [ 'enabled' => false , 'clinical_checks' => true ] , 'turned off on this server' ] ,
            'clinical checks off'          => [ [ 'clinical_checks' => false ] , 'turned off on this server' ] ,
            'service on another website'   => [ [ 'clinical_checks' => true , 'url' => 'https://ai.example.com' ] , 'outside of the private network' ] ,
            'service at a public address'  => [ [ 'clinical_checks' => true , 'url' => 'https://8.8.8.8' ] , 'outside of the private network' ] ,
        ];
    }

    #[DataProvider('settingsWithoutCheck')]
    public function test_without_the_settings_no_photo_leaves_the_application(array $settings , string $text): void
    {
        Http::fake();
        $this->turnAiOn($settings);
        $this->createPhotoOf($this->patient , file_get_contents(self::inventedPhoto('spot.jpg')));

        $this->openForm()->assertDontSee('/check"' , false)->assertDontSee('check_photo_form');
        $this->check()->assertOk()->assertSee('Nothing was checked')->assertSee($text);

        Http::assertNothingSent();
        $this->assertSame([ 'ehr.open' ] , ActivityLog::pluck('action')->all());
    }

    public function test_a_photo_of_another_clinic_does_not_exist(): void
    {
        $other_owner = $this->createClinicOwner([ 'id' => 20 ]);
        $this->createPhotoOf($this->createPatientOf($other_owner , [ 'patient_id' => 200 ]) , file_get_contents(self::inventedPhoto('spot.jpg')));

        $this->check()->assertNotFound();
        // The id as the other clinic would write it
        $this->actingAs($other_owner);
        $address = '/ehr/photo/'.encryptDecrypt('encrypt' , 701).'/check';
        $this->actingAs($this->admin)->post($address)->assertNotFound();

        $this->assertSame([] , $this->ai_requests);
        $this->assertSame(0 , ActivityLog::count());
    }

    public function test_a_photo_without_its_file_does_not_exist(): void
    {
        $photo = $this->createPhotoOf($this->patient , 'x');
        Storage::disk('ehr_photos')->delete($photo->pathOfFile());

        $this->check()->assertNotFound();
        $this->check(999)->assertNotFound();
        $this->post('/ehr/photo/abc/check')->assertNotFound();
        $this->assertSame([] , $this->ai_requests);
    }

    public function test_users_below_admin_and_guests_can_not_check(): void
    {
        $this->createPhotoOf($this->patient , file_get_contents(self::inventedPhoto('spot.jpg')));

        $this->actingAs($this->createClinicOwner([ 'id' => 13 , 'parent_id' => 11 , 'user_level' => '1' ]));
        $this->check()->assertForbidden();
        $address = '/ehr/photo/'.encryptDecrypt('encrypt' , 701).'/check';
        auth()->logout();
        $this->post($address)->assertRedirect('/login');
        $this->assertSame([] , $this->ai_requests);
    }

    public static function filesThatAreNotSent(): array
    {
        return [ 'empty file' => [ '' , 'The file is empty.' ] , 'larger than an upload' => [ str_repeat('x' , 10048 * 1024 + 1) , 'too large' ] ];
    }

    #[DataProvider('filesThatAreNotSent')]
    public function test_a_file_that_the_service_can_not_take_is_not_sent(string $content , string $text): void
    {
        $this->createPhotoOf($this->patient , $content);

        $this->check()->assertOk()->assertSee('Nothing was checked')->assertSee($text);

        $this->assertSame([] , $this->ai_requests);
        $this->assertSame(0 , ActivityLog::count());
    }

    public function test_an_answer_that_does_not_fit_is_not_shown(): void
    {
        $this->app->forgetInstance('http');
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeAiService(function (Request $request)
        {
            $answer = $this->contentOfAnswer($request);
            $answer['result']['disposition'] = 'ADVISORY_ONLY';
            return $this->signedAnswer($request , $answer);
        });
        $this->createPhotoOf($this->patient , file_get_contents(self::inventedPhoto('blurred.jpg')));

        $this->check()->assertOk()->assertSee('Nothing was checked')->assertSee('does not fit to this photo')->assertDontSee('No quality problem');

        $this->assertSame(0 , ActivityLog::count());
    }

    public static function failures(): array
    {
        return [ 'not there' => [ null , 'does not answer' ] , 'busy' => [ 429 , 'other photos' ] , 'refused' => [ 422 , 'did not accept this photo' ] ];
    }

    #[DataProvider('failures')]
    public function test_a_service_that_fails_does_not_stop_the_photos(?int $status , string $text): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeAiService(function (Request $request) use ($status)
        {
            return $status === null ? Http::failedConnection()($request) : $this->signedAnswer($request , [ 'error' => $status === 429 ? 'busy' : 'invalid_request' ] , $status);
        });
        $this->createPhotoOf($this->patient , file_get_contents(self::inventedPhoto('spot.jpg')));

        $this->check()->assertOk()->assertSee('Nothing was checked')->assertSee($text);

        $this->get(route('ehr.photo' , encryptDecrypt('encrypt' , 701)))->assertOk();
        $this->openForm();
    }

    public function test_a_photo_can_be_checked_ten_times_a_minute(): void
    {
        $this->createPhotoOf($this->patient , '<svg/>');
        for ( $i = 0 ; $i < 10 ; $i++ )
        {
            $this->check()->assertOk();
        }

        $this->check()->assertStatus(429);
        $this->get(route('ehr.photo' , encryptDecrypt('encrypt' , 701)))->assertOk();
    }

    public function test_the_log_holds_nothing_about_the_patient_or_the_photo(): void
    {
        $content = file_get_contents(self::inventedPhoto('spot.jpg'));
        $this->createPhotoOf($this->patient , $content);

        $this->check()->assertOk();

        $log = json_encode($this->log).json_encode(DB::table('activity_logs')->get());
        foreach ( [ 'Zimmermann' , 'Knee' , 'random701' , substr(base64_encode($content) , 0 , 40) , hash('sha256' , $content) ] as $private )
        {
            $this->assertStringNotContainsString($private , $log);
        }
    }
}
