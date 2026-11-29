<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

$id = (string) ($_GET['id'] ?? '');
$job = job_load($id);
if (!$job) {
    http_response_code(404);
    page_header('Tidak ditemukan');
    echo '<div class="card empty"><h2>Hasil pemindaian tidak ditemukan</h2><p><a href="index.php">← Kembali</a></p></div>';
    page_footer();
    exit;
}

$status = job_status($id) ?? ['state' => 'error', 'error' => 'Status tidak terbaca'];
$result = ($status['state'] ?? '') === 'done' ? job_result($id) : null;

page_header($result['video']['title'] ?? $status['video']['title'] ?? 'Pemindaian');
if ($result) {
    include __DIR__ . '/views/result.php';
} else {
    include __DIR__ . '/views/progress.php';
}
page_footer();
