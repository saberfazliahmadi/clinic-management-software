<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** A guideline file of one clinic and what is known about it **/
class Guideline extends Model
{
    const UPLOADED  = 'uploaded' ;
    const EXTRACTED = 'extracted' ;
    const REFUSED   = 'refused' ;

    protected $casts =
    [
        'clinic_id'        => 'integer' , 'uploader_user_id'      => 'integer' , 'publication_year'   => 'integer' ,
        'file_size'        => 'integer' , 'page_count'            => 'integer' , 'pages_not_read'     => 'array' , 'parts_not_read' => 'array' ,
        'entries_left_out' => 'integer' , 'sentences_without_cue' => 'integer' , 'sentences_too_long' => 'integer' ,
    ];

    public function entries()
    {
        return $this->hasMany(GuidelineEntry::class) ;
    }

    public function scopeOfThisClinic($query)
    {
        return $query->where('clinic_id' , findAdminIdFromUsersTable()) ;
    }

    public static function findOfThisClinic($id) : ?self
    {
        return self::ofThisClinic()->find((int) $id) ;
    }

    public function pathOfFile() : string
    {
        return $this->clinic_id.'/'.$this->file_name ;
    }

    /** Saves a checked report of the AI service. Only the first report of a guideline is saved, because its passages have reviews
     @return bool false if the guideline was already read or deleted **/
    public function saveReport(array $report) : bool
    {
        return DB::transaction(function () use ($report)
        {
            $is_first = self::whereKey($this->id)->where('status' , '!=' , self::EXTRACTED)->lockForUpdate()->exists() ;
            if( !$is_first )
            {
                return false ;
            }

            $this->forceFill([
                'status'                => $report['outcome'] ,
                'problem'               => $report['problem'] ,
                'page_count'            => $report['page_count'] ,
                'pages_not_read'        => $report['pages_not_read'] ,
                'parts_not_read'        => $report['parts_not_read'] ,
                'sentences_without_cue' => $report['sentences_without_cue'] ,
                'sentences_too_long'    => $report['sentences_too_long'] ,
                'entries_left_out'      => $report['entries_left_out'] ,
            ])->save() ;

            $rows = array_map(fn (array $entry) =>
            [
                'clinic_id'     => $this->clinic_id ,
                'guideline_id'  => $this->id ,
                'position'      => $entry['position'] ,
                'page'          => $entry['page'] ,
                'section'       => $entry['section'] ,
                'source'        => $entry['source'] ,
                'kind'          => $entry['kind'] ,
                'population'    => $entry['population'] ,
                'has_negation'  => $entry['has_negation'] ,
                'instruction_like' => $entry['instruction_like'] ,
                'original_text' => $entry['quote'] ,
                'created_at'    => now() ,
                'updated_at'    => now() ,
            ] , $report['entries']) ;
            foreach ( array_chunk($rows , 50) as $some_rows )
            {
                GuidelineEntry::insert($some_rows) ;
            }
            return true ;
        }) ;
    }

    public function deleteWithReviews() : void
    {
        GuidelineReview::whereIn('guideline_entry_id' , $this->entries()->select('id'))->toBase()->delete() ;
        $this->entries()->toBase()->delete() ;
        $this->delete() ;
    }
}
