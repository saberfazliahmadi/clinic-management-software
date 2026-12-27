<?php
namespace Tests\Unit\AI;

use App\Services\AI\Results\PhotoReport;
use App\Services\AI\Tasks\PhotoWords;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The answer comes with a valid signature, but the page still shows only what fits to the photo that was sent **/
class PhotoReportTest extends TestCase
{
    private const TRACE = [ [ 'name' => 'look_at_photo' , 'status' => 'ok' , 'duration_ms' => 1.5 , 'details' => [ 'bytes' => 5 ] ] ] ;

    private static function contract(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__ , 3).'/ai-service/contracts/'.$name) , true);
    }

    private static function photo(string $name): string
    {
        return file_get_contents(dirname(__DIR__ , 3).'/ai-service/evaluation/fixtures/photos/'.$name);
    }

    /** @return string[] the photos that were sent with every invented photo of the contract **/
    private static function candidates(): array
    {
        return array_map('base64_decode' , array_column(self::contract('photo_answer_v1.json')['candidates'] , 'embedding' , 'id'));
    }

    private static function reportOf(array $result , string $content , ?array $candidates = null): ?array
    {
        return PhotoReport::of([ 'result' => $result , 'trace' => [ 'steps' => self::TRACE ] ] , $content , $candidates ?? self::candidates());
    }

    /** The contract leaves out the zeros at the end **/
    private static function packed(array $numbers): string
    {
        return pack('c*' , ...array_pad($numbers , 128 , 0));
    }

    public function test_the_codes_and_limits_are_those_of_the_contract(): void
    {
        $contract = self::contract('photo_v1.json');

        $this->assertSame($contract['max_file_bytes'] , PhotoWords::MAX_FILE_BYTES);
        $this->assertSame([ $contract['preview_side'] , $contract['max_preview_bytes'] ] , [ PhotoWords::PREVIEW_SIDE , PhotoWords::MAX_PREVIEW_BYTES ]);
        $this->assertSame([ $contract['patch_side'] , $contract['token_side'] ] , [ PhotoWords::PATCH_SIDE , PhotoWords::TOKEN_SIDE ]);
        $this->assertSame($contract['limits'] , PhotoWords::LIMITS);
        $this->assertSame([ $contract['shape_model'] , $contract['most_distance'] , $contract['section_margin'] ] , [ PhotoWords::SHAPE_MODEL , PhotoWords::MOST_DISTANCE , PhotoWords::SECTION_MARGIN ]);
        $this->assertSame(array_diff_key($contract['similar'] , [ 'examples' => 1 ]) , PhotoWords::SIMILAR);
        foreach ( [ 'types' => PhotoWords::TYPES , 'dispositions' => PhotoWords::DISPOSITIONS , 'problems' => PhotoWords::PROBLEMS , 'methods' => PhotoWords::METHODS , 'retake_reasons' => PhotoWords::REASONS , 'notes' => PhotoWords::NOTES , 'shapes' => PhotoWords::SHAPES ] as $name => $words )
        {
            $this->assertSame($contract[$name] , array_keys($words) , $name);
        }
    }

    public static function realAnswers(): array
    {
        return array_map(static function ($name) { return [ $name ]; } , array_combine($names = [ 'spot.jpg' , 'ring.jpg' , 'page.png' , 'film.jpg' , 'blurred.jpg' , 'dark.jpg' ] , $names));
    }

    #[DataProvider('realAnswers')]
    public function test_a_real_answer_is_accepted(string $name): void
    {
        $result = self::contract('photo_answer_v1.json')['results'][$name];
        $report = self::reportOf($result , self::photo($name));

        $this->assertSame([ $result['disposition'] , $result['reasons'] , $result['notes'] , self::TRACE ] , [ $report['disposition'] , $report['reasons'] , $report['notes'] , $report['steps'] ]);
        $this->assertSame($result['similar'] , $report['similar']);
        $this->assertSame($result['embedding'] === null ? null : base64_decode($result['embedding']) , $report['embedding']);
        if( $result['previews'] === null )
        {
            $this->assertNull($report['previews']);
            return;
        }
        // The application writes the address itself
        $this->assertSame($result['disposition'] === 'ADVISORY_ONLY' ? [ 'frame' , 'region' , 'heatmap' ] : [ 'frame' , 'region' ] , array_keys($report['previews']));
        $this->assertSame($result['shape'] , $report['shape']);
        foreach ( $report['previews'] as $which => $address )
        {
            $this->assertSame('data:image/jpeg;base64,'.$result['previews'][$which] , $address);
        }
    }

    public function test_a_refused_file_is_accepted_only_without_anything_else(): void
    {
        $refused = self::contract('photo_answer_v1.json')['refused'];

        $this->assertSame([ 'REFUSED' , 'not_a_photo' , null ] , array_values(array_intersect_key(self::reportOf($refused , '<svg/>') , [ 'disposition' => 1 , 'problem' => 1 , 'previews' => 1 ])));
        $this->assertNull(self::reportOf([ 'disposition' => 'ADVISORY_ONLY' ] + $refused , '<svg/>'));
        $this->assertNull(self::reportOf([ 'problem' => null ] + $refused , '<svg/>'));
        $this->assertNull(self::reportOf([ 'problem' => 'Zimmermann' ] + $refused , '<svg/>'));
        $this->assertNull(self::reportOf([ 'reasons' => [ 'blurry' ] ] + $refused , '<svg/>'));
        $this->assertNull(self::reportOf([ 'similar' => [] ] + $refused , '<svg/>'));
        $this->assertNull(self::reportOf([ 'embedding' => base64_encode(self::packed([ 127 ])) ] + $refused , '<svg/>'));
        $this->assertNull(self::reportOf([ 'measures' => self::contract('photo_answer_v1.json')['results']['spot.jpg']['measures'] ] + $refused , '<svg/>'));
    }

    public static function decisions(): array
    {
        return array_map(static function ($example) { return [ $example ]; } , self::contract('photo_v1.json')['decisions']);
    }

    #[DataProvider('decisions')]
    public function test_the_decision_is_worked_out_again(array $example): void
    {
        $this->assertSame($example['reasons'] , PhotoReport::reasonsToRetake($example['measures'] , $example['smaller_side']));
        $this->assertSame($example['clipped'] , PhotoReport::isClipped($example['measures']));
    }

    public static function tokens(): array
    {
        return array_map(static function ($example) { return [ $example ]; } , self::contract('photo_v1.json')['tokens']);
    }

    #[DataProvider('tokens')]
    public function test_the_tokens_are_estimated_again(array $example): void
    {
        $this->assertSame([ $example['frame_tokens'] , $example['region_tokens'] , $example['saved_permille'] ] , PhotoReport::estimateTokens($example['frame'] , $example['region']));
    }

    public static function shapeDecisions(): array
    {
        return array_map(static function ($example) { return [ $example ]; } , self::contract('photo_v1.json')['shape_decisions']);
    }

    #[DataProvider('shapeDecisions')]
    public function test_the_shape_model_can_only_make_the_decision_stricter(array $example): void
    {
        $this->assertSame($example['disposition'] , PhotoReport::decide([] , $example['distance']));
        $this->assertSame('RETAKE_OR_MANUAL_REVIEW' , PhotoReport::decide([ 'blurry' ] , $example['distance']));
    }

    public static function sections(): array
    {
        return array_map(static function ($example) { return [ $example ]; } , self::contract('photo_v1.json')['sections']);
    }

    #[DataProvider('sections')]
    public function test_the_part_for_the_shape_model_is_worked_out_again(array $example): void
    {
        $region = array_combine([ 'left' , 'top' , 'width' , 'height' ] , $example['region']) + [ 'method' => $example['method'] ];

        $this->assertSame($example['section'] , PhotoReport::sectionOf($region , [ 'width' => $example['photo'][0] , 'height' => $example['photo'][1] ]));
    }

    public static function similarPhotos(): array
    {
        $examples = self::contract('photo_v1.json')['similar']['examples'];

        return array_combine(array_column($examples , 'why') , array_map(static function ($example) { return [ $example ]; } , $examples));
    }

    #[DataProvider('similarPhotos')]
    public function test_the_similar_photos_are_worked_out_again(array $example): void
    {
        $candidates = array_map(self::packed(...) , array_column($example['candidates'] , 1 , 0));
        $expected   = array_map(static function ($pair) { return array_combine([ 'id' , 'permille' ] , $pair); } , $example['similar']);

        $this->assertSame($expected , PhotoReport::mostSimilar(self::packed($example['embedding']) , $candidates));
    }

    public function test_without_other_photos_the_list_is_empty(): void
    {
        $result = self::contract('photo_answer_v1.json')['results']['ring.jpg'];

        $this->assertNull(self::reportOf($result , self::photo('ring.jpg') , []) , 'Photos that nobody sent');
        $this->assertSame([] , self::reportOf([ 'similar' => [] ] + $result , self::photo('ring.jpg') , [])['similar']);
    }

    public static function numbersThatAreNoPhoto(): array
    {
        return [
            'too few'                      => [ substr(self::packed([ 127 ]) , 1) ] ,
            'too many'                     => [ self::packed([ 127 ])."\0" ] ,
            'only zeros'                   => [ self::packed([]) ] ,
            'not the whole range'          => [ self::packed([ 126 ]) ] ,
            'a number that is not written' => [ self::packed([ 127 , -128 ]) ] ,
        ];
    }

    #[DataProvider('numbersThatAreNoPhoto')]
    public function test_other_bytes_are_never_saved_as_the_numbers_of_a_photo(string $embedding): void
    {
        // Without other photos, so that only the numbers can be wrong
        $result = [ 'embedding' => base64_encode($embedding) , 'similar' => [] ] + self::contract('photo_answer_v1.json')['results']['ring.jpg'];

        $this->assertNull(self::reportOf($result , self::photo('ring.jpg') , []));
        $this->assertSame(self::packed([ -127 ]) , self::reportOf([ 'embedding' => base64_encode(self::packed([ -127 ])) ] + $result , self::photo('ring.jpg') , [])['embedding']);
    }

    public static function answersThatDoNotFit(): array
    {
        $jpeg = static function (int $width , int $height)
        {
            // Only a header, but PHP reads the size from it
            return base64_encode("\xff\xd8\xff\xc0\x00\x11\x08".pack('nn' , $height , $width)."\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00\xff\xda\x00\x02\xff\xd9");
        };

        return [
            'milder decision'            => [ 'blurred.jpg' , static function (array &$r) { $r['disposition'] = 'ADVISORY_ONLY'; } ] ,
            'milder, without the reason' => [ 'blurred.jpg' , static function (array &$r) { $r['disposition'] = 'ADVISORY_ONLY'; $r['reasons'] = []; } ] ,
            'stricter decision'          => [ 'spot.jpg' , static function (array &$r) { $r['disposition'] = 'RETAKE_OR_MANUAL_REVIEW'; } ] ,
            'unknown decision'           => [ 'spot.jpg' , static function (array &$r) { $r['disposition'] = 'HEALTHY'; } ] ,
            'other reason'               => [ 'blurred.jpg' , static function (array &$r) { $r['reasons'] = [ 'too_dark' ]; } ] ,
            'missing note'               => [ 'film.jpg' , static function (array &$r) { $r['notes'] = []; } ] ,
            'unknown note'               => [ 'film.jpg' , static function (array &$r) { $r['notes'][] = 'tumor'; } ] ,
            'unknown field'              => [ 'spot.jpg' , static function (array &$r) { $r['diagnosis'] = 'melanoma'; } ] ,
            'unknown measure'            => [ 'spot.jpg' , static function (array &$r) { $r['measures']['cancer'] = 0.9; } ] ,
            'missing measure'            => [ 'spot.jpg' , static function (array &$r) { unset($r['measures']['blur']); } ] ,
            'measure as a text'          => [ 'spot.jpg' , static function (array &$r) { $r['measures']['blur'] = '0'; } ] ,
            'share above one'            => [ 'spot.jpg' , static function (array &$r) { $r['measures']['content'] = 1.1; } ] ,
            'brightness above 255'       => [ 'spot.jpg' , static function (array &$r) { $r['measures']['highlight'] = 256; } ] ,
            'shadow above highlight'     => [ 'spot.jpg' , static function (array &$r) { $r['measures']['shadow'] = 193; } ] ,
            'only one measure missing'   => [ 'spot.jpg' , static function (array &$r) { $r['measures']['blur'] = null; } ] ,
            'another type'               => [ 'spot.jpg' , static function (array &$r) { $r['photo']['type'] = 'png'; } ] ,
            'another size'               => [ 'spot.jpg' , static function (array &$r) { $r['photo']['width'] = 801; } ] ,
            'no photo'                   => [ 'spot.jpg' , static function (array &$r) { $r['photo'] = null; } ] ,
            'problem'                    => [ 'spot.jpg' , static function (array &$r) { $r['problem'] = 'unreadable'; } ] ,
            'no region'                  => [ 'spot.jpg' , static function (array &$r) { $r['region'] = null; $r['previews'] = null; } ] ,
            'region outside'             => [ 'spot.jpg' , static function (array &$r) { $r['region']['left'] = 700; } ] ,
            'region with minus'          => [ 'spot.jpg' , static function (array &$r) { $r['region']['top'] = -1; } ] ,
            'unknown method'             => [ 'spot.jpg' , static function (array &$r) { $r['region']['method'] = 'lesion'; } ] ,
            'whole frame that is a part' => [ 'spot.jpg' , static function (array &$r) { $r['region']['method'] = 'full_frame'; } ] ,
            'more saved tokens'          => [ 'spot.jpg' , static function (array &$r) { $r['region']['saved_permille'] = 999; } ] ,
            'other tokens'               => [ 'spot.jpg' , static function (array &$r) { $r['region']['region_tokens'] = 1; } ] ,
            'region of a bad photo'      => [ 'blurred.jpg' , static function (array &$r) { $r['region'] = self::contract('photo_answer_v1.json')['results']['spot.jpg']['region']; } ] ,
            'previews of a bad photo'    => [ 'blurred.jpg' , static function (array &$r) { $r['previews'] = self::contract('photo_answer_v1.json')['results']['spot.jpg']['previews']; } ] ,
            'no previews'                => [ 'spot.jpg' , static function (array &$r) { $r['previews'] = null; } ] ,
            'one preview'                => [ 'spot.jpg' , static function (array &$r) { unset($r['previews']['region']); } ] ,
            'whole address as preview'   => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] = 'data:image/jpeg;base64,'.$r['previews']['frame']; } ] ,
            'address of a website'       => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] = 'https://evil.example/a.jpg'; } ] ,
            'end of the attribute'       => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] .= '" onerror="alert(1)'; } ] ,
            'line break in the preview'  => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] = chunk_split($r['previews']['frame']); } ] ,
            'SVG as preview'             => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] = base64_encode('<svg onload="alert(1)"/>'); } ] ,
            'GIF as preview'             => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'; } ] ,
            'only the magic bytes'       => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] = base64_encode("\xff\xd8\xff<script>alert(1)</script>"); } ] ,
            'text behind the preview'    => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] = base64_encode(base64_decode($r['previews']['frame']).'<script>'); } ] ,
            'preview of another size'    => [ 'spot.jpg' , static function (array &$r) use ($jpeg) { $r['previews']['frame'] = $jpeg(480 , 361); } ] ,
            'preview that is too large'  => [ 'spot.jpg' , static function (array &$r) { $jpeg = base64_decode($r['previews']['frame']); $r['previews']['frame'] = base64_encode(substr($jpeg , 0 , -2).str_repeat("\0" , 200000)."\xff\xd9"); } ] ,
            // The shape model
            'no shape'                       => [ 'ring.jpg' , static function (array &$r) { $r['shape'] = null; } ] ,
            'unknown shape'                  => [ 'ring.jpg' , static function (array &$r) { $r['shape']['name'] = 'melanoma'; } ] ,
            'unknown score'                  => [ 'ring.jpg' , static function (array &$r) { $r['shape']['scores']['melanoma'] = 0.0; } ] ,
            'missing score'                  => [ 'ring.jpg' , static function (array &$r) { unset($r['shape']['scores']['plain']); } ] ,
            'score as a text'                => [ 'ring.jpg' , static function (array &$r) { $r['shape']['scores']['plain'] = '0'; } ] ,
            'score below zero'               => [ 'ring.jpg' , static function (array &$r) { $r['shape']['scores']['plain'] = -0.01; } ] ,
            'scores that are more than all'  => [ 'ring.jpg' , static function (array &$r) { $r['shape']['scores']['plain'] += 0.1; } ] ,
            'balanced score below zero'      => [ 'ring.jpg' , static function (array &$r) { $r['shape']['scores']['ring'] += $r['shape']['scores']['plain'] + 0.01; $r['shape']['scores']['plain'] = -0.01; } ] ,
            'right score as a text'          => [ 'ring.jpg' , static function (array &$r) { $r['shape']['scores']['plain'] = (string) $r['shape']['scores']['plain']; } ] ,
            'name without the best score'    => [ 'ring.jpg' , static function (array &$r) { $r['shape']['name'] = 'line'; } ] ,
            'no scores'                      => [ 'ring.jpg' , static function (array &$r) { $r['shape']['scores'] = null; } ] ,
            'no name'                        => [ 'ring.jpg' , static function (array &$r) { $r['shape']['name'] = null; } ] ,
            'another model'                  => [ 'ring.jpg' , static function (array &$r) { $r['shape']['model'] = 'skin-v9'; } ] ,
            'another field of the shape'     => [ 'ring.jpg' , static function (array &$r) { $r['shape']['disease'] = 'none'; } ] ,
            'distance below zero'            => [ 'ring.jpg' , static function (array &$r) { $r['shape']['distance'] = -0.1; } ] ,
            'distance as a text'             => [ 'ring.jpg' , static function (array &$r) { $r['shape']['distance'] = '0.5'; } ] ,
            'known, but too far'             => [ 'ring.jpg' , static function (array &$r) { $r['shape']['distance'] = 1.001; } ] ,
            'stricter without the distance'  => [ 'ring.jpg' , static function (array &$r) { $r['disposition'] = 'NOT_LIKE_TRAINING_IMAGES'; } ] ,
            'stricter, without the heatmap'  => [ 'ring.jpg' , static function (array &$r) { $r['disposition'] = 'NOT_LIKE_TRAINING_IMAGES'; $r['previews']['heatmap'] = null; } ] ,
            'retake without a reason'        => [ 'ring.jpg' , static function (array &$r) { $r['disposition'] = 'RETAKE_OR_MANUAL_REVIEW'; $r['previews']['heatmap'] = null; } ] ,
            'no heatmap'                     => [ 'ring.jpg' , static function (array &$r) { $r['previews']['heatmap'] = null; } ] ,
            'heatmap of another size'        => [ 'ring.jpg' , static function (array &$r) use ($jpeg) { $r['previews']['heatmap'] = $jpeg(480 , 481); } ] ,
            'heatmap that is no picture'     => [ 'ring.jpg' , static function (array &$r) { $r['previews']['heatmap'] = base64_encode('<svg onload="alert(1)"/>'); } ] ,
            'heatmap that is too large'      => [ 'ring.jpg' , static function (array &$r) { $jpeg = base64_decode($r['previews']['heatmap']); $r['previews']['heatmap'] = base64_encode(substr($jpeg , 0 , -2).str_repeat("\0" , 200000)."\xff\xd9"); } ] ,
            'strange, but called good'       => [ 'film.jpg' , static function (array &$r) { $r['disposition'] = 'ADVISORY_ONLY'; } ] ,
            'strange, but good with heatmap' => [ 'film.jpg' , static function (array &$r) { $r['disposition'] = 'ADVISORY_ONLY'; $r['previews']['heatmap'] = $r['previews']['region']; } ] ,
            'strange, but near'              => [ 'film.jpg' , static function (array &$r) { $r['shape']['distance'] = 0.5; } ] ,
            'strange, but near and good'     => [ 'film.jpg' , static function (array &$r) { $r['shape']['distance'] = 0.5; $r['disposition'] = 'ADVISORY_ONLY'; } ] ,
            'name of a strange picture'      => [ 'film.jpg' , static function (array &$r) { $r['shape']['name'] = 'line'; } ] ,
            'scores of a strange picture'    => [ 'film.jpg' , static function (array &$r) { $r['shape']['scores'] = self::contract('photo_answer_v1.json')['results']['ring.jpg']['shape']['scores']; } ] ,
            'heatmap of a strange picture'   => [ 'film.jpg' , static function (array &$r) { $r['previews']['heatmap'] = $r['previews']['region']; } ] ,
            'shape of a bad photo'           => [ 'blurred.jpg' , static function (array &$r) { $r['shape'] = self::contract('photo_answer_v1.json')['results']['ring.jpg']['shape']; } ] ,
            // Similar photos. The candidates 31 to 34 were sent, and 32 and 34 are similar
            'photo that was not sent'        => [ 'ring.jpg' , static function (array &$r) { $r['similar'][0]['id'] = 99; } ] ,
            'one more that was not sent'     => [ 'ring.jpg' , static function (array &$r) { $r['similar'][] = [ 'id' => 99 , 'permille' => 700 ]; } ] ,
            'photo that is not similar'      => [ 'ring.jpg' , static function (array &$r) { $r['similar'][] = [ 'id' => 33 , 'permille' => 700 ]; } ] ,
            'similar photo that is missing'  => [ 'ring.jpg' , static function (array &$r) { array_pop($r['similar']); } ] ,
            'the same photo twice'           => [ 'ring.jpg' , static function (array &$r) { $r['similar'][] = $r['similar'][0]; } ] ,
            'more similar than it is'        => [ 'ring.jpg' , static function (array &$r) { $r['similar'][0]['permille']++; } ] ,
            'less similar than it is'        => [ 'ring.jpg' , static function (array &$r) { $r['similar'][1]['permille']--; } ] ,
            'other order'                    => [ 'ring.jpg' , static function (array &$r) { $r['similar'] = array_reverse($r['similar']); } ] ,
            'number of the photo as a text'  => [ 'ring.jpg' , static function (array &$r) { $r['similar'][0]['id'] = (string) $r['similar'][0]['id']; } ] ,
            'similarity as a text'           => [ 'ring.jpg' , static function (array &$r) { $r['similar'][0]['permille'] = (string) $r['similar'][0]['permille']; } ] ,
            'similar photo with a name'      => [ 'ring.jpg' , static function (array &$r) { $r['similar'][0]['patient'] = 'Zimmermann'; } ] ,
            'similar photos as a text'       => [ 'ring.jpg' , static function (array &$r) { $r['similar'] = '<script>alert(1)</script>'; } ] ,
            'no list of similar photos'      => [ 'ring.jpg' , static function (array &$r) { $r['similar'] = null; } ] ,
            'no numbers of the photo'        => [ 'ring.jpg' , static function (array &$r) { $r['embedding'] = null; } ] ,
            'neither numbers nor a list'     => [ 'ring.jpg' , static function (array &$r) { $r['embedding'] = null; $r['similar'] = null; } ] ,
            'numbers of another photo'       => [ 'ring.jpg' , static function (array &$r) { $r['embedding'] = self::contract('photo_answer_v1.json')['results']['spot.jpg']['embedding']; } ] ,
            'numbers with a line break'      => [ 'ring.jpg' , static function (array &$r) { $r['embedding'] = chunk_split($r['embedding']); } ] ,
            'numbers as a list'              => [ 'ring.jpg' , static function (array &$r) { $r['embedding'] = [ $r['embedding'] ]; } ] ,
            'similar to a strange picture'   => [ 'film.jpg' , static function (array &$r) { $r['similar'] = []; } ] ,
            'numbers of a strange picture'   => [ 'film.jpg' , static function (array &$r) { $r['embedding'] = self::contract('photo_answer_v1.json')['results']['ring.jpg']['embedding']; } ] ,
            'similar to a bad photo'         => [ 'blurred.jpg' , static function (array &$r) { $r['similar'] = []; } ] ,
            'numbers of a bad photo'         => [ 'blurred.jpg' , static function (array &$r) { $r['embedding'] = self::contract('photo_answer_v1.json')['results']['ring.jpg']['embedding']; } ] ,
            'preview as a list'          => [ 'spot.jpg' , static function (array &$r) { $r['previews']['frame'] = [ $r['previews']['frame'] ]; } ] ,
        ];
    }

    #[DataProvider('answersThatDoNotFit')]
    public function test_an_answer_that_does_not_fit_is_not_used(string $name , callable $change): void
    {
        $result = self::contract('photo_answer_v1.json')['results'][$name];
        $change($result);

        $this->assertNull(self::reportOf($result , self::photo($name)));
    }

    public function test_a_png_preview_gets_the_address_of_its_own_type(): void
    {
        $chunk  = static fn (string $name , string $data) => pack('N' , strlen($data)).$name.$data.pack('N' , crc32($name.$data));
        $png    = base64_encode("\x89PNG\r\n\x1a\n".$chunk('IHDR' , pack('NNC5' , 480 , 360 , 8 , 2 , 0 , 0 , 0)).$chunk('IEND' , ''));
        $result = self::contract('photo_answer_v1.json')['results']['spot.jpg'];
        $result['previews']['frame'] = $png;

        $this->assertSame('data:image/png;base64,'.$png , self::reportOf($result , self::photo('spot.jpg'))['previews']['frame']);
    }

    public function test_the_answer_for_another_photo_is_not_used(): void
    {
        $this->assertNull(self::reportOf(self::contract('photo_answer_v1.json')['results']['spot.jpg'] , self::photo('film.jpg')));
        $this->assertNull(self::reportOf(self::contract('photo_answer_v1.json')['results']['spot.jpg'] , '<svg/>'));
    }

    public function test_a_trace_with_a_text_is_not_used(): void
    {
        $answer = [ 'result' => self::contract('photo_answer_v1.json')['results']['spot.jpg'] , 'trace' => [ 'steps' => [ [ 'details' => [ 'note' => 'Mary Smith' ] ] + self::TRACE[0] ] ] ];

        $this->assertNull(PhotoReport::of($answer , self::photo('spot.jpg') , self::candidates()));
        $this->assertNull(PhotoReport::of([] , self::photo('spot.jpg') , self::candidates()));
    }
}
