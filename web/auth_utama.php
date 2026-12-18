<?php
// ─────────────────────────────────────────────────────────────────────
// LOGIN DASHBOARD UTAMA (index.php) — tanpa database.
// Username & password diatur LANGSUNG di sini. Untuk menambah user, tambah baris
// 'nama' => 'password'. File .php tidak bisa dibaca dari browser (dijalankan server).
// ─────────────────────────────────────────────────────────────────────
const LOGIN_USER = array(
    'admin' => 'ganti-password',   // contoh: ganti sebelum dipakai
);
const LOGIN_JAM = 12;   // lama sesi (jam) sebelum harus login ulang

function mulaiSesiUtama() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.gc_maxlifetime', (string)(LOGIN_JAM * 3600));
    session_name('GS_UTAMA');   // terpisah dari sesi aplikasi lain di server
    session_set_cookie_params(array(
        'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ));
    session_start();
}

function sudahLogin() {
    mulaiSesiUtama();
    if (empty($_SESSION['gs_user']) || !isset(LOGIN_USER[$_SESSION['gs_user']])) return false;
    if (time() - (int)($_SESSION['gs_waktu'] ?? 0) > LOGIN_JAM * 3600) { $_SESSION = array(); return false; }
    return true;
}

// Panggil di baris paling atas halaman yang dilindungi. $json = true untuk endpoint AJAX.
function wajibLogin($json = false) {
    if (sudahLogin()) { session_write_close(); return; }
    session_write_close();
    if ($json) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        exit('{"status":"login"}');
    }
    header('Location: login.php');
    exit;
}

function cobaLogin($user, $pass) {
    mulaiSesiUtama();
    $user = (string)$user; $pass = (string)$pass;
    if (isset(LOGIN_USER[$user]) && hash_equals(LOGIN_USER[$user], $pass)) {
        session_regenerate_id(true);
        $_SESSION['gs_user']  = $user;
        $_SESSION['gs_waktu'] = time();
        return true;
    }
    sleep(1);   // perlambat tebak-tebakan password
    return false;
}

function namaLogin() { return isset($_SESSION['gs_user']) ? $_SESSION['gs_user'] : ''; }

function keluarSesi() {
    mulaiSesiUtama();
    $_SESSION = array();
    session_destroy();
    setcookie(session_name(), '', time() - 3600, '/');
}
