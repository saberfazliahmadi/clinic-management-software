<?php
namespace App\Models;
use Database\Factories\PatientsPhotoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class patients_photo extends Model
{
    use SoftDeletes , HasFactory ;
    protected $primaryKey = 'patients_photos_id' ;
    protected $fillable = [
        'patients_photos_file_name' ,
        'patients_photos_file_description' ,
        'patients_photos_patient_related_id' ,
        'patients_photos_dr_related_id'
    ] ;

    /**
     * Create a new factory instance for the model.
     *
     * @return \Illuminate\Database\Eloquent\Factories\Factory
     */
    protected static function newFactory()
    {
        return new PatientsPhotoFactory() ;
    }

    public function scopeequalThisToAdminIdFromUserTable($query, $equal_this)
    {
        return $query->where($equal_this, findAdminIdFromUsersTable()) ;
    }

    protected static function booted()
    {
        // Before the photo, so that an error leaves nothing of a deleted photo behind
        static::deleting(static function (patients_photo $photo)
        {
            PhotoEmbedding::where('photo_id' , $photo->patients_photos_id)->delete() ;
        }) ;
    }

    static function resultOfPatientEhrPhoto($request_patient_id)
    {
        return self::
        equalThisToAdminIdFromUserTable('patients_photos_dr_related_id')
        ->where( 'patients_photos_patient_related_id' , $request_patient_id )
        ->latest('patients_photos_id')
        ->get() ;
    }

    /** The photos that a user of this clinic can open. Those of a deleted patient are not among them **/
    public function scopeOfThisClinic($query)
    {
        return $query
        ->equalThisToAdminIdFromUserTable('patients_photos_dr_related_id')
        ->whereIn( 'patients_photos_patient_related_id' , patients_general_info::equalThisToAdminIdFromUserTable('patient_dr_related_id')->select('patient_id') ) ;
    }

    static function findPhotoOfThisClinic($photo_id)
    {
        return self::ofThisClinic()->where( 'patients_photos_id' , (int) $photo_id )->first() ;
    }

    /** The place of the file on the ehr_photos disk **/
    public function pathOfFile()
    {
        return $this->patients_photos_dr_related_id.'/'.$this->patients_photos_patient_related_id.'/para/'.$this->patients_photos_file_name ;
    }

    static function store_patient_photo_from_ehr_page($fileName, $request_keyboard_paraclinic_file_title, $request_patient_id )
    {
        return self::create(
            [
                'patients_photos_file_name'          => $fileName,
                'patients_photos_file_description'   => $request_keyboard_paraclinic_file_title,
                'patients_photos_patient_related_id' => $request_patient_id,
                'patients_photos_dr_related_id'      => findAdminIdFromUsersTable()
            ]
        );
    }

}