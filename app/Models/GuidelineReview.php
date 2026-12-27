<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Who decided what about which round of a passage. Rows are only added, and go only together with their guideline **/
class GuidelineReview extends Model
{
    const UPDATED_AT = null ;

    const CONFIRM = 'confirm' ;
    const REFINE  = 'refine' ;
    const REJECT  = 'reject' ;

    protected $casts = [ 'clinic_id' => 'integer' , 'guideline_entry_id' => 'integer' , 'reviewer_user_id' => 'integer' , 'review_round' => 'integer' ] ;

    protected static function booted()
    {
        $refuse = static function () { throw new LogicException('Reviews of a guideline are only added') ; } ;
        static::updating($refuse) ;
        static::deleting($refuse) ;
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class , 'reviewer_user_id') ;
    }

    public static function add(GuidelineEntry $entry , string $decision , int $reviewer_id) : void
    {
        (new self)->forceFill([
            'clinic_id'          => $entry->clinic_id ,
            'guideline_entry_id' => $entry->id ,
            'reviewer_user_id'   => $reviewer_id ,
            'decision'           => $decision ,
            'review_round'       => $entry->review_round ,
        ])->save() ;
    }
}
