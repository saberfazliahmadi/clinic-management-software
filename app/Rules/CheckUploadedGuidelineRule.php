<?php
namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Http\UploadedFile;

/** The name and the first bytes of the file have to say the same type. The AI service opens the file and checks the rest **/
class CheckUploadedGuidelineRule implements Rule
{
    private const FIRST_BYTES = [ 'pdf' => '%PDF-' , 'docx' => "PK\x03\x04" ] ;

    public function passes($attribute, $value)
    {
        return $value instanceof UploadedFile && self::typeOf($value) !== null ;
    }

    public static function typeOf(UploadedFile $file) : ?string
    {
        $type    = strtolower($file->getClientOriginalExtension()) ;
        $content = $file->getContent() ;

        $is_valid = match ($type)
        {
            'pdf' , 'docx' => str_starts_with($content , self::FIRST_BYTES[$type]) ,
            'txt'          => $content !== '' && !str_contains($content , "\0") && mb_check_encoding($content , 'UTF-8') ,
            default        => false ,
        } ;
        return $is_valid ? $type : null ;
    }

    public function message()
    {
        return 'The :attribute must be a PDF, a Word file (DOCX) or a text file (TXT, saved as UTF-8).' ;
    }
}
