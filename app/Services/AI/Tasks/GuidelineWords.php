<?php
namespace App\Services\AI\Tasks;

/** The codes and limits of ai-service/contracts/guideline_v1.json with the words of the pages. Change both together **/
final class GuidelineWords
{
    public const MAX_FILE_BYTES         = 10 * 1024 * 1024 ;
    public const MAX_PAGES              = 40 ;
    public const MAX_ENTRIES            = 500 ;
    public const MAX_LETTERS            = 2000 ;
    public const MAX_LETTERS_OF_SECTION = 250 ;

    // The connection to the database uses three bytes for a sign, and these need four
    public const SIGNS_THAT_CAN_NOT_BE_SAVED = '/[\x{10000}-\x{10FFFF}]/u' ;

    public const FILE_TYPES =
    [
        'pdf'  => 'application/pdf' ,
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ,
        'txt'  => 'text/plain; charset=UTF-8' ,
    ];

    public const PROBLEMS =
    [
        'encrypted'        => 'The file is protected with a password.' ,
        'scan_only'        => 'The file has only pictures of text, for example a scan. This service does not read text in pictures.' ,
        'no_text'          => 'There is no text in the file.' ,
        'unreadable'       => 'The file is damaged or has an unusual format.' ,
        'tracked_changes'  => 'The Word file has tracked changes, so it is not clear which text counts. Accept or reject them in Word and upload the file again.' ,
        'too_large_inside' => 'The Word file is much larger inside than outside, so it was not opened.' ,
        'too_many_pages'   => 'The PDF has more than '.self::MAX_PAGES.' pages. Upload only the chapters that you need.' ,
        'too_slow'         => 'Reading the file took too long. Upload a shorter part of it.' ,
    ];

    public const KINDS =
    [
        'recommendation'   => 'Recommendation' ,
        'contraindication' => 'Contraindication' ,
        'dose'             => 'Dose' ,
        'red_flag'         => 'Red flag' ,
        'info'             => 'Other information' ,
    ];

    // Of a passage
    public const POPULATIONS = [ 'adult' => 'Adults' , 'child' => 'Children' , 'unclear' => 'Not stated' ] ;

    // Of a whole guideline, as the user enters it
    public const POPULATIONS_OF_GUIDELINE = [ 'adult' => 'Adults' , 'child' => 'Children' , 'all' => 'Adults and children' ] ;
    public const LANGUAGES                = [ 'de' => 'German' , 'en' => 'English' ] ;

    public const PARTS_NOT_READ =
    [
        'content_controls' => 'Text in form fields of Word' ,
        'footnotes'        => 'Footnotes and endnotes' ,
        'hidden_text'      => 'Hidden text' ,
        'nested_tables'    => 'Tables inside of tables' ,
        'pictures'         => 'Text in pictures' ,
        'struck_text'      => 'Struck text' ,
        'text_boxes'       => 'Text boxes' ,
    ];
}
