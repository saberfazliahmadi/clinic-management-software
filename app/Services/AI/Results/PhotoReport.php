<?php
namespace App\Services\AI\Results;

use App\Services\AI\Tasks\PhotoWords;

/** Checks the answer about a photo and works out its decision again. An answer that does not fit in every detail is not used at all **/
final class PhotoReport
{
    private const FIELDS   = [ 'disposition' , 'problem' , 'photo' , 'measures' , 'reasons' , 'notes' , 'region' , 'shape' , 'previews' , 'embedding' , 'similar' ] ;
    private const MEASURES = [ 'content' , 'blur' , 'shadow' , 'highlight' , 'black' , 'white' ] ;
    private const REGION   = [ 'method' , 'left' , 'top' , 'width' , 'height' , 'frame_tokens' , 'region_tokens' , 'saved_permille' ] ;

    // The first and the last bytes of the only two types that a page shows
    private const PREVIEWS =
    [
        'image/jpeg' => [ "\xff\xd8\xff" , "\xff\xd9" ] ,
        'image/png'  => [ "\x89PNG\r\n\x1a\n" , "\x00\x00\x00\x00IEND\xae\x42\x60\x82" ] ,
    ];

    /**
     * @param string $content the photo that was sent
     * @param string[] $candidates the numbers of the other photos that were sent, each with the id of its photo
     * @return array|null the result with the addresses of the previews, the numbers of the photo as bytes and the steps, or nothing if it does not fit
     **/
    public static function of(array $answer , #[\SensitiveParameter] string $content , #[\SensitiveParameter] array $candidates) : ?array
    {
        $result = $answer['result'] ?? null ;
        $steps  = $answer['trace']['steps'] ?? null ;
        if( !AnswerFormat::hasExactly($result , self::FIELDS) || !AnswerFormat::isListOf($steps , AnswerFormat::isStepOfTrace(...)) )
        {
            return null ;
        }

        if( $result['problem'] !== null )
        {
            return self::isRefusal($result) ? $result + [ 'steps' => $steps ] : null ;
        }
        if( !self::isThisPhoto($result['photo'] , $content) || !self::hasValidMeasures($result['measures']) )
        {
            return null ;
        }

        $reasons = self::reasonsToRetake($result['measures'] , min($result['photo']['width'] , $result['photo']['height'])) ;
        if( $result['reasons'] !== $reasons )
        {
            return null ;
        }

        $notes = self::isClipped($result['measures']) ? [ 'clipped' ] : [] ;
        if( $reasons !== [] )
        {
            $has_nothing_else = $result['region'] === null && $result['shape'] === null && $result['previews'] === null && !isset($result['embedding']) && !isset($result['similar']) ;
            return $result['disposition'] === self::decide($reasons) && $result['notes'] === $notes && $has_nothing_else ? $result + [ 'steps' => $steps ] : null ;
        }
        if( !self::isShape($result['shape']) || $result['disposition'] !== self::decide([] , $result['shape']['distance']) )
        {
            return null ;
        }
        // Only the service sees if the part touches the edge
        $can_be_at_edge = ($result['region']['method'] ?? null) === 'stands_out' && $result['notes'] === [ ...$notes , 'region_at_edge' ] ;
        if( ($result['notes'] !== $notes && !$can_be_at_edge) || !self::isRegionOf($result['photo'] , $result['region']) )
        {
            return null ;
        }

        $embedding = self::bytesOfEmbedding($result['embedding']) ;
        $similar   = null ;
        if( $result['disposition'] === 'ADVISORY_ONLY' )
        {
            if( $embedding === null )
            {
                return null ;
            }
            $similar = self::mostSimilar($embedding , $candidates) ;
        }
        // The same list again, so a photo that was not sent can not be in it. For any other photo there is neither a list nor numbers
        if( $result['similar'] !== $similar || ($similar === null && $result['embedding'] !== null) )
        {
            return null ;
        }

        $previews = self::addressesOfPreviews($result) ;
        return $previews === null ? null : [ 'previews' => $previews , 'embedding' => $embedding ] + $result + [ 'steps' => $steps ] ;
    }

    /**
     * The same as vision/similar.py of the service
     * @param string[] $candidates
     * @return array[] the ids of the photos and how similar they are, the newest first if two are the same
     **/
    public static function mostSimilar(#[\SensitiveParameter] string $embedding , #[\SensitiveParameter] array $candidates) : array
    {
        $own     = self::numbersOf($embedding) ;
        $length  = self::product($own , $own) ;
        $similar = [] ;
        foreach ( $candidates as $id => $candidate )
        {
            $other    = self::numbersOf($candidate) ;
            // Whole numbers up to the root and the division, so both sides get exactly the same
            $permille = (int) floor(1000 * self::product($other , $own) / sqrt(self::product($other , $other) * $length)) ;
            if( $permille >= PhotoWords::SIMILAR['least_permille'] )
            {
                $similar[] = [ 'id' => $id , 'permille' => $permille ] ;
            }
        }
        usort($similar , static fn (array $a , array $b) => [ $b['permille'] , $b['id'] ] <=> [ $a['permille'] , $a['id'] ]) ;

        return array_slice($similar , 0 , PhotoWords::SIMILAR['most_shown']) ;
    }

    private static function bytesOfEmbedding(mixed $embedding) : ?string
    {
        $bytes = is_string($embedding) ? base64_decode($embedding , true) : false ;
        if( $bytes === false || base64_encode($bytes) !== $embedding || strlen($bytes) !== PhotoWords::SIMILAR['numbers'] )
        {
            return null ;
        }
        return max(array_map('abs' , self::numbersOf($bytes))) === PhotoWords::SIMILAR['strongest'] ? $bytes : null ;
    }

    /** @return int[] **/
    private static function numbersOf(string $embedding) : array
    {
        return unpack('c*' , $embedding) ;
    }

    private static function product(array $first , array $second) : int
    {
        $sum = 0 ;
        foreach ( $first as $place => $number )
        {
            $sum += $number * $second[$place] ;
        }
        return $sum ;
    }

    /** The quality decides first. The shape model comes last, so it can only make the decision stricter **/
    public static function decide(array $reasons , int|float|null $distance = null) : string
    {
        if( $reasons !== [] )
        {
            return 'RETAKE_OR_MANUAL_REVIEW' ;
        }
        return $distance !== null && $distance <= PhotoWords::MOST_DISTANCE ? 'ADVISORY_ONLY' : 'NOT_LIKE_TRAINING_IMAGES' ;
    }

    /** The same rules as vision/policy.py of the service **/
    public static function reasonsToRetake(array $measures , int $smaller_side) : array
    {
        $limits  = PhotoWords::LIMITS ;
        $reasons = $smaller_side < $limits['smallest_side'] ? [ 'too_small' ] : [] ;
        if( $measures['blur'] === null || $measures['content'] < $limits['least_content'] )
        {
            return [ ...$reasons , 'no_content' ] ;
        }

        return [ ...$reasons , ...array_keys(array_filter([
            'blurry'       => $measures['blur'] > $limits['most_blur'] ,
            'too_dark'     => $measures['highlight'] < $limits['darkest_highlight'] ,
            'too_bright'   => $measures['shadow'] > $limits['brightest_shadow'] ,
            'low_contrast' => $measures['highlight'] - $measures['shadow'] < $limits['least_contrast'] ,
        ])) ] ;
    }

    public static function isClipped(array $measures) : bool
    {
        return $measures['black'] + $measures['white'] >= PhotoWords::LIMITS['much_clipping'] ;
    }

    /** @return int[] the tokens of the frame, those of the region, and how many of 1000 are saved. The same as vision/roi.py of the service **/
    public static function estimateTokens(array $frame , array $region) : array
    {
        $divisor    = max($frame[0] , $frame[1] , PhotoWords::TOKEN_SIDE) * PhotoWords::PATCH_SIDE ;
        $patches_of = static fn (int $side) => intdiv($side * PhotoWords::TOKEN_SIDE + $divisor - 1 , $divisor) ;
        $all        = $patches_of($frame[0]) * $patches_of($frame[1]) ;
        $part       = $patches_of($region[0]) * $patches_of($region[1]) ;

        return [ $all , $part , intdiv(($all - $part) * 1000 , $all) ] ;
    }

    /** @return int[] left, top, width and height of what the shape model saw. The same as vision/roi.py of the service **/
    public static function sectionOf(array $region , array $photo) : array
    {
        $margin = $region['method'] === 'stands_out' ? intdiv(max($region['width'] , $region['height']) * PhotoWords::SECTION_MARGIN , 100) : 0 ;
        $left   = max(0 , $region['left'] - $margin) ;
        $top    = max(0 , $region['top'] - $margin) ;

        return [
            $left , $top ,
            min($photo['width'] , $region['left'] + $region['width'] + $margin) - $left ,
            min($photo['height'] , $region['top'] + $region['height'] + $margin) - $top ,
        ] ;
    }

    private static function isRefusal(array $result) : bool
    {
        return $result['disposition'] === 'REFUSED' && is_string($result['problem']) && isset(PhotoWords::PROBLEMS[$result['problem']])
            && $result['reasons'] === [] && $result['notes'] === []
            && !isset($result['photo']) && !isset($result['measures']) && !isset($result['region']) && !isset($result['shape']) && !isset($result['previews'])
            && !isset($result['embedding']) && !isset($result['similar']) ;
    }

    /** Width and height can change places, because the service turns the photo upright **/
    private static function isThisPhoto(mixed $photo , string $content) : bool
    {
        if( !AnswerFormat::hasExactly($photo , [ 'type' , 'width' , 'height' ]) || !is_string($photo['type']) || !is_int($photo['width']) || !is_int($photo['height']) )
        {
            return false ;
        }
        $size = @getimagesizefromstring($content) ;

        return $size !== false && $size[0] > 0 && $size[1] > 0 && (PhotoWords::TYPES[$photo['type']] ?? null) === $size[2]
            && in_array([ $photo['width'] , $photo['height'] ] , [ [ $size[0] , $size[1] ] , [ $size[1] , $size[0] ] ] , true) ;
    }

    private static function hasValidMeasures(mixed $measures) : bool
    {
        if( !AnswerFormat::hasExactly($measures , self::MEASURES) || !AnswerFormat::isShare($measures['content']) || !AnswerFormat::isShare($measures['black']) || !AnswerFormat::isShare($measures['white']) )
        {
            return false ;
        }
        [ 'blur' => $blur , 'shadow' => $shadow , 'highlight' => $highlight ] = $measures ;
        if( $blur === null )
        {
            return $shadow === null && $highlight === null ;
        }
        return AnswerFormat::isNumber($blur) && is_int($shadow) && is_int($highlight) && $shadow >= 0 && $shadow <= $highlight && $highlight <= 255 ;
    }

    /** A name and scores only for a picture that is like the drawings of the training. For any other they would be a guess **/
    private static function isShape(mixed $shape) : bool
    {
        if( !AnswerFormat::hasExactly($shape , [ 'model' , 'distance' , 'name' , 'scores' ]) || $shape['model'] !== PhotoWords::SHAPE_MODEL || !AnswerFormat::isNumber($shape['distance']) )
        {
            return false ;
        }
        [ 'name' => $name , 'scores' => $scores ] = $shape ;
        if( $shape['distance'] > PhotoWords::MOST_DISTANCE )
        {
            return $name === null && $scores === null ;
        }

        return is_string($name) && AnswerFormat::hasExactly($scores , array_keys(PhotoWords::SHAPES))
            && array_filter($scores , AnswerFormat::isShare(...)) === $scores
            && isset($scores[$name]) && $scores[$name] === max($scores)
            // Each score is rounded on its own
            && abs(array_sum($scores) - 1) < 0.001 ;
    }

    private static function isRegionOf(array $photo , mixed $region) : bool
    {
        if( !AnswerFormat::hasExactly($region , self::REGION) || !is_string($region['method']) || !isset(PhotoWords::METHODS[$region['method']]) || array_filter(array_diff_key($region , [ 'method' => '' ]) , 'is_int') !== array_diff_key($region , [ 'method' => '' ]) )
        {
            return false ;
        }
        $is_inside     = $region['left'] >= 0 && $region['top'] >= 0 && $region['width'] > 0 && $region['height'] > 0
                         && $region['left'] + $region['width'] <= $photo['width'] && $region['top'] + $region['height'] <= $photo['height'] ;
        $is_everything = $region['width'] === $photo['width'] && $region['height'] === $photo['height'] ;

        return $is_inside && $is_everything === ($region['method'] === 'full_frame')
            && [ $region['frame_tokens'] , $region['region_tokens'] , $region['saved_permille'] ] === self::estimateTokens([ $photo['width'] , $photo['height'] ] , [ $region['width'] , $region['height'] ]) ;
    }

    /** @return string[]|null the addresses are written here, so nothing of the service gets into an attribute of the page as it came **/
    private static function addressesOfPreviews(array $result) : ?array
    {
        if( !AnswerFormat::hasExactly($result['previews'] , [ 'frame' , 'region' , 'heatmap' ]) )
        {
            return null ;
        }

        $sizes = [ 'frame' => [ $result['photo']['width'] , $result['photo']['height'] ] , 'region' => [ $result['region']['width'] , $result['region']['height'] ] ] ;
        if( $result['disposition'] === 'ADVISORY_ONLY' )
        {
            $sizes['heatmap'] = array_slice(self::sectionOf($result['region'] , $result['photo']) , 2) ;
        }
        elseif( $result['previews']['heatmap'] !== null )
        {
            return null ;
        }

        $addresses = [] ;
        foreach ( $sizes as $name => $size )
        {
            $address = self::addressOf($result['previews'][$name] , self::sizeOfPreview(...$size)) ;
            if( $address === null )
            {
                return null ;
            }
            $addresses[$name] = $address ;
        }
        return $addresses ;
    }

    private static function addressOf(mixed $preview , array $size) : ?string
    {
        $image = is_string($preview) ? base64_decode($preview , true) : false ;
        // Also refuses spaces and line breaks, which the strict decoder still accepts
        if( $image === false || base64_encode($image) !== $preview || strlen($image) > PhotoWords::MAX_PREVIEW_BYTES )
        {
            return null ;
        }

        foreach ( self::PREVIEWS as $type => [ $first_bytes , $last_bytes ] )
        {
            if( str_starts_with($image , $first_bytes) && str_ends_with($image , $last_bytes) )
            {
                $found = @getimagesizefromstring($image) ;
                return $found !== false && $found['mime'] === $type && [ $found[0] , $found[1] ] === $size ? 'data:'.$type.';base64,'.base64_encode($image) : null ;
            }
        }
        return null ;
    }

    /** The same as vision/photo.py of the service **/
    private static function sizeOfPreview(int $width , int $height) : array
    {
        $longest = max($width , $height) ;
        if( $longest <= PhotoWords::PREVIEW_SIDE )
        {
            return [ $width , $height ] ;
        }
        return [ max(1 , intdiv($width * PhotoWords::PREVIEW_SIDE , $longest)) , max(1 , intdiv($height * PhotoWords::PREVIEW_SIDE , $longest)) ] ;
    }
}
