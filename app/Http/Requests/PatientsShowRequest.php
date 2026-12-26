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
        $suggestion = "\nSuggestion: You can search based on the patient's mobile number,\nwhich should be more than 2 letters\nPlease re-enter the correct type of information and press the Search button again" ;
        return [
            'search_text.required'  => 'The word you entered to search for patient should be more than 2 letter'.$suggestion,
            'search_text.min'       => 'The word you entered to search for patient should be more than 2 letter'.$suggestion,
            'search_text.regex'     => 'The word you entered to search for patient can only contain letters, numbers, spaces, hyphens and apostrophes'.$suggestion,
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
