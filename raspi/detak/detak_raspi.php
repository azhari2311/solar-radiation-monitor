<?php
// ─────────────────────────────────────────────────────────────────────
// DETAK RASPI → server (tabel "Status Raspi" di dashboard utama).
// Dipasang di Raspi: /home/<user>/detak_raspi.php, crontab tiap 2 menit:
//   */2 * * * * php /home/<user>/detak_raspi.php >/dev/null 2>&1
// Memakai koneksi & kebun dari dashboard offline (config_lokal.php) dan CRON_KEY dari
// config_matahari.php, jadi tidak ada password/kunci tambahan di file ini.
// Melapor: antrean belum terkirim (statusSync = 0), data sensor terakhir lokal, uptime.
// ─────────────────────────────────────────────────────────────────────
const DASHBOARD_LOKAL = '/var/www/html/sensor/dashboard';
const URL_DETAK       = 'https://example.com/heartbeat.php';

date_default_timezone_set('Asia/Jakarta');
require_once DASHBOARD_LOKAL . '/config_matahari.php';   // memuat config_lokal.php + CRON_KEY

$kebun = KEBUN_LOKAL[0];
$tabel = TABEL_DATA_LOKAL[$kebun];

$antre = '';
$lokal = '';
$conn  = @mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn) {
    // statusSync=0 memakai index idx_sync; baris terakhir lewat PRIMARY KEY (cepat)
    $r = @mysqli_query($conn, "SELECT COUNT(*) FROM `$tabel` WHERE statusSync = 0");
    if ($r) $antre = (string)(int)mysqli_fetch_row($r)[0];
    $r = @mysqli_query($conn, "SELECT dateTime FROM `$tabel` ORDER BY id DESC LIMIT 1");
    if ($r && ($x = mysqli_fetch_row($r))) $lokal = (string)$x[0];
}
$up = (int)floatval((string)@file_get_contents('/proc/uptime'));

$url = URL_DETAK . '?' . http_build_query([
    'key' => CRON_KEY, 'kebun' => $kebun, 'antre' => $antre, 'lokal' => $lokal, 'up' => $up,
]);
exec('curl -fsS --max-time 20 ' . escapeshellarg($url) . ' 2>&1', $out, $rc);
echo date('Y-m-d H:i:s') . " $kebun antre=$antre lokal=$lokal → " . ($rc === 0 ? 'ok' : 'gagal: ' . implode(' ', $out)) . "\n";
exit($rc === 0 ? 0 : 1);
