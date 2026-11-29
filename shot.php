<?php
declare(strict_types=1);
/** Menyajikan tangkapan layar frame tempat QR terdeteksi. */
require __DIR__ . '/lib/app.php';

$id = (string) ($_GET['id'] ?? '');
$f = (string) ($_GET['f'] ?? '');
$file = is_valid_job_id($id) && preg_match('/^q\d+_s\d+\.jpg$/', $f) ? job_dir($id) . '/shots/' . $f : '';

if ($file === '' || !is_file($file)) {
    http_response_code(404);
    exit('Not found');
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($file));
header('Cache-Control: public, max-age=31536000, immutable');
readfile($file);
