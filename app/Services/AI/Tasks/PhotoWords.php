<?php
namespace App\Services\AI\Tasks;

/** The codes and limits of ai-service/contracts/photo_v1.json with the words of the page. Change both together **/
final class PhotoWords
{
    // As in the form of the health record: 10048 KB
    public const MAX_FILE_BYTES    = 10048 * 1024 ;
    public const PREVIEW_SIDE      = 480 ;
    public const MAX_PREVIEW_BYTES = 200000 ;
    public const PATCH_SIDE        = 28 ;
    public const TOKEN_SIDE        = 1568 ;
    // The small model that knows only invented shapes. At a larger distance a picture is not like its drawings
    public const SHAPE_MODEL       = 'shapes-v1' ;
    public const MOST_DISTANCE     = 1 ;
    public const SECTION_MARGIN    = 20 ;

    // Similar photos of the same clinic. Each photo has 128 numbers from -127 to 127, and 1000 means the same direction
    public const SIMILAR = [ 'numbers' => 128 , 'strongest' => 127 , 'max_candidates' => 2000 , 'most_shown' => 5 , 'least_permille' => 500 ] ;

    public const TYPES = [ 'jpeg' => IMAGETYPE_JPEG , 'png' => IMAGETYPE_PNG , 'gif' => IMAGETYPE_GIF ] ;

    public const LIMITS =
    [
        'smallest_side'     => 200 ,
        'least_content'     => 0.005 ,
        'most_blur'         => 2.5 ,
        'darkest_highlight' => 70 ,
        'brightest_shadow'  => 195 ,
        'least_contrast'    => 25 ,
        'much_clipping'     => 0.3 ,
    ];

    // Each with its meaning, the strictest first
    public const DISPOSITIONS =
    [
        'REFUSED'                  => [ 'This photo was not checked' , 'The file could not be used:' ] ,
        'RETAKE_OR_MANUAL_REVIEW'  => [ 'Take this photo again or look at it closely' , 'With these problems a check of details would only be a guess, so it stopped here. Doctors decide if the photo is good enough.' ] ,
        'NOT_LIKE_TRAINING_IMAGES' => [ 'No quality problem was found, but the shape model does not know such pictures' , 'The fixed rules found no blur and no wrong exposure. They can miss a problem, so please look at the photo on your own. This photo is not like the invented drawings of the small shape model, so the model says nothing about it. This is expected for most real photos, radiographs and pages.' ] ,
        'ADVISORY_ONLY'            => [ 'No quality problem was found' , 'The fixed rules found no blur and no wrong exposure. They can miss a problem, so please look at the photo on your own.' ] ,
    ];

    public const PROBLEMS =
    [
        'not_a_photo'     => 'It is not a JPEG, PNG or GIF photo.' ,
        'incomplete'      => 'The end of the file is missing.' ,
        'too_many_pixels' => 'The photo has more than 40 million pixels.' ,
        'unreadable'      => 'The file is damaged or has an unusual format.' ,
        'too_slow'        => 'Reading the photo took too long.' ,
    ];

    public const REASONS =
    [
        'too_small'    => 'The photo is too small: its shorter side has fewer than 200 pixels.' ,
        'no_content'   => 'Nearly nothing can be seen in the photo.' ,
        'blurry'       => 'The photo is blurry.' ,
        'too_dark'     => 'The photo is too dark.' ,
        'too_bright'   => 'The photo is too bright.' ,
        'low_contrast' => 'Light and dark parts are nearly the same.' ,
    ];

    public const NOTES =
    [
        'clipped'        => 'A large part of the photo is almost black or almost white. This is normal for radiographs and scans of a page. In another photo, details can be missing there.' ,
        'region_at_edge' => 'The part that stands out touches the edge of the photo, so a piece of it can be missing.' ,
    ];

    // Invented shapes and no findings
    public const SHAPES =
    [
        'plain'      => 'no single shape' ,
        'round_spot' => 'one round spot' ,
        'line'       => 'one line' ,
        'ring'       => 'one ring' ,
    ];

    public const METHODS =
    [
        'stands_out'     => 'The part that stands out from a calm background' ,
        'border_trimmed' => 'The photo without its empty border' ,
        'full_frame'     => 'The whole photo, because no part of it stands out clearly' ,
    ];
}
