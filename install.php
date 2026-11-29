<?php
declare(strict_types=1);
/**
 * Pemasangan otomatis program pendukung (yt-dlp, ffmpeg, ZBar, Deno) ke folder bin/.
 *   GET  install.php                 halaman pemasangan / progres
 *   GET  install.php?action=status   JSON progres (dipolling halaman)
 *   POST install.php?action=start    mulai pemasangan
 *   POST install.php?action=cancel   batalkan
 * Hanya bisa dipakai dari komputer tempat aplikasi berjalan (localhost).
 */
require __DIR__ . '/lib/app.php';

$local = is_local_request();
$action = (string) ($_GET['action'] ?? '');

if ($action === 'status') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$local) {
        http_response_code(403);
        exit('{"ok":false}');
    }
    $st = Installer::status() ?? ['state' => 'none'];
    $st['log'] = tail_text((string) @file_get_contents(Installer::logFile()), 40);
    echo json_encode(['ok' => true] + $st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$local || !is_same_origin_post()) {
        http_response_code(403);
        $error = 'Permintaan ditolak. Pemasangan hanya bisa dijalankan dari komputer ini.';
    } else {
        try {
            $action === 'cancel' ? Installer::cancel() : Installer::start();
            header('Location: install.php');
            exit;
        } catch (Throwable $ex) {
            $error = $ex->getMessage();
        }
    }
}

$st = Installer::status();
$active = Installer::isActive($st);
$needed = Installer::needed();
$missingRequired = array_filter($needed, fn($i) => $i[3]);
$blocker = Installer::blocker();

/** Teks status satu program. */
function install_state_text(array $i): string
{
    return match ($i['state']) {
        'skip' => 'Sudah ada',
        'pending' => 'Menunggu',
        'download' => $i['total'] > 0 ? 'Mengunduh ' . (int) floor($i['bytes'] / $i['total'] * 100) . '%' : ($i['bytes'] > 0 ? 'Mengunduh… ' . fmt_bytes($i['bytes']) : 'Menghubungkan…'),
        'extract' => 'Mengekstrak…',
        'done' => 'Terpasang',
        'error' => 'Gagal',
        default => '',
    };
}

page_header('Pasang program pendukung', 'check.php');
?>
<div class="install-page">
<div class="section-head">
  <h1>Pasang program pendukung</h1>
</div>
<p class="lead">QR Code Finder membutuhkan beberapa program gratis untuk mengunduh video dan membaca QR code. Semuanya bisa dipasang otomatis dengan satu klik.</p>

<?php if ($error): ?>
  <div class="alert alert-err"><?= e($error) ?></div>
<?php endif; ?>

<?php if (!Installer::supported()): ?>
  <div class="card prose">
    <h2>Linux / macOS</h2>
    <p>Pemasangan otomatis hanya tersedia di Windows. Di Linux, jalankan perintah berikut di terminal:</p>
    <pre>sudo apt install ffmpeg zbar-tools
sudo curl -L https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -o /usr/local/bin/yt-dlp
sudo chmod a+rx /usr/local/bin/yt-dlp</pre>
    <p><a href="check.php">Cek sistem →</a></p>
  </div>

<?php elseif (!$local): ?>
  <div class="alert alert-warn">
    Demi keamanan, pemasangan otomatis hanya bisa dijalankan dari komputer tempat aplikasi ini berjalan.
    Buka aplikasi lewat <code>http://localhost/…</code> di komputer tersebut.
  </div>

<?php elseif ($active): ?>
  <div class="card" id="install" data-state="<?= e($st['state']) ?>">
    <div class="bar"><div class="bar-fill" id="i-bar" style="width: <?= (float) ($st['progress'] ?? 0) ?>%"></div></div>
    <div class="bar-label">
      <span id="i-message"><?= e($st['message'] ?? '') ?></span>
      <strong id="i-percent"><?= round((float) ($st['progress'] ?? 0)) ?>%</strong>
    </div>
    <ul class="inst-list" id="i-items">
      <?php foreach ($st['items'] as $key => $i): ?>
        <li class="inst-item is-<?= e($i['state']) ?>" data-key="<?= e($key) ?>">
          <span class="inst-icon" aria-hidden="true"></span>
          <div class="inst-body"><strong><?= e($i['label']) ?></strong><span class="muted small"><?= e(Installer::ITEMS[$key][1] ?? '') ?></span></div>
          <span class="inst-state"><?= e(install_state_text($i)) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="hint">Halaman ini boleh ditutup; pemasangan tetap berjalan di latar belakang.</p>
    <div class="actions">
      <form method="post" action="install.php?action=cancel">
        <button class="btn" type="submit">Batalkan</button>
      </form>
    </div>
  </div>
  <details class="card log-card">
    <summary>Log proses</summary>
    <pre id="i-log"><?= e(tail_text((string) @file_get_contents(Installer::logFile()), 40)) ?></pre>
  </details>

<?php elseif (!$missingRequired): ?>
  <div class="card install-done">
    <div class="done-icon" aria-hidden="true">✔</div>
    <h2>Semua program sudah terpasang</h2>
    <p class="muted">Aplikasi siap dipakai.</p>
    <?php if (isset($needed['deno'])): ?>
      <p class="small warn-text">Deno (opsional) belum terpasang<?= ($st['items']['deno']['state'] ?? '') === 'error' ? ': ' . e($st['items']['deno']['error']) : '' ?>.
        Pemindaian tetap bisa berjalan, tetapi sebagian video YouTube mungkin gagal diunduh.</p>
    <?php endif; ?>
    <div class="actions center">
      <a class="btn btn-primary" href="index.php">Mulai memindai →</a>
      <?php if (isset($needed['deno']) && !$blocker): ?>
        <form method="post" action="install.php?action=start"><button class="btn" type="submit">Pasang Deno</button></form>
      <?php endif; ?>
    </div>
  </div>

<?php else: ?>
  <?php if (($st['state'] ?? '') === 'error'): ?>
    <div class="alert alert-err">
      <strong>Pemasangan belum berhasil.</strong>
      <pre><?= e($st['error'] ?? '') ?></pre>
    </div>
  <?php elseif (($st['state'] ?? '') === 'cancelled'): ?>
    <div class="alert alert-muted">Pemasangan sebelumnya dibatalkan.</div>
  <?php endif; ?>

  <div class="card">
    <ul class="inst-list">
      <?php
      $totalMb = 0;
      foreach (Installer::ITEMS as $key => [$label, $desc, $mb, $required]):
          $have = !isset($needed[$key]);
          $totalMb += $have ? 0 : $mb;
      ?>
        <li class="inst-item <?= $have ? 'is-skip' : 'is-pending' ?>">
          <span class="inst-icon" aria-hidden="true"></span>
          <div class="inst-body"><strong><?= e($label) ?><?= $required ? '' : ' <span class="muted small">(opsional)</span>' ?></strong><span class="muted small"><?= e($desc) ?></span></div>
          <span class="inst-state"><?= $have ? 'Sudah ada' : '± ' . $mb . ' MB' ?></span>
        </li>
      <?php endforeach; ?>
    </ul>

    <?php if ($blocker): ?>
      <div class="alert alert-warn"><?= e($blocker) ?></div>
    <?php else: ?>
      <form method="post" action="install.php?action=start" class="install-start" id="install-form">
        <button class="btn btn-primary btn-lg" type="submit" id="install-btn"><?= ($st['state'] ?? '') === 'error' ? 'Coba lagi' : 'Pasang otomatis' ?></button>
        <span class="hint">Butuh koneksi internet · total unduhan ± <?= $totalMb ?> MB · biasanya beberapa menit.<br>
          Program disimpan di folder <code>bin/</code> aplikasi ini; tidak ada yang dipasang ke Windows.</span>
      </form>
    <?php endif; ?>
  </div>
  <p class="hint">Lebih suka memasang manual? Lihat petunjuk di <a href="check.php">Cek Sistem</a>.</p>
<?php endif; ?>
</div>
<?php
page_footer();
