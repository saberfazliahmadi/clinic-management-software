<?php
namespace AppEHR\Http\Requests;

use AppEHR\MessageSender;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Do not add a field for the address or the text of the message, both have to come from the database **/
class SendMessageRequest extends FormRequest
{
    public function authorize() : bool
    {
        return true ;
    }

    public function rules() : array
    {
        return [
            'channel'             => [ 'bail' , 'required' , 'string' , Rule::in(array_keys(MessageSender::CHANNELS)) ] ,
            'include_medications' => 'sometimes|nullable|boolean' ,
        ] ;
    }
}
