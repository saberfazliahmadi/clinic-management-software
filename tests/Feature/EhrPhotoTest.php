<?php
namespace Tests\Feature;

use App\Models\patients_general_info;
use App\Models\patients_photo;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class EhrPhotoTest extends TestCase
{
    use SubmitsPageForms;

    private const PNG  = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ;
    private const GIF  = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ;
    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=' ;

    /** @var User */
    private $clinic_owner ;
    /** @var patients_general_info */
    private $patient ;
    /** @var string */
    private $folder ;

    public function setUp(): void
    {
        parent::setUp();

        chdir(public_path());
        // With the settings of the real disk, because they decide whether a failure throws an exception
        Storage::fake('ehr_photos' , config('filesystems.disks.ehr_photos'));
        // Shows whether an upload writes into the public folder, without touching the real one
        $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('ehr-photo-' , true);
        File::makeDirectory($this->folder.'/public' , 0755 , true);
        $this->app->instance('path.public' , $this->folder.'/public');

        $this->clinic_owner = $this->createClinicOwner();
        $this->patient      = $this->createPatientOf($this->clinic_owner);
        $this->actingAs($this->clinic_owner);
    }

    public function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        File::deleteDirectory(storage_path('framework/testing/disks/ehr_photos'));

        parent::tearDown();
    }

    /**
     * @dataProvider acceptedPhotos
     */
    public function test_a_photo_is_stored_only_in_the_private_folder(string $content , string $client_name , string $extension)
    {
        $response = $this->saveEhrWith($this->fileOf($content , $client_name));

        $response->assertSessionHasNoErrors();
        $this->assertStringEndsWith('/true' , $response->headers->get('Location'));
        $photo = patients_photo::firstOrFail();
        // Nothing of the name on the computer of the user is kept
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}\.'.$extension.'\z/' , $photo->patients_photos_file_name);
        $this->assertSame('X-ray' , $photo->patients_photos_file_description);
        $files = Storage::disk('ehr_photos')->allFiles();
        $this->assertCount(1 , $files);
        $this->assertStringEndsWith('/'.$photo->patients_photos_file_name , $files[0]);
        $this->assertSame(base64_decode($content) , Storage::disk('ehr_photos')->get($files[0]));
        $this->assertSame([] , File::allFiles($this->folder.'/public'));
    }

    public static function acceptedPhotos(): array
    {
        return [
            'png'                    => [ self::PNG  , 'x-ray.png' , 'png' ] ,
            'gif'                    => [ self::GIF  , 'x-ray.gif' , 'gif' ] ,
            'jpeg'                   => [ self::JPEG , 'x-ray.jpeg' , 'jpg' ] ,
            'jpg in capital letters' => [ self::JPEG , '../../Mary Smith.JPG' , 'jpg' ] ,
        ];
    }

    /**
     * @dataProvider refusedFiles
     */
    public function test_another_file_is_refused(string $content , string $client_name)
    {
        $response = $this->saveEhrWith($this->fileOf(base64_encode($content) , $client_name));

        $response->assertRedirect()->assertSessionHasErrors('image');
        $this->assertCount(1 , session('errors')->all() , 'One clear message and not one per rule');
        $this->assertDatabaseCount('patients_photos' , 0);
        $this->assertDatabaseCount('patients_e_h_r_documents' , 0);
        $this->assertSame([] , Storage::disk('ehr_photos')->allFiles());
        $this->assertSame([] , File::allFiles($this->folder.'/public'));
    }

    public static function refusedFiles(): array
    {
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="9" height="9"><script>alert(1)</script></svg>' ;

        return [
            'svg'                                  => [ $svg , 'x-ray.svg' ] ,
            'svg without xml line'                 => [ substr($svg , 21) , 'x-ray.svg' ] ,
            'svg named png'                        => [ $svg , 'x-ray.png' ] ,
            'png named svg'                        => [ base64_decode(self::PNG) , 'x-ray.svg' ] ,
            'png named php'                        => [ base64_decode(self::PNG) , 'x-ray.php' ] ,
            'png named html'                       => [ base64_decode(self::PNG) , 'x-ray.html' ] ,
            'php named jpg'                        => [ '<?php echo 1;' , 'x-ray.jpg' ] ,
            'html named gif'                       => [ '<html><script>alert(1)</script></html>' , 'x-ray.gif' ] ,
            'only the first bytes of a jpeg'       => [ "\xFF\xD8\xFF\xE0<script>alert(1)</script>" , 'x-ray.jpg' ] ,
            'text'                                 => [ 'notes' , 'notes.txt' ] ,
            'empty file'                           => [ '' , 'x-ray.png' ] ,
        ];
    }

    public function test_a_photo_that_is_not_saved_in_the_database_leaves_no_file()
    {
        DB::unprepared("CREATE TRIGGER refuse_photos BEFORE INSERT ON patients_photos BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->saveEhrWith($this->fileOf(self::PNG , 'x-ray.png'));

        $this->assertDatabaseCount('patients_e_h_r_documents' , 0);
        $this->assertSame([] , Storage::disk('ehr_photos')->allFiles());
    }

    /**
     * @dataProvider failures
     */
    public function test_a_photo_that_can_not_be_stored_is_reported_and_leaves_no_entry(string $failure)
    {
        $disk = Storage::disk('ehr_photos');
        $file = $this->fileOf(self::PNG , 'x-ray.png');
        if( $failure === 'folder' )
        {
            // A file is in the place of the folder of the clinic
            $disk->put((string) $this->clinic_owner->id , '');
        }
        else
        {
            // A folder is in the place of the file
            $disk->makeDirectory($this->clinic_owner->id.'/'.$this->patient->patient_id.'/para/same-name.png');
            $file = new class($file->getPathname() , 'x-ray.png' , null , null , true) extends UploadedFile
            {
                public function hashName($path = null)
                {
                    return 'same-name.png';
                }
            };
        }
        $logged_errors = 0;
        Event::listen(MessageLogged::class , function (MessageLogged $log) use (&$logged_errors)
        {
            $logged_errors += $log->level === 'error' ? 1 : 0;
        });

        $this->saveEhrWith($file);

        $this->assertStringContainsString('Photo of patient DID NOT save' , session('success_message'));
        $this->assertDatabaseCount('patients_photos' , 0);
        $this->assertDatabaseCount('patients_e_h_r_documents' , 1);
        $this->assertSame(1 , $logged_errors);
    }

    public static function failures(): array
    {
        return [
            'the folder can not be made'  => [ 'folder' ] ,
            'the file can not be written' => [ 'file' ] ,
        ];
    }

    /**
     * @dataProvider colleagues
     */
    public function test_the_clinic_of_the_patient_can_open_the_photo_from_the_ehr_page(bool $is_owner)
    {
        $this->saveEhrWith($this->fileOf(self::PNG , 'x-ray.png'));
        $this->actingAs($is_owner ? $this->clinic_owner : $this->createStaffOf($this->clinic_owner , config('global.admin_level')));

        $link  = $this->linkOfPhoto();
        $photo = $this->get($link->getAttribute('href'))->assertOk();

        // The photo viewer can not guess the type from an address without a file extension
        $this->assertSame('image' , $link->getAttribute('data-fancybox-type'));
        $this->assertSame(base64_decode(self::PNG) , $photo->streamedContent());
        $photo->assertHeader('Content-Type' , 'image/png')->assertHeader('X-Content-Type-Options' , 'nosniff');
        $this->assertStringStartsWith('inline' , $photo->headers->get('Content-Disposition'));
        $this->assertTrue($photo->headers->hasCacheControlDirective('private'));
        $this->assertTrue($photo->headers->hasCacheControlDirective('no-store'));
    }

    public static function colleagues(): array
    {
        return [ 'owner' => [ true ] , 'staff who works with EHR documents' => [ false ] ];
    }

    public function test_a_guest_can_not_open_the_photo()
    {
        $address = $this->addressOfSavedPhoto();
        auth()->logout();

        $this->get($address)->assertForbidden();
    }

    public function test_staff_who_can_not_open_ehr_documents_can_not_open_the_photo()
    {
        $address = $this->addressOfSavedPhoto();

        $this->actingAs($this->createStaffOf($this->clinic_owner , config('global.user_level')))->get($address)->assertForbidden();
    }

    public function test_a_banned_user_can_not_open_the_photo()
    {
        $address = $this->addressOfSavedPhoto();
        $this->clinic_owner->update([ 'status' => config('global.ban') ]);

        $this->assertNotSame(200 , $this->get($address)->getStatusCode());
        $this->assertGuest();
    }

    public function test_opening_photos_does_not_use_up_the_requests_for_the_pages()
    {
        $address = $this->addressOfSavedPhoto();
        $before  = $this->ehrPage()->headers->get('X-RateLimit-Remaining');

        $this->get($address)->assertOk();

        $this->assertEquals($before - 1 , $this->ehrPage()->headers->get('X-RateLimit-Remaining'));
    }

    public function test_another_clinic_can_not_open_the_photo()
    {
        $address  = $this->addressOfSavedPhoto();
        $photo_id = patients_photo::firstOrFail()->patients_photos_id;
        $this->actingAs($this->createClinicOwner());

        $this->get($address)->assertNotFound();
        // The id is only hidden with a key that every clinic can use for itself
        $this->get(route('ehr.photo' , encryptDecrypt('encrypt' , $photo_id)))->assertNotFound();
    }

    public function test_a_photo_of_a_deleted_patient_or_without_a_file_is_not_found()
    {
        $address = $this->addressOfSavedPhoto();

        $this->patient->delete();
        $this->get($address)->assertNotFound();

        $this->patient->restore();
        $this->get($address)->assertOk();
        Storage::disk('ehr_photos')->delete(Storage::disk('ehr_photos')->allFiles());
        $this->get($address)->assertNotFound();
    }

    public function test_an_svg_that_was_uploaded_before_is_only_downloaded()
    {
        $address = $this->addressOfSavedPhoto();
        [ $file ] = Storage::disk('ehr_photos')->allFiles();
        $photo    = patients_photo::firstOrFail();
        $old_name = str_replace('.png' , '.svg' , $photo->patients_photos_file_name);
        Storage::disk('ehr_photos')->put(dirname($file).'/'.$old_name , '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $photo->update([ 'patients_photos_file_name' => $old_name ]);

        $this->assertStringStartsWith('attachment' , $this->get($address)->assertOk()->headers->get('Content-Disposition'));
    }

    private function saveEhrWith(UploadedFile $file): TestResponse
    {
        $address = '/ehr/'.encryptDecrypt('encrypt' , $this->patient->patient_id).'/store';
        $fields  = $this->unchangedFields($this->parsePage($this->ehrPage()) , url($address));

        return $this->post($address , [ 'image' => $file , 'keyboard_paraclinic_file_title' => 'X-ray' ] + $fields);
    }

    private function ehrPage(): TestResponse
    {
        return $this->get('/ehr/create/'.encryptDecrypt('encrypt' , $this->patient->patient_id));
    }

    private function linkOfPhoto(): \DOMElement
    {
        $links = $this->parsePage($this->ehrPage())->query('//a[@class="fancybox-buttons"]');
        $this->assertSame(1 , $links->length);

        return $links->item(0);
    }

    private function addressOfSavedPhoto(): string
    {
        $this->saveEhrWith($this->fileOf(self::PNG , 'x-ray.png'));

        return $this->linkOfPhoto()->getAttribute('href');
    }

    /**
     * A real uploaded file: the fake files of Laravel take their type from the name and not from the content.
     */
    private function fileOf(string $base64_content , string $client_name): UploadedFile
    {
        $path = $this->folder.'/'.uniqid('upload-' , true);
        file_put_contents($path , base64_decode($base64_content));

        return new UploadedFile($path , $client_name , null , null , true);
    }
}
