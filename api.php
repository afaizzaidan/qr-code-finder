<?php
declare(strict_types=1);
/**
 * Endpoint kecil:
 *   GET  api.php?action=status&id=…              → JSON progres (dipolling halaman progres)
 *   POST api.php?action=cancel&id=…              → batalkan pemindaian
 *   POST api.php?action=delete&id=…              → hapus hasil
 *   GET  api.php?action=export&format=csv|json&id=…
 */
require __DIR__ . '/lib/app.php';

$action = (string) ($_GET['action'] ?? '');
$id = (string) ($_GET['id'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!job_load($id)) {
    json_out(['ok' => false, 'error' => 'Job tidak ditemukan'], 404);
}

switch ($action) {
    case 'status':
        $st = job_status($id) ?? [];
        $st['log'] = tail_text((string) @file_get_contents(job_dir($id) . '/scan.log'), 40);
        json_out(['ok' => true] + $st);

    case 'cancel':
        if (!$post) {
            json_out(['ok' => false, 'error' => 'Gunakan POST'], 405);
        }
        $st = job_status($id) ?? [];
        if (($st['state'] ?? '') === 'queued') {
            $st['state'] = 'cancelled';
            $st['message'] = 'Dibatalkan oleh pengguna';
            write_json(job_dir($id) . '/status.json', $st);
        } elseif (($st['state'] ?? '') === 'running') {
            touch(job_dir($id) . '/cancel'); // worker memeriksa file ini lalu berhenti
        }
        header('Location: job.php?id=' . $id);
        exit;

    case 'delete':
        if (!$post) {
            json_out(['ok' => false, 'error' => 'Gunakan POST'], 405);
        }
        $st = job_status($id) ?? [];
        if (in_array($st['state'] ?? '', ['running', 'queued'], true)) {
            touch(job_dir($id) . '/cancel');
            for ($i = 0; $i < 40 && in_array(job_status($id)['state'] ?? '', ['running'], true); $i++) {
                usleep(250000); // beri waktu worker berhenti (maks. 10 dtk)
            }
        }
        rrmdir(job_dir($id));
        header('Location: history.php');
        exit;

    case 'export':
        $res = job_result($id);
        if (!$res) {
            json_out(['ok' => false, 'error' => 'Hasil belum tersedia'], 404);
        }
        $base = 'qr-' . $res['video']['id'] . '-' . date('Ymd-His', (int) $res['generated_at']);
        if (($_GET['format'] ?? '') === 'json') {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $base . '.json"');
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
        // CSV: satu baris per kemunculan; pemisah ";" + BOM agar langsung rapi di Excel (locale Indonesia)
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $base . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['qr_no', 'kemunculan_ke', 'muncul', 'menit_ke', 'hilang', 'muncul_detik', 'hilang_detik', 'durasi_detik',
            'jenis', 'isi_qr', 'link_youtube', 'judul_video'], ';', '"', '');
        foreach ($res['qrs'] as $q) {
            foreach ($q['segments'] as $i => $seg) {
                fputcsv($out, [
                    $q['no'], $i + 1,
                    fmt_time($seg['start']), intdiv((int) $seg['start'], 60) + 1, fmt_time($seg['start'] + $seg['visible']),
                    $seg['start'], round($seg['start'] + $seg['visible'], 2), $seg['visible'],
                    $q['content']['label'], $q['data'], yt_watch_url($res['video']['id'], $seg['start']), $res['video']['title'],
                ], ';', '"', '');
            }
        }
        fclose($out);
        exit;

    default:
        json_out(['ok' => false, 'error' => 'Aksi tidak dikenal'], 400);
}
