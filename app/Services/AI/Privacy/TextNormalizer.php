<?php
namespace App\Services\AI\Privacy;

use Normalizer;

/** One way to write every digit and letter, the same as in ai-service/src/matabe_ai/privacy/redaction.py **/
final class TextNormalizer
{
    private static ?array $characters = null ;

    /** NFC and not NFKC, which would turn 10² into 102 **/
    public static function normalize(#[\SensitiveParameter] string $text) : string
    {
        $normalized = Normalizer::normalize($text , Normalizer::FORM_C) ;
        if( $normalized === false )
        {
            throw new ScrubbingFailedException() ;
        }

        $replaced = preg_replace('/(?<=[0-9])[\x{200C}\x{200D}]+(?=[0-9])/u' , '' , strtr($normalized , self::characters())) ;
        return $replaced ?? throw new ScrubbingFailedException() ;
    }

    private static function characters() : array
    {
        if( self::$characters === null )
        {
            $characters = [ "\u{064A}" => 'ی' , "\u{0649}" => 'ی' , "\u{0643}" => 'ک' ] ;
            foreach (range(0 , 9) as $digit)
            {
                $characters[mb_chr(0x06F0 + $digit)] = (string) $digit ;
                $characters[mb_chr(0x0660 + $digit)] = (string) $digit ;
            }
            // Full-width forms of ASCII
            foreach (range(0xFF01 , 0xFF5E) as $code)
            {
                $characters[mb_chr($code)] = chr($code - 0xFEE0) ;
            }
            foreach ([ 0x00A0 , ...range(0x2000 , 0x200A) , 0x202F , 0x205F , 0x3000 ] as $space)
            {
                $characters[mb_chr($space)] = ' ' ;
            }
            foreach ([ 0x2010 , 0x2011 , 0x2012 , 0x2013 , 0x2212 ] as $dash)
            {
                $characters[mb_chr($dash)] = '-' ;
            }
            // Control and invisible signs (not tab and line break), the long line of Arabic letters and the signs for vowels
            foreach ([ ...range(0x00 , 0x08) , 0x0B , 0x0C , ...range(0x0E , 0x1F) , 0x7F , 0x00AD , 0x0640 , 0x200B , 0x200E , 0x200F , 0xFEFF , ...range(0x064B , 0x0652) , ...range(0x202A , 0x202E) , ...range(0x2060 , 0x2069) ] as $removed)
            {
                $characters[mb_chr($removed)] = '' ;
            }
            self::$characters = $characters ;
        }
        return self::$characters ;
    }
}
