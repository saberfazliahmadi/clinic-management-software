<?php
namespace AppEHR\Services;

use App\Models\patients_general_info;
use App\Models\User;
use AppEHR\MessageSender;
use AppEHR\MessageSenderFacade;
use AppEHR\Interfaces\EHRRepositoryInterface;
use AppEHR\Models\PatientsEHRDocument;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Sends a message about a saved EHR to its patient. Call send() only after a click of a user, never automatically.
 The address and the text come from the database. The only choices of the user are the channel and whether the medications are included **/
class PatientMessagesService
{
    // Longer than a driver waits for its provider
    private const SECONDS_BETWEEN_THE_SAME_MESSAGE = 60 ;

    private const REASONS_OF_A_MISSING_ADDRESS =
    [
        'email' => 'This patient has no valid email address.' ,
        'sms'   => 'This patient has no valid mobile number.' ,
        'bale'  => 'This patient is not connected to the Bale bot (no Bale chat ID).' ,
    ] ;

    private $EHRRepository ;
    private $PatientMessageText ;
    public function __construct(EHRRepositoryInterface $EHRRepository , PatientMessageText $PatientMessageText)
    {
        $this->EHRRepository      = $EHRRepository ;
        $this->PatientMessageText = $PatientMessageText ;
    }

    /** Everything the page shows before the user sends a message **/
    public function resultOfPreview(PatientsEHRDocument $ehr_document) : array
    {
        $clinic_owner = User::ownerOfThisClinic() ;
        $patient      = $this->patientOf($ehr_document) ;
        $channels     = [] ;
        foreach ( MessageSender::CHANNELS as $channel => $name )
        {
            $channels[$channel] =
            [
                'name'       => $name ,
                'address'    => $this->addressOf($patient , $channel) ,
                'reason'     => $this->reasonWhyChannelCanNotBeUsed($channel , $patient , $clinic_owner) ,
                'sms_credit' => $channel === 'sms' ? $clinic_owner->notif_sms_credit : null
            ] ;
        }

        return
        [
            'message_reminder'         => $this->textOf($ehr_document , $clinic_owner , false) ?? $this->reasonOfAnEmptyText(false) ,
            'message_with_medications' => $this->textOf($ehr_document , $clinic_owner , true)  ?? $this->reasonOfAnEmptyText(true) ,
            'message_channels'         => $channels
        ] ;
    }

    /** Gives NULL after the message was sent, or the reason why nothing was sent.
     Throws the exception of the driver when the provider refused the message or did not answer **/
    public function send(PatientsEHRDocument $ehr_document , string $channel , bool $include_medications) : ?string
    {
        // The lock stays after the message was sent, so that a double click does not send it again.
        // It comes first, because after the last credit the second click should not answer that nothing was sent
        $lock = Cache::lock('ehr_message_'.$ehr_document->EHR_document_id.'_'.$channel , self::SECONDS_BETWEEN_THE_SAME_MESSAGE) ;
        if( ! $lock->get() )
        {
            return 'The same message was sent less than a minute ago, or it is being sent now. Please wait a minute.' ;
        }

        $is_sent = false ;
        try
        {
            $reason  = $this->sendOnce($ehr_document , $channel , $include_medications) ;
            $is_sent = $reason === null ;
            return $reason ;
        }
        finally
        {
            $is_sent ?: $lock->release() ;
        }
    }

    private function sendOnce(PatientsEHRDocument $ehr_document , string $channel , bool $include_medications) : ?string
    {
        $clinic_owner = User::ownerOfThisClinic() ;
        $patient      = $this->patientOf($ehr_document) ;
        $driver       = MessageSenderFacade::driver($channel) ;

        $reason = $this->reasonWhyChannelCanNotBeUsed($channel , $patient , $clinic_owner) ;
        if( $reason !== null )
        {
            return $reason ;
        }

        $text = $this->textOf($ehr_document , $clinic_owner , $include_medications) ;
        if( $text === null )
        {
            return $this->reasonOfAnEmptyText($include_medications) ;
        }
        if( $driver->maximumLength() !== null && mb_strlen($text) > $driver->maximumLength() )
        {
            return 'The text is too long for '.MessageSender::CHANNELS[$channel].'. It may have at most '.$driver->maximumLength().' characters.' ;
        }

        // The credit is taken before the request, so two messages at the same moment can not use the same one
        if( $channel === 'sms' && ! User::useOneSmsCreditOfThisClinic() )
        {
            return $this->reasonOfNoCredit() ;
        }
        try
        {
            $driver->send($driver->addressOf($patient) , $text , $clinic_owner->nameOfClinic()) ;
        }
        catch (Throwable $exception)
        {
            if( $channel === 'sms' )
            {
                // An error here is logged and does not hide the error of the provider
                rescue(static function () { User::giveBackOneSmsCreditOfThisClinic() ; }) ;
            }
            throw $exception ;
        }
        return null ;
    }

    private function patientOf(PatientsEHRDocument $ehr_document) : ?patients_general_info
    {
        return $this->EHRRepository->fetchInfoOfThisPatientId($ehr_document->EHR_document_patient_related_id) ;
    }

    private function textOf(PatientsEHRDocument $ehr_document , User $clinic_owner , bool $include_medications) : ?string
    {
        return $this->PatientMessageText->build($ehr_document , $clinic_owner->nameOfClinic() , explode(',' , Auth::user()->cms_menu_title) , $include_medications) ;
    }

    private function addressOf(?patients_general_info $patient , string $channel) : ?string
    {
        // The patient can be deleted after the EHR was saved
        return $patient === null ? null : MessageSenderFacade::driver($channel)->addressOf($patient) ;
    }

    private function reasonWhyChannelCanNotBeUsed(string $channel , ?patients_general_info $patient , User $clinic_owner) : ?string
    {
        $reasons = [] ;
        if( ! MessageSenderFacade::driver($channel)->isConfigured() )
        {
            $reasons[] = MessageSender::CHANNELS[$channel].' is not set up on this server.' ;
        }
        if( $this->addressOf($patient , $channel) === null )
        {
            $reasons[] = self::REASONS_OF_A_MISSING_ADDRESS[$channel] ;
        }
        if( $channel === 'sms' && $clinic_owner->notif_sms_credit < 1 )
        {
            $reasons[] = $this->reasonOfNoCredit() ;
        }
        return $reasons === [] ? null : implode(' ' , $reasons) ;
    }

    private function reasonOfNoCredit() : string
    {
        return 'The clinic has no SMS credit left.' ;
    }

    private function reasonOfAnEmptyText(bool $include_medications) : string
    {
        return $include_medications
            ? 'This EHR has no medications, diet or instructions for the next visit.'
            : 'This EHR has no instructions for the next visit, so there is nothing to remind the patient of.' ;
    }
}
