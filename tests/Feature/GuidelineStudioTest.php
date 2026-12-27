<?php
namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Guideline;
use App\Models\GuidelineEntry;
use App\Models\User;
use App\Services\AI\AiNotice;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesAiService;
use Tests\GuidelineFixtures;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class GuidelineStudioTest extends TestCase
{
    use FakesAiService;
    use GuidelineFixtures;
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        $this->fakeGuidelineDisk();
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->clinic_owner = $this->createClinicOwner();
        $this->actingAs($this->clinic_owner);
    }

    public static function files(): array
    {
        return [
            'PDF'                            => [ 'quelvatrin_2025_de.pdf' , 'Leitlinie Müller.PDF' , 'pdf' ] ,
            'Word'                           => [ 'nebrulan_kinder_2023_de.docx' , 'x.docx' , 'docx' ] ,
            'text'                           => [ 'quelvatrin_2025_en.txt' , 'x.txt' , 'txt' ] ,
        ];
    }

    #[DataProvider('files')]
    public function test_a_file_is_saved_in_the_private_folder_of_the_clinic_under_a_random_name(string $name , string $name_on_the_computer , string $type)
    {
        $staff = $this->createStaffOf($this->clinic_owner , '2');

        $response = $this->actingAs($staff)->post(route('guidelines.store') , self::guidelineForm([ 'file' => self::guidelineFile($name , $name_on_the_computer) ]));

        $guideline = Guideline::sole();
        $response->assertRedirect(route('guidelines.show' , $guideline->id));
        $this->assertSame([ $this->clinic_owner->id , $staff->id , 'uploaded' , $type , filesize(self::pathOfGuideline($name)) , hash_file('sha256' , self::pathOfGuideline($name)) ] ,
            [ $guideline->clinic_id , $guideline->uploader_user_id , $guideline->status , $guideline->file_type , $guideline->file_size , $guideline->file_sha256 ]);
        $this->assertSame([ $this->clinic_owner->id.'/'.$guideline->file_name ] , Storage::disk('guidelines')->allFiles());
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{40}\.'.$type.'\z/' , $guideline->file_name);
        $this->assertFileEquals(self::pathOfGuideline($name) , Storage::disk('guidelines')->path($guideline->pathOfFile()));
        // Reading the file is a step of its own
        Http::assertNothingSent();
    }

    public function test_the_folder_of_the_files_is_not_public()
    {
        $disk = require base_path('config/filesystems.php');

        $this->assertSame(storage_path('app/private/guidelines') , $disk['disks']['guidelines']['root']);
        $this->assertTrue($disk['disks']['guidelines']['throw']);
        $this->assertArrayNotHasKey('url' , $disk['disks']['guidelines']);
        $this->assertNotTrue($disk['disks']['guidelines']['serve'] ?? null);
    }

    public static function wrongFields(): array
    {
        $file = static function (string $name , string $content) { return [ 'file' => UploadedFile::fake()->createWithContent($name , $content) ]; };

        return [
            'no title'                     => [ [ 'title' => '' ] , 'title' ] ,
            'title that is a list'         => [ [ 'title' => [ 'x' ] ] , 'title' ] ,
            'title that is too long'       => [ [ 'title' => str_repeat('a' , 256) ] , 'title' ] ,
            'title with an emoji'          => [ [ 'title' => "Dose \u{1F6D1}" ] , 'title' ] ,
            'other language'               => [ [ 'language' => 'fa' ] , 'language' ] ,
            'no year'                      => [ [ 'publication_year' => '' ] , 'publication_year' ] ,
            'year in the future'           => [ [ 'publication_year' => '2999' ] , 'publication_year' ] ,
            'other population'             => [ [ 'population' => 'unclear' ] , 'population' ] ,
            'no file'                      => [ [ 'file' => null ] , 'file' ] ,
            'file as a text'               => [ [ 'file' => 'C:\guideline.pdf' ] , 'file' ] ,
            'empty file'                   => [ $file('x.txt' , '') , 'file' ] ,
            'website with the name of a PDF' => [ $file('x.pdf' , '<script>alert(1)</script>') , 'file' ] ,
            'PDF with another name'        => [ $file('x.html' , '%PDF-1.7') , 'file' ] ,
            'PDF without a name for its type' => [ $file('x' , '%PDF-1.7') , 'file' ] ,
            'PDF as a text'                => [ $file('x.txt' , "%PDF-1.7\0") , 'file' ] ,
            'Word that is no zip'          => [ $file('x.docx' , 'PK text') , 'file' ] ,
            'old Word'                     => [ $file('x.doc' , "\xD0\xCF\x11\xE0") , 'file' ] ,
            'text that is not UTF-8'       => [ $file('x.txt' , "Tagesh\xF6chstdosis") , 'file' ] ,
            'file that is too large'       => [ $file('x.txt' , str_repeat('a' , 10 * 1024 * 1024 + 1)) , 'file' ] ,
        ];
    }

    #[DataProvider('wrongFields')]
    public function test_a_wrong_upload_saves_nothing(array $changes , string $field)
    {
        $this->from(route('guidelines.create'))->post(route('guidelines.store') , self::guidelineForm($changes))->assertRedirect(route('guidelines.create'))->assertSessionHasErrors([ $field ]);

        $this->assertDatabaseCount('guidelines' , 0);
        $this->assertSame([] , Storage::disk('guidelines')->allFiles());
    }

    public function test_the_largest_file_is_accepted()
    {
        $file = UploadedFile::fake()->createWithContent('x.txt' , str_repeat('a' , 10 * 1024 * 1024));

        $this->post(route('guidelines.store') , self::guidelineForm([ 'file' => $file ]))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('guidelines' , 1);
    }

    public function test_the_same_file_is_saved_once_in_each_clinic()
    {
        $this->post(route('guidelines.store') , self::guidelineForm());
        $this->post(route('guidelines.store') , self::guidelineForm([ 'title' => 'Again' ]))->assertRedirect(route('guidelines.show' , Guideline::sole()->id))->assertSessionHas('success_message' , 'Your clinic already has this file, so it was NOT uploaded again.');

        $this->assertCount(1 , Storage::disk('guidelines')->allFiles());
        $this->actingAs($this->createClinicOwner())->post(route('guidelines.store') , self::guidelineForm());
        $this->assertDatabaseCount('guidelines' , 2);
    }

    public function test_a_file_that_can_not_be_written_leaves_no_row()
    {
        // A file is in the place of the folder of the clinic
        Storage::disk('guidelines')->put((string) $this->clinic_owner->id , '');

        $this->post(route('guidelines.store') , self::guidelineForm())->assertSessionHas('success_message' , 'The guideline WAS NOT uploaded!');

        $this->assertDatabaseCount('guidelines' , 0);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_a_row_that_can_not_be_saved_leaves_no_file()
    {
        DB::unprepared("CREATE TRIGGER refuse BEFORE INSERT ON guidelines BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->post(route('guidelines.store') , self::guidelineForm())->assertSessionHas('success_message' , 'The guideline WAS NOT uploaded!');

        $this->assertSame([] , Storage::disk('guidelines')->allFiles());
    }

    public function test_the_file_is_only_a_download()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner , [ 'title' => "x\"\r\nSet-Cookie: a=b" ]);

        $response = $this->get(route('guidelines.file' , $guideline->id))->assertOk();

        $this->assertSame('attachment; filename=guideline-'.$guideline->id.'.pdf' , $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff' , $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('no-store, private' , $response->headers->get('Cache-Control'));
        $this->assertSame('application/pdf' , $response->headers->get('Content-Type'));
        $this->assertSame(file_get_contents(self::pathOfGuideline('quelvatrin_2025_de.pdf')) , $response->streamedContent());
    }

    public function test_a_file_that_is_missing_is_not_found()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);
        Storage::disk('guidelines')->delete($guideline->pathOfFile());

        $this->get(route('guidelines.file' , $guideline->id))->assertNotFound();

        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_the_service_reads_exactly_the_saved_file()
    {
        $this->travelTo(now()->startOfSecond());
        $guideline = $this->createGuidelineOf($this->clinic_owner);

        $this->post(route('guidelines.extract' , $guideline->id))->assertRedirect(route('guidelines.show' , $guideline->id))->assertSessionHas('success_message' , '12 passages were found. None of them is used before a doctor of your clinic confirmed it.');

        [$request] = $this->ai_requests;
        $this->assertRequestIsSigned($request , $this->clinic_owner->id);
        $content = file_get_contents(self::pathOfGuideline('quelvatrin_2025_de.pdf'));
        // Neither the title nor a name
        $this->assertSame([ 'file_type' => 'pdf' , 'content_base64' => base64_encode($content) , 'sha256' => hash('sha256' , $content) ] , json_decode($request->body() , true)['payload']);
        $this->assertSame([ 'extracted' , null , 2 ] , [ $guideline->refresh()->status , $guideline->problem , $guideline->page_count ]);
        $entry = GuidelineEntry::where('position' , 9)->sole();
        $this->assertSame(
            [ $this->clinic_owner->id , $guideline->id , 2 , '3 Gegenanzeigen' , 'text' , 'contraindication' , 'unclear' , true , 'Quelvatrin darf nicht gegeben werden bei: schwerer Leberinsuffizienz' , null , 'pending' , 0 , 1 ] ,
            [ $entry->clinic_id , $entry->guideline_id , $entry->page , $entry->section , $entry->source , $entry->kind , $entry->population , $entry->has_negation , $entry->original_text , $entry->refined_text , $entry->status , $entry->trust_level , $entry->review_round ]
        );
        $this->assertSame([ 12 ] , [ GuidelineEntry::where('instruction_like' , false)->count() ]);
        // Nothing is accepted by default
        $this->assertSame([ 'pending' ] , GuidelineEntry::distinct()->pluck('status')->all());
        $this->assertDatabaseCount('guideline_reviews' , 0);
    }

    public function test_the_mark_of_a_passage_that_gives_orders_is_saved()
    {
        $this->fakeAiAnswer(function (Request $request)
        {
            $answer = $this->contentOfAnswer($request);
            $answer['result']['entries'][1]['instruction_like'] = true;
            return $this->signedAnswer($request , $answer);
        });

        $this->post(route('guidelines.extract' , $this->createGuidelineOf($this->clinic_owner)->id));

        $this->assertSame([ 2 ] , GuidelineEntry::where('instruction_like' , true)->pluck('position')->all());
    }

    public function test_a_guideline_is_read_once_so_that_reviews_are_never_lost()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);
        $this->post(route('guidelines.extract' , $guideline->id));

        $this->post(route('guidelines.extract' , $guideline->id))->assertSessionHas('success_message' , 'This guideline was already read, so nothing was changed.');

        $this->assertCount(1 , $this->ai_requests);
        $this->assertDatabaseCount('guideline_entries' , 12);
    }

    public function test_of_two_answers_at_the_same_time_only_one_is_saved()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);
        $this->fakeAiAnswer(function (Request $request) use ($guideline)
        {
            // The other request is faster
            Guideline::whereKey($guideline->id)->update([ 'status' => 'extracted' ]);
            return $this->signedAnswer($request , $this->contentOfAnswer($request));
        });

        $this->post(route('guidelines.extract' , $guideline->id))->assertSessionHas('success_message' , 'This guideline was already read, so nothing was changed.');

        $this->assertDatabaseCount('guideline_entries' , 0);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_a_file_that_was_refused_says_why_and_can_be_read_again()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);
        $refused   = [ 'outcome' => 'refused' , 'problem' => 'scan_only' , 'page_count' => null , 'pages_not_read' => [] , 'parts_not_read' => [] , 'entries' => [] , 'sentences_without_cue' => 0 , 'sentences_too_long' => 0 , 'entries_left_out' => 0 ];
        $this->fakeAiAnswer(function (Request $request) use ($refused) { return $this->signedAnswer($request , [ 'result' => $refused ] + $this->contentOfAnswer($request)); });

        $this->post(route('guidelines.extract' , $guideline->id));

        $this->assertStringContainsString('This file could not be read' , session('success_message'));
        $this->assertSame([ 'refused' , 'scan_only' ] , [ $guideline->refresh()->status , $guideline->problem ]);
        $this->get(route('guidelines.show' , $guideline->id))->assertSee('only pictures of text')->assertSee('Read the file again');
        $this->fakeAiAnswer(null);
        $this->post(route('guidelines.extract' , $guideline->id));
        $this->assertSame([ 'extracted' , null ] , [ $guideline->refresh()->status , $guideline->problem ]);
    }

    public static function servicesWithoutAnswer(): array
    {
        return [
            'not there'      => [ 'down' , 'does not answer at the moment' ] ,
            'busy'           => [ 429 , 'reads other files at the moment' ] ,
            'does not accept' => [ 422 , 'did not accept this file' ] ,
            'wrong answer'   => [ 200 , 'could not be used' ] ,
        ];
    }

    #[DataProvider('servicesWithoutAnswer')]
    public function test_without_an_answer_nothing_is_changed_and_the_page_still_works(string|int $status , string $text)
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);
        $entry     = $this->createEntryOf($this->createGuidelineOf($this->clinic_owner));
        $this->fakeAiAnswer(function (Request $request) use ($status)
        {
            return $status === 'down' ? (Http::failedConnection())($request) : $this->signedAnswer($request , [ 'result' => [ 'entries' => 'x' ] ] + $this->contentOfAnswer($request) , $status);
        });

        $this->post(route('guidelines.extract' , $guideline->id));

        $this->assertStringContainsString($text , session('success_message'));
        $this->assertSame('uploaded' , $guideline->refresh()->status);
        $this->assertDatabaseCount('activity_logs' , 0);
        $this->get(route('guidelines.show' , $guideline->id))->assertOk();
        // Reviewing does not need the service
        $this->patch(route('guidelines.entries.confirm' , [ $entry->guideline_id , $entry->id ]) , [ 'review_round' => 1 ]);
        $this->assertSame('confirmed' , $entry->refresh()->status);
    }

    public function test_a_busy_service_does_not_stop_the_other_checks()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);
        $this->fakeAiAnswer(function (Request $request) { return $this->signedAnswer($request , [ 'error' => 'busy' ] , 429); });

        $this->post(route('guidelines.extract' , $guideline->id));

        $this->assertFalse(cache()->has('ai_service_has_a_pause'));
    }

    public function test_the_page_names_everything_that_was_not_read()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner , [ 'status' => 'extracted' , 'page_count' => 9 , 'pages_not_read' => [ 4 , 7 ] , 'parts_not_read' => [ 'pictures' ] , 'sentences_without_cue' => 31 , 'sentences_too_long' => 2 , 'entries_left_out' => 5 ]);

        $page = $this->get(route('guidelines.show' , $guideline->id))->assertOk();

        foreach ( [ 'Pages that were not or only partly read: 4, 7' , 'Text in pictures' , '31 sentences without a sign of a recommendation' , '2 passages were too long' , '5 more passages were left out' , AiNotice::TEXT ] as $text )
        {
            $page->assertSee($text);
        }
    }

    public function test_deleting_removes_the_file_and_every_row_of_this_guideline_only()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);
        $entry     = $this->createEntryOf($guideline);
        $other     = $this->createEntryOf($this->createGuidelineOf($this->clinic_owner));
        foreach ( [ $entry , $other ] as $confirmed )
        {
            $this->patch(route('guidelines.entries.confirm' , [ $confirmed->guideline_id , $confirmed->id ]) , [ 'review_round' => 1 ]);
        }

        $this->checkCsrfTokens();
        $this->pressButton($this->get(route('guidelines.show' , $guideline->id)) , '//button[@formaction="'.route('guidelines.destroy' , $guideline->id).'"]')->assertRedirect(route('guidelines.index'));

        $this->assertSame([ $other->guideline_id ] , Guideline::pluck('id')->all());
        $this->assertSame([ $other->id ] , GuidelineEntry::pluck('id')->all());
        $this->assertSame([ $other->id ] , DB::table('guideline_reviews')->pluck('guideline_entry_id')->all());
        $this->assertSame([ Guideline::sole()->pathOfFile() ] , Storage::disk('guidelines')->allFiles());
    }

    public static function requests(): array
    {
        return [
            'page'    => [ 'GET' , '' ] , 'file' => [ 'GET' , '/file' ] , 'extract' => [ 'POST' , '/extract' ] , 'delete' => [ 'DELETE' , '' ] ,
            'confirm' => [ 'PATCH' , '/entries/{entry}/confirm' ] , 'refine' => [ 'PATCH' , '/entries/{entry}/refine' ] , 'reject' => [ 'PATCH' , '/entries/{entry}/reject' ] ,
        ];
    }

    #[DataProvider('requests')]
    public function test_another_clinic_can_neither_see_nor_change_a_guideline(string $method , string $address)
    {
        $guideline = $this->createGuidelineOf($this->createClinicOwner() , [ 'title' => 'Secret of the other clinic' ]);
        $entry     = $this->createEntryOf($guideline);
        // With an own guideline in the address the entry is still that of the other clinic
        $own       = $this->createGuidelineOf($this->clinic_owner);
        $fields    = [ 'review_round' => 1 , 'text' => 'Changed' , 'kind' => 'info' , 'population' => 'child' ];

        foreach ( str_contains($address , '{entry}') ? [ $guideline->id , $own->id ] : [ $guideline->id ] as $id )
        {
            $response = $this->call($method , '/guidelines/'.$id.str_replace('{entry}' , $entry->id , $address) , $fields);
            $address === '/file' ? $response->assertNotFound() : $response->assertRedirect()->assertSessionHas('success_message' , str_contains($address , '{entry}') ? 'The requested passage does not exist!' : 'The requested guideline does not exist!');
        }

        $this->assertEquals($entry->getAttributes() , $entry->fresh()->getAttributes());
        $this->assertSame('uploaded' , $guideline->refresh()->status);
        $this->assertTrue(Storage::disk('guidelines')->exists($guideline->pathOfFile()));
        $this->assertDatabaseCount('activity_logs' , 0);
        Http::assertNothingSent();
        $this->get(route('guidelines.index'))->assertOk()->assertDontSee('Secret of the other clinic');
    }

    #[DataProvider('requests')]
    public function test_a_user_below_admin_is_refused(string $method , string $address)
    {
        $entry = $this->createEntryOf($this->createGuidelineOf($this->clinic_owner));

        $this->actingAs($this->createStaffOf($this->clinic_owner , '1'))->call($method , '/guidelines/'.$entry->guideline_id.str_replace('{entry}' , $entry->id , $address))->assertForbidden();
    }

    public static function switches(): array
    {
        return [ 'AI is off' => [ [ 'enabled' => false , 'clinical_checks' => true ] ] , 'only the connection is on' => [ [ 'clinical_checks' => false ] ] ];
    }

    #[DataProvider('switches')]
    public function test_without_both_switches_there_is_no_studio(array $settings)
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);
        $this->get(route('home'))->assertSee(route('guidelines.index'));
        $this->turnAiOn($settings);

        $this->get(route('home'))->assertOk()->assertDontSee(route('guidelines.index'));
        foreach ( [ [ 'GET' , '/guidelines' ] , [ 'GET' , '/guidelines/create' ] , [ 'POST' , '/guidelines' ] , [ 'GET' , '/guidelines/'.$guideline->id ] , [ 'GET' , '/guidelines/'.$guideline->id.'/file' ] , [ 'POST' , '/guidelines/'.$guideline->id.'/extract' ] , [ 'DELETE' , '/guidelines/'.$guideline->id ] ] as [ $method , $address ] )
        {
            $this->call($method , $address)->assertRedirect(route('home'))->assertSessionHas('success_message' , 'The guidelines are turned off on this server.');
        }

        $this->assertNotNull($guideline->fresh());
        Http::assertNothingSent();
    }

    public function test_opening_the_pages_never_asks_the_service()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner);

        foreach ( [ route('guidelines.index') , route('guidelines.create') , route('guidelines.show' , $guideline->id) ] as $address )
        {
            $this->get($address)->assertOk()->assertSee(AiNotice::TEXT);
        }

        Http::assertNothingSent();
    }

    public function test_the_form_warns_not_to_upload_data_of_patients()
    {
        $this->get(route('guidelines.create'))->assertSee('Do not upload a file with data of patients')->assertSee('without any change to the AI service');
    }

    public function test_words_in_the_place_of_an_id_do_not_reach_a_guideline()
    {
        foreach ( [ '/guidelines/x' , '/guidelines/1x' , '/guidelines/1/entries/x/confirm' ] as $address )
        {
            $this->get($address)->assertNotFound();
        }
    }

    public function test_the_reading_has_its_own_limit()
    {
        $guideline = $this->createGuidelineOf($this->clinic_owner , [ 'status' => 'extracted' ]);
        foreach ( range(1 , 10) as $request )
        {
            $this->post(route('guidelines.extract' , $guideline->id))->assertRedirect();
        }

        $this->post(route('guidelines.extract' , $guideline->id))->assertTooManyRequests();
        $this->get(route('guidelines.show' , $guideline->id))->assertOk();
    }

    public function test_the_log_has_no_text_of_the_guideline()
    {
        $lines = [];
        Log::listen(static function ($log) use (&$lines) { $lines[] = json_encode([ $log->message , $log->context ]); });

        $this->post(route('guidelines.store') , self::guidelineForm([ 'title' => 'Titel Zimmermann' , 'file' => self::guidelineFile('quelvatrin_2025_de.pdf' , 'Zimmermann.pdf') ]));
        $guideline = Guideline::sole();
        $this->post(route('guidelines.extract' , $guideline->id));
        $entry = GuidelineEntry::firstOrFail();
        $this->patch(route('guidelines.entries.refine' , [ $guideline->id , $entry->id ]) , [ 'review_round' => 1 , 'text' => 'Zimmermann erhält 5 mg.' , 'kind' => 'dose' , 'population' => 'adult' ]);

        $log = implode("\n" , $lines);
        $this->assertStringContainsString('"guideline_id":'.$guideline->id.',"guideline_entry_id":'.$entry->id , $log);
        foreach ( [ 'Zimmermann' , 'Quelvatrin' , '5 mg' ] as $private )
        {
            $this->assertStringNotContainsString($private , $log.ActivityLog::all()->toJson());
        }
        $this->assertSame([ 'guideline.upload' , 'guideline.extract' , 'guideline_entry.refine' ] , ActivityLog::pluck('action')->all());
    }

    private function fakeAiAnswer(?\Closure $answer): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->ai_requests = [];
        cache()->forget('ai_service_has_a_pause');
        $this->fakeAiService($answer);
    }
}
