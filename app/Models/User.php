<?php
namespace App\Models;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes ;
    protected $primaryKey = 'id' ;

    /**
     * Every user has their own row with settings, so a new member of staff gets a copy of these settings of the owner.
     * The SMS credit is not one of them, it belongs to the owner.
     */
    private const SETTINGS_COPIED_TO_NEW_STAFF = [
        'clinic_doctors_name' ,
        'financial_management' ,
        'gap_time_between_appointments' ,
        'cms_menu_title' ,
        'common_drug' ,
        'common_diet' ,
        'common_return_date' ,
        'common_hypersensitivity' ,
        'options_for_user' ,
        'phone_number' ,
        'contact_address' ,
        'college_branch' ,
        'company_name' ,
        'website' ,
        'language' ,
        'telegram' ,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'id' ,
        'name',
        'phone',
        'gender',
        'dob',
        'user_level' ,
        'email',
        'email_verified_at',
        'password' ,
        'gap_time_between_appointments' ,
        'company_name' ,
        'contact_address' ,
        'college' ,
        'college_branch' ,
        'phone_number' ,
        'mobile_number' ,
        'website' ,
        'user_ip' ,
        'http_user_agent' ,
        'status' ,
        'language' ,
        'telegram' ,
        'common_hypersensitivity' ,
        'cms_menu_title' ,
        'common_drug' ,
        'common_diet' ,
        'common_return_date' ,
        'clinic_doctors_name' ,
        'notif_sms_credit' ,
        'financial_management' ,
        'options_for_user' ,
        'remember_token' ,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    public static function scopename($query,$this_user_name)
    {
        return $query->where('name' , $this_user_name) ;
    }

    public static function scopeid($query,$Auth_user_id)
    {
        return $query->where('id' , $Auth_user_id) ;
    }

    public function scopeequalThisToAdminIdFromUserTable($query, $equal_this)
    {
        return $query->where($equal_this, findAdminIdFromUsersTable()) ;
    }

    /** The name of the clinic and its SMS credit count only on the row of the owner, not on the rows of the staff **/
    public static function ownerOfThisClinic()
    {
        return self::find(findAdminIdFromUsersTable()) ;
    }

    public function nameOfClinic() : string
    {
        return trim((string) $this->college_branch) !== '' ? $this->college_branch : $this->name ;
    }

    /** One conditional update, so two requests can not use the same credit. Gives false when there is no credit **/
    public static function useOneSmsCreditOfThisClinic() : bool
    {
        return self::id(findAdminIdFromUsersTable())->where('notif_sms_credit' , '>' , 0)->decrement('notif_sms_credit') === 1 ;
    }

    public static function giveBackOneSmsCreditOfThisClinic() : void
    {
        self::id(findAdminIdFromUsersTable())->increment('notif_sms_credit') ;
    }

    public static function fetchMainSettingsOfSoftwareFormData()
    {
        return self::
        id(Auth::id())
        ->name(Auth::user()->name)
        ->limit('1')
        ->first();
    }

    public static function updateMainSettingsOfSoftwareForm( $common_drug, $common_diet, $common_return_date, $phone_number, $college_branch, $contact_address, $common_hypersensitivity, $options_for_user, $cms_menu_title, $gap_time_between_appointments, $clinic_doctors_name , $financial_management )
    {
        return self::
        name(Auth::user()->name)
        ->id(Auth::id())
        ->limit('1')
        ->update(
        [
            'common_drug'                   => $common_drug,
            'common_diet'                   => $common_diet,
            'common_return_date'            => $common_return_date,
            'phone_number'                  => $phone_number,
            'college_branch'                => $college_branch,
            'contact_address'               => $contact_address,
            'common_hypersensitivity'       => $common_hypersensitivity,
            'options_for_user'              => $options_for_user,
            'cms_menu_title'                => $cms_menu_title,
            'gap_time_between_appointments' => $gap_time_between_appointments,
            'clinic_doctors_name'           => $clinic_doctors_name ,
            'financial_management'          => $financial_management
        ]);
    }

    public static function updateMainSettingsOfSoftwareFormForSuperAdmin($id_of_user , $name_of_user , $common_drug, $common_diet, $common_return_date, $phone_number, $college_branch, $contact_address, $common_hypersensitivity, $options_for_user, $cms_menu_title, $gap_time_between_appointments, $clinic_doctors_name , $request_status_of_user , $request_level_of_user , $financial_management )
    {
        return self::
        name($name_of_user)
        ->id($id_of_user)
        ->limit('1')
        ->update(
        [
            'common_drug'                   => $common_drug,
            'common_diet'                   => $common_diet,
            'common_return_date'            => $common_return_date,
            'phone_number'                  => $phone_number,
            'college_branch'                => $college_branch,
            'contact_address'               => $contact_address,
            'common_hypersensitivity'       => $common_hypersensitivity,
            'options_for_user'              => $options_for_user,
            'cms_menu_title'                => $cms_menu_title,
            'gap_time_between_appointments' => $gap_time_between_appointments,
            'clinic_doctors_name'           => $clinic_doctors_name ,
            'user_level'                    => $request_level_of_user ,
            'status'                        => $request_status_of_user ,
            'financial_management'          => $financial_management ,
        ]);
    }

    /**
     * The levels that the owner of a clinic can give to staff.
     */
    public static function levelsOfStaff() : array
    {
        return [
            config('global.user_level')  => 'User' ,
            config('global.admin_level') => 'Admin' ,
        ];
    }

    public function isClinicOwner() : bool
    {
        return $this->parent_id === null ;
    }

    public static function createStaffOfThisClinic(string $name , string $email , string $phone , string $level_of_user , string $hashed_password) : self
    {
        $staff = new self( Auth::user()->only(self::SETTINGS_COPIED_TO_NEW_STAFF) + [
            'name'       => $name ,
            'email'      => $email ,
            'phone'      => $phone ,
            'user_level' => $level_of_user ,
            'password'   => $hashed_password ,
        ]);
        // Not in $fillable, so that no form can move a user to another clinic
        $staff->parent_id = Auth::id() ;
        $staff->save() ;

        return $staff ;
    }

    public static function allUsersRelatedToThisSuperAdmin()
    {
        return self::
        where('parent_id',Auth::id())
        ->get();
    }

    public static function runChangePasswordForm($hashed_new_password)
    {
        return self::
        select( [ 'id' , 'name' , 'password' ] )
        ->id(Auth::id())
        ->name(Auth::user()->name)
        ->limit('1')
        ->update(['password' => $hashed_new_password ]);
    }

    public static function countExistanceOfParentIdRelatedToThisIdOfUser($id_of_user)
    {
        return self::
        select(['id','parent_id'])
        ->where([ 'id'        => $id_of_user ,
                   'parent_id' => Auth::id() ])
        ->limit('1')
        ->count() ;
    }
}