<?php
// Koneksi database LOKAL Raspi (mode offline).
// Semua nilai DB_* diambil dari config_lokal.php — tidak ada password server di sini.
if (!is_file(__DIR__ . '/config_lokal.php')) {
    die(json_encode([
        'status'  => 'error',
        'message' => 'config_lokal.php belum dibuat. Salin dari config_lokal.contoh.php lalu isi password DB lokal.'
    ]));
}
require_once __DIR__ . '/config_lokal.php';

$conn = @mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);

if (!$conn) {
    die(json_encode([
        'status'  => 'error',
        'message' => 'Koneksi database lokal gagal: ' . mysqli_connect_error()
    ]));
}

mysqli_set_charset($conn, 'utf8');
