# QR Code Finder

Aplikasi web **PHP native** (tanpa framework) untuk memindai video YouTube dari sebuah link dan menemukan semua QR code yang muncul di dalamnya.

![Halaman utama QR Code Finder](docs/screenshots/beranda.png)

## Tampilan aplikasi

### Hasil pemindaian

Ringkasan statistik, pemutar YouTube, peta kemunculan, tabel kronologi, serta detail setiap QR lengkap dengan tangkapan layar frame-nya.

![Halaman hasil pemindaian](docs/screenshots/hasil.png)

### Riwayat pemindaian

![Halaman riwayat](docs/screenshots/riwayat.png)

### Cek sistem

Memeriksa versi PHP, fungsi yang dibutuhkan, dan apakah yt-dlp, ffmpeg, ZBar, serta Deno sudah terdeteksi.

![Halaman cek sistem](docs/screenshots/cek-sistem.png)

## Output

- **Waktu kemunculan** setiap QR: `mm:ss` dan **menit ke berapa** (mis. `02:15 · menit ke-3`), beserta kapan hilang dan berapa lama terlihat.
- **Isi QR** lengkap, plus jenisnya: URL (dengan deteksi platform), WiFi (SSID/sandi), **QRIS** (merchant, kota, nominal), vCard/MeCard, email, telepon, SMS, lokasi, kalender, OTP, kripto, dan teks.
- **Peringatan keamanan**: tautan pendek (bit.ly, s.id, …), HTTP tanpa enkripsi, IP address, domain punycode, dan QR pembayaran.
- **Peta kemunculan** (timeline) dan pemutar YouTube tersemat. Klik waktu mana pun untuk langsung memutar video di detik tersebut.
- **Tabel kronologi** semua kemunculan dan **tangkapan layar** frame tempat QR terdeteksi.
- **Ekspor CSV** (siap dibuka di Excel) dan **JSON**, plus riwayat pemindaian.

## Cara kerja

```
link YouTube ─► yt-dlp (unduh video tanpa audio)
            ─► ffmpeg (ambil 1 frame tiap N detik)
            ─► zbarimg (baca QR di tiap frame, paralel)
            ─► PHP: kelompokkan per isi QR → rentang waktu kemunculan
```

Pemindaian berjalan sebagai **proses latar belakang** (`worker.php`). Halaman progres membaca `status.json` setiap detik, sehingga tidak ada timeout di browser. Video dan frame sementara disimpan di folder temp sistem (bukan di OneDrive) lalu dihapus setelah selesai. Yang disimpan hanya `result.json` dan tangkapan layar di `storage/jobs/<id>/`.

## Kebutuhan

- PHP 8.1+ (CLI) dengan `proc_open`/`popen` aktif dan ekstensi `mbstring`
- [yt-dlp](https://github.com/yt-dlp/yt-dlp), [ffmpeg](https://www.gyan.dev/ffmpeg/builds/), [ZBar](https://sourceforge.net/projects/zbar/) (`zbarimg`)
- Opsional: [Deno](https://github.com/denoland/deno) (JS runtime yang dianjurkan yt-dlp untuk YouTube)

### Windows: tombol "Pasang otomatis"

yt-dlp, ffmpeg, dan Deno tidak disertakan di repository karena ukurannya terlalu besar (ffmpeg > 100 MB). ZBar sudah disertakan di `bin/zbar/`.

1. Jalankan aplikasi (lihat [Menjalankan](#menjalankan)) lalu buka di browser.
2. Halaman utama akan menampilkan **"Program pendukung belum lengkap"**. Klik **Pasang otomatis**.
3. Tunggu progresnya selesai (± 175 MB, beberapa menit), lalu klik **Mulai memindai**.

Semua program disimpan versi portable di folder `bin/` aplikasi; tidak ada yang dipasang ke Windows. Demi keamanan, tombol ini hanya berfungsi bila aplikasi dibuka dari komputer itu sendiri (`localhost`).

Alternatif lewat PowerShell:

```powershell
powershell -ExecutionPolicy Bypass -File setup-tools.ps1
```

### Linux

```bash
sudo apt install php-cli php-mbstring ffmpeg zbar-tools
sudo curl -L https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -o /usr/local/bin/yt-dlp
sudo chmod a+rx /usr/local/bin/yt-dlp
```

## Menjalankan

```bash
php -S localhost:8000 router.php
```

Buka http://localhost:8000. Halaman **Cek Sistem** menunjukkan apakah semua program sudah terdeteksi.

Untuk XAMPP: salin folder ke `htdocs`. Jika worker tidak berjalan, isi `tools.php` di `config.php` (mis. `C:/xampp/php/php.exe`).

## Pengaturan (`config.php`)

| Kunci | Fungsi |
|---|---|
| `intervals` / `default_interval` | Jeda antar frame. Makin kecil makin teliti, tapi makin lambat. |
| `qualities` | Resolusi unduhan. Pilih 1080p untuk QR yang kecil di layar. |
| `decode_workers` | Jumlah proses zbarimg paralel. |
| `gap_tolerance_frames` | Jumlah frame gagal-baca yang ditoleransi sebelum kemunculan dianggap terputus. |
| `max_duration` | Batas panjang bagian video yang dipindai. |
| `ytdlp_extra_args` | Misal `['--cookies-from-browser', 'firefox']` untuk video yang meminta login. |

## Struktur

```
index.php        form pemindaian (POST → buat job → jalankan worker)
job.php          halaman progres / hasil
api.php          status (JSON), batal, hapus, ekspor CSV/JSON
install.php      pemasangan otomatis program pendukung (Windows)
history.php      riwayat
check.php        cek sistem & panduan pemasangan
shot.php         menyajikan tangkapan layar
worker.php       worker CLI (pemindaian / pemasangan)
lib/Scanner.php  pipeline unduh → frame → dekode → analisis
lib/Installer.php  pengunduh program pendukung ke bin/
lib/QrContent.php  pengenal jenis isi QR
lib/app.php      helper (storage, proses, deteksi tool, waktu)
views/           template hasil, progres, daftar
```

## Batasan

- QR yang tampil lebih singkat dari jeda frame bisa terlewat.
- Akurasi waktu ± satu jeda frame (default 1 detik).
- QR yang sangat buram, miring, atau terpotong mungkin tidak terbaca.
- Siaran live yang masih berlangsung tidak didukung.
