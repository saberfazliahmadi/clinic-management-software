<?php
use App\Services\AI\Tasks\GuidelineWords ;

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

// call the header include.
include 'layout/header.php' ;

// After a wrong request a field can hold anything, also a list
$typed_value    = static fn (string $field) : string => is_scalar(old($field)) ? (string) old($field) : '' ;
$options        = static function (array $choices , string $field) use ($typed_value) : string
{
    $html = '<option value="" >Please choose</option>' ;
    foreach ( $choices as $value => $text )
    {
        $html .= '<option value="'.e($value).'"'.($value === $typed_value($field) ? ' selected' : '').' >'.e($text).'</option>' ;
    }
    return $html ;
} ;
$style_of_label = 'display:block;text-align:left;margin-top:20px;font-size:17px;' ;

echo '
<!-- page content -->
<div class="right_col" role="main">

    <center>
        <h3>'.e($title_of_page).'</h3>
    </center>

    <div class="col-md-8 col-sm-12 col-xs-12" style="margin-bottom:100px;text-align:left;font-size:16px;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>
        <div class="alert alert-danger" role="note" style="color:#333;text-shadow:none;" >
            <strong>Do not upload a file with data of patients.</strong>
            The file is stored for your clinic, and when you press the button to read it, it is sent without any change to the AI service of this server.
        </div>

        <form method="POST" action="'.route('guidelines.store').'" enctype="multipart/form-data" >
            <input type="hidden" name="_token" value="'.csrf_token().'" >

            <label for="guideline_title" style="'.$style_of_label.'" > * Title </label>
            <input id="guideline_title" type="text" name="title" value="'.e($typed_value('title')).'" required maxlength="255" class="form-control" autocomplete="off" >

            <label for="guideline_year" style="'.$style_of_label.'" > * Year of the publication </label>
            <input id="guideline_year" type="number" name="publication_year" value="'.e($typed_value('publication_year')).'" required min="1950" max="'.now()->year.'" class="form-control" >

            <label for="guideline_language" style="'.$style_of_label.'" > * Language </label>
            <select id="guideline_language" name="language" required class="form-control" >'.$options(GuidelineWords::LANGUAGES , 'language').'</select>

            <label for="guideline_population" style="'.$style_of_label.'" > * For which patients is it? </label>
            <select id="guideline_population" name="population" required class="form-control" >'.$options(GuidelineWords::POPULATIONS_OF_GUIDELINE , 'population').'</select>

            <label for="guideline_file" style="'.$style_of_label.'" > * File: PDF (up to '.GuidelineWords::MAX_PAGES.' pages), DOCX or TXT, up to '.e($max_megabytes).' MB </label>
            <input id="guideline_file" type="file" name="file" required accept=".pdf,.docx,.txt" class="form-control" style="height:auto;" >

            <button type="submit" class="btn btn-success" style="margin-top:25px;font-size:20px;" >
                <i class="fa fa-upload" aria-hidden="true"></i> Upload
            </button>
        </form>
    </div>
</div>
<!-- /page content -->' ;

// call the footer include.
include 'layout/footer.php' ;
