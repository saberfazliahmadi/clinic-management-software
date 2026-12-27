<?php
namespace App\Services\AI;

use App\Services\AI\Http\RequestSigner;
use JsonSerializable;
use Symfony\Component\HttpFoundation\IpUtils;

/** The settings of the connection to the AI service. Unclear or unsafe settings count as no settings **/
final class AiSettings implements JsonSerializable
{
    // Not every private address: 169.254.169.254 belongs to the cloud provider of a server
    private const PRIVATE_NETWORKS = [ '127.0.0.0/8' , '10.0.0.0/8' , '172.16.0.0/12' , '192.168.0.0/16' , '::1/128' , 'fc00::/7' ] ;

    private bool $is_enabled ;
    private bool $has_clinical_checks ;
    private ?string $url ;
    private ?string $key ;
    private ?string $key_id ;

    public function __construct(#[\SensitiveParameter] array $settings)
    {
        $this->is_enabled = filter_var($settings['enabled'] ?? false , FILTER_VALIDATE_BOOLEAN) ;
        // A second switch: the connection test sends an invented text, but the checks send texts of patients
        $this->has_clinical_checks = filter_var($settings['clinical_checks'] ?? false , FILTER_VALIDATE_BOOLEAN) ;
        $this->url        = $this->prepareUrl((string) ($settings['url'] ?? '')) ;
        $this->key        = $this->prepareKey((string) ($settings['secret'] ?? '')) ;
        $this->key_id     = RequestSigner::isValid('key_id' , (string) ($settings['key_id'] ?? '')) ? $settings['key_id'] : null ;
    }

    public static function fromConfig() : self
    {
        return new self((array) config('services.ai')) ;
    }

    public function isDisabled() : bool
    {
        return !$this->is_enabled ;
    }

    public function allowsClinicalChecks() : bool
    {
        return $this->is_enabled && $this->has_clinical_checks ;
    }

    /** A photo can not be scrubbed, so the service has to be in the private network, also with https **/
    public function allowsPhotoChecks() : bool
    {
        return $this->allowsClinicalChecks() && $this->url !== null && $this->isPrivateHost(self::partsOf($this->url)['host']) ;
    }

    public function isReady() : bool
    {
        return $this->is_enabled && isset($this->url , $this->key , $this->key_id) ;
    }

    public function url() : string
    {
        return $this->url ;
    }

    public function key() : string
    {
        return $this->key ;
    }

    public function keyId() : string
    {
        return $this->key_id ;
    }

    public function __debugInfo() : array
    {
        return [ 'is_ready' => $this->isReady() ] ;
    }

    public function jsonSerialize() : array
    {
        return $this->__debugInfo() ;
    }

    // Only scheme, host and port. The texts are not encrypted with http, so it has to stay in the private network
    private function prepareUrl(string $url) : ?string
    {
        $parts = self::partsOf($url) ;

        return $parts !== null && ($parts['scheme'] === 'https' || $this->isPrivateHost($parts['host'])) ? rtrim($url , '/') : null ;
    }

    private static function partsOf(string $url) : ?array
    {
        if( !preg_match('~\A(https?)://(\[[0-9a-f:]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?/?\z~i' , $url , $parts) || (int) ($parts[3] ?? 1) > 65535 )
        {
            return null ;
        }
        return [ 'scheme' => strtolower($parts[1]) , 'host' => strtolower($parts[2]) ] ;
    }

    private function isPrivateHost(string $host) : bool
    {
        $address = trim($host , '[]') ;
        if( filter_var($address , FILTER_VALIDATE_IP) )
        {
            return IpUtils::checkIp($address , self::PRIVATE_NETWORKS) ;
        }

        // A name without a dot is a computer of the own network, for example a service of Docker Compose
        return $host === 'host.docker.internal' || preg_match('/\A[a-z][a-z0-9-]*\z/' , $host) === 1 ;
    }

    private function prepareKey(#[\SensitiveParameter] string $secret) : ?string
    {
        return preg_match('/\A(?:[0-9a-f]{2}){32,128}\z/i' , $secret) ? hex2bin($secret) : null ;
    }
}
