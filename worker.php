<?php
declare(strict_types=1);
/**
 * Worker CLI — dijalankan otomatis di latar belakang oleh index.php:
 *   php worker.php <job-id>
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require __DIR__ . '/lib/app.php';

set_time_limit(0);
ignore_user_abort(true);

$id = $argv[1] ?? '';
if (!is_valid_job_id($id)) {
    fwrite(STDERR, "Penggunaan: php worker.php <job-id>\n");
    exit(1);
}
(new Scanner($id))->run();
