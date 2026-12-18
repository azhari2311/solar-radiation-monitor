<?php
// API Monitor Radiasi Matahari — semua kebun
//   ?kebun=dokan&action=detail&tanggal=YYYY-MM-DD
//   ?kebun=dokan&action=harian&dari=YYYY-MM-DD&sampai=YYYY-MM-DD
require_once __DIR__ . '/matahari_lib.php';
require_once __DIR__ . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

function resp($d) { echo json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE); exit; }
function respError($msg) { http_response_code(400); resp(array('status' => 'error', 'message' => $msg)); }

$kebun  = isset($_GET['kebun'])   ? $_GET['kebun']   : (defined('KEBUN_LOKAL') ? KEBUN_LOKAL[0] : 'dokan');
$action = isset($_GET['action'])  ? $_GET['action']  : '';
$tgl    = isset($_GET['tanggal']) ? $_GET['tanggal'] : date('Y-m-d');
$dari   = isset($_GET['dari'])    ? $_GET['dari']    : date('Y-m-d', strtotime('-89 days'));
$sampai = isset($_GET['sampai'])  ? $_GET['sampai']  : date('Y-m-d');

if (!kebunValid($kebun)) respError('Kebun tidak dikenal. Pilihan: ' . implode(', ', array_filter(array_keys(KEBUN), 'kebunValid')));

if ($action === 'detail') {
    if (!tanggalValid($tgl)) respError('Format tanggal harus YYYY-MM-DD');
    $d = detailHari($conn, $kebun, $tgl);
    resp(array(
        'status'   => 'ok',
        'kebun'    => labelKebun($kebun),
        'tanggal'  => $tgl,
        'hardware' => $d['hardware'],
        'harian'   => $d['harian'],
        'radiasi'  => $d['radiasi'],
    ));
}

if ($action === 'harian') {
    if (!tanggalValid($dari) || !tanggalValid($sampai)) respError('Format tanggal harus YYYY-MM-DD');
    resp(array(
        'status' => 'ok',
        'kebun'  => labelKebun($kebun),
        'dari'   => $dari,
        'sampai' => $sampai,
        'data'   => riwayatHarian($conn, $kebun, $dari, $sampai),
    ));
}

resp(array(
    'status'    => 'ok',
    'api'       => 'GreenSense API — Radiasi Matahari',
    'kebun'     => labelKebun($kebun),
    'sensor'    => daftarSensor($kebun),
    'endpoints' => array(
        'detail' => "?kebun={$kebun}&action=detail&tanggal=" . date('Y-m-d'),
        'harian' => "?kebun={$kebun}&action=harian&dari=" . RIWAYAT_DARI . '&sampai=' . date('Y-m-d'),
    ),
));
