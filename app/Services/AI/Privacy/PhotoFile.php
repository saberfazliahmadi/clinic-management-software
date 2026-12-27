<?php
namespace App\Services\AI\Privacy;

/** A photo of a health record as it is stored. Names can be written in the picture and nobody can remove them for sure, so it is sent
 unchanged and only to a service in the private network (AiSettings::allowsPhotoChecks()). Neither its name, its title nor its id is sent.
 With it go the photos to compare with, as their ids and the numbers of the shape model. PhotoEmbedding::comparableWith() takes only those of the same clinic **/
final class PhotoFile implements AiPayload
{
    /** @param string[] $candidates the numbers of other photos, each with the id of its photo **/
    public function __construct(#[\SensitiveParameter] private string $content , #[\SensitiveParameter] private array $candidates)
    {
    }

    public function toArray() : array
    {
        return [
            'content_base64' => base64_encode($this->content) ,
            'sha256'         => hash('sha256' , $this->content) ,
            'candidates'     => array_map(static fn (int $id , string $embedding) => [ 'id' => $id , 'embedding' => base64_encode($embedding) ] , array_keys($this->candidates) , $this->candidates) ,
        ] ;
    }
}
