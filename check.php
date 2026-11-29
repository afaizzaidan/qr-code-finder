<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

function tool_version(string $name, string $path): string
{
    $args = ['yt-dlp' => ['--version'], 'ffmpeg' => ['-version'], 'zbarimg' => ['--version'], 'deno' => ['--version'], 'php' => ['-v']][$name] ?? ['--version'];
    try {
        run_process(array_merge([$path], $args), $out, $err);
    } catch (Throwable) {
        return '';
    }
    $line = strtok(trim($out !== '' ? $out : $err), "\n");
    return trim((string) $line);
}

$checks = [];
$add = function (string $name, bool $ok, string $detail, bool $required = true, string $help = '') use (&$checks) {
    $checks[] = compact('name', 'ok', 'detail', 'required', 'help');
};

$add('PHP ' . PHP_VERSION, version_compare(PHP_VERSION, '8.1', '>='), 'Butuh PHP 8.1 atau lebih baru', true);
$disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
foreach (['proc_open', 'popen', 'exec'] as $fn) {
    $add("Fungsi $fn()", function_exists($fn) && !in_array($fn, $disabled, true), 'Dipakai untuk menjalankan yt-dlp/ffmpeg/zbarimg', true,
        'Hapus dari disable_functions di php.ini.');
}
$add('Ekstensi mbstring', extension_loaded('mbstring'), 'Pengolahan teks UTF-8', true, 'Aktifkan extension=mbstring di php.ini.');

foreach (['storage' => jobs_dir(), 'kerja (temp)' => dirname(work_dir('x'))] as $label => $dir) {
    try {
        ensure_dir($dir);
        $ok = is_writable($dir);
    } catch (Throwable) {
        $ok = false;
    }
    $add("Folder $label", $ok, $dir, true, 'Pastikan folder bisa ditulis oleh web server.');
}

$tools = [
    'php'     => ['PHP CLI (untuk worker)', true, 'Isi tools.php di config.php dengan path php.exe (mis. C:/xampp/php/php.exe).'],
    'yt-dlp'  => ['yt-dlp', true, 'Unduh yt-dlp.exe dari github.com/yt-dlp/yt-dlp/releases lalu taruh di folder bin/.'],
    'ffmpeg'  => ['ffmpeg', true, 'Unduh "ffmpeg-release-essentials.zip" dari gyan.dev/ffmpeg/builds, ekstrak ffmpeg.exe ke folder bin/.'],
    'zbarimg' => ['ZBar (zbarimg)', true, 'Pasang ZBar 0.10 dari sourceforge.net/projects/zbar (Windows) atau "apt install zbar-tools" (Linux).'],
    'deno'    => ['Deno (opsional)', false, 'JS runtime yang direkomendasikan yt-dlp untuk YouTube. Unduh deno.exe dari github.com/denoland/deno/releases ke bin/.'],
];
foreach ($tools as $name => [$label, $required, $help]) {
    $path = $name === 'php' ? php_cli() : find_tool($name);
    $add($label, (bool) $path, $path ? $path . ' — ' . tool_version($name, $path) : 'tidak ditemukan', $required, $help);
}

$allOk = !array_filter($checks, fn($c) => $c['required'] && !$c['ok']);

page_header('Cek sistem', 'check.php');
?>
<div class="section-head">
  <h1>Cek sistem</h1>
  <?= $allOk ? '<span class="badge badge-ok">Siap dipakai</span>' : '<span class="badge badge-err">Belum lengkap</span>' ?>
</div>

<?php if (Installer::supported() && (Installer::needed() || Installer::isActive())): ?>
  <div class="alert alert-warn">
    <?php if (Installer::isActive()): ?>
      <strong>Program pendukung sedang dipasang…</strong>
      <div class="alert-actions"><a class="btn btn-primary" href="install.php">Lihat progres →</a></div>
    <?php else: ?>
      <strong>Ada program yang belum terpasang.</strong> Pasang semuanya otomatis dengan satu klik.
      <div class="alert-actions">
        <?php if (is_local_request() && !Installer::blocker()): ?>
          <form method="post" action="install.php?action=start"><button class="btn btn-primary" type="submit">Pasang otomatis</button></form>
        <?php endif; ?>
        <a href="install.php">Detail</a>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="card">
  <table class="checks">
    <tbody>
    <?php foreach ($checks as $c): ?>
      <tr class="<?= $c['ok'] ? 'ok' : ($c['required'] ? 'fail' : 'optional') ?>">
        <td class="check-icon"><?= $c['ok'] ? '✔' : ($c['required'] ? '✘' : '–') ?></td>
        <td>
          <strong><?= e($c['name']) ?></strong>
          <div class="muted small mono"><?= e($c['detail']) ?></div>
          <?php if (!$c['ok'] && $c['help']): ?><div class="small help"><?= e($c['help']) ?></div><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="card prose">
  <h2>Pemasangan (Windows)</h2>
  <p>Cara termudah: buka halaman <a href="install.php">Pasang program pendukung</a> lalu klik <strong>Pasang otomatis</strong>.</p>
  <p>Alternatif lewat PowerShell: jalankan skrip berikut dari folder proyek. Skrip mengunduh yt-dlp, ffmpeg, ZBar, dan Deno versi portable ke folder <code>bin/</code> tanpa mengubah sistem:</p>
  <pre>powershell -ExecutionPolicy Bypass -File setup-tools.ps1</pre>
  <h2>Linux</h2>
  <pre>sudo apt install ffmpeg zbar-tools
sudo curl -L https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -o /usr/local/bin/yt-dlp
sudo chmod a+rx /usr/local/bin/yt-dlp</pre>
  <h2>Menjalankan aplikasi</h2>
  <pre>php -S localhost:8000 router.php</pre>
  <p>Lalu buka <code>http://localhost:8000</code>. Bisa juga ditaruh di <code>htdocs</code> XAMPP; jika worker tidak berjalan, isi <code>tools.php</code> di <code>config.php</code> dengan path <code>php.exe</code>.</p>
  <p>Jika yt-dlp gagal karena YouTube meminta login ("Sign in to confirm you're not a bot"), perbarui yt-dlp (<code>bin\yt-dlp.exe -U</code>) atau isi <code>ytdlp_extra_args</code> di <code>config.php</code>, misalnya <code>['--cookies-from-browser', 'firefox']</code>.</p>
</div>
<?php
page_footer();
