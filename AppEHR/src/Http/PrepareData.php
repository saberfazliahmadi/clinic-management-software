<?php
namespace AppEHR\Http;
use Illuminate\Http\Request;
use phpDocumentor\Reflection\Types\Null_;

class PrepareData
{
    public function prepareHistoryOfPatient($request_validated)
    {
        /** A clinic can hide the history tab, then the form does not send its fields.
        Only the sent fields are returned, so the saved history of the patient is not replaced by empty values **/
        $history = array_intersect_key($request_validated , array_flip([ 'patient_surgery_history' , 'patient_disease_background' , 'patient_medication_history' , 'patient_allergies_history' ])) ;
        if( array_key_exists('patient_more_description' , $request_validated) )
        {
            $history['patient_more_description'] = $this->preparePatientMoreDescriptionVariable($request_validated) ;
        }
        return $history ;
    }

    public function prepareChartsVariable($request_all)
    {
        return [
            'EHR_document_chart_1' => $request_all['keyboard_chart_1'] ?? NULL ,
            'EHR_document_chart_2' => $request_all['keyboard_chart_2'] ?? NULL ,
            'EHR_document_chart_3' => $request_all['keyboard_chart_3'] ?? NULL ,
            'EHR_document_chart_4' => $request_all['keyboard_chart_4'] ?? NULL ,
        ] ;
    }

    public function preparePatientMoreDescriptionVariable($request_validated)
    {
        $patient_more_description  = '' ;

        if( $request_validated['patient_more_description'] !== NULL )
        {
            $patient_more_description .= $request_validated['patient_more_description'] ;
        }

        if( isset($request_validated['common_hypersensitivity_2311']) && is_array($request_validated['common_hypersensitivity_2311']) )
        {
            foreach ($request_validated['common_hypersensitivity_2311'] as $item)
            {
                $patient_more_description .= ', '.$item;
            }
        }

        if( isset($request_validated['typed_keyboard_savabegh']) )
        {
            $patient_more_description .= ', '.$request_validated['typed_keyboard_savabegh'] ;
        }

        return $patient_more_description ;
    }

    public function prepareCommonDrugVariable($request_all)
    {
        $common_drug = NULL ;
        // The form sends the name of every predefined drug, but only the selected drugs have a usage
        foreach( $request_all['common_drug'] ?? [] as $drug )
        {
            if( isset($drug['name'] , $drug['usage']) )
            {
                $common_drug .= $drug['name'].' = '.$drug['usage'].',' ;
            }
        }

        // Get keyboard_medications_picker if exist and concatenate it with $common_drug
        if( isset($request_all['keyboard_medications_picker']) )
        {
            $common_drug .= $request_all['keyboard_medications_picker'].',' ;
        }
        return $common_drug ;
    }

    public function prepareCommonDietVariable($request_all)
    {
        $common_diet = NULL ;
        if(isset($request_all['common_diet']) && is_array($request_all['common_diet']))
        {
            foreach ($request_all['common_diet'] as $item)
            {
                $common_diet .= $item.',' ;
            }
        }

        // Get keyboard_common_diet if exist and concatenate it with $common_diet
        if( isset($request_all['keyboard_common_diet']) )
        {
            $common_diet .= $request_all['keyboard_common_diet'].',' ;
        }
        return $common_diet ;
    }

    public function prepareCommonReturnDateVariable($request_all)
    {
        $common_return_date = NULL ;
        if(isset($request_all['common_return_date']) && is_array($request_all['common_return_date']))
        {
            foreach ($request_all['common_return_date'] as $item)
            {
                $common_return_date .= $item.',' ;
            }
        }

        // Get keyboard_common_return_date if exist and concatenate it with $common_return_date
        if( isset($request_all['keyboard_common_return_date']) )
        {
            $common_return_date .= $request_all['keyboard_common_return_date'].',' ;
        }
        return $common_return_date ;
    }

    public function prepareEHRDocumentRelatedAppointmentIdVariable($request_post_EHR_document_related_appointment_id)
    {
        $EHR_document_related_appointment_id_trick = NULL ;
        if( $request_post_EHR_document_related_appointment_id !== NULL )
        {
            $EHR_document_related_appointment_id_trick = $request_post_EHR_document_related_appointment_id ;
        }
        return $EHR_document_related_appointment_id_trick ;
    }

    public function prepareEHRDocumentRelatedClinicDoctorName($request_post_EHR_document_related_clinic_doctor_name)
    {
        $EHR_document_related_clinic_doctor_name_trick = NULL ;
        if( $request_post_EHR_document_related_clinic_doctor_name !== NULL )
        {
            $EHR_document_related_clinic_doctor_name_trick = $request_post_EHR_document_related_clinic_doctor_name ;
        }
        return $EHR_document_related_clinic_doctor_name_trick ;
    }
}