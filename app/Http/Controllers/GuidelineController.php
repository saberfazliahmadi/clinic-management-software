<?php
namespace App\Http\Controllers;

use App\Http\Requests\GuidelinesStoreRequest;
use App\Models\ActivityLog;
use App\Models\Guideline;
use App\Models\GuidelineEntry;
use App\Responses\Responses;
use App\Rules\CheckUploadedGuidelineRule;
use App\Services\AI\AiNotice;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Tasks\GuidelineExtraction;
use App\Services\AI\Tasks\GuidelineWords;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** The guideline files of a clinic. The AI service is asked only by extract(), after its button was pressed.
 The id is a parameter of the methods, because $request->id reads the fields of the form before the address **/
class GuidelineController extends Controller
{
    private const DISK             = 'guidelines' ;
    private const PASSAGES_ON_PAGE = 20 ;
    private const ALREADY_READ     = 'This guideline was already read, so nothing was changed.' ;
    private const REASONS          =
    [
        AiResult::BUSY           => 'The AI service reads other files at the moment. Please try it again in a few seconds.' ,
        AiResult::REFUSED        => 'The AI service did not accept this file. If this happens every time, please tell the person who runs this server.' ,
        AiResult::INVALID_ANSWER => 'The answer of the AI service could not be used, so nothing was saved.' ,
    ];

    public function index()
    {
        try
        {
            $guidelines = Guideline::ofThisClinic()
            ->withCount([ 'entries' , 'entries as pending_count' => static fn ($query) => $query->where('status' , GuidelineEntry::PENDING) ])
            ->latest('id')->paginate(self::PASSAGES_ON_PAGE) ;
            return Responses::view('back.guidelines_index' , [ 'title_of_page' => 'Guidelines' , 'notice' => AiNotice::TEXT , 'guidelines' => $guidelines ]) ;
        }
        catch (Throwable $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not open the guidelines!' , $exception ) ;
        }
    }

    public function create()
    {
        return Responses::view('back.guidelines_create' ,
        [
            'title_of_page' => 'Add a Guideline' ,
            'notice'        => AiNotice::TEXT ,
            // PHP can allow less than the application
            'max_megabytes' => intdiv((int) min(GuidelineWords::MAX_FILE_BYTES , UploadedFile::getMaxFilesize()) , 1024 * 1024) ,
        ]) ;
    }

    public function store(GuidelinesStoreRequest $request)
    {
        $file      = $request->file('file') ;
        $type      = CheckUploadedGuidelineRule::typeOf($file) ;
        $guideline = new Guideline ;
        try
        {
            $sha256   = hash_file('sha256' , $file->getRealPath()) ;
            $existing = Guideline::ofThisClinic()->where('file_sha256' , $sha256)->first() ;
            if( $existing !== null )
            {
                return Responses::failed( 'guidelines.show' , $existing->id , 'Your clinic already has this file, so it was NOT uploaded again.' ) ;
            }

            $guideline->forceFill([
                'clinic_id'        => findAdminIdFromUsersTable() ,
                'uploader_user_id' => Auth::id() ,
                'title'            => $request->title ,
                'language'         => $request->language ,
                'publication_year' => $request->publication_year ,
                'population'       => $request->population ,
                // Nothing of the name on the computer of the user is kept
                'file_name'        => bin2hex(random_bytes(20)).'.'.$type ,
                'file_type'        => $type ,
                'file_size'        => $file->getSize() ,
                'file_sha256'      => $sha256 ,
                'status'           => Guideline::UPLOADED ,
            ]) ;
            // An error of the disk also removes the row, and the file is stored last, so a failed row leaves no file behind
            DB::transaction(static function () use ($guideline , $file)
            {
                $guideline->save() ;
                $file->storeAs(dirname($guideline->pathOfFile()) , basename($guideline->pathOfFile()) , self::DISK) ;
            }) ;
        }
        catch (Throwable $exception)
        {
            return Responses::failedWithException( 'guidelines.create' , '' , 'The guideline WAS NOT uploaded!' , $exception ) ;
        }

        ActivityLog::record('guideline.upload' , $guideline->id) ;
        return Responses::success( 'guidelines.show' , $guideline->id , 'The guideline was uploaded. Now the AI service can look for its passages.' ) ;
    }

    public function show(Request $request , $id)
    {
        try
        {
            $guideline = Guideline::findOfThisClinic($id) ;
            if( $guideline === null )
            {
                return $this->answerThatItDoesNotExist() ;
            }

            $choices = [ GuidelineEntry::PENDING , GuidelineEntry::CONFIRMED , GuidelineEntry::REJECTED , 'all' ] ;
            $status  = in_array($request->query('status') , $choices , true) ? $request->query('status') : GuidelineEntry::PENDING ;
            $counts  = $guideline->entries()->toBase()->selectRaw('status , count(*) as number')->groupBy('status')->pluck('number' , 'status') ;
            $entries = $guideline->entries()->with('reviews.reviewer:id,name')
            ->when($status !== 'all' , static fn ($query) => $query->where('status' , $status))
            ->orderBy('position')->paginate(self::PASSAGES_ON_PAGE)->appends([ 'status' => $status ]) ;

            return Responses::view('back.guidelines_show' ,
            [
                'title_of_page' => 'Guideline' ,
                'notice'        => AiNotice::TEXT ,
                'guideline'     => $guideline ,
                'entries'       => $entries ,
                'status'        => $status ,
                'counts'        => array_replace(array_fill_keys($choices , 0) , $counts->all() , [ 'all' => $counts->sum() ]) ,
            ]) ;
        }
        catch (Throwable $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not open this guideline!' , $exception ) ;
        }
    }

    // Only a download, so that nothing inside of the file can run as a page of this website
    public function showFile($id)
    {
        $guideline = Guideline::findOfThisClinic($id) ;
        $disk      = Storage::disk(self::DISK) ;
        if( $guideline === null || !$disk->exists($guideline->pathOfFile()) )
        {
            abort(404) ;
        }

        ActivityLog::record('guideline.view_file' , $guideline->id) ;
        return $disk->download($guideline->pathOfFile() , 'guideline-'.$guideline->id.'.'.$guideline->file_type ,
        [
            'Content-Type'           => GuidelineWords::FILE_TYPES[$guideline->file_type] ,
            'X-Content-Type-Options' => 'nosniff' ,
            'Cache-Control'          => 'private, no-store' ,
        ]) ;
    }

    public function extract(GuidelineExtraction $extraction , $id)
    {
        try
        {
            $guideline = Guideline::findOfThisClinic($id) ;
            if( $guideline === null )
            {
                return $this->answerThatItDoesNotExist() ;
            }
            if( $guideline->status === Guideline::EXTRACTED )
            {
                return Responses::failed( 'guidelines.show' , $guideline->id , self::ALREADY_READ ) ;
            }

            $result = $extraction->run($guideline->file_type , Storage::disk(self::DISK)->get($guideline->pathOfFile())) ;
            if( !$result->isAvailable() )
            {
                return Responses::failed( 'guidelines.show' , $guideline->id , AiNotice::explain($result , self::REASONS) ) ;
            }
            $report = $result->data() ;
            if( !$guideline->saveReport($report) )
            {
                return Responses::failed( 'guidelines.show' , $guideline->id , self::ALREADY_READ ) ;
            }
        }
        catch (Throwable $exception)
        {
            return Responses::failedWithException( 'guidelines.show' , (int) $id , 'We have an error to read this guideline!' , $exception ) ;
        }

        ActivityLog::record('guideline.extract' , $guideline->id) ;
        if( $report['outcome'] === Guideline::REFUSED )
        {
            return Responses::failed( 'guidelines.show' , $guideline->id , 'This file could not be read. '.GuidelineWords::PROBLEMS[$report['problem']] ) ;
        }
        return Responses::success( 'guidelines.show' , $guideline->id , count($report['entries']).' passages were found. None of them is used before a doctor of your clinic confirmed it.' ) ;
    }

    public function destroy($id)
    {
        try
        {
            $guideline = Guideline::findOfThisClinic($id) ;
            if( $guideline === null )
            {
                return $this->answerThatItDoesNotExist() ;
            }
            // The file goes last: if it can not be deleted, the rows stay too
            DB::transaction(static function () use ($guideline)
            {
                $guideline->deleteWithReviews() ;
                Storage::disk(self::DISK)->delete($guideline->pathOfFile()) ;
            }) ;
        }
        catch (Throwable $exception)
        {
            return Responses::failedWithException( 'guidelines.index' , '' , 'The guideline WAS NOT deleted!' , $exception ) ;
        }

        ActivityLog::record('guideline.delete' , $guideline->id) ;
        return Responses::success( 'guidelines.index' , '' , 'The guideline, its file and its passages were deleted.' ) ;
    }

    private function answerThatItDoesNotExist()
    {
        return Responses::failed( 'guidelines.index' , '' , 'The requested guideline does not exist!' ) ;
    }
}
