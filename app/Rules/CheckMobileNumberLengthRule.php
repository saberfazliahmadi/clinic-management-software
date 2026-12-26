<?php
namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

/** Do not use "min" for the length of a number: together with "numeric" it compares the value, so it accepts 9 **/
class CheckMobileNumberLengthRule implements Rule
{
    public function passes($attribute, $value)
    {
        return is_scalar($value) && preg_match('/^\+?[0-9]{8,15}\z/' , (string) $value) === 1 ;
    }

    public function message()
    {
        return 'The :attribute should have 8 to 15 digits, and it can start with a + sign.' ;
    }
}
