<?php
namespace App\Rules;

use App\Models\patients_general_info;
use Illuminate\Contracts\Validation\Rule;

/** Use this rule on every form field which contains a patient id.
 Encryption of an id is not a proof of ownership, because its key comes only from the clinic id. **/
class CheckPatientBelongsToThisClinicRule implements Rule
{
    private $is_encrypted ;

    public function __construct(bool $is_encrypted = false)
    {
        $this->is_encrypted = $is_encrypted ;
    }

    public function passes($attribute, $value)
    {
        if( !is_string($value) )
        {
            return false ;
        }

        $patient_id = $this->is_encrypted ? (string) encryptDecrypt('decrypt' , $value) : $value ;
        return ctype_digit($patient_id) && patients_general_info::checkValidityOfPatientID($patient_id) === 1 ;
    }

    // The message is the same for a patient of another clinic and for a patient which does not exist, so it does not reveal which ids are in use
    public function message()
    {
        return '<span style="color:blue;">The Requested Patient Does Not Exist!</span>' ;
    }
}
