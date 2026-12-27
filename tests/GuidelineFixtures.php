<?php
namespace Tests;

use App\Models\Guideline;
use App\Models\GuidelineEntry;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The invented guidelines of ai-service/evaluation, and rows of a guideline that was already read.
 */
trait GuidelineFixtures
{
    protected function fakeGuidelineDisk(): void
    {
        Storage::fake('guidelines' , config('filesystems.disks.guidelines'));
    }

    protected static function pathOfGuideline(string $name): string
    {
        return dirname(__DIR__).'/ai-service/evaluation/fixtures/'.$name;
    }

    protected static function guidelineFile(string $name = 'quelvatrin_2025_de.pdf', ?string $name_on_the_computer = null): UploadedFile
    {
        return new UploadedFile(self::pathOfGuideline($name) , $name_on_the_computer ?? $name , null , null , true);
    }

    protected static function guidelineForm(array $changes = []): array
    {
        return $changes + [
            'title'            => 'Quelvatrin bei Erwachsenen' ,
            'language'         => 'de' ,
            'publication_year' => '2025' ,
            'population'       => 'adult' ,
            'file'             => self::guidelineFile() ,
        ];
    }

    protected function createGuidelineOf(User $clinic_owner, array $attributes = []): Guideline
    {
        $guideline = (new Guideline)->forceFill($attributes + [
            'clinic_id'        => $clinic_owner->id ,
            'uploader_user_id' => $clinic_owner->id ,
            'title'            => 'Quelvatrin bei Erwachsenen' ,
            'language'         => 'de' ,
            'publication_year' => 2025 ,
            'population'       => 'adult' ,
            'file_name'        => bin2hex(random_bytes(20)).'.pdf' ,
            'file_type'        => 'pdf' ,
            'file_size'        => filesize(self::pathOfGuideline('quelvatrin_2025_de.pdf')) ,
            'file_sha256'      => bin2hex(random_bytes(32)) ,
            'status'           => Guideline::UPLOADED ,
        ]);
        $guideline->save();
        Storage::disk('guidelines')->put($guideline->pathOfFile() , file_get_contents(self::pathOfGuideline('quelvatrin_2025_de.pdf')));

        return $guideline->fresh();
    }

    protected function createEntryOf(Guideline $guideline, array $attributes = []): GuidelineEntry
    {
        $entry = (new GuidelineEntry)->forceFill($attributes + [
            'clinic_id'     => $guideline->clinic_id ,
            'guideline_id'  => $guideline->id ,
            'position'      => 1 + GuidelineEntry::where('guideline_id' , $guideline->id)->count() ,
            'page'          => 1 ,
            'section'       => '1 Dosierung' ,
            'source'        => 'text' ,
            'kind'          => 'dose' ,
            'population'    => 'adult' ,
            'has_negation'  => false ,
            'original_text' => 'Die Tageshöchstdosis für Erwachsene beträgt 20 mg.' ,
        ]);
        $entry->save();

        return $entry->fresh();
    }
}
