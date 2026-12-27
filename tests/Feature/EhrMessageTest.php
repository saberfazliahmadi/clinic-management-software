<?php
namespace Tests\Feature;

use App\Mail\EHRMessage;
use App\Models\ActivityLog;
use App\Models\patients_general_info;
use App\Models\User;
use AppEHR\Drivers\SenderEmail\Email;
use AppEHR\Drivers\SenderSms\KavehNegar;
use AppEHR\Drivers\SenderSocialMessengerBot\Bale;
use AppEHR\MessageSenderFacade;
use AppEHR\Models\PatientsEHRDocument;
use AppEHR\Services\PatientMessagesService;
use DOMXPath;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * No test sends a real message: Mail::fake() keeps the emails and Http::preventStrayRequests() stops every request without a prepared answer.
 */
class EhrMessageTest extends TestCase
{
    use SubmitsPageForms;

    private const EMAIL         = 'mary@mail.test' ;
    private const MOBILE_NUMBER = '09121112233' ;
    private const BALE_CHAT_ID  = 123456789 ;
    private const SMS_URL       = 'https://api.kavenegar.com/v1/sms-key-55555/sms/send.json' ;
    private const BALE_URL      = 'https://tapi.bale.ai/bot77777:bale-token/sendMessage' ;
    private const REMINDER      = "In the name of God\n\nTehran Clinic\n\nNext Visit:\nTwo Weeks\nAfter the blood test\n\nYour health is our wish\nThis message was sent to you on date 2026/12/27" ;
    private const FULL_TEXT     = "In the name of God\n\nTehran Clinic\n\nMedications:\nRebif = 3 * a week\n# Avonex\n\nRecommendations:\nNo salt\n\nNext Visit:\nTwo Weeks\nAfter the blood test\n\nYour health is our wish\nThis message was sent to you on date 2026/12/27" ;

    /** @var User */
    private $clinic_owner ;
    /** @var User */
    private $admin ;
    /** @var patients_general_info */
    private $patient ;
    /** @var PatientsEHRDocument */
    private $ehr_document ;
    /** @var string */
    private $working_directory ;

    public function setUp(): void
    {
        parent::setUp();

        $this->working_directory = getcwd();
        chdir(public_path());
        $this->travelTo('2026-12-27 10:00:00');
        Mail::fake();
        Http::preventStrayRequests();
        config([
            'mail.from.address'  => 'clinic@clinic.test' ,
            'services.kavenegar' => [ 'api_key' => 'sms-key-55555' , 'sender' => '10004346' , 'base_url' => 'https://api.kavenegar.com' ] ,
            'services.bale'      => [ 'bot_token' => '77777:bale-token' , 'base_url' => 'https://tapi.bale.ai' ] ,
        ]);

        // The settings of the staff differ, because everything about the clinic has to come from the owner
        $this->clinic_owner = $this->createClinicOwner([ 'name' => 'Leila Owner' , 'college_branch' => 'Tehran Clinic' , 'notif_sms_credit' => 5 ]);
        $this->admin        = $this->createClinicOwner([ 'name' => 'Shirin Admin' , 'college_branch' => 'Old Name' , 'notif_sms_credit' => 100 , 'parent_id' => $this->clinic_owner->id , 'user_level' => '2' ]);
        $this->patient      = $this->createPatientOf($this->clinic_owner , [ 'patient_email_address' => self::EMAIL , 'patient_mobile_number' => self::MOBILE_NUMBER , 'patient_from_external_platform_id' => self::BALE_CHAT_ID ]);
        $this->actingAs($this->admin);
        $this->ehr_document = $this->createEhrOf($this->patient);
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);

        parent::tearDown();
    }

    public function test_the_facade_gives_the_driver_of_a_channel()
    {
        $this->assertInstanceOf(Email::class      , MessageSenderFacade::driver('email'));
        $this->assertInstanceOf(KavehNegar::class , MessageSenderFacade::driver('sms'));
        $this->assertInstanceOf(Bale::class       , MessageSenderFacade::driver('bale'));
        $this->assertInstanceOf(Email::class      , MessageSenderFacade::driver());
    }

    public function test_saving_and_opening_an_ehr_sends_nothing()
    {
        $response = $this->post('/ehr/'.encryptDecrypt('encrypt' , $this->patient->patient_id).'/store' , [
            'encrypted_patient_id'                    => encryptDecrypt('encrypt' , $this->patient->patient_id) ,
            'encrypted_patient_name'                  => encryptDecrypt('encrypt' , 'Mary Smith') ,
            'keyboard_medications_picker'             => 'Rebif' ,
            'keyboard_common_return_date'             => 'Two weeks' ,
            'EHR_document_related_appointment_id'     => '' ,
            'EHR_document_related_clinic_doctor_name' => '' ,
        ])->assertSessionHasNoErrors();
        $page = $this->get($response->headers->get('Location'));

        $this->assertDatabaseCount('patients_e_h_r_documents' , 2);
        $page->assertOk()->assertSee('Nothing is sent automatically')->assertDontSee('by BOT automatically');
        $this->assertNothingSent();
    }

    #[DataProvider('channels')]
    public function test_a_message_has_no_medications_if_nobody_asked_for_them(string $channel , string $address , string $message)
    {
        $this->fakeProviders();

        $this->send($channel)->assertRedirect($this->pageOfEhr())->assertSessionHas('success_message' , $message);

        $this->assertSame([ [ $address , self::REMINDER ] ] , $this->sentMessages($channel));
    }

    #[DataProvider('channels')]
    public function test_a_message_with_medications_has_to_be_chosen(string $channel , string $address , string $message)
    {
        $this->fakeProviders();

        $this->send($channel , [ 'include_medications' => '1' ])->assertRedirect($this->pageOfEhr())->assertSessionHas('success_message' , $message);

        $text = $channel === 'bale' ? str_replace('*' , '∗' , self::FULL_TEXT) : self::FULL_TEXT ;
        $this->assertSame([ [ $address , $text ] ] , $this->sentMessages($channel));
    }

    public static function channels(): array
    {
        return [
            'email' => [ 'email' , self::EMAIL , 'The Message Was Sent By Email' ] ,
            'sms'   => [ 'sms'   , self::MOBILE_NUMBER , 'The Message Was Sent By SMS' ] ,
            'bale'  => [ 'bale'  , (string) self::BALE_CHAT_ID , 'The Message Was Sent By Bale' ] ,
        ];
    }

    public static function namesOfChannels(): array
    {
        return [ 'email' => [ 'email' ] , 'sms' => [ 'sms' ] , 'bale' => [ 'bale' ] ];
    }

    public function test_the_page_shows_exactly_what_is_sent()
    {
        $dom = $this->openPage();

        $this->assertSame(self::REMINDER  , $this->textOf($dom , 'message_reminder'));
        $this->assertSame(self::FULL_TEXT , $this->textOf($dom , 'message_with_medications'));
        $this->assertSame(0 , $dom->query('//input[@name="include_medications" and @checked]')->length);
        $this->assertStringContainsString('SMS and standard email are not end-to-end encrypted' , $dom->document->textContent);
    }

    public function test_the_buttons_of_the_page_send_the_message()
    {
        $this->checkCsrfTokens();
        $this->fakeProviders();

        $this->pressButton($this->get($this->pageOfEhr()) , '//button[@value="email"]')->assertSessionHas('success_message' , 'The Message Was Sent By Email');
        $this->pressButton($this->get($this->pageOfEhr()) , '//button[@value="sms"]' , [ 'include_medications' => '1' ])->assertSessionHas('success_message' , 'The Message Was Sent By SMS');

        $this->assertSame([ [ self::EMAIL , self::REMINDER ] ] , $this->sentMessages('email'));
        $this->assertSame([ [ self::MOBILE_NUMBER , self::FULL_TEXT ] ] , $this->sentMessages('sms'));
    }

    public function test_the_form_can_not_choose_the_receiver_or_the_text()
    {
        $this->fakeProviders();
        $forged = [ 'email' => 'other@mail.test' , 'to' => 'other@mail.test' , 'address' => '09350000000' , 'receptor' => '09350000000' , 'chat_id' => '1' , 'message' => 'Forged' , 'text' => 'Forged' , 'patient_email_address' => 'other@mail.test' , 'patient_id' => '999' ];

        $this->send('email' , $forged);
        $this->send('sms'   , $forged);
        $this->send('bale'  , $forged);

        $this->assertSame([ [ self::EMAIL , self::REMINDER ] ] , $this->sentMessages('email'));
        $this->assertSame([ [ self::MOBILE_NUMBER , self::REMINDER ] ] , $this->sentMessages('sms'));
        $this->assertSame([ [ (string) self::BALE_CHAT_ID , self::REMINDER ] ] , $this->sentMessages('bale'));
    }

    public function test_the_providers_get_what_their_documents_ask_for()
    {
        $this->fakeProviders();

        $this->send('sms');
        $this->send('bale');

        $requests = Http::recorded()->map(function ($pair) { return [ $pair[0]->method() , $pair[0]->url() , $pair[0]->isForm() , $pair[0]->data() ]; })->all();
        $this->assertSame([
            [ 'POST' , self::SMS_URL  , true , [ 'receptor' => self::MOBILE_NUMBER , 'message' => self::REMINDER , 'sender' => '10004346' ] ] ,
            [ 'POST' , self::BALE_URL , true , [ 'chat_id' => (string) self::BALE_CHAT_ID , 'text' => self::REMINDER ] ] ,
        ] , $requests);
    }

    /**
     * Bale reads every text as Markdown and has no sign to switch this off, so a dose could lose its stars or be hidden in a link.
     */
    public function test_bale_shows_the_signs_of_a_text_instead_of_formatting_it()
    {
        $this->ehr_document->update([ 'EHR_document_prescribed_next_appointment' => 'Take *2* tablets [after food](not before) ```x```' ]);
        $this->fakeProviders();

        $this->send('bale');

        $this->assertStringContainsString("Take ∗2∗ tablets [after food] (not before) '''x'''" , $this->sentMessages('bale')[0][1]);
    }

    public function test_an_sms_uses_the_standard_sender_of_the_account_when_no_sender_is_set()
    {
        config([ 'services.kavenegar.sender' => null ]);
        $this->fakeProviders();

        $this->send('sms')->assertSessionHas('success_message' , 'The Message Was Sent By SMS');

        Http::assertSent(function (Request $request) { return !array_key_exists('sender' , $request->data()); });
    }

    /**
     * Sent with the real mailer into memory, because Mail::fake() does not build the email.
     */
    public function test_an_email_keeps_the_lines_and_signs_of_the_text()
    {
        Mail::swap(new MailManager($this->app));
        $this->ehr_document->update([ 'EHR_document_prescribed_common_diet' => 'No salt <2 g & sugar,' ]);

        $this->send('email' , [ 'include_medications' => '1' ])->assertSessionHas('success_message' , 'The Message Was Sent By Email');

        $emails = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1 , $emails);
        $email = $emails[0]->getOriginalMessage();
        $text  = str_replace('No salt' , 'No salt <2 g & sugar' , self::FULL_TEXT);
        $this->assertSame('Follow-up message from Tehran Clinic' , $email->getSubject());
        $this->assertSame([ self::EMAIL ] , array_map(function ($address) { return $address->getAddress(); } , $email->getTo()));
        $this->assertSame([ 'clinic@clinic.test' ] , array_map(function ($address) { return $address->getAddress(); } , $email->getFrom()));
        $this->assertSame($text , trim($email->getTextBody()));
        $this->assertStringContainsString(nl2br(e($text)) , $email->getHtmlBody());
    }

    public function test_the_owner_gives_the_name_of_the_clinic()
    {
        $this->clinic_owner->update([ 'college_branch' => '' ]);
        $this->fakeProviders();

        $this->send('email');

        $this->assertSame([ [ self::EMAIL , str_replace('Tehran Clinic' , 'Leila Owner' , self::REMINDER) ] ] , $this->sentMessages('email'));
    }

    public function test_a_part_without_a_title_gets_the_standard_title()
    {
        $this->admin->update([ 'cms_menu_title' => 'Previous Cases,Para-clinic' ]);
        $this->fakeProviders();

        $this->send('email' , [ 'include_medications' => '1' ]);

        $this->assertSame([ [ self::EMAIL , self::FULL_TEXT ] ] , $this->sentMessages('email'));
    }

    public function test_a_reminder_without_instructions_is_not_sent()
    {
        $this->ehr_document->update([ 'EHR_document_prescribed_next_appointment' => ' , ' ]);
        $this->fakeProviders();

        $dom = $this->openPage();
        $this->send('sms')->assertSessionHas('success_message' , 'The Message WAS NOT Sent: This EHR has no instructions for the next visit, so there is nothing to remind the patient of.');

        $this->assertStringContainsString('no instructions for the next visit' , $this->textOf($dom , 'message_reminder'));
        $this->assertNothingSent();
        $this->assertSame(5 , $this->creditOf($this->clinic_owner));

        $this->send('sms' , [ 'include_medications' => '1' ])->assertSessionHas('success_message' , 'The Message Was Sent By SMS');
    }

    public function test_an_empty_ehr_is_not_sent()
    {
        $empty_ehr = PatientsEHRDocument::create([ 'EHR_document_patient_related_id' => $this->patient->patient_id , 'EHR_document_dr_related_id' => $this->clinic_owner->id ]);

        $this->send('email' , [ 'include_medications' => '1' ] , $empty_ehr)->assertSessionHas('success_message' , 'The Message WAS NOT Sent: This EHR has no medications, diet or instructions for the next visit.');

        $this->assertNothingSent();
    }

    public function test_an_sms_uses_one_credit_of_the_owner()
    {
        $this->fakeProviders();

        $this->send('sms');

        $this->assertSame([ 4 , 100 ] , [ $this->creditOf($this->clinic_owner) , $this->creditOf($this->admin) ]);
    }

    public function test_email_and_bale_use_no_sms_credit()
    {
        $this->clinic_owner->update([ 'notif_sms_credit' => 0 ]);
        $this->fakeProviders();

        $this->send('email')->assertSessionHas('success_message' , 'The Message Was Sent By Email');
        $this->send('bale')->assertSessionHas('success_message' , 'The Message Was Sent By Bale');

        $this->assertSame(0 , $this->creditOf($this->clinic_owner));
    }

    #[DataProvider('emptyCredits')]
    public function test_without_credit_no_sms_is_sent(int $credit)
    {
        $this->clinic_owner->update([ 'notif_sms_credit' => $credit ]);

        $this->send('sms')->assertRedirect($this->pageOfEhr())->assertSessionHas('success_message' , 'The Message WAS NOT Sent: The clinic has no SMS credit left.');

        $this->assertNothingSent();
        $this->assertSame([ $credit , 100 ] , [ $this->creditOf($this->clinic_owner) , $this->creditOf($this->admin) ]);
        $this->assertButton('sms' , false , 'The clinic has no SMS credit left.');
    }

    /** Another request can use the last credit after this one has read it **/
    #[DataProvider('emptyCredits')]
    public function test_a_credit_that_is_gone_can_not_be_used(int $credit)
    {
        $this->clinic_owner->forceFill([ 'notif_sms_credit' => $credit ])->save();

        $this->assertFalse(User::useOneSmsCreditOfThisClinic());
        $this->assertSame($credit , $this->creditOf($this->clinic_owner));
    }

    public static function emptyCredits(): array
    {
        return [ 'zero' => [ 0 ] , 'below zero' => [ -1 ] ];
    }

    /**
     * The credit is taken before the request to the provider, so two messages at the same moment can not use the same one.
     */
    public function test_the_last_credit_can_not_be_used_twice()
    {
        $this->clinic_owner->update([ 'notif_sms_credit' => 1 ]);
        $other_ehr = $this->createEhrOf($this->patient);
        $during    = [];
        Http::fake(function () use ($other_ehr , &$during)
        {
            $during[] = $this->creditOf($this->clinic_owner);
            $during[] = $this->app->make(PatientMessagesService::class)->send($other_ehr , 'sms' , false);

            return self::acceptedSms();
        });

        $this->send('sms')->assertSessionHas('success_message' , 'The Message Was Sent By SMS');

        $this->assertSame([ 0 , 'The clinic has no SMS credit left.' ] , $during);
        Http::assertSentCount(1);
        $this->assertSame(0 , $this->creditOf($this->clinic_owner));
    }

    #[DataProvider('refusalsOfProviders')]
    public function test_a_message_that_the_provider_refuses_costs_nothing(string $channel , $answer , string $reason)
    {
        Http::fake([ '*' => $answer() ]);

        $this->send($channel)->assertRedirect($this->pageOfEhr())->assertSessionHas('success_message' , $reason);

        // One request: a second try could send the message twice
        Http::assertSentCount(1);
        $this->assertSame(5 , $this->creditOf($this->clinic_owner));
        $this->assertSame(0 , ActivityLog::where('action' , 'ehr.send_message')->count());

        // The clinic can try again at once
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeProviders();
        $this->assertStringContainsString('Was Sent By' , $this->send($channel)->getSession()->get('success_message'));
    }

    public static function refusalsOfProviders(): array
    {
        $refused    = 'The Message WAS NOT Sent: The provider refused it.' ;
        $no_answer  = 'We Do Not Know If The Message Was Sent: The provider did not answer as expected. Ask the patient before you send it again.' ;
        $sms_credit = ' No SMS credit was used.' ;

        return [
            'sms, no credit at the provider'   => [ 'sms' , function () { return Http::response([ 'return' => [ 'status' => 418 , 'message' => 'x' ] , 'entries' => null ] , 418); } , $refused.$sms_credit ] ,
            'sms, refused with HTTP status 200' => [ 'sms' , function () { return Http::response([ 'return' => [ 'status' => 411 , 'message' => 'x' ] ] , 200); } , $refused.$sms_credit ] ,
            'sms, error page with status 200'  => [ 'sms' , function () { return Http::response('<html>Maintenance</html>' , 200); } , $no_answer.$sms_credit ] ,
            'sms, error of the server'         => [ 'sms' , function () { return Http::response('' , 500); } , $no_answer.$sms_credit ] ,
            'sms, moved to another address'    => [ 'sms' , function () { return Http::response('' , 302 , [ 'Location' => 'https://other.test/' ]); } , $no_answer.$sms_credit ] ,
            'sms, no answer'                   => [ 'sms' , function () { return Http::failedConnection('cURL error 28: Operation timed out for '.self::SMS_URL); } , $no_answer.$sms_credit ] ,
            'bale, refused'                    => [ 'bale' , function () { return Http::response([ 'ok' => false , 'error_code' => 403 , 'description' => 'x' ] , 403); } , $refused ] ,
            'bale, refused with status 200'    => [ 'bale' , function () { return Http::response([ 'ok' => false , 'error_code' => 400 , 'description' => 'x' ] , 200); } , $refused ] ,
            'bale, error page'                 => [ 'bale' , function () { return Http::response('<html>Maintenance</html>' , 502); } , $no_answer ] ,
            'bale, no answer'                  => [ 'bale' , function () { return Http::failedConnection('cURL error 28: Operation timed out for '.self::BALE_URL); } , $no_answer ] ,
        ];
    }

    #[DataProvider('errorsOfTheMailServer')]
    public function test_an_email_that_can_not_be_sent_is_reported(TransportException $error , string $message)
    {
        Mail::shouldReceive('to')->once()->andThrow($error);

        $this->send('email')->assertRedirect($this->pageOfEhr())->assertSessionHas('success_message' , $message);

        $this->assertSame(0 , ActivityLog::where('action' , 'ehr.send_message')->count());
    }

    public static function errorsOfTheMailServer(): array
    {
        return [
            'no answer' => [ new TransportException('Connection timed out for '.self::EMAIL) , 'We Do Not Know If The Message Was Sent: The provider did not answer as expected. Ask the patient before you send it again.' ] ,
            'refused'   => [ new UnexpectedResponseException('Expected 250 but got 550 for '.self::EMAIL , 550) , 'The Message WAS NOT Sent: The provider refused it.' ] ,
            // The server closed the connection, so there is no code
            'no code'   => [ new UnexpectedResponseException('Expected 250 but got an empty response' , 0) , 'We Do Not Know If The Message Was Sent: The provider did not answer as expected. Ask the patient before you send it again.' ] ,
        ];
    }

    #[DataProvider('longTexts')]
    public function test_a_text_that_is_too_long_for_the_channel_is_not_sent(string $channel , int $limit , string $name)
    {
        $this->fakeProviders();
        $length_without_instructions = mb_strlen(str_replace("Two Weeks\nAfter the blood test" , '' , self::REMINDER));
        $this->ehr_document->update([ 'EHR_document_prescribed_next_appointment' => str_repeat('پ' , $limit - $length_without_instructions + 1) ]);

        $this->send($channel)->assertSessionHas('success_message' , "The Message WAS NOT Sent: The text is too long for $name. It may have at most $limit characters.");
        $this->assertNothingSent();
        $this->assertSame(5 , $this->creditOf($this->clinic_owner));

        $this->ehr_document->update([ 'EHR_document_prescribed_next_appointment' => str_repeat('پ' , $limit - $length_without_instructions) ]);
        $this->send($channel)->assertSessionHas('success_message' , "The Message Was Sent By $name");
    }

    /**
     * The limits are in the documents of the providers.
     */
    public static function longTexts(): array
    {
        return [ 'sms' => [ 'sms' , 1800 , 'SMS' ] , 'bale' => [ 'bale' , 4096 , 'Bale' ] ];
    }

    public function test_the_providers_have_only_some_seconds_to_answer()
    {
        $times = [];
        Http::fake(function (Request $request , array $options) use (&$times)
        {
            $times[] = [ $options['connect_timeout'] , $options['timeout'] , $options['allow_redirects'] ];

            return str_contains($request->url() , 'kavenegar') ? self::acceptedSms() : self::acceptedByBale();
        });

        $this->send('sms');
        $this->send('bale');

        $this->assertSame([ [ 5 , 10 , false ] , [ 5 , 10 , false ] ] , $times);
    }

    #[DataProvider('namesOfChannels')]
    public function test_a_double_click_sends_one_message(string $channel)
    {
        $this->fakeProviders();
        $wait = 'The Message WAS NOT Sent: The same message was sent less than a minute ago, or it is being sent now. Please wait a minute.' ;

        $this->send($channel);
        $this->send($channel)->assertRedirect($this->pageOfEhr())->assertSessionHas('success_message' , $wait);
        $this->send($channel , [ 'include_medications' => '1' ])->assertSessionHas('success_message' , $wait);

        $this->assertCount(1 , $this->sentMessages($channel));
        $this->assertSame($channel === 'sms' ? 4 : 5 , $this->creditOf($this->clinic_owner));

        $this->travel(61)->seconds();
        $this->send($channel);
        $this->assertCount(2 , $this->sentMessages($channel));
    }

    /**
     * The browser shows only the answer to the second click, which must not say that nothing was sent because of the credit.
     */
    public function test_a_double_click_with_the_last_credit_says_that_the_message_was_sent()
    {
        $this->clinic_owner->update([ 'notif_sms_credit' => 1 ]);
        $this->fakeProviders();

        $this->send('sms');
        $this->send('sms')->assertSessionHas('success_message' , 'The Message WAS NOT Sent: The same message was sent less than a minute ago, or it is being sent now. Please wait a minute.');

        $this->assertCount(1 , $this->sentMessages('sms'));
    }

    public function test_the_wait_is_only_for_the_same_ehr_and_channel()
    {
        $this->fakeProviders();

        $this->send('sms');
        $this->send('email')->assertSessionHas('success_message' , 'The Message Was Sent By Email');
        $this->send('sms' , [] , $this->createEhrOf($this->patient))->assertSessionHas('success_message' , 'The Message Was Sent By SMS');

        $this->assertCount(2 , $this->sentMessages('sms'));
    }

    #[DataProvider('unavailableChannels')]
    public function test_a_channel_that_can_not_be_used_is_switched_off(string $channel , array $settings , array $patient , string $reason)
    {
        config($settings);
        $this->patient->update($patient);

        $this->assertButton($channel , false , $reason);
        $this->send($channel)->assertRedirect($this->pageOfEhr())->assertSessionHas('success_message' , 'The Message WAS NOT Sent: '.$reason);

        $this->assertNothingSent();
        $this->assertSame(5 , $this->creditOf($this->clinic_owner));
        $this->assertSame(0 , ActivityLog::where('action' , 'ehr.send_message')->count());
    }

    public static function unavailableChannels(): array
    {
        $no_email   = 'This patient has no valid email address.' ;
        $no_mobile  = 'This patient has no valid mobile number.' ;
        $no_chat_id = 'This patient is not connected to the Bale bot (no Bale chat ID).' ;

        return [
            'email, no sender'                   => [ 'email' , [ 'mail.from.address' => null ] , [] , 'Email is not set up on this server.' ] ,
            'email, sender of the example'       => [ 'email' , [ 'mail.from.address' => 'hello@example.com' ] , [] , 'Email is not set up on this server.' ] ,
            // This mailer writes the address and the text to laravel.log
            'email, written to the log'          => [ 'email' , [ 'mail.default' => 'log' ] , [] , 'Email is not set up on this server.' ] ,
            'email, log as the second mailer'    => [ 'email' , [ 'mail.default' => 'failover' ] , [] , 'Email is not set up on this server.' ] ,
            'email, no address'                  => [ 'email' , [] , [ 'patient_email_address' => null ] , $no_email ] ,
            'email, two addresses'               => [ 'email' , [] , [ 'patient_email_address' => 'a@mail.test,b@mail.test' ] , $no_email ] ,
            'sms, no key'                        => [ 'sms'   , [ 'services.kavenegar.api_key' => '' ] , [] , 'SMS is not set up on this server.' ] ,
            'sms, no number'                     => [ 'sms'   , [] , [ 'patient_mobile_number' => '' ] , $no_mobile ] ,
            'sms, two numbers'                   => [ 'sms'   , [] , [ 'patient_mobile_number' => '09121112233,09121112234' ] , $no_mobile ] ,
            'bale, no token'                     => [ 'bale'  , [ 'services.bale.bot_token' => null ] , [] , 'Bale is not set up on this server.' ] ,
            'bale, no chat id'                   => [ 'bale'  , [] , [ 'patient_from_external_platform_id' => null ] , $no_chat_id ] ,
            'bale, neither a token nor a chat id' => [ 'bale' , [ 'services.bale.bot_token' => null ] , [ 'patient_from_external_platform_id' => null ] , 'Bale is not set up on this server. '.$no_chat_id ] ,
        ];
    }

    public function test_the_page_shows_the_usable_channels_with_their_address()
    {
        $this->assertButton('email' , true , self::EMAIL);
        $this->assertButton('sms'   , true , self::MOBILE_NUMBER);
        $this->assertButton('sms'   , true , 'SMS credit left: 5');
        $this->assertButton('bale'  , true , (string) self::BALE_CHAT_ID);
    }

    public function test_the_ehr_of_a_deleted_patient_can_be_opened_but_not_sent()
    {
        $this->patient->delete();

        $this->assertButton('email' , false , 'This patient has no valid email address.');
        $this->send('email')->assertRedirect(route('home'))->assertSessionHas('success_message' , 'The Patient of This EHR Does Not Exist!');

        $this->assertNothingSent();
    }

    #[DataProvider('unknownChannels')]
    public function test_an_unknown_channel_is_refused($channel)
    {
        $this->from($this->pageOfEhr())->post($this->address() , [ 'channel' => $channel ])->assertRedirect($this->pageOfEhr())->assertSessionHasErrors('channel');

        $this->assertNothingSent();
    }

    public static function unknownChannels(): array
    {
        return [ 'missing' => [ null ] , 'telegram' => [ 'telegram' ] , 'list' => [ [ 'email' ] ] ];
    }

    public function test_the_ehr_of_another_clinic_can_not_be_sent()
    {
        $other_owner = $this->createClinicOwner([ 'notif_sms_credit' => 7 ]);
        $address     = $this->address();
        $this->actingAs($other_owner);
        $own_ehr     = $this->createEhrOf($this->createPatientOf($other_owner));

        $this->post($address , [ 'channel' => 'sms' ])->assertRedirect(route('home'))->assertSessionHas('success_message' , 'The Requested EHR Document Does Not Exist!');
        // The same number, encrypted with the key of the other clinic
        $this->post('/ehr/'.encryptDecrypt('encrypt' , $this->ehr_document->EHR_document_id).'/send_message' , [ 'channel' => 'sms' ])->assertRedirect(route('home'));
        // A field with the name of the id does not replace the id in the address
        $this->post('/ehr/'.encryptDecrypt('encrypt' , $this->ehr_document->EHR_document_id).'/send_message' , [ 'channel' => 'sms' , 'encrypted_ehr_id' => encryptDecrypt('encrypt' , $own_ehr->EHR_document_id) ])->assertRedirect(route('home'))->assertSessionHas('success_message' , 'The Requested EHR Document Does Not Exist!');

        $this->assertNothingSent();
        $this->assertSame([ 5 , 7 ] , [ $this->creditOf($this->clinic_owner) , $this->creditOf($other_owner) ]);
    }

    public function test_only_admins_and_owners_can_send()
    {
        $this->fakeProviders();
        $address = $this->address();

        $this->actingAs($this->createStaffOf($this->clinic_owner , '1'))->post($address , [ 'channel' => 'sms' ])->assertForbidden();
        auth()->logout();
        $this->post($address , [ 'channel' => 'sms' ])->assertRedirect(route('login'));
        $this->assertNothingSent();

        $this->actingAs($this->clinic_owner)->post($address , [ 'channel' => 'sms' ])->assertSessionHas('success_message' , 'The Message Was Sent By SMS');
    }

    public function test_sending_has_its_own_limit()
    {
        $this->fakeProviders();
        for( $number = 1 ; $number <= 10 ; $number++ )
        {
            $this->send('email' , [] , $this->createEhrOf($this->patient))->assertRedirect();
        }

        $this->send('email')->assertStatus(429);

        $this->assertCount(10 , $this->sentMessages('email'));
        $this->get('/home')->assertOk();
    }

    public function test_a_json_client_gets_the_result()
    {
        $this->fakeProviders();

        $this->send('sms' , [ 'client' => 'json' ])->assertOk()->assertExactJson([ 'Message' => 'The Message Was Sent By SMS' ]);
        $this->clinic_owner->update([ 'notif_sms_credit' => 0 ]);
        $this->travel(61)->seconds();
        $this->send('sms' , [ 'client' => 'json' ])->assertOk()->assertExactJson([ 'Message' => 'The Message WAS NOT Sent: The clinic has no SMS credit left.' ]);
    }

    public function test_the_appointments_page_has_no_button_for_group_messages()
    {
        $this->createAppointmentOf($this->patient , [ 'appointment_date' => '2026-12-27' ]);

        $page = $this->get('/appointments/show?show_all_appointments_on_this_date=2026-12-27');

        $page->assertOk()->assertSee(self::MOBILE_NUMBER)->assertDontSee('Send Group Message')->assertDontSee('submit_send_sms_notif_turn_to_all_patient' , false);
    }

    /**
     * Only the credit of the owner is used, so the number of a staff account says nothing.
     */
    public function test_only_the_owner_sees_sms_credit_in_the_settings()
    {
        $settings = function (User $user) { return $this->actingAs($user)->get('/users/edit')->assertOk()->assertSee('Update Settings of Software'); };

        $settings($this->clinic_owner)->assertSee('Remaining SMS credit: 5');
        $settings($this->admin)->assertDontSee('SMS credit');
        $this->actingAs($this->clinic_owner)->get('/users/edit_group')->assertOk()->assertSee('Shirin Admin')->assertDontSee('SMS credit');
    }

    #[DataProvider('listsOfAppointments')]
    public function test_a_patient_with_a_chat_id_has_no_link_that_leads_nowhere(string $address , string $list)
    {
        $this->patient->update([ 'patient_from_external_platform_id' => 123456789 ]);
        $this->createAppointmentOf($this->patient , [ 'appointment_date' => now()->format('Y-m-d') ]);

        $dom = $this->parsePage($this->get(str_replace('{today}' , now()->format('Y-m-d') , $address)));

        $this->assertSame(1 , $dom->query($list.'//a[contains(@href , "/edit") and contains(@class , "btn-success")]')->length , 'The link next to it stays');
        $this->assertSame(0 , $dom->query($list.'//a[not(@href) or @href=""]')->length);
    }

    public static function listsOfAppointments(): array
    {
        return [
            'header'         => [ '/home' , '//*[@id="today_turn_res"]' ] ,
            'list of a date' => [ '/appointments/show?show_all_appointments_on_this_date={today}' , '//*[@role="main"]' ] ,
        ];
    }

    private function createEhrOf(patients_general_info $patient): PatientsEHRDocument
    {
        return PatientsEHRDocument::create([
            'EHR_document_patient_related_id'          => $patient->patient_id ,
            'EHR_document_dr_related_id'               => $patient->patient_dr_related_id ,
            'EHR_document_prescribed_common_drug'      => 'Rebif = 3 * a week,# Avonex,' ,
            'EHR_document_prescribed_common_diet'      => 'No salt,' ,
            'EHR_document_prescribed_next_appointment' => 'Two Weeks,After the blood test,' ,
        ]);
    }

    private function address(?PatientsEHRDocument $ehr_document = null): string
    {
        return '/ehr/'.encryptDecrypt('encrypt' , ($ehr_document ?? $this->ehr_document)->EHR_document_id).'/send_message' ;
    }

    private function send(string $channel , array $fields = [] , ?PatientsEHRDocument $ehr_document = null): TestResponse
    {
        return $this->post($this->address($ehr_document) , [ 'channel' => $channel ] + $fields);
    }

    private function pageOfEhr(): string
    {
        return route('ehr.show' , [ encryptDecrypt('encrypt' , $this->ehr_document->EHR_document_id) , encryptDecrypt('encrypt' , $this->patient->patient_first_name.' '.$this->patient->patient_last_name) ]);
    }

    private function openPage(): DOMXPath
    {
        return $this->parsePage($this->get($this->pageOfEhr()));
    }

    /**
     * The lines as the browser shows them: only <br> starts a new line.
     */
    private function textOf(DOMXPath $dom , string $id): string
    {
        $lines = [ '' ];
        foreach ( $dom->query('//*[@id="'.$id.'"]//node()[self::text() or self::br]') as $node )
        {
            $node->nodeName === 'br' ? $lines[] = '' : $lines[count($lines) - 1] .= trim($node->nodeValue , "\r\n");
        }

        return trim(implode("\n" , array_map('trim' , $lines)));
    }

    private function assertButton(string $channel , bool $can_be_pressed , string $text): void
    {
        $dom    = $this->openPage();
        $button = $dom->query('//button[@name="channel" and @value="'.$channel.'"]');
        $this->assertSame(1 , $button->length);
        $this->assertSame($can_be_pressed , !$button->item(0)->hasAttribute('disabled'));
        $this->assertStringContainsString($text , $dom->query('//*[@id="channel_'.$channel.'"]')->item(0)->textContent);
    }

    private function fakeProviders(): void
    {
        Http::preventStrayRequests();
        Http::fake([ self::SMS_URL => self::acceptedSms() , self::BALE_URL => self::acceptedByBale() ]);
    }

    private static function acceptedSms()
    {
        return Http::response([ 'return' => [ 'status' => 200 , 'message' => 'OK' ] , 'entries' => [ [ 'messageid' => 8792343 , 'status' => 1 , 'receptor' => self::MOBILE_NUMBER , 'cost' => 120 ] ] ]);
    }

    private static function acceptedByBale()
    {
        return Http::response([ 'ok' => true , 'result' => [ 'message_id' => 1 ] ]);
    }

    /**
     * @return array[] the address and the text of every message
     */
    private function sentMessages(string $channel): array
    {
        if( $channel === 'email' )
        {
            return Mail::sent(EHRMessage::class)->map(function (EHRMessage $email) { return [ implode(',' , array_column($email->to , 'address')) , $email->message_text ]; })->values()->all();
        }
        [$url , $address , $text] = $channel === 'sms' ? [ self::SMS_URL , 'receptor' , 'message' ] : [ self::BALE_URL , 'chat_id' , 'text' ];

        return Http::recorded(function (Request $request) use ($url) { return $request->url() === $url; })
            ->map(function ($pair) use ($address , $text) { return [ $pair[0][$address] , $pair[0][$text] ]; })->values()->all();
    }

    private function assertNothingSent(): void
    {
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    private function creditOf(User $user): int
    {
        return (int) $user->fresh()->notif_sms_credit;
    }
}
