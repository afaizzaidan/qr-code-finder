<?php
declare(strict_types=1);

/** Helper tampilan (HTML) */

function e(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Warna konsisten per nomor QR (dipakai di timeline & kartu). */
function qr_color(int $no): string
{
    $palette = ['#2563eb', '#db2777', '#059669', '#d97706', '#7c3aed', '#0891b2', '#dc2626', '#65a30d', '#c026d3', '#0d9488'];
    return $palette[($no - 1) % count($palette)];
}

function state_badge(string $state): string
{
    $map = [
        'queued' => ['Menunggu', 'muted'], 'running' => ['Berjalan', 'info'], 'done' => ['Selesai', 'ok'],
        'error' => ['Gagal', 'err'], 'cancelled' => ['Dibatalkan', 'muted'],
    ];
    [$label, $cls] = $map[$state] ?? [$state ?: '?', 'muted'];
    return '<span class="badge badge-' . $cls . '">' . e($label) . '</span>';
}

function page_header(string $title, string $active = ''): void
{
    $nav = ['index.php' => 'Pindai', 'history.php' => 'Riwayat', 'check.php' => 'Cek Sistem'];
    ?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · <?= e(APP_NAME) ?></title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'><rect width='24' height='24' rx='5' fill='%232563eb'/><path fill='white' d='M5 5h5v5H5zm1.5 1.5v2h2v-2zM14 5h5v5h-5zm1.5 1.5v2h2v-2zM5 14h5v5H5zm1.5 1.5v2h2v-2zM14 14h2v2h-2zm3 0h2v2h-2zm-3 3h2v2h-2zm3 0h2v2h-2z'/></svg>">
<link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
</head>
<body>
<header class="topbar">
  <div class="wrap topbar-inner">
    <a class="brand" href="index.php">
      <svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true"><rect width="24" height="24" rx="6" fill="currentColor"/><path fill="var(--bg)" d="M5 5h5v5H5zm1.5 1.5v2h2v-2zM14 5h5v5h-5zm1.5 1.5v2h2v-2zM5 14h5v5H5zm1.5 1.5v2h2v-2zM14 14h2v2h-2zm3 0h2v2h-2zm-3 3h2v2h-2zm3 0h2v2h-2z"/></svg>
      <span><?= e(APP_NAME) ?></span>
    </a>
    <nav>
      <?php foreach ($nav as $href => $label): ?>
        <a href="<?= $href ?>" class="<?= $active === $href ? 'active' : '' ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
</header>
<main class="wrap">
    <?php
}

function page_footer(): void
{
    ?>
</main>
<footer class="wrap footer">
  <?= e(APP_NAME) ?> v<?= APP_VERSION ?> · PHP native + yt-dlp + ffmpeg + ZBar
</footer>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
    <?php
}
