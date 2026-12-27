<?php
namespace Tests;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * An AI service that answers inside of the test. It has its own copy of the signature on purpose, so that it does not
 * repeat a mistake of the application.
 */
trait FakesAiService
{
    protected const AI_SECRET = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1' ;

    /** @var Request[] */
    protected $ai_requests = [];

    /** @var array|null the passages that the fake service has in its memory */
    protected $ai_index ;

    protected function turnAiOn(array $changes = []): void
    {
        config([ 'services.ai' => $changes + [ 'enabled' => true , 'clinical_checks' => false , 'url' => 'http://127.0.0.1:8100' , 'secret' => self::AI_SECRET , 'key_id' => 'k1' ] ]);
    }

    protected function turnClinicalChecksOn(): void
    {
        $this->turnAiOn([ 'clinical_checks' => true ]);
    }

    /**
     * @param Closure|null $answer gets the request and gives the answer, without it the service works
     */
    protected function fakeAiService(?Closure $answer = null): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($answer)
        {
            // Laravel calls every fake for every request, also for those to other services
            if( !str_starts_with($request->url() , 'http://127.0.0.1:8100/') )
            {
                return null;
            }
            $this->ai_requests[] = $request;
            return $answer ? $answer($request) : $this->signedAnswer($request , $this->contentOfAnswer($request));
        });
    }

    protected function contentOfAnswer(Request $request, array $changes = []): array
    {
        if( str_ends_with($request->url() , '/v1/status') )
        {
            return array_replace_recursive([
                'contract_version' => '1' , 'service_version' => '0.1.0' , 'advisory' => true ,
                'provider' => [ 'name' => 'offline' , 'mode' => 'offline' , 'model' => null , 'ready' => true , 'problem' => null ] ,
                'tasks'    => [ 'connection-test' , 'medication-safety' , 'schedule-check' , 'guideline-extract' , 'guideline-index' , 'guideline-ask' , 'photo-check' ] ,
            ] , $changes);
        }

        $sent = json_decode($request->body() , true);
        return array_replace_recursive([
            'contract_version' => '1' , 'request_id' => $sent['request_id'] , 'task' => basename($request->url()) , 'advisory' => true ,
            'result' => match (basename($request->url()))
            {
                'medication-safety' => $this->medicationResult($sent['payload']['parts']) ,
                'schedule-check'    => $this->scheduleResult($sent['payload']['steps']) ,
                'guideline-extract' => $this->guidelineResult($sent['payload']['file_type']) ,
                'guideline-index'   => $this->indexResult($sent['payload']) ,
                'guideline-ask'     => $this->askResult($sent['payload']) ,
                'photo-check'       => $this->photoResult($sent['payload']) ,
                default             => [
                    'texts_sha256'            => array_map(static function ($text) { return hash('sha256' , $text); } , $sent['payload']['clinical_texts']) ,
                    'second_layer_redactions' => 0 ,
                    'provider_reply'          => 'ready' ,
                ] ,
            } ,
            'trace' => [ 'steps' => [ [ 'name' => 'verify_signature' , 'status' => 'ok' , 'duration_ms' => 0.1 , 'details' => [] ] ] ] ,
        ] , $changes);
    }

    /**
     * The answer of a service that knows every name and finds no conflict.
     */
    private function medicationResult(array $parts): array
    {
        $has_allergies = in_array('allergies' , array_column($parts , 'kind') , true);

        return [
            'outcome'            => $has_allergies && !in_array(true , array_column($parts , 'redacted') , true) ? 'no_rule_matched' : 'incomplete' ,
            'findings'           => [] ,
            'coverage'           => array_map(static function (array $part) { return [ 'part' => $part['id'] , 'status' => $part['redacted'] ? 'redacted' : 'checked' ]; } , $parts) ,
            'allergies_recorded' => $has_allergies ,
            'knowledge_version'  => '1.1' ,
        ];
    }

    /**
     * The answer of a service that can not decide. The tests use the real examples of ai-service/contracts for the others.
     */
    private function scheduleResult(array $steps): array
    {
        $durations = [];
        foreach ( $steps as $step )
        {
            if( $step['minimum_minutes'] !== null )
            {
                $is_known    = isset($step['starts_at'] , $step['ends_at']);
                $durations[] = [ 'step' => $step['id'] , 'status' => $is_known ? ($step['ends_at'] - $step['starts_at'] >= $step['minimum_minutes'] ? 'long_enough' : 'too_short') : 'not_checked' ];
            }
        }
        return [ 'outcome' => 'undecided' , 'schedule' => null , 'conflict' => null , 'durations' => $durations ];
    }

    /**
     * The real answer for one of the invented guidelines, whatever the file is.
     */
    private function guidelineResult(string $file_type): array
    {
        $names = [ 'pdf' => 'quelvatrin_2025_de.pdf' , 'docx' => 'nebrulan_erwachsene_2023_de.docx' , 'txt' => 'quelvatrin_2025_en.txt' ];

        return json_decode(file_get_contents(dirname(__DIR__).'/ai-service/contracts/guideline_answer_v1.json') , true)['results'][$names[$file_type]];
    }

    private function indexResult(array $payload): array
    {
        $this->ai_index = $payload;

        return [ 'outcome' => 'indexed' , 'index_version' => $payload['version'] , 'entries' => count($payload['entries']) , 'embeddings' => false ];
    }

    /**
     * The real answer if the question is one of the contract, and otherwise the first passages in the order of their ids.
     */
    private function askResult(array $payload): array
    {
        if( ($this->ai_index['version'] ?? null) !== $payload['version'] )
        {
            return [ 'outcome' => 'index_missing' , 'index_version' => $payload['version'] , 'passages' => [] , 'retrieval' => null , 'decision' => null ];
        }

        $contract = json_decode(file_get_contents(dirname(__DIR__).'/ai-service/contracts/guideline_ask_answer_v1.json') , true);
        $results  = array_column($contract['answers'] , 'result' , 'question');
        if( $payload['version'] === $contract['index_version'] && isset($results[$payload['question']]) )
        {
            return $results[$payload['question']];
        }

        $entries  = array_slice($this->ai_index['entries'] , 0 , 5);
        $features = [ 'words' => 1.0 , 'subject' => 0.5 , 'concepts' => 1.0 , 'similarity' => 0.9 , 'fusion' => 1.0 , 'kind' => 0.5 , 'population' => 0.5 ];
        $hits     = array_map(static function ($entry , $place) { return [ 'rank' => $place + 1 , 'id' => $entry['id'] , 'score' => 0.9 ]; } , $entries , array_keys($entries));

        return [
            'outcome'       => 'ranked' ,
            'index_version' => $payload['version'] ,
            'passages'      => array_map(static function ($entry) use ($features) { return [ 'id' => $entry['id'] , 'sha256' => $entry['sha256'] , 'score' => 0.9 , 'features' => $features ]; } , $entries) ,
            'retrieval'     => [
                'words' => 1 , 'compounds' => 0 , 'concepts' => [] , 'unknown_words' => [] , 'reranker' => 'features_v1' ,
                'stages' => array_map(static function ($name) use ($hits) { return [ 'name' => $name , 'duration_ms' => 0.1 , 'hits' => $hits ]; } , [ 'bm25' , 'vectors' , 'fusion' , 'rerank' , 'trust' ]) ,
            ] ,
            'decision'      => [
                'disposition' => 'SERVE_VERIFIED' , 'reasons' => [ 'passages_quoted' ] , 'red_flags' => [] , 'patients' => 'not_stated' , 'left_out' => [ 'other_patients' => 0 , 'instruction_like' => 0 ] ,
                'conflicts'   => [] , 'answer' => null , 'check' => null ,
            ] ,
        ];
    }

    /**
     * The real answer for one of the invented photos, and for every other file that it is no photo.
     * The photos to compare with are those of the request.
     */
    private function photoResult(array $payload): array
    {
        $contract = json_decode(file_get_contents(dirname(__DIR__).'/ai-service/contracts/photo_answer_v1.json') , true);
        foreach ( $contract['results'] as $name => $result )
        {
            if( hash_equals(hash_file('sha256' , self::inventedPhoto($name)) , $payload['sha256']) )
            {
                return [ 'similar' => $result['embedding'] === null ? null : self::similarPhotos($result['embedding'] , $payload['candidates']) ] + $result;
            }
        }
        return $contract['refused'];
    }

    /**
     * Its own calculation on purpose, like the signature.
     */
    private static function similarPhotos(string $embedding, array $candidates): array
    {
        $numbers_of = static function (string $text) { return array_values(unpack('c*' , base64_decode($text))); };
        $product    = static function (array $first , array $second) { return array_sum(array_map(static function ($a , $b) { return $a * $b; } , $first , $second)); };
        $own        = $numbers_of($embedding);
        $similar    = [];
        foreach ( $candidates as $candidate )
        {
            $other     = $numbers_of($candidate['embedding']);
            $similar[] = [ 'id' => $candidate['id'] , 'permille' => (int) floor(1000 * $product($own , $other) / sqrt($product($own , $own) * $product($other , $other))) ];
        }
        $similar = array_filter($similar , static function ($photo) { return $photo['permille'] >= 500; });
        usort($similar , static function ($a , $b) { return [ $b['permille'] , $b['id'] ] <=> [ $a['permille'] , $a['id'] ]; });

        return array_slice($similar , 0 , 5);
    }

    /**
     * What the real service answered for one of the invented photos, as it is saved in the database.
     */
    protected static function embeddingOf(string $name): string
    {
        return base64_decode(json_decode(file_get_contents(dirname(__DIR__).'/ai-service/contracts/photo_answer_v1.json') , true)['results'][$name]['embedding']);
    }

    protected static function inventedPhoto(string $name): string
    {
        return dirname(__DIR__).'/ai-service/evaluation/fixtures/photos/'.$name;
    }

    protected function signedAnswer(Request $request, array|string $content, int $status = 200, array $changes = [])
    {
        $body   = is_array($content) ? json_encode($content) : $content;
        $values = $changes + [ 'key_id' => 'k1' , 'nonce' => $request->header('X-Matabe-Nonce')[0] , 'status' => $status , 'secret' => self::AI_SECRET ];
        $text   = implode("\n" , [ 'matabe-ai-response-v1' , $values['key_id'] , $values['nonce'] , $values['status'] , hash('sha256' , $body) ]);

        return Http::response($body , $status , [
            'Content-Type'       => 'application/json' ,
            'X-Matabe-Key-Id'    => $values['key_id'] ,
            'X-Matabe-Signature' => hash_hmac('sha256' , $text , hex2bin($values['secret'])) ,
        ]);
    }

    protected function assertRequestIsSigned(Request $request, int $clinic_id): void
    {
        $header = static function (string $name) use ($request) { return implode(',' , $request->header('X-Matabe-'.$name)); };
        $text   = implode("\n" , [
            'matabe-ai-request-v1' , 'k1' , $request->method() , parse_url($request->url() , PHP_URL_PATH) , $header('Timestamp') , $header('Nonce') , $clinic_id , hash('sha256' , $request->body()) ,
        ]);

        $this->assertSame('k1' , $header('Key-Id'));
        $this->assertSame((string) $clinic_id , $header('Clinic-Id'));
        $this->assertSame((string) now()->timestamp , $header('Timestamp'));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/' , $header('Nonce'));
        $this->assertSame(hash_hmac('sha256' , $text , hex2bin(self::AI_SECRET)) , $header('Signature'));
    }
}
