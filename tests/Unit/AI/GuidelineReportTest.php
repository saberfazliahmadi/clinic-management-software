<?php
namespace Tests\Unit\AI;

use App\Services\AI\Privacy\GuidelineIndex;
use App\Services\AI\Privacy\GuidelineQuestion;
use App\Services\AI\Results\GuidelineReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The contract files are also read by the tests of the AI service, so both sides agree on them.
 */
class GuidelineReportTest extends TestCase
{
    private static function contract(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__ , 3).'/ai-service/contracts/'.$name) , true , 512 , JSON_THROW_ON_ERROR);
    }

    private static function index(): GuidelineIndex
    {
        return GuidelineIndex::of(array_map(static fn (array $entry) => array_diff_key($entry , [ 'sha256' => '' ]) , self::contract('guideline_ask_answer_v1.json')['entries']));
    }

    /** The first question finds two passages of different years **/
    private static function answer(int $number = 0): array
    {
        $steps = [ [ 'name' => 'search' , 'status' => 'ok' , 'duration_ms' => 0.1 , 'details' => [ 'passages' => 2 ] ] ];

        return [ 'result' => self::contract('guideline_ask_answer_v1.json')['answers'][$number]['result'] , 'trace' => [ 'steps' => $steps ] ];
    }

    private static function question(int $number = 0): string
    {
        return self::contract('guideline_ask_answer_v1.json')['answers'][$number]['question'];
    }

    public function test_the_codes_and_limits_are_those_of_the_contract()
    {
        $contract = self::contract('guideline_ask_v1.json');

        $this->assertSame($contract['outcomes'] , GuidelineReport::OUTCOMES);
        $this->assertSame($contract['stages'] , array_keys(GuidelineReport::STAGES));
        $this->assertSame($contract['features'] , array_keys(GuidelineReport::FEATURES));
        $this->assertSame([ $contract['max_passages'] , $contract['max_candidates'] ] , [ GuidelineReport::MAX_PASSAGES , GuidelineReport::MAX_CANDIDATES ]);
        $this->assertSame([ $contract['max_entries'] , $contract['max_letters'] ] , [ GuidelineIndex::MAX_ENTRIES , GuidelineIndex::MAX_LETTERS ]);
        // A placeholder can be longer than what it replaces
        $this->assertLessThan($contract['max_question_letters'] * 0.7 , GuidelineQuestion::MAX_LETTERS);
    }

    public function test_the_hashes_and_the_version_are_those_of_the_contract()
    {
        $contract = self::contract('guideline_ask_v1.json');
        foreach ( $contract['hashes'] as $example )
        {
            $this->assertSame($example['sha256'] , GuidelineIndex::hashOf($example['entry']) , $example['about']);
        }

        $first  = [ 'id' => 12 ] + $contract['hashes'][0]['entry'];
        $second = [ 'id' => 3 ] + $contract['hashes'][1]['entry'];
        $this->assertSame($contract['version']['sha256'] , GuidelineIndex::of([ $first , $second ])->version());
        $this->assertSame($contract['version']['sha256'] , GuidelineIndex::of([ $second , $first ])->version());
        $this->assertSame(self::contract('guideline_ask_answer_v1.json')['index_version'] , self::index()->version());
    }

    public function test_the_index_is_sent_as_the_service_expects_it()
    {
        $contract = self::contract('guideline_ask_answer_v1.json');

        $this->assertEquals([ 'version' => $contract['index_version'] , 'entries' => $contract['entries'] ] , self::index()->toArray());
    }

    public static function realAnswers(): array
    {
        return array_map(static fn ($number) => [ $number ] , array_keys(self::contract('guideline_ask_answer_v1.json')['answers']));
    }

    #[DataProvider('realAnswers')]
    public function test_a_real_answer_is_accepted_whole(int $number)
    {
        $answer = self::answer($number);

        $report = GuidelineReport::of($answer , self::index() , self::question($number));

        $this->assertSame($answer['result']['outcome'] , $report['outcome']);
        $this->assertSame(array_column($answer['result']['passages'] , 'id') , array_column($report['passages'] , 'id'));
        $this->assertSame($answer['result']['retrieval'] , $report['retrieval']);
        $this->assertSame($answer['trace']['steps'] , $report['steps']);
    }

    public function test_a_missing_index_is_an_answer_too()
    {
        $answer = [ 'result' => [ 'outcome' => 'index_missing' , 'index_version' => self::index()->version() , 'passages' => [] , 'retrieval' => null ] ] + self::answer();

        $this->assertSame('index_missing' , GuidelineReport::of($answer , self::index() , 'x')['outcome']);
    }

    public static function wrongAnswers(): array
    {
        return [
            'no result'                          => [ static function (array &$r) { $r = null; } ] ,
            'unknown outcome'                    => [ static function (array &$r) { $r['outcome'] = 'answered'; } ] ,
            'another version'                    => [ static function (array &$r) { $r['index_version'] = str_repeat('0' , 64); } ] ,
            'passage that was not sent'          => [ static function (array &$r) { $r['passages'][0]['id'] = 999; $r['retrieval']['stages'][4]['hits'][0]['id'] = 999; } ] ,
            'id as a text'                       => [ static function (array &$r) { $r['passages'][0]['id'] = '101'; } ] ,
            'hash of another passage'            => [ static function (array &$r) { $r['passages'][0]['sha256'] = $r['passages'][1]['sha256']; } ] ,
            'passage without a hash'             => [ static function (array &$r) { unset($r['passages'][0]['sha256']); } ] ,
            'the same passage twice'             => [ static function (array &$r) { $r['passages'][1] = $r['passages'][0]; $r['retrieval']['stages'][4]['hits'][1]['id'] = 101; } ] ,
            'found, but nothing there'           => [ static function (array &$r) { $r['passages'] = []; $r['retrieval']['stages'][4]['hits'] = []; } ] ,
            'nothing found, but passages there'  => [ static function (array &$r) { $r['outcome'] = 'nothing_found'; } ] ,
            'missing index with passages'        => [ static function (array &$r) { $r['outcome'] = 'index_missing'; } ] ,
            'more passages than allowed'         => [ static function (array &$r) { $r['passages'] = array_fill(0 , 6 , $r['passages'][0]); } ] ,
            'score above 1'                      => [ static function (array &$r) { $r['passages'][0]['score'] = 1.2; } ] ,
            'worse passage first'                => [ static function (array &$r) { $r['passages'][1]['score'] = 0.99; $r['retrieval']['stages'][4]['hits'][1]['score'] = 0.99; $r['passages'][0]['score'] = 0.5; $r['retrieval']['stages'][4]['hits'][0]['score'] = 0.5; } ] ,
            'other score than in the trace'      => [ static function (array &$r) { $r['passages'][0]['score'] = 0.9999; } ] ,
            'text instead of a number'           => [ static function (array &$r) { $r['passages'][0]['features']['words'] = 'Take 400 mg'; } ] ,
            'unknown feature'                    => [ static function (array &$r) { $r['passages'][0]['features']['Take 400 mg'] = 1; } ] ,
            'missing feature'                    => [ static function (array &$r) { unset($r['passages'][0]['features']['words']); } ] ,
            'text that nobody asked for'         => [ static function (array &$r) { $r['passages'][0]['text'] = 'Take 400 mg'; } ] ,
            'an answer in words'                 => [ static function (array &$r) { $r['answer'] = 'Take 400 mg'; } ] ,
            'no trace of the search'             => [ static function (array &$r) { $r['retrieval'] = null; } ] ,
            'concept with a text'                => [ static function (array &$r) { $r['retrieval']['concepts'][0] = 'Take 400 mg'; } ] ,
            'word outside of the question'       => [ static function (array &$r) { $r['retrieval']['unknown_words'] = [ [ 2 , 900 ] ]; } ] ,
            'word that ends before it starts'    => [ static function (array &$r) { $r['retrieval']['unknown_words'] = [ [ 5 , 5 ] ]; } ] ,
            'missing stage'                      => [ static function (array &$r) { array_splice($r['retrieval']['stages'] , 1 , 1); } ] ,
            'stages in another order'            => [ static function (array &$r) { $r['retrieval']['stages'] = array_reverse($r['retrieval']['stages']); } ] ,
            'stage with a gap in its places'     => [ static function (array &$r) { $r['retrieval']['stages'][0]['hits'][1]['rank'] = 3; } ] ,
            'stage with an unknown passage'      => [ static function (array &$r) { $r['retrieval']['stages'][0]['hits'][0]['id'] = 999; } ] ,
            'stage without a duration'           => [ static function (array &$r) { unset($r['retrieval']['stages'][0]['duration_ms']); } ] ,
            'end that differs from the passages' => [ static function (array &$r) { array_pop($r['retrieval']['stages'][4]['hits']); } ] ,
            'more compounds than words'          => [ static function (array &$r) { $r['retrieval']['compounds'] = 99; } ] ,
            'reranker with a text'               => [ static function (array &$r) { $r['retrieval']['reranker'] = 'Take 400 mg'; } ] ,
        ];
    }

    #[DataProvider('wrongAnswers')]
    public function test_an_answer_that_does_not_fit_is_not_used_at_all(callable $change)
    {
        $answer = self::answer();
        $change($answer['result']);

        $this->assertNull(GuidelineReport::of($answer , self::index() , self::question()));
    }

    public function test_an_audit_trace_with_a_text_is_refused()
    {
        $answer = self::answer();
        $answer['trace']['steps'][0]['details']['note'] = 'Take 400 mg';

        $this->assertNull(GuidelineReport::of($answer , self::index() , self::question()));
    }

    public function test_the_list_of_a_real_embedding_model_is_accepted()
    {
        $answer = self::answer();
        array_splice($answer['result']['retrieval']['stages'] , 2 , 0 , [ [ 'name' => 'embeddings' ] + $answer['result']['retrieval']['stages'][1] ]);

        $this->assertNotNull(GuidelineReport::of($answer , self::index() , self::question()));
    }
}
