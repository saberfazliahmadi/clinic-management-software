<?php
use Illuminate\Support\Facades\Auth;

if (!function_exists('encryptDecrypt'))
{
    function encryptDecrypt($action, $string)
    {
        $output         = false;
        $encrypt_method = "AES-256-CBC";
        // A guest has no clinic id
        $secret_key     = (string) findAdminIdFromUsersTable();
        $secret_iv      = $secret_key;
        $string         = (string) $string;
        // hash
        $key            = hash('sha256', $secret_key);
        // iv - encrypt method AES-256-CBC expects 16 bytes - else you will get a warning
        $iv             = substr(hash('sha256', $secret_iv), 0, 16);
        if ($action === 'encrypt')
        {
            $output = openssl_encrypt($string, $encrypt_method, $key, 0, $iv);
            $output = base64_encode($output);
        }
        elseif ($action === 'decrypt')
        {
            $output = openssl_decrypt(base64_decode($string), $encrypt_method, $key, 0, $iv);
        }
        return $output ;
    }
}

if (!function_exists('findAdminIdFromUsersTable'))
{
    function findAdminIdFromUsersTable()
    {
        if(Auth::user() !== null)
        {
            // If the user has a parent_id so user_level = 'global.user_level' OR user_level = 'global.admin_level' ,So we return Auth::user()->parent_id
            if (strlen((string) Auth::user()->parent_id) > 0)
            {
                return Auth::user()->parent_id;
            }
            // If the user DOES NOT have parent_id so user_level='global.super_admin_level' , So we return Auth::id()
            return Auth::id();
        }
    }
}

if (!function_exists('jsonForScript'))
{
    /** For values inside a <script> tag. e() is only for HTML and does not protect them.
    The flags keep the value from closing the script tag or the quotes around it **/
    function jsonForScript($value)
    {
        return json_encode($value , JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ;
    }
}
