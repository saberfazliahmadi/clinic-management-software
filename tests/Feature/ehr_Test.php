<?php

namespace Tests\Feature;

use Tests\TestCase;

class ehr_Test extends TestCase
{
    public function test_should_check_user_can_not_open_or_store_ehr_of_a_patient_of_another_clinic()
    {
        $foreign_patient = $this->createPatientOf($this->createClinicOwner() , [ 'patient_more_description' => 'Original description' ]);
        $this->actingAs($this->createClinicOwner());
        $encrypted_patient_id = encryptDecrypt('encrypt' , $foreign_patient->patient_id);

        $create_response = $this->get(route('ehr.create' , $encrypted_patient_id));
        $store_response  = $this->post(route('ehr.store' , $encrypted_patient_id) , [ 'patient_more_description' => 'Changed' ]);

        $create_response->assertRedirect(route('home'));
        $store_response->assertRedirect(route('home'));
        $this->assertDatabaseCount('patients_e_h_r_documents' , 0);
        $this->assertDatabaseHas('patients_general_infos' , [ 'patient_id' => $foreign_patient->patient_id , 'patient_more_description' => 'Original description' ]);
    }
}
