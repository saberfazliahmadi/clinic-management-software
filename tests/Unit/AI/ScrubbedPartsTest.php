<?php
namespace Tests\Unit\AI;

use App\Services\AI\Privacy\PatientIdentifiers;
use App\Services\AI\Privacy\ScrubbedParts;
use App\Services\AI\Tasks\UsagePhrases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A part that was changed on the way has to be known here, because the service can not know what is missing.
 */
class ScrubbedPartsTest extends TestCase
{
    private function partsOf(string $prescription, array $texts = [], array $identifiers = []): ScrubbedParts
    {
        return ScrubbedParts::of($prescription , $texts , new PatientIdentifiers(...$identifiers) , 'adult');
    }

    private function summaryOf(ScrubbedParts $parts): array
    {
        return array_map(static function (array $part)
        {
            return [ $part['text'] , $part['usage'] , $part['redacted'] ];
        } , $parts->toArray()['parts']);
    }

    public function test_every_drug_and_every_sentence_is_one_part(): void
    {
        $parts = $this->partsOf('Rebif = سه بار در هفته,Metformin 500 mg 1-0-1، Paracetamol 0,5 g,' , [
            'allergies'  => "Penicillin, Aspirin\r\nLatex" ,
            'conditions' => 'DM, HTN. No seizures; creatinine 1.2' ,
            'note'       => '' ,
        ]);

        $this->assertSame([
            'parts' => [
                [ 'id' => 1 , 'kind' => 'prescribed' , 'text' => 'Rebif' , 'usage' => 'three_times_a_week' , 'redacted' => false ] ,
                [ 'id' => 2 , 'kind' => 'prescribed' , 'text' => 'Metformin 500 mg 1-0-1' , 'usage' => null , 'redacted' => false ] ,
                [ 'id' => 3 , 'kind' => 'prescribed' , 'text' => 'Paracetamol 0,5 g' , 'usage' => null , 'redacted' => false ] ,
                [ 'id' => 4 , 'kind' => 'allergies' , 'text' => 'Penicillin, Aspirin' , 'usage' => null , 'redacted' => false ] ,
                [ 'id' => 5 , 'kind' => 'allergies' , 'text' => 'Latex' , 'usage' => null , 'redacted' => false ] ,
                [ 'id' => 6 , 'kind' => 'conditions' , 'text' => 'DM, HTN' , 'usage' => null , 'redacted' => false ] ,
                [ 'id' => 7 , 'kind' => 'conditions' , 'text' => 'No seizures' , 'usage' => null , 'redacted' => false ] ,
                [ 'id' => 8 , 'kind' => 'conditions' , 'text' => 'creatinine 1.2' , 'usage' => null , 'redacted' => false ] ,
            ] ,
            'age' => 'adult' ,
        ] , $parts->toArray());
        $this->assertSame('Rebif = سه بار در هفته' , $parts->originalTexts()[1]);
        $this->assertSame([] , $parts->redactedIds());
    }

    public static function namesThatAreDrugs(): array
    {
        return [
            'Senna'                       => [ [ 'last_name' => 'Senna' ] , 'Senna 8.6 mg' , '[NAME] 8.6 mg' ] ,
            'Asa, written as ASA'         => [ [ 'first_name' => 'Asa' ] , 'ASA 80' , '[NAME] 80' ] ,
            'Li'                          => [ [ 'last_name' => 'Li' ] , 'Li 300 mg' , '[NAME] 300 mg' ] ,
            'number of the bot in a dose' => [ [ 'external_id' => '50010' ] , 'Metformin 500 1-0-1' , 'Metformin [ID]-1' ] ,
            'phone number'                => [ [] , 'Aspirin 09121112233' , 'Aspirin [PHONE]' ] ,
        ];
    }

    #[DataProvider('namesThatAreDrugs')]
    public function test_a_changed_drug_is_marked_and_the_others_are_not(array $identifiers , string $drug , string $scrubbed): void
    {
        $parts = $this->partsOf('Rebif = روزانه یک عدد,'.$drug.' = هر شب یک عدد,Avonex,' , [] , $identifiers);

        $this->assertSame([ [ 'Rebif' , 'daily' , false ] , [ $scrubbed , 'every_night' , true ] , [ 'Avonex' , null , false ] ] , $this->summaryOf($parts));
        $this->assertSame([ 2 ] , $parts->redactedIds());
        // For the page of the clinic only
        $this->assertSame($drug.' = هر شب یک عدد' , $parts->originalTexts()[2]);
    }

    public function test_a_name_inside_of_a_usage_does_not_destroy_the_usage(): void
    {
        $parts = $this->partsOf('Rebif = هر شب یک عدد,' , [] , [ 'first_name' => 'شب' ]);

        $this->assertSame([ [ 'Rebif' , 'every_night' , false ] ] , $this->summaryOf($parts));
    }

    public function test_the_whole_text_is_scrubbed_before_it_is_split(): void
    {
        // The address goes over two parts, so none of them alone looks like it
        $parts = $this->partsOf('Rebif,Hauptstr. 5, 10115 Berlin,Avonex,' , [] , [ 'address' => 'Hauptstr. 5, 10115 Berlin' ]);

        $this->assertSame([ [ 'Rebif' , null , false ] , [ '[ADDRESS]' , null , true ] , [ 'Avonex' , null , false ] ] , $this->summaryOf($parts));
        $this->assertSame('Hauptstr. 5, 10115 Berlin' , $parts->originalTexts()[2]);
        $this->assertSame([ 2 ] , $parts->redactedIds());
    }

    public function test_other_digits_and_letters_are_no_redaction(): void
    {
        $parts = $this->partsOf('متفورمين ۵۰۰ میلی گرم,');

        $this->assertSame([ [ 'متفورمین 500 میلی گرم' , null , false ] ] , $this->summaryOf($parts));
        $this->assertSame('متفورمين ۵۰۰ میلی گرم' , $parts->originalTexts()[1]);
    }

    public function test_a_wide_sign_that_becomes_a_separator_loses_no_text(): void
    {
        $parts = $this->partsOf('Rebif；Avonex,Aspirin,');

        // One entry before and two after it: the entry can not be told apart, so it does not count as checked
        $this->assertSame([ [ 'Rebif Avonex' , null , true ] , [ 'Aspirin' , null , false ] ] , $this->summaryOf($parts));
    }

    public function test_an_unknown_usage_stays_in_the_text(): void
    {
        $this->assertSame([ [ 'Rebif = 3 * a week' , null , false ] ] , $this->summaryOf($this->partsOf('Rebif = 3 * a week,')));
    }

    public function test_the_usages_are_those_of_the_contract(): void
    {
        $contract = json_decode(file_get_contents(__DIR__.'/../../../ai-service/contracts/medication_v1.json') , true);

        $this->assertSame(array_column($contract['usages'] , 'code' , 'phrase') , UsagePhrases::CODES);
        $this->assertSame([ $contract['max_parts'] , $contract['max_prescribed'] , $contract['max_text_length'] ] , [ ScrubbedParts::MAX_PARTS , ScrubbedParts::MAX_PRESCRIBED , ScrubbedParts::MAX_TEXT_LENGTH ]);
    }

    public static function largeRecords(): array
    {
        return [
            'as large as allowed'   => [ str_repeat('Rebif,' , 40) , [ 'note' => str_repeat("a\n" , 60) ] , false ] ,
            'too many drugs'        => [ str_repeat('Rebif,' , 41) , [] , true ] ,
            'too many sentences'    => [ 'Rebif,' , [ 'note' => str_repeat("a\n" , 100) ] , true ] ,
            'a sentence too long'   => [ 'Rebif,' , [ 'note' => str_repeat('پ' , 2001) ] , true ] ,
            'a sentence just right' => [ 'Rebif,' , [ 'note' => str_repeat('پ' , 2000) ] , false ] ,
            'too many bytes'        => [ 'Rebif,' , [ 'note' => str_repeat(str_repeat('پ' , 1900)."\n" , 70) ] , true ] ,
            // Every quotation mark needs two bytes on the way
            'too many signs'        => [ 'Rebif,' , [ 'note' => str_repeat(str_repeat('"' , 1900)."\n" , 70) ] , true ] ,
        ];
    }

    #[DataProvider('largeRecords')]
    public function test_a_record_that_the_service_would_refuse_is_noticed_before(string $prescription , array $texts , bool $is_too_large): void
    {
        $this->assertSame($is_too_large , $this->partsOf($prescription , $texts)->isTooLarge());
    }

    public function test_a_record_without_drugs_has_nothing_to_check(): void
    {
        $this->assertFalse($this->partsOf(' , ,' , [ 'allergies' => 'Penicillin' , 'medication_history' => "\n" ])->hasMedication());
        $this->assertTrue($this->partsOf('Rebif')->hasMedication());
        $this->assertTrue($this->partsOf('' , [ 'medication_history' => 'Aspirin' ])->hasMedication());
    }

    public function test_the_original_texts_do_not_get_into_a_dump(): void
    {
        $parts = $this->partsOf('Rebif,');

        ob_start();
        var_dump($parts);
        $this->assertStringNotContainsString('Rebif' , ob_get_clean().print_r($parts , true).json_encode($parts));
    }
}
