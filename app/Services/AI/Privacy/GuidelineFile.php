<?php
namespace App\Services\AI\Privacy;

/** A guideline file as the clinic uploaded it. Nothing is removed from it, because a quote has to be exactly the text of the file.
 The form of the upload says so and asks for files without data of patients **/
final class GuidelineFile implements AiPayload
{
    public function __construct(private string $type , private string $content)
    {
    }

    public function toArray() : array
    {
        return [ 'file_type' => $this->type , 'content_base64' => base64_encode($this->content) , 'sha256' => hash('sha256' , $this->content) ] ;
    }
}
