<?php
/** @var array $jobs hasil list_jobs() */
?>
<div class="job-list">
  <?php foreach ($jobs as $j):
      $st = $j['status'];
      $v = $st['video'] ?? null;
      $state = $st['state'] ?? '';
      $thumb = 'https://i.ytimg.com/vi/' . rawurlencode($j['job']['video_id']) . '/mqdefault.jpg';
  ?>
    <a class="job-item card" href="job.php?id=<?= e($j['id']) ?>">
      <img src="<?= e($thumb) ?>" alt="" loading="lazy" referrerpolicy="no-referrer">
      <div class="job-body">
        <div class="job-title"><?= e($v['title'] ?? $j['job']['url']) ?></div>
        <div class="job-meta">
          <?= state_badge($state) ?>
          <?php if ($j['summary']): ?>
            <span class="qr-count <?= $j['summary']['unique_qr'] ? 'has' : '' ?>"><?= (int) $j['summary']['unique_qr'] ?> QR</span>
            <?php if ($j['summary']['first_qr_at'] !== null): ?>
              <span>pertama di <?= e(fmt_time((float) $j['summary']['first_qr_at'])) ?></span>
            <?php endif; ?>
          <?php elseif ($state === 'running'): ?>
            <span><?= e(round((float) ($st['progress'] ?? 0))) ?>%</span>
          <?php endif; ?>
          <span class="muted"><?= e(date('d/m/Y H:i', (int) $j['job']['created_at'])) ?></span>
        </div>
      </div>
    </a>
  <?php endforeach; ?>
</div>
