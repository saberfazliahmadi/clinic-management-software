<?php

namespace App\Http\Requests;

use App\Rules\CheckUploadedGuidelineRule;
use App\Services\AI\Tasks\GuidelineWords;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuidelinesStoreRequest extends FormRequest
{
    public function authorize() : bool
    {
        return true;
    }

    public function rules() : array
    {
        return [
            'title'            => [ 'bail' , 'required' , 'string' , 'max:255' , 'not_regex:'.GuidelineWords::SIGNS_THAT_CAN_NOT_BE_SAVED ] ,
            'language'         => [ 'bail' , 'required' , 'string' , Rule::in(array_keys(GuidelineWords::LANGUAGES)) ] ,
            'publication_year' => [ 'bail' , 'required' , 'integer' , 'between:1950,'.now()->year ] ,
            'population'       => [ 'bail' , 'required' , 'string' , Rule::in(array_keys(GuidelineWords::POPULATIONS_OF_GUIDELINE)) ] ,
            'file'             => [ 'bail' , 'required' , 'file' , 'max:'.intdiv(GuidelineWords::MAX_FILE_BYTES , 1024) , new CheckUploadedGuidelineRule ] ,
        ];
    }

    public function messages() : array
    {
        return [ 'title.not_regex' => 'The title has a sign that can not be saved, for example an emoji.' ];
    }
}
