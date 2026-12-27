<?php
namespace App\Services\AI\Privacy;

/** Removes personal data from a text before it leaves the application: the known data of the patient and everything that
 looks like a contact, a number of a person or a full date. The year of a date and all doses stay.
 The names of other people in a text can not be found this way, so this is no promise that a text is anonymous.
 The patterns are the same as in ai-service/src/matabe_ai/privacy/redaction.py, and both sides check
 ai-service/contracts/redaction_v1.json **/
final class PhiScrubber
{
    private const YEAR         = '(?:1[2-9][0-9]{2}|20[0-9]{2})' ;
    private const DAY          = '(?:3[01]|[12][0-9]|0?[1-9])' ;
    private const MONTH        = '(?:1[0-2]|0?[1-9])' ;
    private const ORDINAL      = '(?:st|nd|rd|th)?' ;
    private const MONTH_SUFFIX = '(?:[ \x{200C}]?ماه)?' ;
    private const NOT_IN_NUMBER = '(?<![0-9])(?<![0-9][.\/\-])' ;
    private const MONTH_NAME   = '(?:January|February|March|April|May|June|July|August|September|October|November|December'
        .'|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sept|Sep|Oct|Nov|Dec'
        .'|Januar|Jänner|Februar|März|Maerz|Mrz|Mai|Juni|Juli|Oktober|Okt|Dezember|Dez'
        .'|فروردین|اردیبهشت|خرداد|تیر|مرداد|شهریور|مهر|آبان|آذر|دی|بهمن|اسفند'
        .'|ژانویه|فوریه|مارس|آوریل|مه|می|ژوئن|ژوئیه|جولای|اوت|آگوست|سپتامبر|اکتبر|نوامبر|دسامبر)' ;
    // A number with a unit behind it is a dose or a duration and not the end of a phone number
    private const NO_UNIT      = '(?![0-9])(?! ?(?:%|(?:mg|mcg|[µμ]g|g|kg|ml|mmol|IE|IU|Einheiten|Tabletten?|Tage?|Wochen?|Monate?'
        .'|tablets?|units?|days?|weeks?|months?|hours?|h|x'
        .'|میلی|گرم|واحد|قرص|عدد|روز|هفته|ماه|ساعت|بار)(?![^\W\d_])))' ;
    private const PHONE_LABEL  = '(?:(?:telephone|phone|mobile|cell|fax)(?: (?:number|no))?(?: is)?|(?:telefon|handy|mobil|fax)(?:nummer|nr)?|tel'
        .'|whatsapp|تلفن(?: همراه| ثابت)?|موبایل|شماره تماس|شماره همراه)' ;
    private const NEXT_DIGITS  = '(?:[ \-\/]{1,3}|\.)[0-9]{2,8}'.self::NO_UNIT ;
    private const FIVE_DIGITS  = '(?=(?:[ \-\/().]{0,3}[0-9]){5})' ;
    private const EIGHT_DIGITS = '(?=(?:[ \-\/().]{0,3}[0-9]){8})' ;
    private const TEN_DIGITS   = '(?=(?:[ \-\/().]{0,3}[0-9]){10})' ;

    // The known data of the patient comes after these two, so that a name inside of an address does not break the address
    private const FIRST_PATTERNS =
    [
        [ 'EMAIL' , '/(?<![^\s@<>"\',;:()\[\]])[^\s@<>"\',;:()\[\]]+@[^\s@<>"\',;:()\[\]]+\.[^\s@<>"\',;:()\[\]]{2,}/iu' ] ,
        [ 'URL'   , '/(?:https?:\/\/|www\.)[^\s<>"\'\[\]]+/iu' ] ,
    ];

    // The order matters: a date or a bank account would otherwise be taken for a phone number
    private const PATTERNS =
    [
        [ 'IBAN'  , '/(?<![A-Z0-9])[A-Z]{2}[0-9]{2}(?:[ \-]?[0-9]{4}){4,5}(?:[ \-]?[0-9]{1,4})?(?![A-Z0-9])/iu' ] ,
        [ 'DATE'  , '/(?<![0-9])(?<year>'.self::YEAR.')([.\/\-])'.self::MONTH.'\2'.self::DAY.'(?![0-9])/iu' ] ,
        [ 'DATE'  , '/'.self::NOT_IN_NUMBER.self::DAY.'([.\/\-])'.self::MONTH.'\1(?<year>'.self::YEAR.'|[0-9]{2})(?![0-9])/iu' ] ,
        [ 'DATE'  , '/'.self::NOT_IN_NUMBER.self::MONTH.'\/'.self::DAY.'\/(?<year>'.self::YEAR.'|[0-9]{2})(?![0-9])/iu' ] ,
        [ 'DATE'  , '/(?<![0-9])'.self::DAY.self::ORDINAL.'\.? {1,3}(?:of )?'.self::MONTH_NAME.self::MONTH_SUFFIX.'\.?,? {1,3}(?<year>'.self::YEAR.')(?![0-9])/iu' ] ,
        [ 'DATE'  , '/(?<!\w)'.self::MONTH_NAME.'\.? {1,3}'.self::DAY.self::ORDINAL.',? {1,3}(?<year>'.self::YEAR.')(?![0-9])/iu' ] ,
        [ 'ID'    , '/(?<![0-9])[0-9]{4}(?:[ \-]?[0-9]{4}){3}(?![0-9])/iu' ] ,
        [ 'ID'    , '/(?<![0-9])(?:[0-9]{3}-[0-9]{6}-[0-9]|[0-9]{3}-[0-9]{2}-[0-9]{4})(?![0-9])/iu' ] ,
        [ 'ID'    , '/(?<![A-Z0-9])[A-Z][0-9]{9}(?![A-Z0-9])/iu' ] ,
        [ 'PHONE' , '/(?<!\w)(?<label>'.self::PHONE_LABEL.'[.:#]{0,2} {0,3})'.self::FIVE_DIGITS.'\+?\(?[0-9]{2,15}\)?(?:'.self::NEXT_DIGITS.'){0,5}(?![0-9])/iu' ] ,
        [ 'PHONE' , '/(?<![0-9A-Z+])(?:\+'.self::EIGHT_DIGITS.'|00'.self::TEN_DIGITS.')[1-9][0-9]{0,14}(?: ?\(0\) ?[0-9]{1,8})?(?:'.self::NEXT_DIGITS.'){0,6}(?![0-9])/iu' ] ,
        [ 'PHONE' , '/(?<![0-9])0[ \-]?9(?:[ \-]?[0-9]){9}(?![0-9])/iu' ] ,
        [ 'PHONE' , '/(?<![0-9A-Z.,])'.self::EIGHT_DIGITS.'\(?0[1-9][0-9]{1,4}\)?(?:'.self::NEXT_DIGITS.'){1,4}(?![0-9])/iu' ] ,
        [ 'PHONE' , '/(?<![0-9A-Z.,])0[1-9][0-9]{6,12}(?![0-9])/iu' ] ,
        [ 'PHONE' , '/(?<![0-9])(?:\([2-9][0-9]{2}\) ?[0-9]{3}[\-. ]?[0-9]{4}|[2-9][0-9]{2}([\-.])[0-9]{3}\1[0-9]{4})(?![0-9])/iu' ] ,
        [ 'ID'    , '/(?<![0-9])(?<![0-9][.,])[0-9]{10,}(?![0-9])/iu' ] ,
    ];

    /** @var array<int , array{string , string}> **/
    private array $patterns ;

    public function __construct(PatientIdentifiers $identifiers)
    {
        $this->patterns = [ ...self::FIRST_PATTERNS , ...IdentifierPatterns::of($identifiers) , ...self::PATTERNS ] ;
    }

    public function __debugInfo() : array
    {
        return [] ;
    }

    /** @return array{text: string , counts: array<string , int>} **/
    public function scrub(#[\SensitiveParameter] string $text) : array
    {
        $counts = [] ;
        $text   = TextNormalizer::normalize($text) ;
        foreach ($this->patterns as [ $kind , $pattern ])
        {
            $text = preg_replace_callback($pattern , static function (array $match) use ($kind)
            {
                $year = $match['year'] ?? '' ;
                return ($match['label'] ?? '').'['.$kind.(strlen($year) === 4 ? ':'.$year : '').']' ;
            } , $text , -1 , $count) ;
            if( $text === null )
            {
                // Without this check a text that is too difficult for the pattern would become an empty text
                throw new ScrubbingFailedException() ;
            }
            $count === 0 ?: $counts[$kind] = ($counts[$kind] ?? 0) + $count ;
        }
        return [ 'text' => $text , 'counts' => $counts ] ;
    }
}
