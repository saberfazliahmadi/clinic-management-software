<?php
namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PatientsShowRequest extends FormRequest
{
    public function authorize() : bool
    {
        return true;
    }

    public function rules() : array
    {
        return [
            // The characters of a patient name (see CheckPatientNameRule) and numbers
            'search_text' => [ 'required' , 'min:2' , 'regex:/^(?=.*[\pL\pN])[\pL\pM\pN\x{200C} \'\-]+\z/u' ]
        ];
    }

    public function messages()
    {
        return [
            'search_text.required'  => '<span style="color:blue;" >The word you entered to search for patient should be more than 2 letter</span> <br>Suggestion: You can search based on the patient\'s mobile number,<br> <span style="font-weight:bolder;" > which should be more than 2 letters</span> <br>Please re-enter the correct type of information and press the Search button again',
            'search_text.min'       => '<span style="color:blue;" >The word you entered to search for patient should be more than 2 letter</span> <br>Suggestion: You can search based on the patient\'s mobile number,<br> <span style="font-weight:bolder;" > which should be more than 2 letters</span> <br>Please re-enter the correct type of information and press the Search button again',
            'search_text.regex'     => '<span style="color:blue;" >The word you entered to search for patient can only contain letters, numbers, spaces, hyphens and apostrophes</span> <br>Suggestion: You can search based on the patient\'s mobile number,<br> <span style="font-weight:bolder;" > which should be more than 2 letters</span> <br>Please re-enter the correct type of information and press the Search button again',
        ];
    }

    ///**
    // *  Filters to be applied to the input.
    // *
    // * @return array
    // */
    //public function filters()
    //{
    //    return [
    //        'search_text' => 'trim|lowercase',
    //        'search_text'  => 'trim|capitalize|escape'
    //    ];
    //}
}
