<?php
namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

class CheckPatientNameRule implements Rule
{
    public function passes($attribute, $value)
    {
        /** Letters of any language (\pL) with their combining marks (\pM), space, hyphen, apostrophe
        and the Persian half-space (\x{200C}), with at least one letter among them **/
        return is_string($value) && preg_match('/^(?=.*\pL)[\pL\pM\x{200C} \'\-]+\z/u' , $value) === 1 ;
    }

    public function message()
    {
        return 'The :attribute can only contain letters, spaces, hyphens and apostrophes.' ;
    }
}
