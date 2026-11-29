<?php
declare(strict_types=1);

/**
 * Bootstrap & fungsi bantu umum QR Code Finder (PHP native, tanpa framework).
 */

define('APP_ROOT', dirname(__DIR__));
define('APP_NAME', 'QR Code Finder');
define('APP_VERSION', '1.0.0');

mb_internal_encoding('UTF-8');

require_once __DIR__ . '/QrContent.php';
require_once __DIR__ . '/Scanner.php';
require_once __DIR__ . '/Installer.php';
require_once __DIR__ . '/view.php';

date_default_timezone_set((string) config('timezone', 'Asia/Jakarta'));

final class JobCancelled extends RuntimeException {}

/* ------------------------------------------------------------------ config */

function config(?string $key = null, mixed $default = null): mixed
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require APP_ROOT . '/config.php';
    }
    return $key === null ? $cfg : ($cfg[$key] ?? $default);
}

/* ----------------------------------------------------------------- storage */

function ensure_dir(string $dir): string
{
    if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("Tidak bisa membuat folder: $dir");
    }
    return $dir;
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

function storage_root(): string
{
    return rtrim((string) config('storage_dir', APP_ROOT . '/storage'), '/\\');
}

function jobs_dir(): string
{
    return ensure_dir(storage_root() . '/jobs');
}

/** Folder program portable (yt-dlp.exe, ffmpeg.exe, zbar/ …). */
function bin_dir(): string
{
    return rtrim((string) config('bin_dir', APP_ROOT . '/bin'), '/\\');
}

function job_dir(string $id): string
{
    return jobs_dir() . '/' . $id;
}

function work_dir(string $id): string
{
    $base = (string) config('work_dir', '');
    if ($base === '') {
        $base = sys_get_temp_dir() . '/qr-code-finder';
    }
    return rtrim($base, '/\\') . '/' . $id;
}

function new_job_id(): string
{
    return date('Ymd-His') . '-' . bin2hex(random_bytes(3));
}

function is_valid_job_id(mixed $id): bool
{
    return is_string($id) && preg_match('/^\d{8}-\d{6}-[a-f0-9]{6}$/', $id) === 1;
}

function read_json(string $file): ?array
{
    for ($i = 0; $i < 5; $i++) {
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw !== false && $raw !== '') {
            $data = json_decode($raw, true);
            if (is_array($data)) {
                return $data;
            }
        }
        usleep(40000); // file mungkin sedang ditulis worker
    }
    return null;
}

function write_json(string $file, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $tmp = $file . '.' . getmypid() . '.tmp';
    file_put_contents($tmp, $json, LOCK_EX);
    for ($i = 0; $i < 10; $i++) {
        if (@rename($tmp, $file)) {
            return;
        }
        usleep(30000); // Windows: file tujuan bisa sedang dibaca
    }
    file_put_contents($file, $json, LOCK_EX);
    @unlink($tmp);
}

function job_load(string $id): ?array
{
    return is_valid_job_id($id) ? read_json(job_dir($id) . '/job.json') : null;
}

function job_result(string $id): ?array
{
    return is_valid_job_id($id) ? read_json(job_dir($id) . '/result.json') : null;
}

/** Status job + deteksi worker yang mati/tidak pernah jalan. */
function job_status(string $id): ?array
{
    if (!is_valid_job_id($id)) {
        return null;
    }
    $file = job_dir($id) . '/status.json';
    $st = read_json($file);
    if ($st === null) {
        return null;
    }
    $state = $st['state'] ?? '';
    $age = time() - (int) ($st['updated_at'] ?? $st['created_at'] ?? time());
    $stale = ($state === 'running' && $age > (int) config('stale_seconds', 300))
        || ($state === 'queued' && $age > 60);
    if ($stale) {
        $log = trim((string) @file_get_contents(job_dir($id) . '/worker.log'));
        $st['state'] = 'error';
        $st['error'] = $state === 'queued'
            ? 'Worker tidak pernah berjalan. Periksa pengaturan PHP CLI di config.php.' . ($log !== '' ? "\n\n" . tail_text($log, 15) : '')
            : 'Worker berhenti tanpa kabar.' . ($log !== '' ? "\n\n" . tail_text($log, 15) : '');
        $st['message'] = 'Gagal';
        write_json($file, $st);
    }
    return $st;
}

function list_jobs(int $limit = 50): array
{
    $dirs = glob(jobs_dir() . '/*', GLOB_ONLYDIR) ?: [];
    rsort($dirs);
    $out = [];
    foreach (array_slice($dirs, 0, $limit) as $d) {
        $id = basename($d);
        if (!($job = job_load($id))) {
            continue;
        }
        $st = job_status($id) ?? [];
        $summary = null;
        if (($st['state'] ?? '') === 'done' && ($res = job_result($id))) {
            $summary = $res['stats'] ?? null;
        }
        $out[] = ['id' => $id, 'job' => $job, 'status' => $st, 'summary' => $summary];
    }
    return $out;
}

/* ----------------------------------------------------------------- YouTube */

/** Ambil ID video (11 karakter) dari berbagai bentuk link YouTube. */
function parse_youtube_id(string $input): ?string
{
    $input = trim($input);
    if (preg_match('/^[A-Za-z0-9_-]{11}$/', $input)) {
        return $input;
    }
    if (!preg_match('~^https?://~i', $input)) {
        $input = 'https://' . $input;
    }
    $p = parse_url($input);
    if (!$p || empty($p['host'])) {
        return null;
    }
    $host = preg_replace('/^(www|m|music)\./', '', strtolower($p['host']));
    $path = $p['path'] ?? '';
    $id = null;
    if ($host === 'youtu.be') {
        $id = explode('/', ltrim($path, '/'))[0] ?? null;
    } elseif (in_array($host, ['youtube.com', 'youtube-nocookie.com'], true)) {
        if (rtrim($path, '/') === '/watch') {
            parse_str($p['query'] ?? '', $q);
            $id = $q['v'] ?? null;
        } elseif (preg_match('~^/(?:shorts|live|embed|v|e)/([^/?#]+)~', $path, $m)) {
            $id = $m[1];
        }
    }
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
}

function yt_watch_url(string $videoId, ?float $t = null): string
{
    return 'https://www.youtube.com/watch?v=' . rawurlencode($videoId) . ($t !== null ? '&t=' . (int) floor($t) . 's' : '');
}

/* -------------------------------------------------------------------- time */

function fmt_time(float $sec): string
{
    $s = max(0, (int) floor($sec + 0.0001));
    $h = intdiv($s, 3600);
    $m = intdiv($s % 3600, 60);
    $r = $s % 60;
    return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $r) : sprintf('%02d:%02d', $m, $r);
}

/** "menit ke-3" = detik 120–179. */
function minute_label(float $sec): string
{
    return 'menit ke-' . (intdiv(max(0, (int) floor($sec)), 60) + 1);
}

function fmt_duration(float $sec): string
{
    $s = (int) round($sec);
    if ($s < 60) {
        return $s . ' dtk';
    }
    $h = intdiv($s, 3600);
    $m = intdiv($s % 3600, 60);
    $r = $s % 60;
    return ($h ? $h . ' j ' : '') . ($m ? $m . ' mnt ' : '') . ($r ? $r . ' dtk' : '');
}

/** Terima "90", "1:30", "01:02:03". Kosong => null, format salah => false. */
function parse_time_input(?string $v): float|null|false
{
    $v = trim((string) $v);
    if ($v === '') {
        return null;
    }
    if (preg_match('/^\d+(\.\d+)?$/', $v)) {
        return (float) $v;
    }
    if (preg_match('/^(?:(\d+):)?(\d{1,2}):(\d{1,2})$/', $v, $m)) {
        return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
    }
    return false;
}

function fmt_bytes(float $b): string
{
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    while ($b >= 1024 && $i < 3) {
        $b /= 1024;
        $i++;
    }
    return number_format($b, $i ? 1 : 0, ',', '.') . ' ' . $u[$i];
}

function tail_text(string $text, int $lines = 8): string
{
    $arr = preg_split('/\R/', trim($text)) ?: [];
    return implode("\n", array_slice($arr, -$lines));
}

/* ------------------------------------------------------------------- tools */

function find_tool(string $name, bool $fresh = false): ?string
{
    static $cache = [];
    if (!$fresh && array_key_exists($name, $cache)) {
        return $cache[$name];
    }
    $win = PHP_OS_FAMILY === 'Windows';
    $exe = $win ? "$name.exe" : $name;
    $bin = bin_dir();

    $cands = [];
    $configured = (string) (config('tools', [])[$name] ?? '');
    if ($configured !== '') {
        $cands[] = $configured;
    }
    $cands[] = "$bin/$exe";
    foreach (['*', '*/bin', '*/*/bin'] as $pat) {
        foreach (glob("$bin/$pat/$exe") ?: [] as $p) {
            $cands[] = $p;
        }
    }
    if ($win && $name === 'zbarimg') {
        $cands[] = 'C:/Program Files (x86)/ZBar/bin/zbarimg.exe';
        $cands[] = 'C:/Program Files/ZBar/bin/zbarimg.exe';
    }
    foreach ($cands as $c) {
        if (is_file($c)) {
            return $cache[$name] = (string) realpath($c);
        }
    }
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
        if ($dir !== '' && is_file($p = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $exe)) {
            return $cache[$name] = $p;
        }
    }
    return $cache[$name] = null;
}

/** PHP CLI untuk worker (bukan httpd.exe ketika berjalan di Apache). */
function php_cli(): ?string
{
    $configured = (string) (config('tools', [])['php'] ?? '');
    if ($configured !== '' && is_file($configured)) {
        return $configured;
    }
    if (in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
        return PHP_BINARY;
    }
    $exe = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';
    foreach ([PHP_BINDIR . '/' . $exe, dirname(PHP_BINARY) . '/' . $exe, dirname(PHP_BINARY, 2) . '/php/' . $exe] as $c) {
        if (is_file($c)) {
            return realpath($c) ?: $c;
        }
    }
    return find_tool('php');
}

/** Tools wajib yang belum ditemukan. */
function missing_tools(): array
{
    $missing = [];
    foreach (['yt-dlp', 'ffmpeg', 'zbarimg'] as $t) {
        if (!find_tool($t)) {
            $missing[] = $t;
        }
    }
    if (!php_cli()) {
        $missing[] = 'php (CLI)';
    }
    return $missing;
}

/* --------------------------------------------------------------- processes */

/** Jalankan program (tanpa shell) dan tunggu selesai. */
function run_process(array $cmd, ?string &$stdout = null, ?string &$stderr = null): int
{
    $out = tempnam(sys_get_temp_dir(), 'qfo');
    $err = tempnam(sys_get_temp_dir(), 'qfe');
    $proc = proc_start($cmd, $out, $err);
    $code = proc_close($proc);
    $stdout = (string) @file_get_contents($out);
    $stderr = (string) @file_get_contents($err);
    @unlink($out);
    @unlink($err);
    return $code;
}

/** Mulai proses; stdout & stderr langsung ke file supaya pipe tidak pernah penuh. */
function proc_start(array $cmd, string $outFile, string $errFile)
{
    $desc = [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']];
    $proc = proc_open($cmd, $desc, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        throw new RuntimeException('Gagal menjalankan ' . basename($cmd[0]));
    }
    fclose($pipes[0]);
    return $proc;
}

/**
 * Jalankan program dan proses stdout baris demi baris (untuk progres).
 * $shouldStop dicek setiap baris; jika true, proses dimatikan.
 */
function run_process_stream(array $cmd, callable $onLine, ?callable $shouldStop, ?string &$stderr = null): int
{
    $err = tempnam(sys_get_temp_dir(), 'qfe');
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $err, 'w']];
    $proc = proc_open($cmd, $desc, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        throw new RuntimeException('Gagal menjalankan ' . basename($cmd[0]));
    }
    fclose($pipes[0]);
    try {
        while (($line = fgets($pipes[1])) !== false) {
            foreach (preg_split('/\r/', rtrim($line, "\r\n")) as $part) {
                if ($part !== '') {
                    $onLine($part);
                }
            }
            if ($shouldStop && $shouldStop()) {
                kill_process($proc);
                throw new JobCancelled('Dibatalkan');
            }
        }
    } finally {
        fclose($pipes[1]);
        $code = proc_close($proc);
        $stderr = (string) @file_get_contents($err);
        @unlink($err);
    }
    return $code;
}

function kill_process($proc): void
{
    $st = proc_get_status($proc);
    if (!$st['running']) {
        return;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        exec('taskkill /F /T /PID ' . (int) $st['pid'] . ' 2>NUL');
    } else {
        proc_terminate($proc, 9);
    }
}

/** Jalankan worker.php untuk sebuah job di latar belakang lalu langsung kembali. */
function spawn_worker(string $id): void
{
    spawn_php_worker($id, job_dir($id) . DIRECTORY_SEPARATOR . 'worker.log');
}

/**
 * Jalankan "php worker.php <arg>" di latar belakang (output ke $log) lalu langsung kembali.
 * $arg hanya boleh huruf, angka, "-" dan "_" karena melewati shell.
 */
function spawn_php_worker(string $arg, string $log): void
{
    $php = php_cli();
    if (!$php) {
        throw new RuntimeException('PHP CLI tidak ditemukan. Isi tools.php di config.php.');
    }
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $arg)) {
        throw new InvalidArgumentException('Argumen worker tidak valid');
    }
    $script = APP_ROOT . DIRECTORY_SEPARATOR . 'worker.php';
    if (PHP_OS_FAMILY === 'Windows') {
        $q = fn(string $s) => '"' . str_replace('"', '', $s) . '"';
        $cmd = 'start "qrfinder" /B ' . $q($php) . ' ' . $q($script) . ' ' . $arg . ' > ' . $q($log) . ' 2>&1';
        pclose(popen($cmd, 'r'));
    } else {
        exec(sprintf('nohup %s %s %s > %s 2>&1 &', escapeshellarg($php), escapeshellarg($script), escapeshellarg($arg), escapeshellarg($log)));
    }
}

/* ---------------------------------------------------------------- keamanan */

/** Permintaan datang dari komputer ini sendiri, bukan dari perangkat lain di jaringan. */
function is_local_request(): bool
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip === '::1' || $ip === '::ffff:127.0.0.1' || str_starts_with($ip, '127.');
}

/** Tolak POST yang dikirim dari situs lain (CSRF). */
function is_same_origin_post(): bool
{
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        return false;
    }
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return true; // browser lama / permintaan non-browser
    }
    $port = parse_url($origin, PHP_URL_PORT);
    $host = strtolower((string) parse_url($origin, PHP_URL_HOST)) . ($port ? ':' . $port : '');
    return $host === strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
}
