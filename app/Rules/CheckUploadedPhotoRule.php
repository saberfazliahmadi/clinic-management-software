<?php
namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

/** The mimes rule looks only at the first bytes of a file. This rule also reads the image header
and refuses a file whose name says that it is something else, such as x-ray.svg or x-ray.php **/
class CheckUploadedPhotoRule implements Rule
{
    public function passes($attribute, $value)
    {
        $type_of_image = @getimagesize($value->getRealPath())[2] ?? null ;

        return in_array($type_of_image , [ IMAGETYPE_JPEG , IMAGETYPE_PNG , IMAGETYPE_GIF ] , true)
            && in_array(strtolower($value->getClientOriginalExtension()) , [ 'jpeg' , 'jpg' , 'jfif' , 'png' , 'gif' ] , true) ;
    }

    public function message()
    {
        return 'The :attribute must be a photo in JPEG, PNG or GIF format.' ;
    }
}
