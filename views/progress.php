<?php
/** @var string $id @var array $job @var array $status */
$state = $status['state'] ?? 'queued';
$v = $status['video'] ?? null;
$thumb = 'https://i.ytimg.com/vi/' . rawurlencode($job['video_id']) . '/hqdefault.jpg';
$retry = 'index.php?' . http_build_query([
    'url' => $job['input_url'] ?? $job['url'], 'interval' => $job['interval'], 'quality' => $job['quality'],
    'start' => $job['start'] ? fmt_time((float) $job['start']) : '', 'end' => $job['end'] !== null ? fmt_time((float) $job['end']) : '',
]);
?>
<div class="progress-page" id="progress" data-id="<?= e($id) ?>" data-state="<?= e($state) ?>">
  <div class="card progress-card">
    <div class="progress-video">
      <img src="<?= e($thumb) ?>" alt="" referrerpolicy="no-referrer">
      <div>
        <div class="eyebrow">Memindai video</div>
        <h1 class="progress-title" id="p-title"><?= e($v['title'] ?? $job['url']) ?></h1>
        <div class="muted" id="p-channel"><?= e($v['channel'] ?? '') ?></div>
        <div class="muted small">Jeda <?= e($job['interval']) ?> dtk · <?= e($job['quality']) ?>p
          <?php if ($job['start'] || $job['end'] !== null): ?>
            · rentang <?= e(fmt_time((float) $job['start'])) ?>–<?= $job['end'] !== null ? e(fmt_time((float) $job['end'])) : 'akhir' ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="bar"><div class="bar-fill" id="p-bar" style="width: <?= (float) ($status['progress'] ?? 0) ?>%"></div></div>
    <div class="bar-label">
      <span id="p-message"><?= e($status['message'] ?? '') ?></span>
      <strong id="p-percent"><?= round((float) ($status['progress'] ?? 0)) ?>%</strong>
    </div>

    <ol class="steps" id="p-steps">
      <?php
      $keys = array_keys(Scanner::STEPS);
      $curIdx = array_search($status['step'] ?? 'meta', $keys, true);
      foreach (Scanner::STEPS as $key => [$label]):
          $idx = array_search($key, $keys, true);
          $cls = $idx < $curIdx ? 'done' : ($idx === $curIdx && in_array($state, ['running', 'queued'], true) ? 'active' : ($idx === $curIdx && $state === 'error' ? 'failed' : ''));
      ?>
        <li data-step="<?= e($key) ?>" class="<?= $cls ?>"><span class="dot"></span><?= e($label) ?></li>
      <?php endforeach; ?>
    </ol>

    <div class="alert alert-err" id="p-error" <?= $state === 'error' ? '' : 'hidden' ?>>
      <strong>Pemindaian gagal.</strong>
      <pre id="p-error-text"><?= e($status['error'] ?? '') ?></pre>
    </div>
    <div class="alert alert-muted" id="p-cancelled" <?= $state === 'cancelled' ? '' : 'hidden' ?>>Pemindaian dibatalkan.</div>

    <div class="actions">
      <form method="post" action="api.php?action=cancel&id=<?= e($id) ?>" id="p-cancel-form" <?= in_array($state, ['running', 'queued'], true) ? '' : 'hidden' ?>>
        <button class="btn" type="submit">Batalkan</button>
      </form>
      <a class="btn" id="p-retry" href="<?= e($retry) ?>" <?= in_array($state, ['error', 'cancelled'], true) ? '' : 'hidden' ?>>Coba lagi</a>
      <form method="post" action="api.php?action=delete&id=<?= e($id) ?>" data-confirm="Hapus pemindaian ini?" id="p-delete-form" <?= in_array($state, ['error', 'cancelled'], true) ? '' : 'hidden' ?>>
        <button class="btn btn-ghost" type="submit">Hapus</button>
      </form>
    </div>
  </div>

  <details class="card log-card">
    <summary>Log proses</summary>
    <pre id="p-log"><?= e(tail_text((string) @file_get_contents(job_dir($id) . '/scan.log'), 40)) ?></pre>
  </details>
</div>
