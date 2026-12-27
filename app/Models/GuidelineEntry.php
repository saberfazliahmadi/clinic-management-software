<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/** A passage of a guideline. Nothing may use it before a doctor of the clinic confirmed it: always ask with searchable() **/
class GuidelineEntry extends Model
{
    const PENDING   = 'pending' ;
    const CONFIRMED = 'confirmed' ;
    const REJECTED  = 'rejected' ;

    const HIGHEST_TRUST = 2 ;

    // What a decision can lead to
    const SAVED     = 'saved' ;
    const NOT_FOUND = 'not_found' ;
    const CHANGED   = 'changed' ;
    const UNCHANGED = 'unchanged' ;

    protected $casts =
    [
        'clinic_id'    => 'integer' , 'guideline_id' => 'integer' , 'position'     => 'integer' , 'page' => 'integer' ,
        'has_negation' => 'boolean' , 'trust_level'  => 'integer' , 'review_round' => 'integer' ,
        'instruction_like' => 'boolean' ,
    ];

    protected static function booted()
    {
        static::updating(static function (self $entry)
        {
            if( $entry->isDirty('original_text') )
            {
                throw new LogicException('The quote of a guideline never changes') ;
            }
        }) ;
    }

    public function guideline()
    {
        return $this->belongsTo(Guideline::class) ;
    }

    public function reviews()
    {
        return $this->hasMany(GuidelineReview::class) ;
    }

    public function scopeSearchable($query)
    {
        return $query->where('status' , self::CONFIRMED)->where('trust_level' , '>' , 0) ;
    }

    public function text() : string
    {
        return $this->refined_text ?? $this->original_text ;
    }

    /** @return string[] the doctors who confirmed exactly the text of today **/
    public function namesOfConfirmingDoctors() : array
    {
        return $this->reviews->where('review_round' , $this->review_round)->where('decision' , '!=' , GuidelineReview::REJECT)
        ->map(static fn (GuidelineReview $review) => $review->reviewer->name ?? 'Deleted user #'.$review->reviewer_user_id)->unique()->values()->all() ;
    }

    /** Saves the decision of a doctor. The row stays locked meanwhile, so of two decisions at the same time the second one sees the first.
     @param int $round of the text that the doctor saw
     @param array $changes text, kind and population, only for a refined passage **/
    public static function review(int $guideline_id , int $id , string $decision , int $reviewer_id , int $round , array $changes = []) : string
    {
        return DB::transaction(static function () use ($guideline_id , $id , $decision , $reviewer_id , $round , $changes)
        {
            $entry = self::where('clinic_id' , findAdminIdFromUsersTable())->where('guideline_id' , $guideline_id)->lockForUpdate()->find($id) ;
            if( $entry === null )
            {
                return self::NOT_FOUND ;
            }
            if( $entry->review_round !== $round )
            {
                return self::CHANGED ;
            }
            return $entry->saveDecision($decision , $reviewer_id , $changes) ? self::SAVED : self::UNCHANGED ;
        }) ;
    }

    private function saveDecision(string $decision , int $reviewer_id , array $changes) : bool
    {
        $doctors = $this->reviews()->where('review_round' , $this->review_round)->where('decision' , '!=' , GuidelineReview::REJECT)->pluck('reviewer_user_id') ;

        if( $decision === GuidelineReview::REJECT )
        {
            if( $this->status === self::REJECTED )
            {
                return false ;
            }
            // The decision belongs to the text of this round. The next round starts without any confirmation
            GuidelineReview::add($this , $decision , $reviewer_id) ;
            $this->forceFill([ 'status' => self::REJECTED , 'trust_level' => 0 , 'review_round' => $this->review_round + 1 ])->save() ;
            return true ;
        }

        if( $decision === GuidelineReview::REFINE )
        {
            $this->forceFill([
                'refined_text' => $changes['text'] === $this->original_text ? null : $changes['text'] ,
                'kind'         => $changes['kind'] ,
                'population'   => $changes['population'] ,
            ]) ;
            if( !$this->isDirty() )
            {
                return false ;
            }
            $this->review_round++ ;
            $trust_level = 1 ;
        }
        else
        {
            if( $doctors->contains($reviewer_id) )
            {
                return false ;
            }
            $trust_level = min(self::HIGHEST_TRUST , $doctors->unique()->count() + 1) ;
        }

        $this->forceFill([ 'status' => self::CONFIRMED , 'trust_level' => $trust_level ])->save() ;
        GuidelineReview::add($this , $decision , $reviewer_id) ;
        return true ;
    }
}
