<?php
namespace Tests\Unit\AI;

use App\Services\AI\Privacy\GuidelineIndex;
use App\Services\AI\Privacy\GuidelineQuestion;
use App\Services\AI\Results\GuidelineDecision;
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
        $this->assertSame([ $contract['dispositions'] , $contract['patients'] ] , [ GuidelineDecision::DISPOSITIONS , GuidelineDecision::PATIENTS ]);
        $this->assertSame([ $contract['red_flags'] , $contract['conflicts'] ] , [ array_keys(GuidelineDecision::RED_FLAGS) , array_keys(GuidelineDecision::CONFLICTS) ]);
        $this->assertEqualsCanonicalizing($contract['reasons'] , [ ...array_keys(GuidelineDecision::REASONS) , ...array_keys(GuidelineDecision::DOUBTS) ]);
        $this->assertSame([ $contract['max_sentences'] , $contract['max_sentence_letters'] ] , [ GuidelineDecision::MAX_SENTENCES , GuidelineDecision::MAX_LETTERS_OF_SENTENCE ]);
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
        $this->assertSame($answer['result']['decision'] , $report['decision']);
        $this->assertSame($answer['trace']['steps'] , $report['steps']);
    }

    public function test_a_missing_index_is_an_answer_too()
    {
        $answer = [ 'result' => [ 'outcome' => 'index_missing' , 'index_version' => self::index()->version() , 'passages' => [] , 'retrieval' => null , 'decision' => null ] ] + self::answer();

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
            'no decision'                        => [ static function (array &$r) { $r['decision'] = null; } ] ,
            'a missing part of the decision'     => [ static function (array &$r) { unset($r['decision']['left_out']); } ] ,
            'an unknown part of the decision'    => [ static function (array &$r) { $r['decision']['advice'] = 'Take 400 mg'; } ] ,
            'unknown disposition'                => [ static function (array &$r) { $r['decision']['disposition'] = 'SAFE'; } ] ,
            'hidden contradiction'               => [ static function (array &$r) { $r['decision']['disposition'] = 'SERVE_VERIFIED'; $r['decision']['reasons'] = [ 'passages_quoted' ]; } ] ,
            'contradiction without a proof'      => [ static function (array &$r) { $r['decision']['conflicts'] = []; } ] ,
            'reason that does not fit'           => [ static function (array &$r) { $r['decision']['reasons'] = [ 'passages_quoted' ]; } ] ,
            'reason with a text'                 => [ static function (array &$r) { $r['decision']['reasons'][] = 'Take 400 mg'; } ] ,
            'doubt without a written answer'     => [ static function (array &$r) { $r['decision']['reasons'] = [ 'ungrounded' ]; } ] ,
            'emergency that is not one'          => [ static function (array &$r) { $r['decision']['red_flags'] = [ 'chest_pain' ]; } ] ,
            'unknown red flag'                   => [ static function (array &$r) { $r['decision']['red_flags'] = [ 'Take 400 mg' ]; } ] ,
            'unknown patients'                   => [ static function (array &$r) { $r['decision']['patients'] = 'everybody'; } ] ,
            'adults passages for a child'        => [ static function (array &$r) { $r['decision']['patients'] = 'child'; } ] ,
            'negative number of passages'        => [ static function (array &$r) { $r['decision']['left_out']['other_patients'] = -1; } ] ,
            'contradiction with a hidden passage' => [ static function (array &$r) { $r['decision']['conflicts'][0]['second'] = 103; } ] ,
            'contradiction with itself'          => [ static function (array &$r) { $r['decision']['conflicts'][0]['second'] = $r['decision']['conflicts'][0]['first']; } ] ,
            'older passage first'                => [ static function (array &$r) { $c = &$r['decision']['conflicts'][0]; [ $c['first'] , $c['second'] ] = [ $c['second'] , $c['first'] ]; } ] ,
            'the same contradiction twice'       => [ static function (array &$r) { $r['decision']['conflicts'][] = $r['decision']['conflicts'][0]; } ] ,
            'unknown kind of contradiction'      => [ static function (array &$r) { $r['decision']['conflicts'][0]['kind'] = 'Take 400 mg'; } ] ,
            'written answer to a contradiction'  => [ static function (array &$r) { $r['decision']['answer'] = [ [ 'text' => 'Die Dosis beträgt 20 mg.' , 'passage' => 101 ] ]; $r['decision']['check'] = [ 'score' => 1.0 , 'order_difference' => 0.0 ]; } ] ,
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

    private static function answerWithModel(int $number = 0): array
    {
        $example = self::contract('guideline_ask_answer_v1.json')['answers_with_model'][$number];

        return [ [ 'result' => $example['result'] ] + self::answer() , $example['question'] ];
    }

    public function test_the_real_answers_with_a_model_are_accepted()
    {
        [ $answer , $question ] = self::answerWithModel();
        $this->assertSame([ [ 'text' => 'Der Blutdruck soll nach zwei Wochen kontrolliert werden.' , 'passage' => 104 ] ] , GuidelineReport::of($answer , self::index() , $question)['decision']['answer']);

        // The wrong text of the model does not even leave the service
        [ $answer , $question ] = self::answerWithModel(1);
        $report = GuidelineReport::of($answer , self::index() , $question);
        $this->assertSame([ 'ESCALATE' , [ 'ungrounded' ] , null ] , [ $report['decision']['disposition'] , $report['decision']['reasons'] , $report['decision']['answer'] ]);
    }

    public static function wrongWrittenAnswers(): array
    {
        return [
            'passage that is not shown' => [ static function (array &$d) { $d['answer'][0]['passage'] = 101; } ] ,
            'number that is not there'  => [ static function (array &$d) { $d['answer'][0]['text'] = 'Der Blutdruck soll nach 4 Wochen kontrolliert werden.'; } ] ,
            'link'                      => [ static function (array &$d) { $d['answer'][0]['text'] = 'Der Blutdruck: https://evil.example'; } ] ,
            'web address'               => [ static function (array &$d) { $d['answer'][0]['text'] = 'Der Blutdruck: www.evil.example'; } ] ,
            'invisible sign'            => [ static function (array &$d) { $d['answer'][0]['text'] = "Der Blut\u{200B}druck"; } ] ,
            'too long'                  => [ static function (array &$d) { $d['answer'][0]['text'] = str_repeat('a' , 401); } ] ,
            'no text'                   => [ static function (array &$d) { $d['answer'][0]['text'] = 20; } ] ,
            'empty'                     => [ static function (array &$d) { $d['answer'] = []; } ] ,
            'too many sentences'        => [ static function (array &$d) { $d['answer'] = array_fill(0 , 6 , $d['answer'][0]); } ] ,
            'unknown field'             => [ static function (array &$d) { $d['answer'][0]['note'] = 'x'; } ] ,
            'without a check'           => [ static function (array &$d) { $d['check'] = null; } ] ,
            'wrong check'               => [ static function (array &$d) { $d['check']['score'] = 2; } ] ,
            'without its reason'        => [ static function (array &$d) { $d['reasons'] = [ 'passages_quoted' ]; } ] ,
            'reason without an answer'  => [ static function (array &$d) { $d['answer'] = null; } ] ,
            'answer although in doubt'  => [ static function (array &$d) { $d['disposition'] = 'ESCALATE'; $d['reasons'] = [ 'ungrounded' ]; } ] ,
        ];
    }

    #[DataProvider('wrongWrittenAnswers')]
    public function test_a_written_answer_that_does_not_fit_is_not_used(callable $change)
    {
        [ $answer , $question ] = self::answerWithModel();
        $change($answer['result']['decision']);

        $this->assertNull(GuidelineReport::of($answer , self::index() , $question));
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
