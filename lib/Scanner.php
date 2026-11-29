<?php
declare(strict_types=1);

/**
 * Pipeline pemindaian satu job:
 *   1. meta     yt-dlp -J               → judul, durasi, dll.
 *   2. download yt-dlp                  → video (tanpa audio)
 *   3. extract  ffmpeg fps=1/interval   → frame JPG
 *   4. decode   zbarimg (paralel)       → isi QR per frame
 *   5. analyze  kelompokkan per isi QR  → rentang waktu kemunculan
 * Progres ditulis ke storage/jobs/{id}/status.json untuk dibaca UI.
 */
final class Scanner
{
    /** langkah => [label, bobot % terhadap progres total] */
    public const STEPS = [
        'meta'     => ['Membaca info video', 5],
        'download' => ['Mengunduh video', 40],
        'extract'  => ['Mengambil frame', 25],
        'decode'   => ['Memindai QR code', 25],
        'analyze'  => ['Menyusun hasil', 5],
    ];

    private string $dir;
    private string $work;
    private array $job;
    private array $status;
    private float $lastSave = 0;
    private float $t0 = 0;

    public function __construct(private string $id)
    {
        $this->dir = job_dir($id);
        $this->work = work_dir($id);
        $job = job_load($id);
        if (!$job) {
            throw new RuntimeException("Job $id tidak ditemukan");
        }
        $this->job = $job;
        $this->status = read_json($this->dir . '/status.json') ?? [];
    }

    public function run(): void
    {
        $this->t0 = microtime(true);
        $this->status = array_merge($this->status, [
            'state' => 'running', 'pid' => getmypid(), 'started_at' => time(), 'error' => null, 'progress' => 0,
        ]);
        $this->save(true);

        try {
            ensure_dir($this->work);
            $meta = $this->stepMeta();
            $video = $this->stepDownload();
            [$frames, $range] = $this->stepExtract($video, $meta);
            $detections = $this->stepDecode($frames);
            $result = $this->stepAnalyze($meta, $frames, $range, $detections);

            $this->status['state'] = 'done';
            $this->status['progress'] = 100;
            $this->status['message'] = sprintf('Selesai: %d QR unik ditemukan', count($result['qrs']));
            $this->status['finished_at'] = time();
            $this->log($this->status['message'] . sprintf(' (%.1f dtk)', microtime(true) - $this->t0));
        } catch (JobCancelled) {
            $this->status['state'] = 'cancelled';
            $this->status['message'] = 'Dibatalkan oleh pengguna';
            $this->log('Dibatalkan.');
        } catch (Throwable $e) {
            $this->status['state'] = 'error';
            $this->status['error'] = $e->getMessage();
            $this->status['message'] = 'Gagal';
            $this->log('ERROR: ' . $e->getMessage());
        } finally {
            rrmdir($this->work); // hapus video & frame sementara
            @unlink($this->dir . '/cancel');
            $this->save(true);
        }
    }

    /* ------------------------------------------------------------ steps */

    private function stepMeta(): array
    {
        $this->begin('meta', 'Membaca informasi video dari YouTube…');
        $cmd = array_merge([$this->tool('yt-dlp'), '-J', '--no-playlist', '--no-warnings'], $this->ytArgs(), [$this->job['url']]);
        $code = run_process($cmd, $out, $err);
        $d = json_decode($out, true);
        if ($code !== 0 || !is_array($d)) {
            throw new RuntimeException("Gagal membaca info video.\n" . tail_text($err, 6));
        }
        if (!empty($d['is_live'])) {
            throw new RuntimeException('Siaran langsung yang masih berlangsung tidak bisa dipindai. Coba lagi setelah siaran selesai.');
        }
        $meta = [
            'id'          => (string) ($d['id'] ?? $this->job['video_id']),
            'title'       => (string) ($d['title'] ?? '(tanpa judul)'),
            'channel'     => (string) ($d['channel'] ?? $d['uploader'] ?? ''),
            'channel_url' => (string) ($d['channel_url'] ?? $d['uploader_url'] ?? ''),
            'duration'    => (float) ($d['duration'] ?? 0),
            'thumbnail'   => (string) ($d['thumbnail'] ?? ''),
            'upload_date' => (string) ($d['upload_date'] ?? ''),
            'view_count'  => (int) ($d['view_count'] ?? 0),
            'url'         => (string) ($d['webpage_url'] ?? yt_watch_url($this->job['video_id'])),
        ];
        $this->status['video'] = $meta;
        $this->log(sprintf('Video: "%s" (%s)', $meta['title'], fmt_time($meta['duration'])));

        $start = (float) ($this->job['start'] ?? 0);
        $end = $this->job['end'] ?? null;
        if ($meta['duration'] > 0 && $start >= $meta['duration']) {
            throw new RuntimeException('Waktu mulai (' . fmt_time($start) . ') melebihi durasi video (' . fmt_time($meta['duration']) . ').');
        }
        $len = ($end !== null ? min((float) $end, $meta['duration'] ?: (float) $end) : $meta['duration']) - $start;
        if ($len > (float) config('max_duration', 10800)) {
            throw new RuntimeException('Bagian video yang dipindai terlalu panjang (' . fmt_duration($len) . '). Batas: '
                . fmt_duration((float) config('max_duration')) . '. Gunakan rentang waktu atau ubah max_duration di config.php.');
        }
        $this->progress(1, 'Info video diterima', true);
        return $meta;
    }

    private function stepDownload(): string
    {
        $this->begin('download', 'Mengunduh video…');
        $h = (int) $this->job['quality'];
        // Video saja (tanpa audio); utamakan H.264 karena paling cepat didekode ffmpeg.
        $format = "bv*[height<=$h][vcodec^=avc1]/bv*[height<=$h]/b[height<=$h]/bv*/b";
        $cmd = array_merge(
            [$this->tool('yt-dlp'), '-f', $format, '--no-playlist', '--no-part', '--newline', '--no-mtime', '--no-warnings',
             '-o', $this->work . '/video.%(ext)s'],
            $this->ytArgs(),
            [$this->job['url']]
        );
        $code = run_process_stream($cmd, function (string $line): void {
            if (preg_match('/^\[download\]\s+([\d.]+)%(?:\s+of\s+~?\s*([\d.]+\s*\w+))?(?:.*?\bat\s+(\S+))?(?:.*?\bETA\s+(\S+))?/', $line, $m)) {
                $msg = sprintf('Mengunduh video… %.1f%%', $m[1]);
                if (!empty($m[2])) {
                    $msg .= ' dari ' . $m[2];
                }
                if (!empty($m[3]) && !str_contains($m[3], 'Unknown')) {
                    $msg .= ' · ' . $m[3];
                }
                if (!empty($m[4]) && !str_contains($m[4], 'Unknown')) {
                    $msg .= ' · sisa ' . $m[4];
                }
                $this->progress((float) $m[1] / 100, $msg);
            }
        }, fn() => $this->cancelled(), $err);

        $files = array_filter(glob($this->work . '/video.*') ?: [], fn($f) => !preg_match('/\.(part|ytdl|tmp)$/', $f));
        if ($code !== 0 || !$files) {
            throw new RuntimeException("Gagal mengunduh video.\n" . tail_text($err, 6));
        }
        usort($files, fn($a, $b) => filesize($b) <=> filesize($a));
        $video = $files[0];
        $this->log('Video terunduh: ' . basename($video) . ' (' . fmt_bytes((float) filesize($video)) . ')');
        $this->progress(1, 'Video terunduh', true);
        return $video;
    }

    /** @return array{0: array<int, array{file:string,t:float}>, 1: array{0:float,1:float}} */
    private function stepExtract(string $video, array $meta): array
    {
        $this->begin('extract', 'Mengambil frame dari video…');
        $interval = (float) $this->job['interval'];
        $start = (float) ($this->job['start'] ?? 0);
        $duration = $meta['duration'] > 0 ? $meta['duration'] : $this->probeDuration($video);
        $end = $this->job['end'] !== null ? min((float) $this->job['end'], $duration ?: (float) $this->job['end']) : $duration;
        $len = max(0.0, $end - $start);

        $framesDir = ensure_dir($this->work . '/frames');
        // fps dalam bentuk pecahan agar timestamp tepat: interval 2 dtk => fps=1/2
        $fps = $interval < 1 ? (string) round(1 / $interval) : '1/' . (int) $interval;

        $cmd = [$this->tool('ffmpeg'), '-hide_banner', '-nostdin', '-loglevel', 'error', '-y'];
        if ($start > 0) {
            array_push($cmd, '-ss', sprintf('%.3f', $start));
        }
        array_push($cmd, '-i', $video);
        if ($this->job['end'] !== null) {
            array_push($cmd, '-t', sprintf('%.3f', $len));
        }
        array_push($cmd, '-map', '0:v:0', '-an', '-sn', '-vf', "fps=$fps", '-q:v', '2',
            '-progress', 'pipe:1', '-nostats', $framesDir . '/f_%06d.jpg');

        $code = run_process_stream($cmd, function (string $line) use ($len): void {
            if ($len > 0 && preg_match('/^out_time=(\d+):(\d+):([\d.]+)/', $line, $m)) {
                $t = $m[1] * 3600 + $m[2] * 60 + (float) $m[3];
                $this->progress($t / $len, sprintf('Mengambil frame… %s / %s', fmt_time($t), fmt_time($len)));
            }
        }, fn() => $this->cancelled(), $err);
        if ($code !== 0) {
            throw new RuntimeException("ffmpeg gagal mengambil frame.\n" . tail_text($err, 6));
        }

        $files = glob($framesDir . '/f_*.jpg') ?: [];
        sort($files);
        if (!$files) {
            throw new RuntimeException('Tidak ada frame yang berhasil diambil dari video.');
        }
        $frames = [];
        foreach ($files as $i => $f) {
            // frame ke-n dari filter fps mewakili detik (n-1) × interval sejak titik mulai
            $frames[] = ['file' => $f, 't' => round($start + $i * $interval, 3)];
        }
        $realEnd = $len > 0 ? $end : end($frames)['t'];
        $this->log(sprintf('%d frame diambil (setiap %s dtk, %s–%s)', count($frames), $this->job['interval'], fmt_time($start), fmt_time($realEnd)));
        $this->progress(1, count($frames) . ' frame siap dipindai', true);
        return [$frames, [$start, (float) $realEnd]];
    }

    /** @return array<int, array{t:float,file:string,data:string,quality:int}> */
    private function stepDecode(array $frames): array
    {
        $total = count($frames);
        $this->begin('decode', "Memindai QR code pada $total frame…");
        $zbar = $this->tool('zbarimg');
        $queue = array_chunk($frames, max(1, (int) config('decode_batch', 30)));
        $maxWorkers = max(1, (int) config('decode_workers', 4));
        $running = [];
        $done = 0;
        $detections = [];
        $unique = [];
        $failures = 0;

        while ($queue || $running) {
            while ($queue && count($running) < $maxWorkers) {
                $chunk = array_shift($queue);
                $out = tempnam($this->work, 'zo');
                $err = tempnam($this->work, 'ze');
                $cmd = array_merge([$zbar, '-q', '--xml', '-Sdisable', '-Sqrcode.enable'], array_column($chunk, 'file'));
                $running[] = ['proc' => proc_start($cmd, $out, $err), 'chunk' => $chunk, 'out' => $out, 'err' => $err];
            }
            usleep(40000);
            if ($this->cancelled()) {
                foreach ($running as $r) {
                    kill_process($r['proc']);
                    proc_close($r['proc']);
                }
                throw new JobCancelled('Dibatalkan');
            }
            foreach ($running as $k => $r) {
                $st = proc_get_status($r['proc']);
                if ($st['running']) {
                    continue;
                }
                proc_close($r['proc']);
                $xml = (string) @file_get_contents($r['out']);
                // exit 0 = ada QR, 4 = tidak ada QR; selain itu error baca gambar
                if (!in_array($st['exitcode'], [0, 4], true) && !str_contains($xml, '<source')) {
                    $failures++;
                    $this->log('zbarimg error: ' . tail_text((string) @file_get_contents($r['err']), 3));
                }
                @unlink($r['out']);
                @unlink($r['err']);
                unset($running[$k]);

                $found = self::parseZbarXml($xml);
                foreach ($r['chunk'] as $f) {
                    foreach ($found[basename($f['file'])] ?? [] as $sym) {
                        $detections[] = ['t' => $f['t'], 'file' => $f['file'], 'data' => $sym['data'], 'quality' => $sym['quality']];
                        $unique[$sym['data']] = true;
                    }
                }
                $done += count($r['chunk']);
                $this->progress($done / $total, sprintf('Memindai frame %d/%d · %d QR unik ditemukan', $done, $total, count($unique)));
            }
        }
        if ($failures > 0 && $failures === count(array_chunk($frames, max(1, (int) config('decode_batch', 30))))) {
            throw new RuntimeException('zbarimg gagal membaca semua frame. Lihat scan.log.');
        }
        $this->log(sprintf('%d deteksi, %d QR unik', count($detections), count($unique)));
        $this->progress(1, count($unique) . ' QR unik ditemukan', true);
        return $detections;
    }

    private function stepAnalyze(array $meta, array $frames, array $range, array $detections): array
    {
        $this->begin('analyze', 'Menyusun hasil…');
        $interval = (float) $this->job['interval'];
        $maxGap = $interval * (1 + (int) config('gap_tolerance_frames', 2)) + 0.001;
        $shotsDir = ensure_dir($this->dir . '/shots');

        $groups = [];
        foreach ($detections as $d) {
            $groups[$d['data']][(string) $d['t']] ??= $d; // 1 deteksi per frame per isi
        }
        // urutkan QR berdasarkan kemunculan pertama
        uasort($groups, fn($a, $b) => min(array_column($a, 't')) <=> min(array_column($b, 't')));

        $qrs = [];
        $no = 0;
        foreach ($groups as $data => $hits) {
            $no++;
            $hits = array_values($hits);
            usort($hits, fn($a, $b) => $a['t'] <=> $b['t']);

            // pecah menjadi segmen kemunculan berdasarkan jeda antar deteksi
            $segments = [];
            $cur = [$hits[0]];
            for ($i = 1, $n = count($hits); $i < $n; $i++) {
                if ($hits[$i]['t'] - $hits[$i - 1]['t'] > $maxGap) {
                    $segments[] = $cur;
                    $cur = [];
                }
                $cur[] = $hits[$i];
            }
            $segments[] = $cur;

            $segOut = [];
            $totalVisible = 0.0;
            foreach ($segments as $si => $seg) {
                $s = $seg[0]['t'];
                $e = end($seg)['t'];
                $visible = min($e + $interval, $range[1] ?: $e + $interval) - $s;
                $totalVisible += $visible;
                $framesInRange = (int) round(($e - $s) / $interval) + 1;

                // screenshot: deteksi dengan kualitas tertinggi, paling dekat ke tengah segmen
                $mid = ($s + $e) / 2;
                usort($seg, fn($a, $b) => [$b['quality'], abs($a['t'] - $mid)] <=> [$a['quality'], abs($b['t'] - $mid)]);
                $shot = null;
                if ($si < 24 && is_file($seg[0]['file'])) {
                    $shot = sprintf('q%d_s%d.jpg', $no, $si + 1);
                    copy($seg[0]['file'], $shotsDir . '/' . $shot);
                }
                $segOut[] = [
                    'start' => $s, 'end' => $e, 'visible' => round($visible, 2),
                    'hits' => count($seg), 'frames' => $framesInRange,
                    'shot' => $shot, 'shot_t' => $seg[0]['t'],
                ];
            }

            $qrs[] = [
                'no' => $no,
                'data' => $data,
                'content' => QrContent::analyze($data),
                'first_seen' => $segOut[0]['start'],
                'last_seen' => end($segOut)['end'],
                'appearances' => count($segOut),
                'detections' => count($hits),
                'total_visible' => round($totalVisible, 2),
                'segments' => $segOut,
            ];
        }

        $result = [
            'id' => $this->id,
            'generated_at' => time(),
            'app_version' => APP_VERSION,
            'video' => $meta,
            'options' => [
                'interval' => (float) $this->job['interval'],
                'quality' => (int) $this->job['quality'],
                'start' => $range[0],
                'end' => $range[1],
            ],
            'stats' => [
                'frames_scanned' => count($frames),
                'scanned_seconds' => round($range[1] - $range[0], 2),
                'unique_qr' => count($qrs),
                'appearances' => array_sum(array_column($qrs, 'appearances')),
                'detections' => count($detections),
                'first_qr_at' => $qrs ? min(array_column($qrs, 'first_seen')) : null,
                'elapsed' => round(microtime(true) - $this->t0, 1),
            ],
            'qrs' => $qrs,
        ];
        write_json($this->dir . '/result.json', $result);
        $this->progress(1, 'Hasil tersimpan', true);
        return $result;
    }

    /* ---------------------------------------------------------- helpers */

    /**
     * Parse output `zbarimg --xml`.
     * @return array<string, array<int, array{data:string,quality:int}>>  basename frame => simbol
     */
    public static function parseZbarXml(string $xml): array
    {
        $out = [];
        preg_match_all("~<source\\s+href=(['\"])(.*?)\\1\\s*>(.*?)</source>~s", $xml, $sources, PREG_SET_ORDER);
        foreach ($sources as $src) {
            $file = basename(str_replace('\\', '/', html_entity_decode($src[2], ENT_QUOTES | ENT_XML1)));
            preg_match_all("~<symbol\\b([^>]*)>.*?<data\\b([^>]*)>(.*?)</data>~s", $src[3], $syms, PREG_SET_ORDER);
            $seen = [];
            foreach ($syms as $sym) {
                $data = self::xmlText($sym[3]);
                if (str_contains($sym[2], 'base64')) {
                    $data = (string) base64_decode($data);
                }
                if (!mb_check_encoding($data, 'UTF-8')) {
                    $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
                }
                if ($data === '' || isset($seen[$data])) {
                    continue;
                }
                $seen[$data] = true;
                $quality = preg_match("~quality=['\"](\\d+)~", $sym[1], $q) ? (int) $q[1] : 0;
                $out[$file][] = ['data' => $data, 'quality' => $quality];
            }
        }
        return $out;
    }

    /** Isi elemen XML: gabungan blok CDATA + teks biasa (entity di-decode). */
    private static function xmlText(string $s): string
    {
        $parts = preg_split('/(<!\[CDATA\[.*?\]\]>)/s', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $txt = '';
        foreach ($parts as $p) {
            $txt .= str_starts_with($p, '<![CDATA[') ? substr($p, 9, -3) : html_entity_decode($p, ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        return $txt;
    }

    private function probeDuration(string $video): float
    {
        run_process([$this->tool('ffmpeg'), '-hide_banner', '-i', $video], $o, $err);
        return preg_match('/Duration:\s*(\d+):(\d+):([\d.]+)/', $err, $m) ? $m[1] * 3600 + $m[2] * 60 + (float) $m[3] : 0.0;
    }

    private function tool(string $name): string
    {
        return find_tool($name) ?? throw new RuntimeException("Program '$name' tidak ditemukan. Buka halaman Cek Sistem.");
    }

    private function ytArgs(): array
    {
        $args = [];
        if ($ff = find_tool('ffmpeg')) {
            array_push($args, '--ffmpeg-location', dirname($ff));
        }
        if ($deno = find_tool('deno')) {
            array_push($args, '--js-runtimes', 'deno:' . $deno);
        }
        return array_merge($args, (array) config('ytdlp_extra_args', []));
    }

    private function begin(string $step, string $message): void
    {
        if ($this->cancelled()) {
            throw new JobCancelled('Dibatalkan');
        }
        $this->status['step'] = $step;
        $this->log($message);
        $this->progress(0, $message, true);
    }

    private function progress(float $frac, ?string $message = null, bool $force = false): void
    {
        $frac = max(0.0, min(1.0, $frac));
        $before = 0;
        foreach (self::STEPS as $key => [, $weight]) {
            if ($key === $this->status['step']) {
                break;
            }
            $before += $weight;
        }
        $this->status['step_progress'] = round($frac * 100, 1);
        $this->status['progress'] = round($before + self::STEPS[$this->status['step']][1] * $frac, 1);
        if ($message !== null) {
            $this->status['message'] = $message;
        }
        $this->save($force);
    }

    private function save(bool $force = false): void
    {
        $now = microtime(true);
        if (!$force && $now - $this->lastSave < 0.5) {
            return;
        }
        $this->status['updated_at'] = time();
        write_json($this->dir . '/status.json', $this->status);
        $this->lastSave = $now;
    }

    private function log(string $msg): void
    {
        file_put_contents($this->dir . '/scan.log', '[' . date('H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND);
    }

    private function cancelled(): bool
    {
        clearstatcache(true, $this->dir . '/cancel');
        return is_file($this->dir . '/cancel');
    }
}
