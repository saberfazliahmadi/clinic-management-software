<?php
namespace Tests\Unit\AI;

use App\Services\AI\Results\ExtractionReport;
use App\Services\AI\Tasks\GuidelineWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The contract files are also read by the tests of the AI service, so both sides agree on them.
 */
class ExtractionReportTest extends TestCase
{
    private static function contract(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__ , 3).'/ai-service/contracts/'.$name) , true , 512 , JSON_THROW_ON_ERROR);
    }

    private static function answer(string $name = 'quelvatrin_2025_de.pdf'): array
    {
        $steps = [ [ 'name' => 'read_file' , 'status' => 'ok' , 'duration_ms' => 0.1 , 'details' => [ 'entries' => 12 ] ] ];

        return [ 'result' => self::contract('guideline_answer_v1.json')['results'][$name] , 'trace' => [ 'steps' => $steps ] ];
    }

    public function test_the_words_are_those_of_the_contract()
    {
        $contract = self::contract('guideline_v1.json');

        $this->assertSame($contract['file_types'] , array_keys(GuidelineWords::FILE_TYPES));
        $this->assertSame($contract['problems'] , array_keys(GuidelineWords::PROBLEMS));
        $this->assertSame($contract['kinds'] , array_keys(GuidelineWords::KINDS));
        $this->assertSame($contract['populations'] , array_keys(GuidelineWords::POPULATIONS));
        $this->assertSame($contract['parts_not_read'] , array_keys(GuidelineWords::PARTS_NOT_READ));
        $this->assertSame([ $contract['max_file_bytes'] , $contract['max_pages'] , $contract['max_entries'] , $contract['max_quote_letters'] , $contract['max_section_letters'] ] ,
            [ GuidelineWords::MAX_FILE_BYTES , GuidelineWords::MAX_PAGES , GuidelineWords::MAX_ENTRIES , GuidelineWords::MAX_LETTERS , GuidelineWords::MAX_LETTERS_OF_SECTION ]);
    }

    public static function realAnswers(): array
    {
        return array_map(static function ($name) { return [ $name ]; } , array_keys(self::contract('guideline_answer_v1.json')['results']));
    }

    #[DataProvider('realAnswers')]
    public function test_a_real_answer_is_accepted_whole(string $name)
    {
        $answer = self::answer($name);

        $this->assertSame($answer['result'] , ExtractionReport::of($answer , pathinfo($name , PATHINFO_EXTENSION)));
    }

    public function test_a_real_refusal_is_accepted()
    {
        $refused = self::contract('guideline_answer_v1.json')['refused'];

        $this->assertSame($refused , ExtractionReport::of([ 'result' => $refused ] + self::answer() , 'pdf'));
    }

    public static function changes(): array
    {
        $entry = static function (string $field , mixed $value) { return [ 'result' => [ 'entries' => [ 2 => [ $field => $value ] ] ] ]; };

        return [
            'other outcome'                  => [ [ 'result' => [ 'outcome' => 'done' ] ] ] ,
            'refused with entries'           => [ [ 'result' => [ 'outcome' => 'refused' , 'problem' => 'scan_only' ] ] ] ,
            'extracted with a problem'       => [ [ 'result' => [ 'problem' => 'scan_only' ] ] ] ,
            'no list of entries'             => [ [ 'result' => [ 'entries' => null ] ] ] ,
            'position twice'                 => [ $entry('position' , 2) ] ,
            'quote without text'             => [ $entry('quote' , ' ') ] ,
            'quote that is too long'         => [ $entry('quote' , str_repeat('ä' , 2001)) ] ,
            'quote with an invisible sign'   => [ $entry('quote' , "20\u{202E}mg") ] ,
            'quote with a control character' => [ $entry('quote' , "20\0mg") ] ,
            'quote that can not be saved'    => [ $entry('quote' , "5 \u{1D707}g") ] ,
            'quote that is no text'          => [ $entry('quote' , 20) ] ,
            'unknown kind'                   => [ $entry('kind' , 'advice') ] ,
            'unknown population'             => [ $entry('population' , 'all') ] ,
            'negation that is no yes or no'  => [ $entry('has_negation' , 1) ] ,
            'mark that is no yes or no'      => [ $entry('instruction_like' , 0) ] ,
            'missing mark'                   => [ $entry('instruction_like' , null) ] ,
            'unknown source'                 => [ $entry('source' , 'picture') ] ,
            'section that is too long'       => [ $entry('section' , str_repeat('a' , 251)) ] ,
            'page that does not exist'       => [ $entry('page' , 3) ] ,
            'entry without a page'           => [ $entry('page' , null) ] ,
            'no number of pages'             => [ [ 'result' => [ 'page_count' => null ] ] ] ,
            'too many pages'                 => [ [ 'result' => [ 'page_count' => 41 ] ] ] ,
            'unread page that does not exist' => [ [ 'result' => [ 'pages_not_read' => [ 3 ] ] ] ] ,
            'unread page twice'              => [ [ 'result' => [ 'pages_not_read' => [ 1 , 1 ] ] ] ] ,
            'unknown unread part'            => [ [ 'result' => [ 'parts_not_read' => [ 'charts' ] ] ] ] ,
            'negative count'                 => [ [ 'result' => [ 'sentences_too_long' => -1 ] ] ] ,
            'count as text'                  => [ [ 'result' => [ 'entries_left_out' => '0' ] ] ] ,
            'free text in the trace'         => [ [ 'trace' => [ 'steps' => [ [ 'details' => [ 'entries' => 'Zwölf Sätze' ] ] ] ] ] ] ,
        ];
    }

    #[DataProvider('changes')]
    public function test_an_answer_that_does_not_fit_is_not_used(array $change)
    {
        $this->assertNull(ExtractionReport::of(array_replace_recursive(self::answer() , $change) , 'pdf'));
    }

    public function test_an_unread_part_of_the_file_is_kept()
    {
        $answer = array_replace_recursive(self::answer() , [ 'result' => [ 'pages_not_read' => [ 2 ] , 'parts_not_read' => [ 'pictures' ] , 'entries_left_out' => 3 ] ]);

        $this->assertSame($answer['result'] , ExtractionReport::of($answer , 'pdf'));
    }

    public function test_only_a_pdf_has_pages()
    {
        $this->assertNull(ExtractionReport::of(self::answer() , 'docx'));
        $this->assertNull(ExtractionReport::of(self::answer('quelvatrin_2025_en.txt') , 'pdf'));
    }

    public function test_an_answer_with_too_many_entries_is_not_used()
    {
        $answer = self::answer();
        $answer['result']['entries'] = array_map(static function ($position) use ($answer) { return [ 'position' => $position ] + $answer['result']['entries'][0]; } , range(1 , 501));

        $this->assertNull(ExtractionReport::of($answer , 'pdf'));
    }
}
