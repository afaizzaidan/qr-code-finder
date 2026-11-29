<?php
/**
 * Konfigurasi QR Code Finder.
 * Semua path boleh dikosongkan ('') agar dideteksi otomatis
 * (folder bin/ proyek dulu, lalu PATH sistem).
 */
return [
    // Lokasi program eksternal. Kosong = deteksi otomatis.
    'tools' => [
        'yt-dlp'  => '',
        'ffmpeg'  => '',
        'zbarimg' => '',
        'php'     => '', // PHP CLI untuk menjalankan worker (wajib diisi jika pakai Apache/XAMPP dan tidak terdeteksi)
        'deno'    => '', // opsional: JS runtime yang dipakai yt-dlp untuk YouTube
    ],

    // Folder program portable (yt-dlp.exe, ffmpeg.exe, zbar/ ...)
    'bin_dir' => __DIR__ . '/bin',

    // Hasil scan (json + screenshot) disimpan di sini.
    'storage_dir' => __DIR__ . '/storage',

    // Folder kerja sementara (video + ribuan frame). Sengaja di luar folder proyek
    // supaya tidak ikut tersinkron OneDrive. Kosong = folder temp sistem.
    'work_dir' => '',

    'timezone' => 'Asia/Jakarta',

    // Batas durasi bagian video yang dipindai (detik).
    'max_duration' => 12 * 3600,

    // Pilihan jeda pengambilan frame (detik) => label.
    'intervals' => [
        '0.5' => '0,5 detik (paling teliti, lambat)',
        '1'   => '1 detik (disarankan)',
        '2'   => '2 detik',
        '3'   => '3 detik',
        '5'   => '5 detik (cepat)',
        '10'  => '10 detik (sangat cepat)',
    ],
    'default_interval' => '1',

    // Resolusi maksimum video yang diunduh.
    'qualities' => ['480' => '480p (cepat)', '720' => '720p (disarankan)', '1080' => '1080p (QR kecil)'],
    'default_quality' => '720',

    // Jumlah frame per pemanggilan zbarimg & jumlah proses zbarimg paralel.
    'decode_batch'   => 30,
    'decode_workers' => 4,

    // Jumlah frame yang boleh "terlewat" sebelum kemunculan QR dianggap terputus.
    'gap_tolerance_frames' => 2,

    // Worker dianggap mati jika status tidak diperbarui selama ini (detik).
    'stale_seconds' => 300,

    // Argumen tambahan untuk yt-dlp, misal video yang butuh login:
    // ['--cookies-from-browser', 'firefox']  atau  ['--cookies', 'C:/path/cookies.txt']
    'ytdlp_extra_args' => [],
];
