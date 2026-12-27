<?php
namespace App\Services\AI\Tasks;

/** The fixed answers to "how often" in the EHR form. They are sent as codes, because a name such as "شب" is also a word in them.
 A new answer in the form needs a line here and in ai-service/contracts/medication_v1.json **/
final class UsagePhrases
{
    public const CODES =
    [
        'روزانه یک عدد'                       => 'daily' ,
        'هر شب یک عدد'                        => 'every_night' ,
        'مصرف موضعی سه بار در روز'            => 'on_the_skin_three_times_daily' ,
        'مصرف موضعی دو بار در روز'            => 'on_the_skin_twice_daily' ,
        'هم اکنون همین یک بار'                => 'once_now' ,
        'صبح ها قبل از صبحانه'                => 'before_breakfast' ,
        'بعد از نهار'                         => 'after_lunch' ,
        'بعد از شام'                          => 'after_dinner' ,
        'بعد صبحانه و بعد از شام'             => 'after_breakfast_and_dinner' ,
        'بعد از صبحانه بعد از نهار بعد از شام' => 'after_every_meal' ,
        'هر چهار ساعت'                        => 'every_4_hours' ,
        'هر شش ساعت'                          => 'every_6_hours' ,
        'بعد از صبحانه و بعد از نهار'         => 'after_breakfast_and_lunch' ,
        'به هنگام نیاز یا به هنگام درد'       => 'when_needed' ,
        'یک روز در میان'                      => 'every_second_day' ,
        'سه بار در هفته'                      => 'three_times_a_week' ,
        'هفتگی'                               => 'weekly' ,
        'ماهانه'                              => 'monthly' ,
        'هر شش ماه'                           => 'every_6_months' ,
        '45 روز یک بار'                       => 'every_45_days' ,
        'هر دو ماه یک بار'                    => 'every_2_months' ,
    ];

    /** @return array{0: string , 1: ?string} the drug and the code, or the whole text when it does not end with a known answer **/
    public static function take(string $drug) : array
    {
        $place = strrpos($drug , ' = ') ;
        $code  = $place === false ? null : self::CODES[trim(substr($drug , $place + 3))] ?? null ;
        return $code === null ? [ $drug , null ] : [ trim(substr($drug , 0 , $place)) , $code ] ;
    }
}
