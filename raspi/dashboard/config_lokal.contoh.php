<?php
// ─────────────────────────────────────────────────────────────────────
// CONTOH konfigurasi untuk instalasi LOKAL di Raspi kebun (mode offline).
//
// Cara pakai di Raspi:
//   cp config_lokal.contoh.php config_lokal.php
//   lalu sesuaikan isinya.
// JANGAN upload config_lokal.php ke server pusat.
// ─────────────────────────────────────────────────────────────────────

// Database lokal Raspi (yang dipakai server-sync.js)
define('DB_HOST', '127.0.0.1');
define('DB_USER', 'root');          // disarankan buat user khusus yang hanya bisa baca + tabel rekap
define('DB_PASS', 'GANTI_PASSWORD');
define('DB_NAME', 'datasensor');

// Kebun yang tersedia di Raspi ini
const KEBUN_LOKAL = array('dokan');

// Nama tabel data mentah di database lokal
const TABEL_DATA_LOKAL = array('dokan' => 'datasensor');

// (Opsional) Paksa kolom waktu per kebun di Raspi ini. Di Raspi, kolom dateHardware
// selalu kosong, jadi kebun yang di config_matahari.php memakai 'dateHardware'/'auto'
// harus di-override ke 'dateTime' di sini.
// const KOLOM_WAKTU_LOKAL = array('nagalingga' => 'dateTime');
