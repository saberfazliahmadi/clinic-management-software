<?php

namespace App\Http\Requests;

use App\Services\AI\Tasks\GuidelineWords;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuidelineReviewRequest extends FormRequest
{
    public function authorize() : bool
    {
        // The model looks for the passage only in the clinic of the user
        return true;
    }

    protected function prepareForValidation() : void
    {
        // Browsers send "\r\n" for a new line, which would count as a change of the text
        if( is_string($this->text) )
        {
            $this->merge([ 'text' => str_replace("\r\n" , "\n" , $this->text) ]);
        }
    }

    public function rules() : array
    {
        // Says which text the doctor saw
        $rules = [ 'review_round' => [ 'bail' , 'required' , 'integer' , 'min:1' ] ];
        if( $this->routeIs('guidelines.entries.refine') )
        {
            $rules['text']       = [ 'bail' , 'required' , 'string' , 'max:'.GuidelineWords::MAX_LETTERS , 'not_regex:'.GuidelineWords::SIGNS_THAT_CAN_NOT_BE_SAVED ];
            $rules['kind']       = [ 'bail' , 'required' , 'string' , Rule::in(array_keys(GuidelineWords::KINDS)) ];
            $rules['population'] = [ 'bail' , 'required' , 'string' , Rule::in(array_keys(GuidelineWords::POPULATIONS)) ];
        }
        return $rules;
    }

    public function messages() : array
    {
        return [ 'text.not_regex' => 'The text has a sign that can not be saved, for example an emoji.' ];
    }
}
