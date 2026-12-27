<?php
namespace App\Services\AI\Privacy;

/** A photo of a health record as it is stored. Names can be written in the picture and nobody can remove them for sure, so it is sent
 unchanged and only to a service in the private network (AiSettings::allowsPhotoChecks()). Neither its name, its title nor its id is sent **/
final class PhotoFile implements AiPayload
{
    public function __construct(#[\SensitiveParameter] private string $content)
    {
    }

    public function toArray() : array
    {
        return [ 'content_base64' => base64_encode($this->content) , 'sha256' => hash('sha256' , $this->content) ] ;
    }
}
