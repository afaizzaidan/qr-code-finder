<?php
declare(strict_types=1);

/**
 * Mengenali jenis isi QR code (URL, WiFi, QRIS, vCard, dll.)
 * dan mengekstrak informasi penting + peringatan keamanan.
 */
final class QrContent
{
    private const SHORTENERS = [
        'bit.ly', 'bitly.com', 's.id', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'is.gd', 'buff.ly',
        'rebrand.ly', 'cutt.ly', 'shorturl.at', 'rb.gy', 't.ly', 'tiny.cc', 'short.io', 'qrco.de',
        'qr.codes', 'qrfy.io', 'me-qr.com', 'l.ead.me', 'linkin.bio', 'bit.do', 'v.gd', 'lnkd.in',
    ];

    private const PLATFORMS = [
        'youtube.com' => 'YouTube', 'youtu.be' => 'YouTube', 'instagram.com' => 'Instagram',
        'tiktok.com' => 'TikTok', 'facebook.com' => 'Facebook', 'fb.me' => 'Facebook',
        'twitter.com' => 'X / Twitter', 'x.com' => 'X / Twitter', 'wa.me' => 'WhatsApp',
        'whatsapp.com' => 'WhatsApp', 'chat.whatsapp.com' => 'Grup WhatsApp', 't.me' => 'Telegram',
        'linkedin.com' => 'LinkedIn', 'github.com' => 'GitHub', 'shopee.co.id' => 'Shopee',
        'tokopedia.com' => 'Tokopedia', 'tokopedia.link' => 'Tokopedia', 'lazada.co.id' => 'Lazada',
        'linktr.ee' => 'Linktree', 'discord.gg' => 'Discord', 'discord.com' => 'Discord',
        'spotify.com' => 'Spotify', 'saweria.co' => 'Saweria', 'trakteer.id' => 'Trakteer',
        'sociabuzz.com' => 'Sociabuzz', 'docs.google.com' => 'Google Docs/Forms',
        'forms.gle' => 'Google Forms', 'drive.google.com' => 'Google Drive', 'play.google.com' => 'Google Play',
        'apps.apple.com' => 'App Store', 'zoom.us' => 'Zoom', 'meet.google.com' => 'Google Meet',
    ];

    /** @return array{type:string,label:string,summary:string,fields:array<string,string>,href:?string,warnings:string[]} */
    public static function analyze(string $raw): array
    {
        $s = trim($raw);

        if (preg_match('~^https?://~i', $s)) {
            return self::url($s);
        }
        if (stripos($s, 'WIFI:') === 0) {
            return self::wifi($s);
        }
        if (preg_match('/^000201/', $s) && ($emv = self::emv($s))) {
            return $emv;
        }
        if (stripos($s, 'BEGIN:VCARD') === 0) {
            return self::vcard($s);
        }
        if (stripos($s, 'MECARD:') === 0) {
            $f = self::semicolonFields(substr($s, 7));
            return self::make('contact', 'Kontak (MeCard)', str_replace(',', ' ', $f['N'] ?? 'Kontak'), array_filter([
                'Nama' => isset($f['N']) ? str_replace(',', ' ', $f['N']) : null,
                'Telepon' => $f['TEL'] ?? null, 'Email' => $f['EMAIL'] ?? null,
                'Alamat' => $f['ADR'] ?? null, 'Situs' => $f['URL'] ?? null,
            ]));
        }
        if (preg_match('/^mailto:([^?]*)/i', $s, $m)) {
            return self::make('email', 'Email', rawurldecode($m[1]), ['Kepada' => rawurldecode($m[1])], $s);
        }
        if (stripos($s, 'MATMSG:') === 0) {
            $f = self::semicolonFields(substr($s, 7));
            return self::make('email', 'Email', $f['TO'] ?? '', array_filter([
                'Kepada' => $f['TO'] ?? null, 'Subjek' => $f['SUB'] ?? null, 'Isi' => $f['BODY'] ?? null,
            ]));
        }
        if (preg_match('/^tel:(.+)$/i', $s, $m)) {
            return self::make('phone', 'Nomor telepon', $m[1], ['Nomor' => $m[1]], $s);
        }
        if (preg_match('/^(?:SMSTO|SMS):([^:]*):?(.*)$/is', $s, $m)) {
            return self::make('sms', 'SMS', $m[1], array_filter(['Nomor' => $m[1], 'Pesan' => $m[2]]));
        }
        if (preg_match('/^geo:(-?[\d.]+),(-?[\d.]+)/i', $s, $m)) {
            $maps = 'https://www.google.com/maps?q=' . $m[1] . ',' . $m[2];
            return self::make('geo', 'Lokasi', $m[1] . ', ' . $m[2], ['Koordinat' => $m[1] . ', ' . $m[2]], $maps);
        }
        if (preg_match('/^BEGIN:(VEVENT|VCALENDAR)/i', $s)) {
            $title = preg_match('/^SUMMARY:(.*)$/mi', $s, $m) ? trim($m[1]) : 'Acara';
            $start = preg_match('/^DTSTART[^:]*:(.*)$/mi', $s, $m) ? trim($m[1]) : null;
            return self::make('event', 'Acara kalender', $title, array_filter(['Acara' => $title, 'Mulai' => $start]));
        }
        if (stripos($s, 'otpauth://') === 0) {
            $p = parse_url($s);
            return self::make('otp', 'Kode 2FA (OTP)', rawurldecode(ltrim($p['path'] ?? '', '/')),
                ['Akun' => rawurldecode(ltrim($p['path'] ?? '', '/'))], null,
                ['Berisi kunci rahasia autentikasi 2 langkah — jangan dipindai/dibagikan sembarangan.']);
        }
        if (preg_match('/^(bitcoin|ethereum|litecoin|dogecoin):([^?]+)/i', $s, $m)) {
            return self::make('crypto', 'Alamat kripto (' . ucfirst(strtolower($m[1])) . ')', $m[2], ['Alamat' => $m[2]], null,
                ['Permintaan pembayaran kripto — pastikan sumbernya terpercaya.']);
        }
        if (!str_contains($s, ' ') && preg_match('~^(?:www\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}(?:[/?#]\S*)?$~i', $s)) {
            $r = self::url('http://' . $s);
            $r['warnings'][] = 'Ditulis tanpa http/https.';
            return $r;
        }
        if (preg_match('~^[a-z][a-z0-9+.-]{1,20}:~i', $s) && !str_contains($s, ' ')) {
            $scheme = strtolower(strstr($s, ':', true));
            return self::make('applink', 'Tautan aplikasi (' . $scheme . ')', $s, ['Skema' => $scheme]);
        }
        if (preg_match('/^\d+$/', $s)) {
            return self::make('number', 'Angka', $s, ['Panjang' => strlen($s) . ' digit']);
        }
        $lines = substr_count($s, "\n") + 1;
        return self::make('text', 'Teks', mb_strimwidth(preg_replace('/\s+/', ' ', $s), 0, 80, '…'),
            ['Panjang' => mb_strlen($s) . ' karakter' . ($lines > 1 ? ", $lines baris" : '')]);
    }

    private static function make(string $type, string $label, string $summary, array $fields = [], ?string $href = null, array $warnings = []): array
    {
        return ['type' => $type, 'label' => $label, 'summary' => $summary, 'fields' => array_map('strval', $fields), 'href' => $href, 'warnings' => $warnings];
    }

    private static function url(string $url): array
    {
        $p = parse_url($url) ?: [];
        $host = strtolower($p['host'] ?? '');
        $bare = preg_replace('/^www\./', '', $host);
        $scheme = strtolower($p['scheme'] ?? 'http');
        $fields = ['Domain' => $host];
        $warnings = [];

        $platform = null;
        foreach (self::PLATFORMS as $domain => $name) {
            if ($bare === $domain || str_ends_with($bare, '.' . $domain)) {
                $platform = $name;
                break;
            }
        }
        if ($platform) {
            $fields['Platform'] = $platform;
        }
        $fields['Protokol'] = strtoupper($scheme) . ($scheme === 'https' ? ' (terenkripsi)' : '');
        if (!empty($p['path']) && $p['path'] !== '/') {
            $fields['Path'] = $p['path'];
        }

        if ($scheme === 'http') {
            $warnings[] = 'Memakai HTTP (tidak terenkripsi).';
        }
        if (in_array($bare, self::SHORTENERS, true)) {
            $fields['Jenis'] = 'Tautan pendek / pengalih';
            $warnings[] = 'Tautan pendek: tujuan akhirnya tidak terlihat sebelum dibuka.';
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $warnings[] = 'Menggunakan alamat IP, bukan nama domain.';
        }
        if (str_contains($host, 'xn--')) {
            $warnings[] = 'Domain internasional (punycode) — waspadai domain tiruan.';
        }
        if (!empty($p['user'])) {
            $warnings[] = 'URL berisi "@"/kredensial — teknik umum penyamaran tautan.';
        }

        $summary = $host . (isset($p['path']) && $p['path'] !== '/' ? mb_strimwidth($p['path'], 0, 40, '…') : '');
        return self::make('url', 'Tautan (URL)' . ($platform ? ' · ' . $platform : ''), $summary, $fields, $url, $warnings);
    }

    private static function wifi(string $s): array
    {
        $f = self::semicolonFields(substr($s, 5));
        $enc = strtoupper($f['T'] ?? '');
        $fields = array_filter([
            'Nama jaringan (SSID)' => $f['S'] ?? null,
            'Keamanan' => $enc === '' || $enc === 'NOPASS' ? 'Terbuka (tanpa sandi)' : $enc,
            'Kata sandi' => $f['P'] ?? null,
            'Tersembunyi' => isset($f['H']) && strtolower($f['H']) === 'true' ? 'Ya' : null,
        ]);
        $warn = ($enc === '' || $enc === 'NOPASS') ? ['Jaringan WiFi terbuka tanpa kata sandi.'] : [];
        return self::make('wifi', 'Jaringan WiFi', $f['S'] ?? 'WiFi', $fields, null, $warn);
    }

    private static function vcard(string $s): array
    {
        $get = function (string $key) use ($s): ?string {
            return preg_match('/^' . $key . '(?:;[^:\r\n]*)?:(.*)$/mi', $s, $m) ? trim($m[1]) : null;
        };
        $name = $get('FN') ?? str_replace(';', ' ', (string) $get('N'));
        return self::make('contact', 'Kontak (vCard)', trim($name) ?: 'Kontak', array_filter([
            'Nama' => trim($name), 'Organisasi' => $get('ORG'), 'Telepon' => $get('TEL'),
            'Email' => $get('EMAIL'), 'Situs' => $get('URL'), 'Alamat' => $get('ADR') ? str_replace(';', ' ', $get('ADR')) : null,
        ]));
    }

    /** QRIS / EMVCo Merchant Presented QR (format TLV: tag 2 digit + panjang 2 digit + nilai). */
    private static function emv(string $s): ?array
    {
        $tags = [];
        $i = 0;
        $len = strlen($s);
        while ($i + 4 <= $len) {
            $tag = substr($s, $i, 2);
            $l = substr($s, $i + 2, 2);
            if (!ctype_digit($tag . $l)) {
                return null;
            }
            $tags[$tag] = substr($s, $i + 4, (int) $l);
            $i += 4 + (int) $l;
        }
        if ($i !== $len || !isset($tags['59'])) {
            return null;
        }
        $isQris = str_contains($s, 'QRIS');
        $fields = array_filter([
            'Merchant' => $tags['59'],
            'Kota' => $tags['60'] ?? null,
            'Jenis QR' => isset($tags['01']) ? ($tags['01'] === '12' ? 'Dinamis (sekali pakai)' : 'Statis') : null,
            'Nominal' => isset($tags['54']) ? (($tags['53'] ?? '') === '360' ? 'Rp ' . number_format((float) $tags['54'], 0, ',', '.') : $tags['54']) : null,
            'Mata uang' => ($tags['53'] ?? '') === '360' ? 'IDR' : ($tags['53'] ?? null),
        ]);
        return self::make('payment', $isQris ? 'Pembayaran QRIS' : 'Pembayaran (EMV QR)', $tags['59'], $fields, null,
            ['QR pembayaran — pastikan nama merchant sesuai sebelum membayar.']);
    }

    /** Parser "K:v;K2:v2;;" dengan dukungan escape "\;". */
    private static function semicolonFields(string $s): array
    {
        $out = [];
        foreach (preg_split('/(?<!\\\\);/', $s) as $part) {
            if (str_contains($part, ':')) {
                [$k, $v] = explode(':', $part, 2);
                $out[strtoupper(trim($k))] = stripcslashes($v);
            }
        }
        return $out;
    }
}
