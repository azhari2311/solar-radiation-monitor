<?php
// ─────────────────────────────────────────────────────────────────────
// DETAK RASPI — dipanggil crontab tiap Raspi kebun (detak_raspi.php) tiap 2 menit.
//   heartbeat.php?key=<CRON_KEY>&kebun=dokan&antre=0&lokal=2026-12-01+08:45:00&up=6540
// Menyimpan 1 baris per kebun di tabel raspi_detak (dibuat otomatis).
// Dipakai tabel "Status Raspi" di index.php: Raspi online walau sensornya tidak mengirim data.
// ─────────────────────────────────────────────────────────────────────
date_default_timezone_set('Asia/Jakarta');
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/matahari-inti/config_matahari.php';   // CRON_KEY & daftar KEBUN

$key = isset($_GET['key']) ? (string)$_GET['key'] : '';
if (CRON_KEY === '' || !hash_equals(CRON_KEY, $key)) {
    http_response_code(403);
    exit("ditolak\n");
}

$kebun = isset($_GET['kebun']) ? strtolower((string)$_GET['kebun']) : '';
if (!isset(KEBUN[$kebun])) {
    http_response_code(400);
    exit("kebun tidak dikenal\n");
}

require_once __DIR__ . '/db.php';

mysqli_query($conn, "CREATE TABLE IF NOT EXISTS raspi_detak (
    kebun      VARCHAR(20) NOT NULL PRIMARY KEY,
    waktu      DATETIME    NOT NULL,              -- waktu detak diterima server
    ip_publik  VARCHAR(45) NULL,                  -- IP internet kebun
    antre      INT         NULL,                  -- baris lokal statusSync = 0 (belum terkirim)
    data_lokal DATETIME    NULL,                  -- data sensor terakhir di DB lokal Raspi
    uptime_dtk INT         NULL                   -- lama Raspi menyala
)");

$antre = (isset($_GET['antre']) && is_numeric($_GET['antre'])) ? max(0, (int)$_GET['antre']) : null;
$up    = (isset($_GET['up'])    && is_numeric($_GET['up']))    ? max(0, (int)$_GET['up'])    : null;
$lokal = isset($_GET['lokal']) ? (string)$_GET['lokal'] : '';
if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $lokal)) $lokal = null;
$ip    = isset($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : null;

$st = mysqli_prepare($conn, "REPLACE INTO raspi_detak (kebun, waktu, ip_publik, antre, data_lokal, uptime_dtk)
                             VALUES (?, NOW(), ?, ?, ?, ?)");
mysqli_stmt_bind_param($st, 'ssisi', $kebun, $ip, $antre, $lokal, $up);
if (!mysqli_stmt_execute($st)) {
    http_response_code(500);
    exit("gagal simpan\n");
}
echo "ok\n";
