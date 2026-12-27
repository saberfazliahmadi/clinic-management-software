<?php
namespace Tests\Unit\AI;

use App\Services\AI\Privacy\PatientIdentifiers;
use App\Services\AI\Privacy\PhiScrubber;
use App\Services\AI\Privacy\ScrubbedPayload;
use App\Services\AI\Privacy\ScrubbingFailedException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The first layer: patterns, which the sidecar checks too, and the known data of the patient, which only Laravel has.
 */
class PhiScrubberTest extends TestCase
{
    private static function casesOf(string $list): array
    {
        $contract = json_decode(file_get_contents(__DIR__.'/../../../ai-service/contracts/redaction_v1.json') , true , 512 , JSON_THROW_ON_ERROR);
        return array_map(static function ($case)
        {
            return [ $case ];
        } , array_column($contract[$list] , null , 'name'));
    }

    public static function patterns(): array
    {
        return self::casesOf('patterns');
    }

    public static function knownValues(): array
    {
        return self::casesOf('known_values');
    }

    private function assertScrubbed(array $case, PatientIdentifiers $identifiers): void
    {
        $scrubber = new PhiScrubber($identifiers);

        $scrubbed = $scrubber->scrub($case['text']);

        $this->assertSame($case['expected'] , $scrubbed['text']);
        $this->assertEquals($case['counts'] , $scrubbed['counts']);
        $this->assertSame([ 'text' => $case['expected'] , 'counts' => [] ] , $scrubber->scrub($scrubbed['text']) , 'Scrubbing twice changes something');
    }

    #[DataProvider('patterns')]
    public function test_a_text_is_scrubbed_as_the_contract_says(array $case): void
    {
        $this->assertScrubbed($case , new PatientIdentifiers());
    }

    #[DataProvider('knownValues')]
    public function test_the_known_data_of_the_patient_is_removed(array $case): void
    {
        $this->assertScrubbed($case , new PatientIdentifiers(...$case['patient']));
    }

    public function test_a_broken_text_is_not_sent(): void
    {
        $this->expectException(ScrubbingFailedException::class);
        $this->expectExceptionMessageMatches('/\AThe text could not be scrubbed\z/');

        (new PhiScrubber(new PatientIdentifiers()))->scrub("Zimmermann \xC3\x28");
    }

    /**
     * PHP gives up on a pattern above this limit and returns an empty result instead of an error.
     * In a process of its own, because PHP keeps the patterns of earlier tests, for which the limit does not count.
     */
    #[RunInSeparateProcess]
    public function test_a_pattern_that_fails_never_leaves_personal_data_in_the_text(): void
    {
        $scrubber = new PhiScrubber(new PatientIdentifiers());
        $results  = $this->resultsWithLimitsOfPhp(static function () use ($scrubber)
        {
            return $scrubber->scrub('Call 030 1234567, 12.03.1980, wolfgang@mail.example')['text'];
        });

        $this->assertSame([ 'stopped' , 'Call [PHONE], [DATE:1980], [EMAIL]' ] , $results);
    }

    /**
     * The known data is prepared with patterns too. A failure there must not leave a name out.
     */
    #[RunInSeparateProcess]
    public function test_known_data_that_can_not_be_prepared_stops_the_scrubber(): void
    {
        $known_values =
        [
            [ [ 'last_name' => 'Zimmermann' ] , '[NAME]' ] ,
            [ [ 'last_name' => 'Li' ] , '[NAME]' ] ,
            [ [ 'first_name' => 'علیرضا' ] , '[NAME]' ] ,
            [ [ 'last_name' => "O'Müller" ] , '[NAME]' ] ,
            [ [ 'address' => 'Lindenstrasse 12' ] , '[ADDRESS]' ] ,
            [ [ 'phone_number' => '1234567' ] , '[PHONE]' ] ,
            [ [ 'external_id' => 'AB-12-CD' ] , '[ID]' ] ,
        ];
        foreach ( $known_values as [ $known , $expected ] )
        {
            $results = $this->resultsWithLimitsOfPhp(static function () use ($known)
            {
                $scrubber = new PhiScrubber(new PatientIdentifiers(...$known));
                ini_set('pcre.backtrack_limit' , '1000000');

                return $scrubber->scrub(reset($known))['text'];
            });

            $this->assertSame([ 'stopped' , $expected ] , $results);
        }
    }

    private function resultsWithLimitsOfPhp(callable $scrub): array
    {
        ini_set('pcre.jit' , '0');
        $results = [];
        foreach ( range(1 , 300) as $limit )
        {
            ini_set('pcre.backtrack_limit' , (string) $limit);
            try
            {
                $results[] = $scrub();
            }
            catch (ScrubbingFailedException $exception)
            {
                $results[] = 'stopped';
            }
        }
        ini_set('pcre.backtrack_limit' , '1000000');

        return array_values(array_unique($results));
    }

    public static function namesWithoutLetters(): array
    {
        return [ [ '-' ] , [ '--' ] , [ "'" ] , [ '.' ] , [ "\u{200C}" ] , [ "-'-" ] ];
    }

    #[DataProvider('namesWithoutLetters')]
    public function test_a_name_without_letters_changes_nothing(string $name): void
    {
        $scrubber = new PhiScrubber(new PatientIdentifiers(first_name: $name , last_name: 'Zimmermann'));

        $this->assertSame('[NAME] - it\'s 5 mg. Next week' , $scrubber->scrub('Zimmermann - it\'s 5 mg. Next week')['text']);
    }

    public static function hostileTexts(): array
    {
        return [
            'digits'   => [ str_repeat('0' , 20000) ] ,
            'groups'   => [ str_repeat('09 ' , 6000) ] ,
            'emails'   => [ str_repeat('a@' , 10000) ] ,
            'plus'     => [ str_repeat('+1 ' , 6000) ] ,
            'letters'  => [ str_repeat('Zimmerman ' , 2000) ] ,
            'half'     => [ str_repeat("ع\u{200C}ل\u{200C}ی " , 3000) ] ,
        ];
    }

    #[DataProvider('hostileTexts')]
    public function test_a_hostile_text_does_not_block_the_page(string $text): void
    {
        $started_at = microtime(true);

        (new PhiScrubber(new PatientIdentifiers(first_name: 'علیرضا' , last_name: 'Zimmermann' , mobile_number: '09359998877' , address: 'Lindenstrasse 12, 10115 Berlin')))->scrub($text);

        $this->assertLessThan(2 , microtime(true) - $started_at);
    }

    public function test_a_payload_holds_only_scrubbed_texts_of_the_known_fields(): void
    {
        $payload = ScrubbedPayload::of([ 'note' => 'Zimmermann: 09123456789' , 'allergies_history' => 'Penicillin' , 'more_description' => ' ' ] , new PatientIdentifiers(last_name: 'Zimmermann'));

        $this->assertSame([ 'note' => '[NAME]: [PHONE]' , 'allergies_history' => 'Penicillin' ] , $payload->clinicalTexts());
        $this->assertSame([ 'NAME' => 1 , 'PHONE' => 1 ] , $payload->counts());
        $this->assertSame([ 'note' ] , $payload->changedFields());
    }

    public function test_a_payload_can_not_be_made_without_scrubbing(): void
    {
        $this->assertFalse((new ReflectionClass(ScrubbedPayload::class))->getConstructor()->isPublic());
    }

    public static function unknownFields(): array
    {
        return [ [ 'patient_last_name' ] , [ 'name' ] , [ 0 ] ];
    }

    #[DataProvider('unknownFields')]
    public function test_a_payload_takes_no_other_field(string|int $field): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\AThis field is not in the list of the clinical texts\z/');

        ScrubbedPayload::of([ $field => 'Zimmermann' ] , new PatientIdentifiers());
    }

    public function test_the_known_data_does_not_show_up_in_a_dump(): void
    {
        $identifiers = new PatientIdentifiers(last_name: 'Zimmermann');

        $this->assertStringNotContainsString('Zimmermann' , print_r($identifiers , true).print_r(new PhiScrubber($identifiers) , true));
        $this->assertStringNotContainsString('Zimmermann' , json_encode($identifiers));
    }
}
