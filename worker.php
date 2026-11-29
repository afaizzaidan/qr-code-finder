<?php
declare(strict_types=1);
/**
 * Worker CLI — dijalankan otomatis di latar belakang:
 *   php worker.php <job-id>   pemindaian (oleh index.php)
 *   php worker.php install    pemasangan program pendukung (oleh install.php)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require __DIR__ . '/lib/app.php';

set_time_limit(0);
ignore_user_abort(true);

$id = $argv[1] ?? '';
if ($id === 'install') {
    (new Installer())->run();
    exit;
}
if (!is_valid_job_id($id)) {
    fwrite(STDERR, "Penggunaan: php worker.php <job-id> | install\n");
    exit(1);
}
(new Scanner($id))->run();
