<?php
/** @var string $id @var array $job @var array $result */
$v = $result['video'];
$s = $result['stats'];
$o = $result['options'];
$qrs = $result['qrs'];
$vid = $v['id'];
$axis = max((float) $v['duration'], (float) $o['end'], 1.0);
$pct = fn(float $t) => round(min(100, max(0, $t / $axis * 100)), 3);

// garis waktu: kelipatan "rapi" agar ada ±6–10 penanda
$tick = 10;
foreach ([10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600] as $step) {
    $tick = $step;
    if ($axis / $step <= 10) {
        break;
    }
}

// kronologi: semua kemunculan dari semua QR, urut waktu
$chrono = [];
foreach ($qrs as $q) {
    foreach ($q['segments'] as $i => $seg) {
        $chrono[] = ['q' => $q, 'seg' => $seg, 'n' => $i + 1];
    }
}
usort($chrono, fn($a, $b) => $a['seg']['start'] <=> $b['seg']['start'] ?: $a['q']['no'] <=> $b['q']['no']);

$rescan = 'index.php?' . http_build_query([
    'url' => $job['input_url'] ?? $job['url'], 'interval' => $job['interval'], 'quality' => $job['quality'],
    'start' => $job['start'] ? fmt_time((float) $job['start']) : '', 'end' => $job['end'] !== null ? fmt_time((float) $job['end']) : '',
]);
?>
<section class="card video-head">
  <a href="<?= e($v['url']) ?>" target="_blank" rel="noopener" class="video-thumb">
    <img src="https://i.ytimg.com/vi/<?= e(rawurlencode($vid)) ?>/hqdefault.jpg" alt="" referrerpolicy="no-referrer">
    <span class="duration"><?= e(fmt_time((float) $v['duration'])) ?></span>
  </a>
  <div class="video-info">
    <div class="eyebrow">Hasil pemindaian</div>
    <h1><?= e($v['title']) ?></h1>
    <div class="muted">
      <?php if ($v['channel']): ?><?= e($v['channel']) ?> · <?php endif; ?>
      <?php if ($v['upload_date'] && preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v['upload_date'], $m)): ?>diunggah <?= e("$m[3]/$m[2]/$m[1]") ?> · <?php endif; ?>
      dipindai <?= e(date('d/m/Y H:i', (int) $result['generated_at'])) ?>
    </div>
    <div class="actions">
      <a class="btn" href="api.php?action=export&format=csv&id=<?= e($id) ?>">⬇ CSV</a>
      <a class="btn" href="api.php?action=export&format=json&id=<?= e($id) ?>">⬇ JSON</a>
      <a class="btn" href="<?= e($rescan) ?>">Pindai ulang</a>
      <a class="btn btn-ghost" href="<?= e($v['url']) ?>" target="_blank" rel="noopener">Buka di YouTube ↗</a>
      <form method="post" action="api.php?action=delete&id=<?= e($id) ?>" data-confirm="Hapus hasil pemindaian ini?">
        <button class="btn btn-ghost btn-danger" type="submit">Hapus</button>
      </form>
    </div>
  </div>
</section>

<section class="stats">
  <div class="stat <?= $s['unique_qr'] ? 'stat-accent' : '' ?>">
    <div class="stat-value"><?= (int) $s['unique_qr'] ?></div>
    <div class="stat-label">QR code unik</div>
  </div>
  <div class="stat">
    <div class="stat-value"><?= (int) $s['appearances'] ?></div>
    <div class="stat-label">Total kemunculan</div>
  </div>
  <div class="stat">
    <div class="stat-value"><?= $s['first_qr_at'] !== null ? e(fmt_time((float) $s['first_qr_at'])) : '—' ?></div>
    <div class="stat-label">QR pertama muncul<?= $s['first_qr_at'] !== null ? ' (' . e(minute_label((float) $s['first_qr_at'])) . ')' : '' ?></div>
  </div>
  <div class="stat">
    <div class="stat-value"><?= number_format((int) $s['frames_scanned'], 0, ',', '.') ?></div>
    <div class="stat-label">Frame dipindai (tiap <?= e(rtrim(rtrim(number_format((float) $o['interval'], 1, ',', ''), '0'), ',')) ?> dtk, <?= (int) $o['quality'] ?>p)</div>
  </div>
  <div class="stat">
    <div class="stat-value"><?= e(fmt_duration((float) $s['elapsed'])) ?></div>
    <div class="stat-label">Waktu proses</div>
  </div>
</section>

<?php if (!$qrs): ?>
  <section class="card empty">
    <div class="empty-icon">∅</div>
    <h2>Tidak ada QR code yang terdeteksi</h2>
    <p>Pada rentang <?= e(fmt_time((float) $o['start'])) ?>–<?= e(fmt_time((float) $o['end'])) ?> tidak ditemukan QR code yang bisa dibaca.</p>
    <ul class="tips">
      <li>QR tampil sangat singkat? Perkecil jeda frame (mis. 0,5 detik).</li>
      <li>QR berukuran kecil di layar? Pilih kualitas 1080p.</li>
      <li>QR buram, terpotong, atau terdistorsi memang sulit dibaca mesin.</li>
    </ul>
    <a class="btn btn-primary" href="<?= e($rescan) ?>">Pindai ulang dengan pengaturan lain</a>
  </section>
<?php else: ?>

<section class="card player-card">
  <div class="player">
    <iframe id="yt-player" src="https://www.youtube-nocookie.com/embed/<?= e(rawurlencode($vid)) ?>?enablejsapi=1&rel=0&modestbranding=1"
            title="Pemutar YouTube" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen></iframe>
  </div>

  <div class="timeline" aria-label="Peta kemunculan QR code">
    <div class="tl-head">
      <h2>Peta kemunculan</h2>
      <span class="muted small">Klik blok untuk memutar video di detik tersebut</span>
    </div>
    <div class="tl-axis">
      <?php for ($t = 0; $t <= $axis; $t += $tick): ?>
        <span style="left: <?= $pct($t) ?>%"><?= e(fmt_time($t)) ?></span>
      <?php endfor; ?>
    </div>
    <?php foreach ($qrs as $q): $c = qr_color($q['no']); ?>
      <div class="tl-lane">
        <a class="tl-name" href="#qr-<?= $q['no'] ?>" title="<?= e($q['data']) ?>">
          <span class="qr-no" style="--c: <?= $c ?>"><?= $q['no'] ?></span>
          <span class="tl-label"><?= e($q['content']['summary'] ?: $q['data']) ?></span>
        </a>
        <div class="tl-track">
          <?php if ($o['start'] > 0): ?><div class="tl-unscanned" style="left:0;width:<?= $pct((float) $o['start']) ?>%"></div><?php endif; ?>
          <?php if ($o['end'] < $axis - 0.5): ?><div class="tl-unscanned" style="left:<?= $pct((float) $o['end']) ?>%;right:0"></div><?php endif; ?>
          <?php foreach ($q['segments'] as $seg): ?>
            <button type="button" class="tl-seg" data-seek="<?= (int) floor($seg['start']) ?>"
                    style="--c: <?= $c ?>; left: <?= $pct($seg['start']) ?>%; width: max(4px, <?= $pct($seg['visible']) ?>%)"
                    title="QR #<?= $q['no'] ?> · <?= e(fmt_time($seg['start'])) ?>–<?= e(fmt_time($seg['start'] + $seg['visible'])) ?> (<?= e(minute_label($seg['start'])) ?>)"></button>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<section class="card">
  <div class="section-head">
    <h2>Kronologi kemunculan</h2>
    <span class="muted small"><?= count($chrono) ?> kemunculan</span>
  </div>
  <div class="table-wrap">
    <table class="chrono">
      <thead>
        <tr><th>Muncul</th><th>Menit ke</th><th>Hilang</th><th>Durasi</th><th>QR</th><th>Isi</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($chrono as $row): $q = $row['q']; $seg = $row['seg']; ?>
        <tr>
          <td><button type="button" class="ts" data-seek="<?= (int) floor($seg['start']) ?>"><?= e(fmt_time($seg['start'])) ?></button></td>
          <td><strong><?= intdiv((int) $seg['start'], 60) + 1 ?></strong></td>
          <td class="muted"><?= e(fmt_time($seg['start'] + $seg['visible'])) ?></td>
          <td class="muted">± <?= e(fmt_duration($seg['visible'])) ?></td>
          <td><a href="#qr-<?= $q['no'] ?>" class="qr-no" style="--c: <?= qr_color($q['no']) ?>"><?= $q['no'] ?></a></td>
          <td class="cell-content">
            <span class="type-pill"><?= e($q['content']['label']) ?></span>
            <span class="truncate" title="<?= e($q['data']) ?>"><?= e($q['data']) ?></span>
          </td>
          <td><a class="icon-link" href="<?= e(yt_watch_url($vid, $seg['start'])) ?>" target="_blank" rel="noopener" title="Buka di YouTube pada detik ini">↗</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<section>
  <div class="section-head"><h2>Detail QR code</h2></div>
  <div class="qr-cards">
  <?php foreach ($qrs as $q): $c = $q['content']; $color = qr_color($q['no']); ?>
    <article class="card qr-card" id="qr-<?= $q['no'] ?>" style="--c: <?= $color ?>">
      <header class="qr-card-head">
        <span class="qr-no big" style="--c: <?= $color ?>"><?= $q['no'] ?></span>
        <div>
          <div class="type-pill"><?= e($c['label']) ?></div>
          <div class="qr-when">
            Pertama muncul <strong><?= e(fmt_time($q['first_seen'])) ?></strong> (<?= e(minute_label($q['first_seen'])) ?>)
            · <?= (int) $q['appearances'] ?>× muncul · total ± <?= e(fmt_duration($q['total_visible'])) ?> terlihat
          </div>
        </div>
      </header>

      <div class="qr-body">
        <div class="qr-main">
          <div class="qr-data">
            <pre><?= e($q['data']) ?></pre>
            <div class="qr-data-actions">
              <button type="button" class="btn btn-sm" data-copy="<?= e($q['data']) ?>">Salin</button>
              <?php if ($c['href']): ?>
                <a class="btn btn-sm" href="<?= e($c['href']) ?>" target="_blank" rel="noopener noreferrer nofollow">Buka tautan ↗</a>
              <?php endif; ?>
            </div>
          </div>

          <?php if ($c['warnings']): ?>
            <ul class="warnings">
              <?php foreach ($c['warnings'] as $w): ?><li><?= e($w) ?></li><?php endforeach; ?>
            </ul>
          <?php endif; ?>

          <?php if ($c['fields']): ?>
            <dl class="fields">
              <?php foreach ($c['fields'] as $k => $val): ?>
                <dt><?= e($k) ?></dt><dd><?= e($val) ?></dd>
              <?php endforeach; ?>
            </dl>
          <?php endif; ?>

          <div class="seg-list">
            <div class="label">Muncul pada</div>
            <?php foreach ($q['segments'] as $seg): ?>
              <button type="button" class="chip" data-seek="<?= (int) floor($seg['start']) ?>" title="<?= (int) $seg['hits'] ?> dari <?= (int) $seg['frames'] ?> frame terbaca">
                <?= e(fmt_time($seg['start'])) ?>–<?= e(fmt_time($seg['start'] + $seg['visible'])) ?>
                <span class="muted">· <?= e(minute_label($seg['start'])) ?></span>
              </button>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="shots">
          <?php $shown = 0; foreach ($q['segments'] as $seg): if (!$seg['shot'] || $shown >= 4) continue; $shown++; ?>
            <figure>
              <a href="shot.php?id=<?= e($id) ?>&f=<?= e($seg['shot']) ?>" target="_blank">
                <img src="shot.php?id=<?= e($id) ?>&f=<?= e($seg['shot']) ?>" alt="Tangkapan layar QR #<?= $q['no'] ?> pada <?= e(fmt_time($seg['shot_t'])) ?>" loading="lazy">
              </a>
              <figcaption><?= e(fmt_time($seg['shot_t'])) ?></figcaption>
            </figure>
          <?php endforeach; ?>
        </div>
      </div>
    </article>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
