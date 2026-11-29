<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

$intervals = config('intervals');
$qualities = config('qualities');
$old = [
    'url' => (string) ($_GET['url'] ?? ''),
    'interval' => (string) ($_GET['interval'] ?? config('default_interval')),
    'quality' => (string) ($_GET['quality'] ?? config('default_quality')),
    'start' => (string) ($_GET['start'] ?? ''),
    'end' => (string) ($_GET['end'] ?? ''),
];
$errors = [];
$missing = missing_tools();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = array_merge($old, array_map(fn($v) => is_string($v) ? trim($v) : '', array_intersect_key($_POST, $old)));

    $videoId = parse_youtube_id($old['url']);
    if ($old['url'] === '') {
        $errors[] = 'Masukkan link video YouTube.';
    } elseif (!$videoId) {
        $errors[] = 'Link tidak dikenali sebagai video YouTube (contoh: https://www.youtube.com/watch?v=xxxxxxxxxxx atau https://youtu.be/xxxxxxxxxxx).';
    }
    if (!isset($intervals[$old['interval']])) {
        $errors[] = 'Pilihan interval tidak valid.';
    }
    if (!isset($qualities[$old['quality']])) {
        $errors[] = 'Pilihan kualitas tidak valid.';
    }
    $start = parse_time_input($old['start']);
    $end = parse_time_input($old['end']);
    if ($start === false || $end === false) {
        $errors[] = 'Format waktu salah. Gunakan detik (90), mm:ss (1:30), atau jj:mm:ss (1:02:03).';
    } elseif ($start !== null && $end !== null && $end <= $start) {
        $errors[] = 'Waktu selesai harus lebih besar dari waktu mulai.';
    }
    if ($missing) {
        $errors[] = 'Program pendukung belum lengkap: ' . implode(', ', $missing) . '. Pasang dulu lewat tombol "Pasang otomatis".';
    }

    if (!$errors) {
        try {
            $id = new_job_id();
            ensure_dir(job_dir($id));
            write_json(job_dir($id) . '/job.json', [
                'id' => $id,
                'url' => yt_watch_url($videoId),
                'input_url' => $old['url'],
                'video_id' => $videoId,
                'interval' => $old['interval'],
                'quality' => $old['quality'],
                'start' => $start ?: 0,
                'end' => $end,
                'created_at' => time(),
            ]);
            write_json(job_dir($id) . '/status.json', [
                'state' => 'queued', 'step' => 'meta', 'progress' => 0,
                'message' => 'Menunggu worker…', 'created_at' => time(), 'updated_at' => time(),
            ]);
            spawn_worker($id);
            header('Location: job.php?id=' . $id);
            exit;
        } catch (Throwable $ex) {
            $errors[] = 'Gagal memulai pemindaian: ' . $ex->getMessage();
        }
    }
}

$recent = array_slice(list_jobs(6), 0, 6);

page_header('Pindai video YouTube', 'index.php');
?>
<section class="hero">
  <h1>Temukan QR code di video YouTube</h1>
  <p class="lead">Tempel link video. Aplikasi akan memindai video frame demi frame dan memberi tahu <strong>di menit ke berapa</strong> setiap QR code muncul, apa isinya, dan berapa lama terlihat.</p>
</section>

<?php if ($missing): ?>
  <div class="alert alert-warn">
    <?php if (Installer::isActive()): ?>
      <strong>Program pendukung sedang dipasang…</strong>
      <div class="alert-actions"><a class="btn btn-primary" href="install.php">Lihat progres →</a></div>
    <?php else: ?>
      <strong>Program pendukung belum lengkap:</strong> <?= e(implode(', ', $missing)) ?>.
      <?php if (Installer::supported() && is_local_request() && !Installer::blocker() && !in_array('php (CLI)', $missing, true)): ?>
        Klik tombol di bawah untuk memasangnya otomatis (butuh internet, beberapa menit).
        <div class="alert-actions">
          <form method="post" action="install.php?action=start"><button class="btn btn-primary" type="submit">Pasang otomatis</button></form>
          <a href="install.php">Detail</a>
        </div>
      <?php else: ?>
        <a href="install.php">Lihat cara memasang →</a>
      <?php endif; ?>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php foreach ($errors as $err): ?>
  <div class="alert alert-err"><?= e($err) ?></div>
<?php endforeach; ?>

<form method="post" class="card scan-form" id="scan-form">
  <label class="field">
    <span class="label">Link video YouTube</span>
    <div class="url-row">
      <input type="text" name="url" value="<?= e($old['url']) ?>" placeholder="https://www.youtube.com/watch?v=…" required autofocus inputmode="url" autocomplete="off">
      <button type="submit" class="btn btn-primary" id="scan-btn">
        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M3 3h6v2H5v4H3zm12 0h6v6h-2V5h-4zM3 15h2v4h4v2H3zm16 0h2v6h-6v-2h4zM7 11h10v2H7z"/></svg>
        Pindai
      </button>
    </div>
    <span class="hint">Mendukung youtube.com/watch, youtu.be, Shorts, dan link live yang sudah selesai.</span>
  </label>

  <details class="advanced" <?= ($old['start'] !== '' || $old['end'] !== '' || $old['interval'] !== config('default_interval') || $old['quality'] !== config('default_quality')) ? 'open' : '' ?>>
    <summary>Pengaturan lanjutan</summary>
    <div class="grid-4">
      <label class="field">
        <span class="label">Jeda antar frame</span>
        <select name="interval">
          <?php foreach ($intervals as $v => $label): ?>
            <option value="<?= e($v) ?>" <?= (string) $v === $old['interval'] ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field">
        <span class="label">Kualitas video</span>
        <select name="quality">
          <?php foreach ($qualities as $v => $label): ?>
            <option value="<?= e($v) ?>" <?= (string) $v === $old['quality'] ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field">
        <span class="label">Mulai dari</span>
        <input type="text" name="start" value="<?= e($old['start']) ?>" placeholder="00:00">
      </label>
      <label class="field">
        <span class="label">Sampai</span>
        <input type="text" name="end" value="<?= e($old['end']) ?>" placeholder="akhir video">
      </label>
    </div>
    <p class="hint">QR yang tampil lebih singkat dari jeda frame bisa terlewat. Untuk QR berukuran kecil di layar, pilih 1080p.</p>
  </details>
</form>

<section class="how">
  <div class="how-step"><span>1</span><div><strong>Unduh</strong><p>Video diambil dengan yt-dlp (tanpa audio).</p></div></div>
  <div class="how-step"><span>2</span><div><strong>Ambil frame</strong><p>ffmpeg mengambil gambar setiap beberapa detik.</p></div></div>
  <div class="how-step"><span>3</span><div><strong>Pindai</strong><p>ZBar membaca setiap QR code pada tiap frame.</p></div></div>
  <div class="how-step"><span>4</span><div><strong>Laporan</strong><p>Waktu muncul, isi, jenis, tangkapan layar, ekspor CSV/JSON.</p></div></div>
</section>

<?php if ($recent): ?>
  <section>
    <div class="section-head">
      <h2>Pemindaian terakhir</h2>
      <a href="history.php">Lihat semua →</a>
    </div>
    <?php $jobs = $recent; include __DIR__ . '/views/job_list.php'; ?>
  </section>
<?php endif; ?>
<?php
page_footer();
