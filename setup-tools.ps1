# Mengunduh program pendukung (portable) ke folder bin\ :
#   yt-dlp.exe, ffmpeg.exe, ZBar (zbarimg.exe + DLL), deno.exe (opsional)
# Jalankan dari folder proyek:
#   powershell -ExecutionPolicy Bypass -File setup-tools.ps1
param([switch]$SkipDeno)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'   # Invoke-WebRequest jauh lebih cepat tanpa progress bar
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$bin  = Join-Path $root 'bin'
$tmp  = Join-Path ([IO.Path]::GetTempPath()) ('qrfinder-setup-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Force $bin, $tmp | Out-Null

function Get-File($url, $out) {
    Write-Host "  mengunduh $url"
    Invoke-WebRequest -Uri $url -OutFile $out -UseBasicParsing
}

try {
    # 1. yt-dlp
    if (-not (Test-Path "$bin\yt-dlp.exe")) {
        Write-Host '[1/4] yt-dlp'
        Get-File 'https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp.exe' "$bin\yt-dlp.exe"
    } else {
        Write-Host '[1/4] yt-dlp sudah ada, memperbarui...'
        & "$bin\yt-dlp.exe" -U
    }

    # 2. ffmpeg (build "essentials" dari gyan.dev)
    if (-not (Test-Path "$bin\ffmpeg.exe")) {
        Write-Host '[2/4] ffmpeg (~120 MB)'
        Get-File 'https://www.gyan.dev/ffmpeg/builds/ffmpeg-release-essentials.zip' "$tmp\ffmpeg.zip"
        Expand-Archive "$tmp\ffmpeg.zip" "$tmp\ffmpeg" -Force
        $exe = Get-ChildItem "$tmp\ffmpeg" -Recurse -Filter ffmpeg.exe | Select-Object -First 1
        Copy-Item $exe.FullName "$bin\ffmpeg.exe"
        Copy-Item (Join-Path $exe.DirectoryName 'ffprobe.exe') "$bin\ffprobe.exe" -ErrorAction SilentlyContinue
    } else { Write-Host '[2/4] ffmpeg sudah ada' }

    # 3. ZBar 0.10 (installer NSIS -> diekstrak dengan 7-Zip agar portable)
    if (-not (Test-Path "$bin\zbar\zbarimg.exe")) {
        Write-Host '[3/4] ZBar'
        Get-File 'https://downloads.sourceforge.net/project/zbar/zbar/0.10/zbar-0.10-setup.exe' "$tmp\zbar-setup.exe"
        $7z = @("$env:ProgramFiles\7-Zip\7z.exe", "${env:ProgramFiles(x86)}\7-Zip\7z.exe") | Where-Object { Test-Path $_ } | Select-Object -First 1
        if ($7z) {
            & $7z x "$tmp\zbar-setup.exe" "-o$tmp\zbar" -y | Out-Null
            New-Item -ItemType Directory -Force "$bin\zbar" | Out-Null
            Copy-Item "$tmp\zbar\bin\*" "$bin\zbar\" -Force
            Copy-Item "$tmp\zbar\COPYING", "$tmp\zbar\LICENSE" "$bin\zbar\" -ErrorAction SilentlyContinue
        } else {
            Write-Host '  7-Zip tidak ditemukan -> menjalankan installer ZBar (ikuti wizard, lokasi default).'
            Start-Process "$tmp\zbar-setup.exe" -Wait
        }
    } else { Write-Host '[3/4] ZBar sudah ada' }

    # 4. Deno (JS runtime yang dianjurkan yt-dlp untuk YouTube)
    if (-not $SkipDeno -and -not (Test-Path "$bin\deno.exe")) {
        Write-Host '[4/4] Deno (opsional)'
        Get-File 'https://github.com/denoland/deno/releases/latest/download/deno-x86_64-pc-windows-msvc.zip' "$tmp\deno.zip"
        Expand-Archive "$tmp\deno.zip" $bin -Force
    } else { Write-Host '[4/4] Deno dilewati/sudah ada' }

    Write-Host ''
    Write-Host 'Versi terpasang:'
    & "$bin\yt-dlp.exe" --version
    (& "$bin\ffmpeg.exe" -version | Select-Object -First 1)
    if (Test-Path "$bin\zbar\zbarimg.exe") { & "$bin\zbar\zbarimg.exe" --version }
    Write-Host ''
    Write-Host 'Selesai. Jalankan:  php -S localhost:8000 router.php   lalu buka http://localhost:8000'
}
finally {
    Remove-Item $tmp -Recurse -Force -ErrorAction SilentlyContinue
}
