<?php
namespace App\Models;

use App\LogTypes\LogTypes;
use App\Services\AI\Tasks\PhotoWords;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/** What the shape model saw in a photo: 128 small numbers, to find similar photos of the same clinic.
 They come from the photo of a patient, so they are treated like the photo: never in the log, never for another clinic **/
class PhotoEmbedding extends Model
{
    protected $hidden = [ 'embedding' ] ;

    /**
     * The newest photos that this photo can be compared with: checked by the same model, and only those that a user of this clinic can open
     * @return string[] the numbers, each with the id of its photo
     **/
    public static function comparableWith(patients_photo $photo) : array
    {
        return self::
        where('clinic_id' , findAdminIdFromUsersTable())
        ->where('model_version' , PhotoWords::SHAPE_MODEL)
        ->where('photo_id' , '!=' , $photo->patients_photos_id)
        ->whereIn('photo_id' , patients_photo::ofThisClinic()->select('patients_photos_id'))
        ->latest('photo_id')
        ->limit(PhotoWords::SIMILAR['max_candidates'])
        ->pluck('embedding' , 'photo_id')
        ->all() ;
    }

    /** Call this only with a checked report. Without numbers the photo was not accepted, and then older ones must not stay either.
     An error of this table is only logged, because the doctor still needs the result of the check **/
    public static function remember(patients_photo $photo , #[\SensitiveParameter] string $content , #[\SensitiveParameter] ?string $embedding) : void
    {
        try
        {
            if( $embedding === null )
            {
                self::where('photo_id' , $photo->patients_photos_id)->delete() ;
                return ;
            }

            // One query, so two checks of the same photo at the same time do not disturb each other
            self::upsert([
                'clinic_id'     => $photo->patients_photos_dr_related_id ,
                'photo_id'      => $photo->patients_photos_id ,
                'model_version' => PhotoWords::SHAPE_MODEL ,
                'photo_sha256'  => hash('sha256' , $content) ,
                'embedding'     => $embedding ,
            ] , [ 'photo_id' ] , [ 'clinic_id' , 'model_version' , 'photo_sha256' , 'embedding' ]) ;
        }
        catch (Throwable $exception)
        {
            LogTypes::runExceptionLog($exception) ;
        }
    }
}
