<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

$jobs = list_jobs(200);

page_header('Riwayat pemindaian', 'history.php');
?>
<div class="section-head">
  <h1>Riwayat pemindaian</h1>
  <span class="muted small"><?= count($jobs) ?> pemindaian</span>
</div>
<?php if (!$jobs): ?>
  <div class="card empty">
    <h2>Belum ada pemindaian</h2>
    <p><a class="btn btn-primary" href="index.php">Pindai video pertama</a></p>
  </div>
<?php else: ?>
  <?php include __DIR__ . '/views/job_list.php'; ?>
<?php endif; ?>
<?php
page_footer();
