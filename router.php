<?php
/**
 * Router untuk server bawaan PHP:  php -S localhost:8000 router.php
 * Menolak akses langsung ke folder/file internal (pengganti .htaccess).
 */
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if (preg_match('~^/(storage|bin|lib|views)(/|$)|^/(config|worker|router)\.php$|\.(ps1|md|log|json)$~i', $path)) {
    http_response_code(403);
    exit('Forbidden');
}
return false; // biarkan server bawaan melayani file/script seperti biasa
