<?php
namespace Tests\Unit\AI;

use App\Services\AI\Http\MalformedRequestException;
use App\Services\AI\Http\RequestSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The signature has to be the same in PHP and in Python. The examples were made with openssl, and pytest reads the same file.
 */
class RequestSignerTest extends TestCase
{
    private static function contract(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../../ai-service/contracts/hmac_v1.json') , true , 512 , JSON_THROW_ON_ERROR);
    }

    private static function casesOf(string $list): array
    {
        $contract = self::contract();
        return array_map(static function ($case) use ($contract)
        {
            return [ $case , $contract ];
        } , array_column($contract[$list] , null , 'name'));
    }

    public static function requests(): array
    {
        return self::casesOf('requests');
    }

    public static function answers(): array
    {
        return self::casesOf('responses');
    }

    public static function malformedRequests(): array
    {
        return self::casesOf('malformed_requests');
    }

    private static function textOfRequest(array $case): string
    {
        return RequestSigner::textOfRequest($case['key_id'] , $case['method'] , $case['path'] , (string) $case['timestamp'] , $case['nonce'] , (string) $case['clinic_id'] , $case['body']);
    }

    #[DataProvider('requests')]
    public function test_a_request_has_the_signature_of_the_contract(array $request, array $contract): void
    {
        $text = self::textOfRequest($request);

        $this->assertSame($request['signed_text'] , $text);
        $this->assertSame($request['signature'] , RequestSigner::sign($text , hex2bin($contract['secret'])));
    }

    #[DataProvider('answers')]
    public function test_an_answer_has_the_signature_of_the_contract(array $answer, array $contract): void
    {
        $text = RequestSigner::textOfAnswer($answer['key_id'] , $answer['nonce'] , $answer['status'] , $answer['body']);

        $this->assertSame($answer['signed_text'] , $text);
        $this->assertSame($answer['signature'] , RequestSigner::sign($text , hex2bin($contract['secret'])));
    }

    #[DataProvider('malformedRequests')]
    public function test_a_malformed_value_is_refused_before_the_text_is_built(array $malformed, array $contract): void
    {
        $this->expectException(MalformedRequestException::class);
        // The whole message, so that it can not hold the value
        $this->expectExceptionMessageMatches('/\AThe field "'.$malformed['field'].'" of the request has a wrong format\z/');

        self::textOfRequest([ $malformed['field'] => $malformed['value'] ] + $contract['requests'][0]);
    }
}
