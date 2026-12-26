<?php
namespace AppEHR\Interfaces;
interface EHRRepositoryInterface
{
    public function fetchInfoOfThisPatientId($decrypted_request_patient_id) ;
    public function resultOfPatientEhrPhoto($decrypted_request_patient_id) ;
    public function resultOfPatientsEhrDocument($decrypted_request_patient_id) ;
    public function updateThisPatientGeneralInfoFromEhrPage($decrypted_request_patient_id, $history) ;
    public function storeNewEhrDoc($common_drug, $common_diet, $common_return_date, $decrypted_request_patient_id, $EHR_document_related_appointment_id_trick, $EHR_document_related_clinic_doctor_name_trick, $charts) ;
    public function showNewSavedEhr($decrypt_request_EHR_document_id ) ;
}