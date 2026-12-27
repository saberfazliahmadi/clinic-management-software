<?php
namespace App\Services\AI\Privacy;

use Normalizer;

/** Turns the known data of a patient into patterns that also find its other spellings **/
final class IdentifierPatterns
{
    private const NO_LETTER_BEFORE = '(?<![\p{L}\p{M}\p{N}])' ;
    private const NO_LETTER_AFTER  = '(?![\p{L}\p{M}\p{N}])' ;
    private const WORD_SEPARATOR   = '[\s\x{200C}\-]' ;
    private const DIGIT_SEPARATOR  = '[ \-\/().]{0,3}' ;

    // Both spellings of the same German letter. The first list is for a saved umlaut, which is often typed without its dots
    private const SPELLINGS =
    [
        'ä' => '(?:ä|ae|a)' , 'ö' => '(?:ö|oe|o)' , 'ü' => '(?:ü|ue|u)' , 'ß' => '(?:ß|ss)' ,
        'ae' => '(?:ae|ä)'  , 'oe' => '(?:oe|ö)'  , 'ue' => '(?:ue|ü)'  , 'ss' => '(?:ss|ß)' ,
    ];

    /** @return array<int , array{string , string}> the kind and the pattern, in the order in which they are used **/
    public static function of(PatientIdentifiers $identifiers) : array
    {
        $patterns = [] ;
        $add      = static function (string $kind , ?string $pattern) use (&$patterns)
        {
            $pattern === null ?: $patterns[] = [ $kind , '/'.$pattern.'/iu' ] ;
        } ;

        $add('EMAIL'   , self::email(self::clean($identifiers->email))) ;
        $add('ADDRESS' , self::address(self::clean($identifiers->address))) ;
        $add('NAME'    , self::names([ self::clean($identifiers->first_name) , self::clean($identifiers->last_name) ])) ;
        $add('PHONE'   , self::phoneNumber(self::clean($identifiers->mobile_number))) ;
        $add('PHONE'   , self::phoneNumber(self::clean($identifiers->phone_number))) ;
        $add('ID'      , self::id(self::clean($identifiers->national_number))) ;
        $add('ID'      , self::id(self::clean($identifiers->external_id))) ;
        return $patterns ;
    }

    private static function clean(?string $value) : string
    {
        return trim(TextNormalizer::normalize((string) $value)) ;
    }

    private static function email(string $email) : ?string
    {
        return $email === '' ? null : self::NO_LETTER_BEFORE.preg_quote($email , '/').self::NO_LETTER_AFTER ;
    }

    /** The first and the last name, and every part of them with at least three letters. Smaller parts such as "de" are words **/
    private static function names(array $names) : ?string
    {
        $alternatives = [] ;
        foreach (array_filter($names , static fn ($name) => self::countLetters($name) > 0) as $name)
        {
            $parts = self::split('/'.self::WORD_SEPARATOR.'+/u' , $name) ;
            foreach ([ $name , ...array_filter($parts , static fn ($part) => self::countLetters($part) >= 3) ] as $value)
            {
                $alternatives[self::name($value)] = mb_strlen($value) ;
            }
        }
        if( $alternatives === [] )
        {
            return null ;
        }

        arsort($alternatives) ;
        $name = '(?:'.implode('|' , array_keys($alternatives)).')'.self::NO_LETTER_AFTER ;
        return self::NO_LETTER_BEFORE.$name.'(?:'.self::WORD_SEPARATOR.'{1,3}'.$name.')*' ;
    }

    private static function name(string $name) : string
    {
        $words = self::split('/'.self::WORD_SEPARATOR.'+/u' , $name) ;
        if( self::countLetters($name) <= 2 )
        {
            // "An" and "Li" are names, "an" and "li" are not
            return '(?-i:'.implode(self::WORD_SEPARATOR.'{0,3}' , array_map(static fn ($word) => preg_quote($word , '/') , $words)).')' ;
        }

        $is_persian = self::checked(preg_match('/\p{Arabic}/u' , $name)) === 1 ;
        // "علیرضا" is also written "علی رضا" and with a half-space
        $separator  = $is_persian && self::countLetters($name) >= 5 ? self::WORD_SEPARATOR.'?' : '' ;
        $pattern    = implode(self::WORD_SEPARATOR.'{0,3}' , array_map(static fn ($word) => self::spellingsOf($word , $separator) , $words)) ;
        // German genitive: "Zimmermanns Allergie"
        return $is_persian ? $pattern : $pattern.'s?' ;
    }

    private static function address(string $address) : ?string
    {
        $segments = self::split('/[,،;\r\n]+/u' , $address) ;
        $values   = array_filter([ $address , ...$segments ] , static fn ($value) => self::countLetters($value) >= 5) ;
        if( $values === [] )
        {
            return null ;
        }

        usort($values , static fn ($first , $second) => mb_strlen($second) <=> mb_strlen($first)) ;
        $patterns = array_map(static function ($value)
        {
            $words = self::split('/[^\p{L}\p{M}\p{N}]+/u' , $value) ;
            return implode('[^\p{L}\p{M}\p{N}]{1,4}' , array_map(static fn ($word) => self::spellingsOf($word) , $words)) ;
        } , array_unique($values)) ;
        return self::NO_LETTER_BEFORE.'(?:'.implode('|' , $patterns).')'.self::NO_LETTER_AFTER ;
    }

    /** The last eight digits are the number itself. The digits before them, the zero and the country are often left out **/
    private static function phoneNumber(string $number) : ?string
    {
        $digits = ltrim(self::checked(preg_replace('/[^0-9]/' , '' , $number)) , '0') ;
        if( strlen($digits) < 6 )
        {
            return null ;
        }

        // Longer numbers start with the code of a country, whose length is not known
        $digits  = substr($digits , -10) ;
        $length  = strlen($digits) === 10 ? 8 : min(7 , strlen($digits)) ;
        $flexible = static fn ($part) => implode(self::DIGIT_SEPARATOR , str_split($part)) ;
        $code    = substr($digits , 0 , -$length) ;
        return '(?<![0-9])(?:(?:\+|00)[0-9]{1,3}'.self::DIGIT_SEPARATOR.')?\(?(?:0'.self::DIGIT_SEPARATOR.')?'
            .($code === '' ? '' : '(?:'.$flexible($code).self::DIGIT_SEPARATOR.')?')
            .$flexible(substr($digits , -$length)).'(?![0-9])' ;
    }

    private static function id(string $id) : ?string
    {
        $characters = self::split('/[^\p{L}\p{N}]*/u' , $id) ;
        return count($characters) < 5 ? null
            : self::NO_LETTER_BEFORE.implode('[ \-\/.]{0,2}' , array_map(static fn ($character) => preg_quote($character , '/') , $characters)).self::NO_LETTER_AFTER ;
    }

    private static function spellingsOf(string $word , string $separator = '') : string
    {
        self::checked(preg_match_all('/ae|oe|ue|ss|./isu' , $word , $letters)) ;
        return implode($separator , array_map(static function ($letter)
        {
            $lower_letter = mb_strtolower($letter) ;
            if( isset(self::SPELLINGS[$lower_letter]) )
            {
                return self::SPELLINGS[$lower_letter] ;
            }
            if( self::checked(preg_match('/[\'’‘ʼ`´]/u' , $letter)) )
            {
                return '[\'’‘ʼ`´]?' ;
            }

            // "José" is also typed "Jose"
            $base_letter = Normalizer::normalize($letter , Normalizer::FORM_D)[0] ;
            return ctype_alpha($base_letter) && $base_letter !== $letter ? '(?:'.$letter.'|'.$base_letter.')' : preg_quote($letter , '/') ;
        } , $letters[0])) ;
    }

    private static function countLetters(string $text) : int
    {
        return self::checked(preg_match_all('/[\p{L}\p{N}]/u' , $text)) ;
    }

    private static function split(string $pattern , string $text) : array
    {
        return self::checked(preg_split($pattern , $text , -1 , PREG_SPLIT_NO_EMPTY)) ;
    }

    /** PHP returns false or null when a pattern fails. Without this check the scrubber would work without this value **/
    private static function checked(mixed $result) : mixed
    {
        return $result === false || $result === null ? throw new ScrubbingFailedException() : $result ;
    }
}
