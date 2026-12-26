<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\CheckMobileNumberLengthRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UsersStoreRequest extends FormRequest
{
    public function authorize() : bool
    {
        // The middleware CheckUserIsClinicOwner runs before this
        return true;
    }

    public function rules() : array
    {
        return [
        'name'          => [ 'bail' , 'required' , 'string' , 'max:255' , 'unique:users,name' ] ,
        'email'         => [ 'bail' , 'required' , 'string' , 'email' , 'max:255' , 'unique:users,email' ] ,
        'phone'         => [ 'bail' , 'required' , new CheckMobileNumberLengthRule() ] ,
        'level_of_user' => [ 'required' , Rule::in(array_keys(User::levelsOfStaff())) ] ,
        'password'      => [ 'bail' , 'required' , 'string' , 'min:8' , 'confirmed' ] ,
        ];
    }
}
