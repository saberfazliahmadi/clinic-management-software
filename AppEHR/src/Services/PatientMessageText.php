<?php
namespace AppEHR\Services;

use AppEHR\Models\PatientsEHRDocument;

/** The only place that writes the text of a message. The page shows this text and the drivers send it, so both are always the same **/
class PatientMessageText
{
    /** Gives NULL when the EHR has nothing to tell the patient **/
    public function build(PatientsEHRDocument $ehr_document , string $name_of_clinic , array $cms_menu_title , bool $include_medications) : ?string
    {
        $parts = [] ;
        if( $include_medications )
        {
            $parts[] = $this->part($cms_menu_title[4] ?? '' , 'Medications'     , $ehr_document->EHR_document_prescribed_common_drug) ;
            $parts[] = $this->part($cms_menu_title[3] ?? '' , 'Recommendations' , $ehr_document->EHR_document_prescribed_common_diet) ;
        }
        $parts[] = $this->part($cms_menu_title[2] ?? '' , 'Next Visit' , $ehr_document->EHR_document_prescribed_next_appointment) ;

        $parts = array_filter($parts) ;
        if( $parts === [] )
        {
            return null ;
        }

        return implode("\n\n" ,
        [
            'In the name of God' ,
            $name_of_clinic ,
            ...$parts ,
            "Your health is our wish\nThis message was sent to you on date ".now()->format('Y/m/d')
        ]) ;
    }

    /** The items are saved with a comma after each of them, and here every item gets its own line **/
    private function part(string $title , string $standard_title , $items) : ?string
    {
        $lines = array_filter(array_map('trim' , preg_split('/[,\r\n]/' , (string) $items)) , 'strlen') ;
        if( $lines === [] )
        {
            return null ;
        }
        return (trim($title) !== '' ? trim($title) : $standard_title).":\n".implode("\n" , $lines) ;
    }
}
