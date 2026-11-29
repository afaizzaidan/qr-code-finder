<?php
declare(strict_types=1);

/**
 * Pemasang otomatis program pendukung (Windows).
 *
 * Mengunduh yt-dlp, ffmpeg, dan Deno versi portable ke folder bin/ lewat tombol
 * "Pasang otomatis" (install.php). Berjalan di latar belakang:  php worker.php install
 * Progres ditulis ke storage/install/status.json dan dibaca halaman setiap detik.
 *
 * ZBar sudah disertakan di bin/zbar/. Jika hilang, installer ZBar diunduh dan
 * diekstrak dengan 7-Zip (hanya bila 7-Zip terpasang).
 */
final class Installer
{
    /** key (nama untuk find_tool) => [label, kegunaan, perkiraan ukuran unduhan (MB), wajib?] */
    public const ITEMS = [
        'yt-dlp'  => ['yt-dlp', 'Mengunduh video dari YouTube', 24, true],
        'ffmpeg'  => ['ffmpeg', 'Mengambil gambar (frame) dari video', 105, true],
        'zbarimg' => ['ZBar', 'Membaca QR code pada gambar', 3, true],
        'deno'    => ['Deno', 'Membantu yt-dlp agar tidak diblokir YouTube', 45, false],
    ];

    private const URLS = [
        'yt-dlp'  => 'https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp.exe',
        'ffmpeg'  => 'https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-essentials.zip',
        'zbarimg' => 'https://downloads.sourceforge.net/project/zbar/zbar/0.10/zbar-0.10-setup.exe',
        'deno'    => 'https://github.com/denoland/deno/releases/latest/download/deno-x86_64-pc-windows-msvc.zip',
    ];

    private array $status = [];
    private string $tmp = '';
    private float $lastWrite = 0.0;

    /* ------------------------------------------------------------ untuk web */

    public static function dir(): string
    {
        return ensure_dir(storage_root() . '/install');
    }

    public static function logFile(): string
    {
        return self::dir() . '/install.log';
    }

    private static function statusFile(): string
    {
        return self::dir() . '/status.json';
    }

    public static function supported(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /** Alasan pemasangan otomatis tidak bisa dijalankan, atau null jika bisa. */
    public static function blocker(): ?string
    {
        if (!self::supported()) {
            return 'Pemasangan otomatis hanya tersedia di Windows.';
        }
        if (!extension_loaded('curl')) {
            return 'Ekstensi PHP "curl" belum aktif. Aktifkan baris extension=curl di php.ini, lalu restart Apache.';
        }
        if (!php_cli()) {
            return 'PHP CLI tidak ditemukan. Isi tools.php di config.php dengan lokasi php.exe (mis. C:/xampp/php/php.exe).';
        }
        try {
            ensure_dir(bin_dir());
        } catch (Throwable) {
        }
        if (!is_dir(bin_dir()) || !is_writable(bin_dir())) {
            return 'Folder ' . bin_dir() . ' tidak bisa ditulis.';
        }
        return null;
    }

    /** Program yang belum ada (key => ITEMS[key]). */
    public static function needed(): array
    {
        $out = [];
        foreach (self::ITEMS as $key => $item) {
            if (!find_tool($key, true)) {
                $out[$key] = $item;
            }
        }
        return $out;
    }

    /** Status pemasangan terakhir (null jika belum pernah), dengan deteksi proses yang mati. */
    public static function status(): ?array
    {
        $st = read_json(self::statusFile());
        if ($st === null) {
            return null;
        }
        $state = $st['state'] ?? '';
        $age = time() - (int) ($st['updated_at'] ?? 0);
        if (($state === 'running' && $age > (int) config('stale_seconds', 300)) || ($state === 'queued' && $age > 60)) {
            $log = tail_text((string) @file_get_contents(self::dir() . '/worker.log'), 15);
            $st['state'] = 'error';
            $st['message'] = 'Pemasangan gagal';
            $st['error'] = ($state === 'queued'
                    ? 'Proses pemasangan tidak pernah berjalan. Periksa pengaturan PHP CLI di config.php.'
                    : 'Proses pemasangan berhenti tanpa kabar.')
                . ($log !== '' ? "\n\n" . $log : '');
            write_json(self::statusFile(), $st);
        }
        return $st;
    }

    public static function isActive(?array $st = null): bool
    {
        $st ??= self::status();
        return in_array($st['state'] ?? '', ['queued', 'running'], true);
    }

    /** Mulai pemasangan di latar belakang (tidak melakukan apa pun jika sedang berjalan). */
    public static function start(): void
    {
        if (self::isActive()) {
            return;
        }
        if ($why = self::blocker()) {
            throw new RuntimeException($why);
        }
        $items = [];
        foreach (self::ITEMS as $key => [$label, , $mb, $required]) {
            $items[$key] = [
                'label' => $label, 'state' => find_tool($key, true) ? 'skip' : 'pending',
                'bytes' => 0, 'total' => 0, 'mb' => $mb, 'required' => $required, 'error' => null,
            ];
        }
        @unlink(self::dir() . '/cancel');
        file_put_contents(self::logFile(), '');
        write_json(self::statusFile(), [
            'state' => 'queued', 'progress' => 0, 'message' => 'Menyiapkan pemasangan…', 'error' => null,
            'items' => $items, 'created_at' => time(), 'updated_at' => time(),
        ]);
        spawn_php_worker('install', self::dir() . DIRECTORY_SEPARATOR . 'worker.log');
    }

    public static function cancel(): void
    {
        $st = self::status();
        if (($st['state'] ?? '') === 'queued') {
            $st['state'] = 'cancelled';
            $st['message'] = 'Pemasangan dibatalkan';
            write_json(self::statusFile(), $st);
        } elseif (($st['state'] ?? '') === 'running') {
            touch(self::dir() . '/cancel'); // worker memeriksa file ini lalu berhenti
        }
    }

    /* --------------------------------------------------------- untuk worker */

    public function run(): void
    {
        $this->status = read_json(self::statusFile()) ?? [];
        if (($this->status['state'] ?? '') !== 'queued') {
            fwrite(STDERR, "Tidak ada pemasangan yang menunggu.\n");
            return;
        }
        $this->save(['state' => 'running', 'started_at' => time(), 'pid' => getmypid(), 'message' => 'Memulai pemasangan…'], true);
        $this->log('Folder tujuan: ' . bin_dir());

        try {
            $this->tmp = ensure_dir(work_dir('install-' . bin2hex(random_bytes(3))));
            ensure_dir(bin_dir());
            foreach (array_keys($this->status['items']) as $key) {
                if ($this->status['items'][$key]['state'] !== 'pending') {
                    continue;
                }
                $label = $this->status['items'][$key]['label'];
                try {
                    $this->installItem($key);
                    if (!find_tool($key, true)) {
                        throw new RuntimeException('Program sudah disalin tetapi tidak ditemukan di folder bin/.');
                    }
                    $this->item($key, ['state' => 'done'], true);
                    $this->log("✔ $label terpasang");
                } catch (JobCancelled $ex) {
                    throw $ex;
                } catch (Throwable $ex) {
                    // lanjutkan program berikutnya; yang sudah berhasil tidak perlu diulang
                    $this->item($key, ['state' => 'error', 'error' => $ex->getMessage()], true);
                    $this->log("✘ $label gagal: " . $ex->getMessage());
                }
            }

            $failed = array_filter($this->status['items'], fn($i) => $i['state'] === 'error' && $i['required']);
            if ($failed) {
                $this->save([
                    'state' => 'error', 'message' => 'Sebagian program gagal dipasang',
                    'error' => implode("\n", array_map(fn($i) => $i['label'] . ': ' . $i['error'], $failed)),
                ], true);
            } else {
                $this->save(['state' => 'done', 'progress' => 100, 'message' => 'Semua program pendukung sudah terpasang'], true);
            }
            $this->log('Selesai.');
        } catch (JobCancelled) {
            foreach ($this->status['items'] as $key => $i) {
                if (in_array($i['state'], ['download', 'extract'], true)) {
                    $this->status['items'][$key]['state'] = 'pending';
                }
            }
            $this->save(['state' => 'cancelled', 'message' => 'Pemasangan dibatalkan'], true);
            $this->log('Dibatalkan oleh pengguna.');
        } catch (Throwable $ex) {
            $this->save(['state' => 'error', 'message' => 'Pemasangan gagal', 'error' => $ex->getMessage()], true);
            $this->log('Gagal: ' . $ex->getMessage());
        } finally {
            if ($this->tmp !== '') {
                rrmdir($this->tmp);
            }
            @unlink(self::dir() . '/cancel');
        }
    }

    private function installItem(string $key): void
    {
        $bin = bin_dir();
        switch ($key) {
            case 'yt-dlp':
                $exe = $this->download($key, $this->tmp . '/yt-dlp.exe', 'MZ');
                $this->place($exe, "$bin/yt-dlp.exe");
                return;

            case 'ffmpeg':
                $zip = $this->download($key, $this->tmp . '/ffmpeg.zip', 'PK');
                $dir = $this->extractZip($key, $zip, $this->tmp . '/ffmpeg');
                $this->place($this->findFile($dir, 'ffmpeg.exe'), "$bin/ffmpeg.exe");
                if ($probe = $this->findFile($dir, 'ffprobe.exe', false)) {
                    $this->place($probe, "$bin/ffprobe.exe");
                }
                return;

            case 'deno':
                $zip = $this->download($key, $this->tmp . '/deno.zip', 'PK');
                $dir = $this->extractZip($key, $zip, $this->tmp . '/deno');
                $this->place($this->findFile($dir, 'deno.exe'), "$bin/deno.exe");
                return;

            case 'zbarimg':
                $sevenZip = self::sevenZip();
                if (!$sevenZip) {
                    throw new RuntimeException('File ZBar di folder bin/zbar/ tidak ada, dan 7-Zip (dibutuhkan untuk mengekstrak ZBar) belum terpasang. '
                        . 'Unduh ulang aplikasi lengkap dari GitHub (ZBar sudah disertakan), atau pasang 7-Zip dari 7-zip.org lalu klik Coba lagi.');
                }
                $setup = $this->download($key, $this->tmp . '/zbar-setup.exe', 'MZ');
                $this->item($key, ['state' => 'extract'], true);
                $dir = ensure_dir($this->tmp . '/zbar');
                $code = run_process([$sevenZip, 'x', '-y', '-o' . $dir, $setup], $out, $err);
                if ($code !== 0 || !is_file("$dir/bin/zbarimg.exe")) {
                    throw new RuntimeException('Gagal mengekstrak ZBar: ' . tail_text($err ?: $out, 3));
                }
                $dest = ensure_dir("$bin/zbar");
                foreach (array_merge(glob("$dir/bin/*") ?: [], ["$dir/COPYING", "$dir/LICENSE"]) as $f) {
                    if (is_file($f)) {
                        $this->place($f, $dest . '/' . basename($f));
                    }
                }
                return;
        }
        throw new RuntimeException("Program tidak dikenal: $key");
    }

    /** Unduh URL milik $key ke $dest (dengan progres & 3x percobaan), lalu cek tanda tangan file. */
    private function download(string $key, string $dest, string $magic): string
    {
        $url = self::URLS[$key];
        $this->item($key, ['state' => 'download', 'bytes' => 0, 'total' => 0], true);
        $this->log('Mengunduh ' . $url);

        for ($attempt = 1; ; $attempt++) {
            $fh = fopen($dest, 'wb');
            if (!$fh) {
                throw new RuntimeException('Tidak bisa menulis file sementara: ' . $dest);
            }
            $stop = false;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fh,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_FAILONERROR => true,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_LOW_SPEED_LIMIT => 1024, // putus jika < 1 KB/s selama 60 detik
                CURLOPT_LOW_SPEED_TIME => 60,
                CURLOPT_USERAGENT => APP_NAME . '/' . APP_VERSION,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => function ($ch, $total, $now) use ($key, &$stop): int {
                    if (microtime(true) - $this->lastWrite >= 0.5) {
                        $this->item($key, ['bytes' => (int) $now, 'total' => (int) $total]);
                        $stop = $this->cancelRequested();
                    }
                    return $stop ? 1 : 0; // nilai bukan 0 menghentikan unduhan
                },
            ]);
            // tanpa CA bundle di php.ini, pakai sertifikat bawaan Windows
            if (ini_get('curl.cainfo') === '' && ini_get('openssl.cafile') === '' && defined('CURLSSLOPT_NATIVE_CA')) {
                curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
            }
            $ok = curl_exec($ch);
            $error = curl_error($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            fclose($fh);

            if ($stop || $this->cancelRequested()) {
                throw new JobCancelled('Dibatalkan');
            }
            if ($ok) {
                break;
            }
            $this->log("  percobaan $attempt gagal: " . ($error ?: "HTTP $http"));
            if ($attempt >= 3) {
                throw new RuntimeException('Gagal mengunduh (' . ($error ?: "HTTP $http") . '). Periksa koneksi internet lalu coba lagi.');
            }
            $this->item($key, ['bytes' => 0, 'total' => 0], true);
            sleep(3 * $attempt);
        }

        if ((string) @file_get_contents($dest, false, null, 0, strlen($magic)) !== $magic) {
            throw new RuntimeException('File yang diunduh rusak atau bukan file yang diharapkan. Coba lagi beberapa saat lagi.');
        }
        $size = (int) filesize($dest);
        $this->item($key, ['bytes' => $size, 'total' => $size], true);
        $this->log('  selesai (' . fmt_bytes($size) . ')');
        return $dest;
    }

    /** Ekstrak ZIP dengan tar.exe bawaan Windows 10+ (cadangan: PowerShell Expand-Archive). */
    private function extractZip(string $key, string $zip, string $dir): string
    {
        $this->item($key, ['state' => 'extract'], true);
        ensure_dir($dir);
        $tar = rtrim((string) (getenv('SystemRoot') ?: 'C:\\Windows'), '\\') . '\\System32\\tar.exe';
        if (is_file($tar)) {
            $code = run_process([$tar, '-xf', $zip, '-C', $dir], $out, $err);
        } else {
            $lit = fn(string $s) => "'" . str_replace("'", "''", $s) . "'";
            $code = run_process(['powershell', '-NoProfile', '-NonInteractive', '-Command',
                'Expand-Archive -LiteralPath ' . $lit($zip) . ' -DestinationPath ' . $lit($dir) . ' -Force'], $out, $err);
        }
        if ($code !== 0) {
            throw new RuntimeException('Gagal mengekstrak arsip: ' . tail_text($err ?: $out, 3));
        }
        return $dir;
    }

    private function findFile(string $dir, string $name, bool $required = true): ?string
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && strcasecmp($f->getFilename(), $name) === 0) {
                return $f->getPathname();
            }
        }
        if ($required) {
            throw new RuntimeException("$name tidak ditemukan di dalam arsip yang diunduh.");
        }
        return null;
    }

    /** Salin ke tujuan lewat file sementara agar tidak pernah tertinggal file setengah jadi. */
    private function place(string $src, string $dest): void
    {
        $part = $dest . '.part';
        if (!@copy($src, $part) || !@rename($part, $dest)) {
            @unlink($part);
            throw new RuntimeException('Tidak bisa menyalin ' . basename($dest) . ' ke folder bin/ (mungkin sedang dipakai program lain).');
        }
    }

    private static function sevenZip(): ?string
    {
        foreach (['ProgramFiles', 'ProgramW6432', 'ProgramFiles(x86)'] as $env) {
            if (($base = getenv($env)) && is_file($p = $base . '\\7-Zip\\7z.exe')) {
                return $p;
            }
        }
        foreach (['C:\\Program Files\\7-Zip\\7z.exe', 'C:\\Program Files (x86)\\7-Zip\\7z.exe'] as $p) {
            if (is_file($p)) {
                return $p;
            }
        }
        return find_tool('7z');
    }

    private function cancelRequested(): bool
    {
        return is_file(self::dir() . '/cancel');
    }

    private function log(string $line): void
    {
        file_put_contents(self::logFile(), '[' . date('H:i:s') . '] ' . $line . "\n", FILE_APPEND);
    }

    private function item(string $key, array $patch, bool $force = false): void
    {
        $this->status['items'][$key] = array_merge($this->status['items'][$key], $patch);
        $this->save([], $force);
    }

    /** Gabungkan perubahan, hitung ulang progres & pesan, tulis status (dibatasi tiap 0,5 dtk). */
    private function save(array $patch, bool $force = false): void
    {
        $this->status = array_merge($this->status, $patch);
        $this->status['updated_at'] = time();

        if (($this->status['state'] ?? '') === 'running') {
            $sum = $weight = 0.0;
            $message = null;
            foreach ($this->status['items'] as $i) {
                if ($i['state'] === 'skip') {
                    continue;
                }
                $w = (float) $i['mb'];
                $weight += $w;
                $sum += $w * match ($i['state']) {
                    'download' => 0.9 * ($i['total'] > 0 ? min(1, $i['bytes'] / $i['total']) : 0),
                    'extract' => 0.92,
                    'done', 'error' => 1.0,
                    default => 0.0,
                };
                if ($i['state'] === 'download') {
                    $message = match (true) {
                        $i['total'] > 0 => 'Mengunduh ' . $i['label'] . '… ' . fmt_bytes($i['bytes']) . ' dari ' . fmt_bytes($i['total']),
                        $i['bytes'] > 0 => 'Mengunduh ' . $i['label'] . '… ' . fmt_bytes($i['bytes']),
                        default => 'Menghubungkan untuk mengunduh ' . $i['label'] . '…',
                    };
                } elseif ($i['state'] === 'extract') {
                    $message = 'Mengekstrak ' . $i['label'] . '…';
                }
            }
            $this->status['progress'] = $weight > 0 ? round($sum / $weight * 100, 1) : 100;
            if ($message) {
                $this->status['message'] = $message;
            }
        }

        if ($force || microtime(true) - $this->lastWrite >= 0.5) {
            write_json(self::statusFile(), $this->status);
            $this->lastWrite = microtime(true);
        }
    }
}
