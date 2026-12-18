<?php
date_default_timezone_set('Asia/Jakarta');

// Wajib login dulu (user & password di auth_utama.php, tanpa database)
require_once __DIR__ . '/auth_utama.php';
wajibLogin(isset($_GET['ajax']));

require_once 'db.php';

// ── PENGATURAN PERFORMA ───────────────────────────────────────────────
define('CACHE_TTL',   30);  // detik: hasil hitung disimpan & dipakai bersama semua pengunjung
define('REFRESH_SEC', 60);  // detik: interval auto-refresh di browser

// Kompres output (HTML/JSON) jika server belum mengompres sendiri
if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler');
}

$today   = date('Y-m-d');
$tgl_esc = mysqli_real_escape_string($conn, $today);

// ── KONSEP PROJECT ────────────────────────────────────────────────────
// Kalibrasi, sensor per periode, kolom waktu & rumus kJ TIDAK diatur di sini, tetapi diambil
// dari matahari-inti/ (config_matahari.php + matahari_lib.php) — sama persis dengan
// dashboard per kebun (/dokan/, /portibi/, ...) dan tabel rekap_matahari_<kebun>.
require_once __DIR__ . '/matahari-inti/matahari_lib.php';

// Hanya tampilan: kartu, warna & halaman detail.
//   kebun : id kebun di config_matahari.php (default = kunci kartu)
//   hw    : paksa sensor tertentu (default = sensor kebun itu untuk hari ini)
//   sub   : keterangan sensor di judul kartu
//   grup  : 'utama' (default) = 1 kartu per kebun di grid atas;
//           'lain' = sensor matahari tambahan, tampil terpisah di bagian "Sensor Matahari Lainnya"
// Sensor tambahan: Dokan Solrad/Esp32Dokan (hanya merekam 08:00–17:59) & Ajinembah MatahariP.
// Tombol Detail aktif hanya jika file detail_page sudah ada di server.
$kebun_list = [
    // ── Utama: 1 kebun 1 kartu ──
    'ajinembah'    => ['warna' => '#D97B29', 'detail_page' => 'ajinembah/matahari_ajinembah.php', 'hw' => 'MatahariH'],
    'dokan'        => ['warna' => '#2E7D9A', 'detail_page' => 'dokan/matahari_dokan.php',         'hw' => 'MatahariH'],
    'nagalingga'   => ['warna' => '#5C7A2E', 'detail_page' => 'nagalingga/matahari_nagalingga.php'],
    'portibi'      => ['warna' => '#7B4DA0', 'detail_page' => 'portibi/matahari_portibi.php'],
    'smik'         => ['warna' => '#C0392B', 'detail_page' => 'smik/matahari_smik.php'],
    // ── Sensor matahari lainnya (bagian terpisah) ──
    'dokan_solrad'    => ['warna' => '#1B5E78', 'detail_page' => 'dokan/solrad_dokan.php',        'hw' => 'Esp32Dokan', 'sub' => 'Solrad',    'kebun' => 'dokan',     'grup' => 'lain'],
    'ajinembah_putih' => ['warna' => '#A85A16', 'detail_page' => 'ajinembah/putih_ajinembah.php', 'hw' => 'MatahariP',  'sub' => 'MatahariP', 'kebun' => 'ajinembah', 'grup' => 'lain'],
];
foreach ($kebun_list as $id => $cfg) {
    $k = isset($cfg['kebun']) ? $cfg['kebun'] : $id;
    $kebun_list[$id]['kebun']      = $k;
    $kebun_list[$id]['grup']       = isset($cfg['grup']) ? $cfg['grup'] : 'utama';
    $kebun_list[$id]['hardware']   = isset($cfg['hw']) ? $cfg['hw'] : sensorUntuk($k, $today);
    $kebun_list[$id]['label']      = labelKebun($k) . (isset($cfg['sub']) ? ' — ' . $cfg['sub'] : '');
    $kebun_list[$id]['detail_ada'] = is_file(__DIR__ . '/' . $cfg['detail_page']);
}

// ── STATUS RASPI (kartu "Status Raspi Kebun") ─────────────────────────
// IP VPN (ZeroTier) tiap Raspi kebun. Nilai di bawah hanya contoh.
// Server tidak ikut ZeroTier (tidak bisa ping), jadi ada 2 sumber:
//   1. Raspi online/offline → tabel raspi_detak, diisi heartbeat.php yang dipanggil crontab
//      tiap Raspi tiap 2 menit (detak_raspi.php); juga membawa antrean belum terkirim.
//   2. Data sensor masuk     → baris terakhir datasensor_<kebun> di server (dateSync).
const RASPI_LIST = [
    'dokan'      => '10.0.0.11',
    'portibi'    => '10.0.0.12',
    'nagalingga' => '10.0.0.13',
    'ajinembah'  => '10.0.0.14',
    'smik'       => '10.0.0.15',
];
define('DETAK_ONLINE_SEC', 300);   // detak terakhir < 5 menit → Raspi Online
define('DATA_MASUK_SEC',   300);   // data terakhir < 5 menit  → data masuk
define('DATA_TELAT_SEC',   3600);  // data terakhir < 60 menit → data terlambat, selebihnya berhenti

function ambilStatusRaspi($conn) {
    $detak = [];
    $r = @mysqli_query($conn, "SELECT kebun, waktu, antre, data_lokal, uptime_dtk,
                                      TIMESTAMPDIFF(SECOND, waktu, NOW()) AS umur FROM raspi_detak");
    while ($r && ($x = mysqli_fetch_assoc($r))) $detak[$x['kebun']] = $x;

    $out = [];
    foreach (RASPI_LIST as $k => $ip) {
        $s = ['label' => labelKebun($k), 'ip' => $ip,
              'raspi' => 'belum', 'detak_dtk' => null, 'antre' => null, 'data_lokal' => null,
              'data' => 'berhenti', 'data_terakhir' => null, 'data_dtk' => null, 'sensor_err' => []];
        if (isset($detak[$k])) {
            $d = $detak[$k];
            $s['detak_dtk']  = max(0, (int)$d['umur']);
            $s['raspi']      = $s['detak_dtk'] < DETAK_ONLINE_SEC ? 'online' : 'offline';
            $s['antre']      = $d['antre'] !== null ? (int)$d['antre'] : null;
            $s['data_lokal'] = $d['data_lokal'];
        }
        $t = tabelData($k);
        $r = @mysqli_query($conn, "SELECT id, dateSync, TIMESTAMPDIFF(SECOND, dateSync, NOW()) AS umur
                                   FROM `$t` ORDER BY id DESC LIMIT 1");
        $last = $r ? mysqli_fetch_assoc($r) : null;
        if ($last) {
            $umur = max(0, (int)$last['umur']);
            $s['data_terakhir'] = $last['dateSync'];
            $s['data_dtk']      = $umur;
            $s['data']          = $umur < DATA_MASUK_SEC ? 'masuk' : ($umur < DATA_TELAT_SEC ? 'telat' : 'berhenti');
            // Sensor yang data terakhirnya error (dari 300 baris terakhir), hanya bila data masih masuk
            if ($s['data'] !== 'berhenti') {
                $seen = [];
                $r = @mysqli_query($conn, "SELECT idHardware, `string` FROM `$t` WHERE id > " . ((int)$last['id'] - 300) . " ORDER BY id DESC");
                while ($r && ($x = mysqli_fetch_assoc($r))) {
                    $hw = $x['idHardware'];
                    if ($hw === '' || isset($seen[$hw])) continue;
                    $seen[$hw] = true;
                    if (strtoupper(trim((string)$x['string'])) !== 'OK') $s['sensor_err'][] = $hw;
                }
                sort($s['sensor_err']);
            }
        }
        $out[$k] = $s;
    }
    return $out;
}

// Sesi penyiraman
$sesi_def = [
    ['label'=>'Sesi 1','mulai'=>'06:30','sampai'=>'08:30'],
    ['label'=>'Sesi 2','mulai'=>'08:30','sampai'=>'10:30'],
    ['label'=>'Sesi 3','mulai'=>'10:30','sampai'=>'12:30'],
    ['label'=>'Sesi 4','mulai'=>'12:30','sampai'=>'14:30'],
    ['label'=>'Sesi 5','mulai'=>'14:30','sampai'=>'16:30'],
    ['label'=>'Sesi 6','mulai'=>'16:30','sampai'=>'18:30'],
];

// ── HITUNG DATA HARI INI PER KEBUN ────────────────────────────────────
// Data per menit terkalibrasi dari ambilPerMenit(); total & max dari integrasi()
// (rumus yang sama dengan dashboard per kebun). Di sini hanya ditambah kumulatif & sesi.
function hitungData($conn, $kebun, $hw, $tgl, $sesi_def) {
    $per  = $hw !== null ? ambilPerMenit($conn, $kebun, [$hw], $tgl) : [];
    $rows = isset($per[$hw]) ? $per[$hw] : [];
    $sum  = integrasi($rows);

    $sesi_kj   = array_fill(0, count($sesi_def), 0.0);
    $sesi_prev = array_fill(0, count($sesi_def), null);
    $sesi_wprv = array_fill(0, count($sesi_def), 0.0);
    $sesi_rng  = [];
    foreach ($sesi_def as $si => $s) {
        $sesi_rng[$si] = [
            intval(substr($s['mulai'],0,2))*3600  + intval(substr($s['mulai'],3,2))*60,
            intval(substr($s['sampai'],0,2))*3600 + intval(substr($s['sampai'],3,2))*60,
        ];
    }

    $kum = []; $run = 0; $prev = null; $w_prev = 0; $sum_w = 0; $last = null;
    $jeda = []; $jeda_mnt = 0;   // data kosong (jeda > JEDA_DETIK), untuk tanda di grafik
    foreach ($rows as $r) {
        $p   = explode(':', $r['jam']);
        $det = (int)$p[0]*3600 + (int)$p[1]*60;
        $w   = (float)$r['w'];
        $kosong = false;
        if ($prev !== null) {
            $sebelum = $run;
            $run += energiInterval($w_prev, $w, $det - $prev);   // sama dengan integrasi()
            if ($det - $prev > JEDA_DETIK) {
                $kosong = true;
                $mnt = (int)round(($det - $prev) / 60);
                $jeda_mnt += $mnt;
                $jeda[] = ['x1' => round($prev / 3600, 4), 'y1' => round($sebelum, 2),
                           'x2' => round($det / 3600, 4),  'y2' => round($run, 2),
                           'mulai' => $r_prev, 'sampai' => $r['jam'], 'menit' => $mnt];
            }
        }
        $kum[] = ['x' => round($det / 3600, 4), 'y' => round($run, 2), 'k' => $kosong];
        foreach ($sesi_rng as $si => $rng) {
            if ($det >= $rng[0] && $det <= $rng[1]) {
                if ($sesi_prev[$si] !== null) $sesi_kj[$si] += energiInterval($sesi_wprv[$si], $w, $det - $sesi_prev[$si]);
                $sesi_prev[$si] = $det; $sesi_wprv[$si] = $w;
            }
        }
        $sum_w += $w; $last = $w; $prev = $det; $w_prev = $w; $r_prev = $r['jam'];
    }

    // Grafik diringkas 1 titik per 5 menit (+ titik terakhir); total tetap dari data per menit.
    // Titik di tepi data kosong selalu dipakai, dan garis diputus (y = null) di tengahnya.
    $kum_ds = []; $lb = null; $n = count($kum);
    foreach ($kum as $i => $pt) {
        $b = (int)floor($pt['x'] * 12);
        $tepi = $pt['k'] || ($i < $n - 1 && $kum[$i + 1]['k']);
        if ($pt['k'] && $i > 0) $kum_ds[] = ['x' => round(($kum[$i - 1]['x'] + $pt['x']) / 2, 4), 'y' => null];
        if ($b !== $lb || $i === $n - 1 || $tepi) { $kum_ds[] = ['x' => $pt['x'], 'y' => $pt['y']]; $lb = $b; }
    }
    if (empty($kum_ds) || $kum_ds[0]['x'] > JAM_MULAI) array_unshift($kum_ds, ['x' => (float)JAM_MULAI, 'y' => 0]);

    return [
        'total_kJ'   => round($sum['total_kJ'], 2),
        'max_wm2'    => round($sum['max'], 2),
        'avg_wm2'    => $n > 0 ? round($sum_w / $n, 1) : 0,
        'last_wm2'   => $last !== null ? round($last, 1) : null,
        'kum_points' => $kum_ds,
        'jeda'       => $jeda,
        'jeda_menit' => $jeda_mnt,
        'sesi_kj'    => array_map(function ($v) { return round($v, 1); }, $sesi_kj),
        'row_count'  => $n,
        'sensor'     => $hw,
    ];
}

// ── DEBUG MODE (?debug=1) ─────────────────────────────────────────────
if (isset($_GET['debug'])) {
    header('Content-Type: text/plain; charset=utf-8');
    foreach ($kebun_list as $id => $cfg) {
        $hw = $cfg['hardware']; $k = $cfg['kebun'];
        echo "=== {$cfg['label']} ({$id}) ===\n";
        echo "  Tabel       : " . tabelData($k) . "\n";
        echo "  Sensor      : {$hw}\n";
        echo "  Kolom waktu : " . kolomWaktu($conn, $k) . "\n";
        echo "  Kalibrasi   : " . ($hw ? faktorKalibrasi($k, $hw, $today) : '-') . "\n";
        $per  = $hw ? ambilPerMenit($conn, $k, [$hw], $today) : [];
        $rows = isset($per[$hw]) ? $per[$hw] : [];
        echo "  Hari ini    : " . count($rows) . " menit data" . ($rows ? ", terakhir " . end($rows)['jam'] : '') . "\n\n";
    }
    exit;
}

// ── AMBIL DATA SEMUA KEBUN (dengan cache bersama) ─────────────────────
// Hasil disimpan ke file selama CACHE_TTL detik. Berapapun jumlah pengunjung,
// database hanya di-query maksimal 1x per CACHE_TTL.
function ambilSemuaData($conn, $kebun_list, $sesi_def, $tgl_esc) {
    $cache_file = sys_get_temp_dir() . '/radiasi_all_v6_' . $tgl_esc . '.json';
    if (is_file($cache_file) && (time() - filemtime($cache_file)) < CACHE_TTL) {
        $c = json_decode((string)@file_get_contents($cache_file), true);
        if (is_array($c) && isset($c['kebun'])) return $c;
    }

    $data_kebun = [];
    foreach ($kebun_list as $id => $cfg) {
        $d  = hitungData($conn, $cfg['kebun'], $cfg['hardware'], $tgl_esc, $sesi_def);
        $kj = $d['total_kJ'];
        if ($kj >= 8000)     $kondisi = ['label'=>'Terik',   'cls'=>'terik'];
        elseif ($kj >= 5000) $kondisi = ['label'=>'Sedang',  'cls'=>'sedang'];
        else                 $kondisi = ['label'=>'Mendung', 'cls'=>'mendung'];
        $d['kondisi']       = $kondisi;
        $data_kebun[$id]    = $d;
    }

    $out = ['tanggal' => $tgl_esc, 'generated' => date('H:i:s'), 'kebun' => $data_kebun,
            'raspi' => ambilStatusRaspi($conn)];
    // Tulis atomik (tmp lalu rename) agar pengunjung lain tidak membaca file setengah jadi
    $tmp = $cache_file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($out)) !== false) {
        @rename($tmp, $cache_file);
    }
    return $out;
}

// ── ENDPOINT JSON (?ajax=1) — dipakai auto-refresh, 1 request untuk semua kebun
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(ambilSemuaData($conn, $kebun_list, $sesi_def, $tgl_esc));
    exit;
}

$all        = ambilSemuaData($conn, $kebun_list, $sesi_def, $tgl_esc);
$data_kebun = $all['kebun'];
$HARI_ID  = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];
$BULAN_ID = ['','Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$hari_id  = $HARI_ID[(int)date('w')] . ', ' . (int)date('j') . ' ' . $BULAN_ID[(int)date('n')] . ' ' . date('Y');
?>

<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<meta name="color-scheme" content="light">
<title>Monitor Radiasi — Semua Kebun</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap">
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<style>
/* ── TOKENS ──────────────────────────────────────────────
   Desain dipoles 15 Des 2026 dengan panduan "unslop" (heydamir, CC BY 4.0):
   permukaan abu netral, satu aksen oranye hanya untuk total kJ, grafik & sesi aktif. */
:root{
  --acc      :#EA580C;   /* aksen: angka total kJ, garis grafik */
  --acc-ink  :#C2410C;   /* aksen sebagai teks kecil (kontras cukup) */
  --acc-soft :#FFF4EC;   /* latar sesi aktif */

  --bg     :#F5F5F5;
  --card   :#FFFFFF;
  --raised :#F4F4F5;
  --text   :#171717;
  --text2  :#525252;
  --muted  :#737373;
  --line   :rgba(23,23,23,.09);
  --sidebar-w:220px;

  /* sidebar gelap, abu netral */
  --sb-bg    :#141415;
  --sb-raised:#232325;
  --sb-line  :rgba(237,237,237,.08);
  --sb-txt   :#EDEDED;
  --sb-txt2  :#A1A1A6;
  --sb-muted :#85858B;

  --ok  :#15803D; --ok-bg :#F0FDF4;
  --warn:#B45309;
  --bad :#B91C1C; --bad-bg:#FEF2F2;

  --ease:cubic-bezier(.22,1,.36,1);
  color-scheme:light;
}
*{box-sizing:border-box;margin:0;padding:0;}
body{
  background:var(--bg);color:var(--text);
  font-family:'Inter',-apple-system,BlinkMacSystemFont,sans-serif;
  display:flex;min-height:100vh;
  -webkit-font-smoothing:antialiased;
}
.ico{width:16px;height:16px;flex-shrink:0;fill:none;stroke:currentColor;stroke-width:1.5;stroke-linecap:round;stroke-linejoin:round;}
a:focus-visible{outline:2px solid var(--acc);outline-offset:2px;}

/* ═══════════════════════════════════════════════════════
   SIDEBAR
══════════════════════════════════════════════════════ */
.sidebar{
  width:var(--sidebar-w);flex-shrink:0;
  background:var(--sb-bg);
  display:flex;flex-direction:column;
  position:fixed;top:0;left:0;bottom:0;z-index:200;
  overflow-y:auto;
}

/* Judul (tanpa merek) */
.sb-brand{
  padding:20px 20px 16px;
  border-bottom:1px solid var(--sb-line);
  display:flex;align-items:flex-start;gap:10px;
}
.sb-logo{color:var(--acc);display:flex;padding-top:1px;}
.sb-logo .ico{width:18px;height:18px;}
.sb-title{font-size:14px;font-weight:600;color:var(--sb-txt);line-height:1.3;}
.sb-sub  {font-size:12px;color:var(--sb-muted);margin-top:2px;}

/* Status refresh */
.sb-live{
  margin:16px 16px 0;
  display:flex;align-items:center;gap:8px;
  font-size:12px;color:var(--sb-txt2);
}
.dot-live{width:6px;height:6px;border-radius:50%;background:var(--acc);flex-shrink:0;}

/* Tanggal & jam */
.sb-datetime{margin:4px 16px 0;padding-left:14px;}
.sb-date{font-size:12px;color:var(--sb-txt);font-weight:500;}
.sb-time{font-size:12px;color:var(--sb-muted);margin-top:2px;font-variant-numeric:tabular-nums;}

/* Label bagian */
.sb-nav-label{
  font-size:12px;color:var(--sb-muted);font-weight:500;
  padding:24px 20px 8px;
}

/* Item navigasi */
.sb-nav-item{
  display:flex;align-items:center;gap:10px;
  height:34px;padding:0 20px;cursor:pointer;
  transition:background-color .15s var(--ease);border-left:2px solid transparent;
  text-decoration:none;color:var(--sb-txt2);
}
.sb-nav-item:hover{background:var(--sb-raised);}
.sb-nav-item.active{
  background:var(--sb-raised);
  border-left-color:var(--acc);color:var(--sb-txt);
}
.sb-dot{width:8px;height:8px;border-radius:50%;flex-shrink:0;}
.sb-nav-name{font-size:13px;color:var(--sb-txt);font-weight:500;}
.sb-nav-kj{font-size:12px;color:var(--sb-muted);margin-left:auto;font-variant-numeric:tabular-nums;}

/* Footer sidebar */
.sb-footer{
  margin-top:auto;padding:16px 20px;
  border-top:1px solid var(--sb-line);
  font-size:11px;color:var(--sb-muted);line-height:1.6;
}
.sb-logout{
  display:flex;align-items:center;gap:8px;margin-bottom:12px;padding:8px 10px;
  border:1px solid var(--sb-line);border-radius:8px;
  color:var(--sb-txt);text-decoration:none;font-size:12px;font-weight:500;
  transition:background-color .15s var(--ease);
}
.sb-logout:hover{background:var(--sb-raised);}
.sb-logout .ico{color:var(--sb-muted);}
.sb-logout span:last-child{margin-left:auto;color:var(--sb-txt2);}

/* ═══════════════════════════════════════════════════════
   MAIN AREA
══════════════════════════════════════════════════════ */
.main{
  margin-left:var(--sidebar-w);
  flex:1;min-width:0;
  display:flex;flex-direction:column;
}

/* Top bar */
.topbar{
  background:var(--card);
  border-bottom:1px solid var(--line);
  padding:0 28px;height:56px;
  display:flex;align-items:center;justify-content:space-between;
  position:sticky;top:0;z-index:100;
}
.topbar-title{font-size:15px;font-weight:600;color:var(--text);}
.topbar-sub  {font-size:12px;color:var(--muted);margin-top:2px;}
.topbar-right{display:flex;align-items:center;gap:8px;}
.tb-pill{
  display:flex;align-items:center;gap:8px;
  background:var(--raised);border:1px solid var(--line);
  border-radius:6px;padding:4px 10px;
  font-size:12px;color:var(--text2);font-variant-numeric:tabular-nums;
}

/* ── GRID ─────────────────────────────── */
.cards-outer{padding:24px 28px 36px;flex:1;}
.cards-grid{
  display:grid;
  grid-template-columns:repeat(2,1fr);
  gap:22px;
}
.cards-grid .kebun-card:last-child:nth-child(odd){
  grid-column:1/-1;max-width:calc(50% - 11px);margin:0 auto;width:100%;
}
.sec-title{
  display:flex;align-items:baseline;gap:12px;flex-wrap:wrap;
  margin:32px 0 16px;padding-top:24px;border-top:1px solid var(--line);
}
.sec-title span{font-size:15px;font-weight:600;color:var(--text);}
.sec-title small{font-size:12px;color:var(--muted);}

/* ── CARD ─────────────────────────────── */
.kebun-card{
  background:var(--card);
  border-radius:16px;
  border:1px solid var(--line);
  box-shadow:0 1px 2px rgba(0,0,0,.05);
  overflow:hidden;display:flex;flex-direction:column;
}

/* Card header */
.card-header{
  display:flex;align-items:center;justify-content:space-between;
  padding:14px 18px 13px;
  border-bottom:1px solid var(--line);
  background:var(--card);
}
.ch-left{display:flex;align-items:center;gap:10px;}
.kebun-dot{width:8px;height:8px;border-radius:50%;background:var(--kebun-color,#ccc);flex-shrink:0;}
.kebun-name{font-size:15px;font-weight:600;color:var(--text);}

/* Card body */
.card-body{padding:16px 18px 0;flex:1;}

/* Total kJ: satu angka beraksen per kartu */
.kj-hero{
  display:flex;align-items:flex-end;justify-content:space-between;
  padding-bottom:14px;border-bottom:1px solid var(--line);margin-bottom:14px;
}
.kj-left .kj-lbl{font-size:11px;line-height:11px;font-weight:500;color:var(--muted);margin-bottom:3px;}
.kj-left .kj-val{font-size:clamp(30px,3.8vw,44px);font-weight:600;line-height:1;color:var(--acc);font-variant-numeric:tabular-nums;letter-spacing:-.02em;}
.kj-left .kj-unit{font-size:11px;line-height:13px;color:var(--muted);margin-top:3px;}
.kj-right{text-align:right;}
.kj-sensor{font-family:ui-monospace,Consolas,monospace;font-size:11px;color:var(--muted);}
.kj-jeda{display:block;font-size:11px;line-height:13px;color:var(--muted);margin-top:4px;}
.kj-jeda[hidden]{display:none;}

/* Stats 3-up */
.stat-row{display:flex;gap:8px;margin-bottom:14px;}
.stat-box{
  flex:1;border-radius:8px;padding:8px 6px;text-align:center;
  background:var(--card);border:1px solid var(--line);
}
.stat-box .s-lbl{font-size:11px;line-height:12px;color:var(--muted);font-weight:500;}
.stat-box .s-val{font-size:13px;font-weight:600;margin-top:3px;color:var(--text);font-variant-numeric:tabular-nums;}
.stat-box .s-unit{font-size:10px;font-weight:400;color:var(--muted);}

/* Chart */
.chart-wrap{position:relative;height:170px;width:100%;margin-bottom:14px;}

/* Sesi penyiraman (ciri khas: sama dengan penanda S1–S6 di grafik) */
.sesi-label{font-size:11px;line-height:11px;color:var(--muted);font-weight:500;margin-bottom:7px;}
.sesi-grid{display:grid;grid-template-columns:repeat(6,1fr);gap:4px;margin-bottom:16px;}
.sesi-box{
  border-radius:8px;padding:5px 2px;text-align:center;
  background:var(--card);border:1px solid var(--line);
  transition:border-color .15s var(--ease),background-color .15s var(--ease);
}
.sesi-box.active{border-color:var(--acc);background:var(--acc-soft);}
.sesi-box.done  {background:var(--raised);}
.sesi-box .s-name{font-size:10px;line-height:12px;color:var(--text2);font-weight:500;}
.sesi-box .s-time{font-size:9px;line-height:12px;color:var(--muted);margin:0 0 2px;font-variant-numeric:tabular-nums;}
.sesi-box .s-kj  {font-size:12px;font-weight:600;color:var(--text);font-variant-numeric:tabular-nums;}
.sesi-box.done   .s-kj{color:var(--muted);}
.sesi-box.active .s-kj{color:var(--acc-ink);}

/* Card footer */
.card-footer{
  border-top:1px solid var(--line);padding:10px 18px;
  display:flex;align-items:center;justify-content:space-between;
  background:var(--card);
}
.last-update{font-size:11px;color:var(--muted);font-variant-numeric:tabular-nums;}
.btn-detail{
  font-size:12px;font-weight:500;color:var(--text);
  background:var(--card);
  border:1px solid rgba(23,23,23,.16);border-radius:8px;padding:4px 12px;cursor:pointer;
  text-decoration:none;display:inline-flex;align-items:center;gap:4px;
  transition:background-color .15s var(--ease),border-color .15s var(--ease);
}
.btn-detail:hover{background:var(--raised);border-color:rgba(23,23,23,.24);}
.btn-detail:active{transform:scale(.98);}
.btn-detail svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-width:1.5;stroke-linecap:round;stroke-linejoin:round;color:var(--muted);}
.btn-detail.belum{color:var(--muted);cursor:default;border-style:dashed;}
.btn-detail.belum:hover{background:var(--card);}

/* ── STATUS RASPI (1 kartu, ukuran sama dengan kartu kebun) ── */
.raspi-sum{font-size:12px;font-weight:500;padding:2px 8px;border-radius:6px;background:var(--ok-bg);color:var(--ok);white-space:nowrap;font-variant-numeric:tabular-nums;}
.raspi-sum.ada-off{background:var(--bad-bg);color:var(--bad);}
.raspi-body{padding:6px 18px;display:flex;flex-direction:column;}
.rp-item{
  flex:1;display:grid;grid-template-columns:3px 1fr auto;column-gap:12px;align-items:center;
  padding:11px 0;border-top:1px solid var(--line);
}
.rp-item:first-child{border-top:none;}
.rp-bar{align-self:stretch;border-radius:2px;background:#A3A3A3;}
.rp-item.online  .rp-bar{background:#22A35A;}
.rp-item.offline .rp-bar{background:#DC2626;}
.rp-name{font-size:14px;font-weight:600;}
.rp-ip{font-family:ui-monospace,Consolas,monospace;font-size:11px;color:var(--muted);margin-left:8px;}
.rp-info{font-size:12px;color:var(--muted);margin-top:4px;line-height:1.5;}
.rp-info b{font-weight:500;font-variant-numeric:tabular-nums;color:var(--text2);}
.rp-err{font-size:12px;color:var(--bad);margin-top:2px;}
.rp-info b.ok{color:var(--ok);} .rp-info b.warn{color:var(--warn);} .rp-info b.bad{color:var(--bad);}
.st-pill{
  display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:500;
  padding:2px 8px;border-radius:6px;white-space:nowrap;
}
.st-pill::before{content:'';width:6px;height:6px;border-radius:50%;background:currentColor;}
.st-online {background:var(--ok-bg);color:var(--ok);}
.st-offline{background:var(--bad-bg);color:var(--bad);}
.st-belum  {background:var(--raised);color:var(--muted);}

/* ── PAGE FOOTER ─────────────────────────── */
.page-footer{
  text-align:center;padding:16px;font-size:11px;color:var(--muted);
  border-top:1px solid var(--line);font-variant-numeric:tabular-nums;
}

/* ── RESPONSIVE ─────────────────────────── */
@media(max-width:960px){
  .sidebar{width:64px;}
  .sb-title,.sb-sub,.sb-live,.sb-datetime,.sb-nav-label,
  .sb-nav-name,.sb-nav-kj,.sb-footer{display:none;}
  .sb-brand{padding:16px;justify-content:center;}
  .sb-nav-item{padding:0;justify-content:center;height:40px;}
  .sb-dot{width:10px;height:10px;}
  .main{margin-left:64px;}
  .cards-outer{padding:16px;}
  .topbar{padding:0 16px;}
}
@media(max-width:640px){
  .cards-grid{grid-template-columns:1fr;}
  .cards-grid .kebun-card:last-child:nth-child(odd){grid-column:auto;max-width:100%;margin:0;}
  .sesi-grid{grid-template-columns:repeat(3,1fr);}
}
</style>
</head>
<body>
 
<!-- SIDEBAR -->
<aside class="sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo"><svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg></div>
    <div>
      <div class="sb-title">Radiasi Matahari</div>
      <div class="sb-sub">Semua kebun</div>
    </div>
  </div>

  <div class="sb-live">
    <span class="dot-live"></span>
    <span>Diperbarui tiap <?= REFRESH_SEC ?> dtk</span>
  </div>
  <div class="sb-datetime">
    <div class="sb-date"><?= (int)date('j') . ' ' . substr($BULAN_ID[(int)date('n')], 0, 3) . ' ' . date('Y') ?></div>
    <div class="sb-time" id="sb-clock"><?= date('H:i:s') ?></div>
  </div>
 
  <div class="sb-nav-label">Kebun</div>
<?php $sb_lain = false;
foreach ($kebun_list as $id => $cfg):
    $kj_sb = $data_kebun[$id]['total_kJ'];
    if ($cfg['grup'] === 'lain' && !$sb_lain): $sb_lain = true; ?>
  <div class="sb-nav-label">Sensor lainnya</div>
<?php endif; ?>
  <a class="sb-nav-item" href="#card-<?= $id ?>">
    <span class="sb-dot" style="background:<?= $cfg['warna'] ?>"></span>
    <span class="sb-nav-name"><?= $cfg['label'] ?></span>
    <span class="sb-nav-kj" id="sb-kj-<?= $id ?>"><?= $kj_sb > 0 ? number_format($kj_sb,0,',','.') : '—' ?></span>
  </a>
<?php endforeach; ?>
 
  <div class="sb-nav-label">Halaman</div>
  <a class="sb-nav-item active" href="index.php">
    <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
    <span class="sb-nav-name">Radiasi matahari</span>
  </a>
  <a class="sb-nav-item" href="dashboard-angin-all.php">
    <svg class="ico" viewBox="0 0 24 24"><path d="M17.7 7.7a2.5 2.5 0 1 1 1.8 4.3H2M9.6 4.6A2 2 0 1 1 11 8H2M12.6 19.4A2 2 0 1 0 14 16H2"/></svg>
    <span class="sb-nav-name">Angin</span>
  </a>

  <div class="sb-footer">
    <a class="sb-logout" href="logout.php">
      <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M20 21a8 8 0 0 0-16 0"/></svg>
      <span><?= htmlspecialchars(namaLogin()) ?></span><span>Keluar</span>
    </a>
    Dimuat <?= date('H:i:s') ?>
  </div>
</aside>
 
<!-- MAIN -->
<div class="main">
  <div class="topbar">
    <div>
      <div class="topbar-title">Radiasi matahari hari ini</div>
      <div class="topbar-sub"><?= $hari_id ?></div>
    </div>
    <div class="topbar-right">
      <div class="tb-pill">
        <span class="dot-live"></span>
        <span id="globalStatus">Diperbarui <?= date('H:i') ?></span>
      </div>
    </div>
  </div>
 
  <div class="cards-outer">
  <div class="cards-grid">

<div class="kebun-card" id="card-raspi" style="--kebun-color:#475569">
  <div class="card-header">
    <div class="ch-left">
      <span class="kebun-dot"></span>
      <span class="kebun-name">Status Raspi kebun</span>
    </div>
    <span class="raspi-sum" id="raspi-sum">—</span>
  </div>
  <div class="card-body raspi-body" id="raspi-list"></div>
  <div class="card-footer">
    <span class="last-update">Detak Raspi tiap 2 mnt · data sensor = baris terakhir di server</span>
  </div>
</div>

<?php
$nowDet = (int)date('H')*3600 + (int)date('i')*60;
 
$lain_dibuka = false;
foreach ($kebun_list as $id => $cfg):
    $d    = $data_kebun[$id];
    $kond = $d['kondisi'];
    $warna = $cfg['warna'];
    if ($cfg['grup'] === 'lain' && !$lain_dibuka): $lain_dibuka = true; ?>
</div><!-- .cards-grid utama -->
<div class="sec-title" id="sensor-lain">
  <span>Sensor Matahari Lainnya</span>
  <small>Sensor tambahan dan pembanding</small>
</div>
<div class="cards-grid">
<?php endif; ?>
<div class="kebun-card" id="card-<?= $id ?>" style="--kebun-color:<?= $warna ?>">
  <div class="card-header">
    <div class="ch-left">
      <span class="kebun-dot"></span>
      <span class="kebun-name"><?= $cfg['label'] ?></span>
    </div>
  </div>
  <div class="card-body">
 
    <div class="kj-hero">
      <div class="kj-left">
        <div class="kj-lbl">Total radiasi hari ini</div>
        <div class="kj-val" id="total-<?= $id ?>"><?= number_format($d['total_kJ'],2,',','.') ?></div>
        <div class="kj-unit">kJ</div>
      </div>
      <div class="kj-right">
        <span class="kj-sensor" title="Sensor yang dipakai"><?= htmlspecialchars($cfg['hardware']) ?></span>
        <span class="kj-jeda" id="jeda-<?= $id ?>"<?= $d['jeda_menit'] > 0 ? '' : ' hidden' ?> title="Biasanya karena listrik padam. Total di jam itu dihitung perkiraan (garis putus-putus di grafik)."><?= $d['jeda_menit'] > 0 ? 'Data kosong ' . $d['jeda_menit'] . ' mnt' : '' ?></span>
      </div>
    </div>
 
    <div class="stat-row">
      <div class="stat-box">
        <div class="s-lbl">Saat ini</div>
        <div class="s-val" id="cur-<?= $id ?>"><?= $d['last_wm2'] !== null ? $d['last_wm2'] : '—' ?><span class="s-unit"> W/m²</span></div>
      </div>
      <div class="stat-box">
        <div class="s-lbl">Tertinggi</div>
        <div class="s-val" id="max-<?= $id ?>"><?= $d['max_wm2'] ?><span class="s-unit"> W/m²</span></div>
      </div>
      <div class="stat-box">
        <div class="s-lbl">Rata-rata</div>
        <div class="s-val" id="avg-<?= $id ?>"><?= $d['avg_wm2'] ?><span class="s-unit"> W/m²</span></div>
      </div>
    </div>
 
    <div class="chart-wrap">
      <canvas id="chart-<?= $id ?>"></canvas>
    </div>
 
    <div class="sesi-label">Sesi penyiraman (kJ)</div>
    <div class="sesi-grid">
<?php foreach ($sesi_def as $si => $s):
    $mDet = intval(substr($s['mulai'],0,2))*3600 + intval(substr($s['mulai'],3,2))*60;
    $sDet = intval(substr($s['sampai'],0,2))*3600 + intval(substr($s['sampai'],3,2))*60;
    $cls  = '';
    if ($nowDet >= $sDet)      $cls = 'done';
    elseif ($nowDet >= $mDet)  $cls = 'active';
    $kj_s = $d['sesi_kj'][$si];
?>
      <div class="sesi-box <?= $cls ?>" id="sesibox-<?= $id ?>-<?= $si ?>">
        <div class="s-name"><?= $s['label'] ?></div>
        <div class="s-time"><?= $s['mulai'] ?>–<?= $s['sampai'] ?></div>
        <div class="s-kj" id="sesikj-<?= $id ?>-<?= $si ?>"><?= $kj_s > 0 ? number_format($kj_s,1,',','.') : '0' ?></div>
      </div>
<?php endforeach; ?>
    </div>
 
  </div>
  <div class="card-footer">
    <span class="last-update" id="upd-<?= $id ?>">Diperbarui <?= date('H:i:s') ?></span>
<?php if ($cfg['detail_ada']): ?>
    <a class="btn-detail" href="<?= $cfg['detail_page'] ?>" target="_blank" rel="noopener">
      Detail
      <svg viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
    </a>
<?php else: ?>
    <span class="btn-detail belum" title="Halaman detail belum tersedia">Detail belum ada</span>
<?php endif; ?>
  </div>
</div>
 
<?php endforeach; ?>
</div><!-- .cards-grid -->
</div><!-- .cards-outer -->
 
<div class="page-footer">
  Monitor radiasi matahari &nbsp;·&nbsp; <?= date('d/m/Y H:i') ?>
</div>
</div><!-- .main -->
 
<?php
// Data awal grafik (nilai lain sudah dirender langsung di HTML)
$init_kum = [];
foreach ($data_kebun as $id => $d) $init_kum[$id] = ['pts' => $d['kum_points'], 'jeda' => $d['jeda']];
$sesi_js = [];
foreach ($sesi_def as $s) $sesi_js[] = [$s['mulai'], $s['sampai']];
?>
<script>
(function(){
  var REFRESH_MS = <?= REFRESH_SEC * 1000 ?>;
  var TODAY      = <?= json_encode($today) ?>;
  var IDS        = <?= json_encode(array_keys($kebun_list)) ?>;
  var INIT_KUM   = <?= json_encode($init_kum) ?>;
  var INIT_RASPI = <?= json_encode(isset($all['raspi']) ? $all['raspi'] : new stdClass()) ?>;
  var SESI       = <?= json_encode($sesi_js) ?>.map(function(s){
    function det(t){ return parseInt(t.slice(0,2),10)*3600 + parseInt(t.slice(3,5),10)*60; }
    return [det(s[0]), det(s[1])];
  });

  var fmt2 = new Intl.NumberFormat('id-ID',{minimumFractionDigits:2,maximumFractionDigits:2});
  var fmt1 = new Intl.NumberFormat('id-ID',{minimumFractionDigits:1,maximumFractionDigits:1});
  var fmt0 = new Intl.NumberFormat('id-ID',{maximumFractionDigits:0});
  var UNIT = '<span class="s-unit"> W/m²</span>';

  // ── Grafik (satu definisi untuk semua kartu) ──────────────
  var siramPlugin = {
    id: 'siram',
    afterDraw: function(ch) {
      var ctx = ch.ctx, xA = ch.scales.x, yA = ch.scales.y;
      var titik = [8.5,10.5,12.5,14.5,16.5,18.5];
      ctx.save();
      ctx.strokeStyle='rgba(23,23,23,0.16)'; ctx.lineWidth=1; ctx.setLineDash([3,3]);
      ctx.fillStyle='#737373'; ctx.font='500 9px Inter, sans-serif'; ctx.textAlign='center';
      titik.forEach(function(jam,i) {
        if (jam < xA.min || jam > xA.max) return;
        var x = xA.getPixelForValue(jam);
        ctx.beginPath(); ctx.moveTo(x,yA.top); ctx.lineTo(x,yA.bottom); ctx.stroke();
        ctx.fillText('S'+(i+1), x, yA.top+8);
      });
      ctx.restore();
    }
  };
  var OPTS = {
    responsive:true, maintainAspectRatio:false, animation:false, parsing:false, normalized:true,
    plugins:{
      legend:{display:false},
      tooltip:{
        mode:'index', intersect:false,
        filter:function(it){ return it.datasetIndex === 0; },
        callbacks:{
          title:function(items){
            if (!items.length) return '';
            var xv=items[0].parsed.x, hh=Math.floor(xv), mm=Math.round((xv-hh)*60);
            return (hh<10?'0':'')+hh+':'+(mm<10?'0':'')+mm;
          },
          label:function(c){ var v=c.parsed.y; return v!==null?v.toFixed(1)+' kJ':null; }
        }
      }
    },
    scales:{
      x:{type:'linear',min:6,max:19,
        ticks:{font:{size:9,family:'Inter'},color:'#737373',stepSize:2,callback:function(v){return(v<10?'0':'')+v+':00';}},
        grid:{color:'rgba(23,23,23,0.05)'}, border:{display:false}
      },
      y:{min:0,
        ticks:{font:{size:9,family:'Inter'},color:'#737373',callback:function(v){return v>=1000?(v%1000?(v/1000).toFixed(1).replace('.',','):v/1000)+'k':v;}},
        grid:{color:'rgba(23,23,23,0.05)'}, border:{display:false}
      }
    }
  };
  // Data kosong: pita abu di belakang garis (daftar jeda per grafik di ch.$jeda)
  var jedaPlugin = {
    id: 'jeda',
    beforeDatasetsDraw: function(ch) {
      var jd = ch.$jeda || [];
      if (!jd.length) return;
      var ctx = ch.ctx, xA = ch.scales.x, yA = ch.scales.y;
      ctx.save();
      ctx.fillStyle = 'rgba(115,115,115,0.12)';
      jd.forEach(function(j){
        var x1 = xA.getPixelForValue(j.x1), x2 = xA.getPixelForValue(j.x2);
        ctx.fillRect(x1, yA.top, Math.max(x2 - x1, 2), yA.bottom - yA.top);
      });
      ctx.restore();
    }
  };
  // Garis putus-putus abu di data kosong (nilai perkiraan)
  function dataPutus(jd) {
    var out = [];
    (jd || []).forEach(function(j){ out.push({x:j.x1,y:j.y1},{x:j.x2,y:j.y2},{x:j.x2+0.0001,y:null}); });
    return out;
  }
  var charts = {};
  function renderChart(id, pts, jd) {
    var ch = charts[id];
    if (!ch) {
      var c = document.getElementById('chart-'+id);
      if (!c) return;
      ch = charts[id] = new Chart(c, {
        type:'line',
        data:{datasets:[{
          data: pts, borderColor:'#EA580C', backgroundColor:'rgba(234,88,12,0.08)',
          fill:true, tension:0.3, pointRadius:0, borderWidth:2, spanGaps:false
        },{
          data: dataPutus(jd), borderColor:'#A3A3A3', borderDash:[4,3], borderWidth:1.5,
          fill:false, tension:0, pointRadius:0, spanGaps:false
        }]},
        options: OPTS, plugins:[siramPlugin, jedaPlugin]
      });
      ch.$jeda = jd || [];
      ch.update('none');
    } else {
      ch.$jeda = jd || [];
      ch.data.datasets[0].data = pts;
      ch.data.datasets[1].data = dataPutus(jd);
      ch.update('none');
    }
  }

  // ── Update tampilan kartu ─────────────────────────────────
  function el(id){ return document.getElementById(id); }
  function nowDet(){ var n=new Date(); return n.getHours()*3600 + n.getMinutes()*60; }

  function updateSesiState() {
    var nd = nowDet();
    IDS.forEach(function(id){
      SESI.forEach(function(r,i){
        var box = el('sesibox-'+id+'-'+i);
        if (!box) return;
        box.classList.toggle('done',   nd >= r[1]);
        box.classList.toggle('active', nd >= r[0] && nd < r[1]);
      });
    });
  }

  function updateCard(id, d) {
    var e;
    if ((e = el('total-'+id))) e.textContent = fmt2.format(d.total_kJ);
    if ((e = el('cur-'+id)))   e.innerHTML = (d.last_wm2 !== null ? fmt1.format(d.last_wm2) : '—') + UNIT;
    if ((e = el('max-'+id)))   e.innerHTML = fmt1.format(d.max_wm2) + UNIT;
    if ((e = el('avg-'+id)))   e.innerHTML = fmt1.format(d.avg_wm2) + UNIT;
    if ((e = el('sb-kj-'+id))) e.textContent = d.total_kJ > 0 ? fmt0.format(d.total_kJ) : '—';
    (d.sesi_kj || []).forEach(function(kj,i){
      var s = el('sesikj-'+id+'-'+i);
      if (s) s.textContent = kj > 0 ? fmt1.format(kj) : '0';
    });
    if ((e = el('jeda-'+id))) {
      e.hidden = !(d.jeda_menit > 0);
      e.textContent = d.jeda_menit > 0 ? 'Data kosong ' + d.jeda_menit + ' mnt' : '';
    }
    renderChart(id, d.kum_points, d.jeda);
  }

  // ── Kartu Status Raspi ────────────────────────────────────
  var RASPI_LBL = {online:'Online', offline:'Offline', belum:'Belum detak'};
  function esc(s){ return String(s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function lama(d) {
    if (d === null || d === undefined) return '—';
    if (d < 60)    return d + ' dtk';
    if (d < 3600)  return Math.floor(d/60) + ' mnt';
    if (d < 86400) return Math.floor(d/3600) + ' jam';
    return Math.floor(d/86400) + ' hari';
  }
  function jamTgl(s) {           // '2026-11-19 09:08:00' → '09:08' (hari ini) / '19/11 09:08'
    if (!s) return '—';
    var tgl = s.slice(0,10), jam = s.slice(11,16);
    if (tgl === TODAY) return jam;
    var p = tgl.split('-'); return p[2] + '/' + p[1] + ' ' + jam;
  }
  function renderRaspi(list) {
    var box = el('raspi-list');
    if (!box || !list) return;
    var html = '', nOn = 0, nAll = 0;
    Object.keys(list).forEach(function(k){
      var s = list[k];
      // Data sensor (dari server)
      var dCls = {masuk:'ok', telat:'warn', berhenti:'bad'}[s.data];
      var dTxt = s.data === 'masuk' ? lama(s.data_dtk) + ' lalu'
               : s.data_terakhir ? (s.data === 'telat' ? 'Telat · ' : 'Sejak ') + jamTgl(s.data_terakhir)
               : 'Belum ada';
      // Sinkron (antrean di Raspi, dari detak)
      var sTxt = '—', sCls = '';
      if (s.raspi === 'online' && s.antre !== null) {
        if (s.antre === 0) { sTxt = 'Lancar'; sCls = 'ok'; }
        else { sTxt = fmt0.format(s.antre) + ' antre'; sCls = s.antre > 50 ? 'warn' : ''; }
      }
      var eTxt = (s.sensor_err && s.sensor_err.length) ? '<div class="rp-err">Sensor error: ' + esc(s.sensor_err.join(', ')) + '</div>' : '';
      nAll++; if (s.raspi === 'online') nOn++;
      html += '<div class="rp-item ' + esc(s.raspi) + '">' +
        '<span class="rp-bar"></span>' +
        '<div><span class="rp-name">' + esc(s.label) + '</span><span class="rp-ip">' + esc(s.ip) + '</span>' +
          '<div class="rp-info">Data sensor <b class="' + dCls + '">' + dTxt + '</b> &nbsp;·&nbsp; Sinkron <b class="' + sCls + '">' + sTxt + '</b></div>' +
          eTxt +
        '</div>' +
        '<span class="st-pill st-' + esc(s.raspi) + '" title="Detak terakhir: ' + lama(s.detak_dtk) + ' lalu">' + RASPI_LBL[s.raspi] + '</span>' +
      '</div>';
    });
    box.innerHTML = html;
    var sum = el('raspi-sum');
    if (sum) { sum.textContent = nOn + '/' + nAll + ' online';sum.classList.toggle('ada-off', nOn < nAll); }
  }

  // ── Auto-refresh: 1 request untuk semua kebun ─────────────
  var busy = false, lastFetch = Date.now();
  var statusEl = el('globalStatus');

  function refresh() {
    if (busy || document.hidden) return;
    // Ganti hari → muat ulang halaman penuh
    var n = new Date();
    var tglNow = n.getFullYear()+'-'+('0'+(n.getMonth()+1)).slice(-2)+'-'+('0'+n.getDate()).slice(-2);
    if (tglNow !== TODAY) { location.reload(); return; }

    busy = true;
    fetch('?ajax=1', {cache:'no-store'})
      .then(function(r){ if (r.status === 401) { location.href = 'login.php'; throw new Error('login'); } if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function(res){
        if (!res || !res.kebun) return;
        IDS.forEach(function(id){ if (res.kebun[id]) updateCard(id, res.kebun[id]); });
        if (res.raspi) renderRaspi(res.raspi);
        updateSesiState();
        var t = new Date().toLocaleTimeString('id-ID');
        IDS.forEach(function(id){ var u = el('upd-'+id); if (u) u.textContent = 'Diperbarui '+t; });
        if (statusEl) statusEl.textContent = 'Diperbarui '+t.slice(0,5);
      })
      .catch(function(){ if (statusEl) statusEl.textContent = 'Gagal memuat, mencoba lagi…'; })
      .then(function(){ busy = false; lastFetch = Date.now(); });
  }

  // Render awal dari data PHP (tanpa request tambahan)
  IDS.forEach(function(id){ if (INIT_KUM[id]) renderChart(id, INIT_KUM[id].pts, INIT_KUM[id].jeda); });
  renderRaspi(INIT_RASPI);

  setInterval(refresh, REFRESH_MS);
  // Tab disembunyikan → refresh berhenti; saat dibuka lagi langsung ambil data terbaru
  document.addEventListener('visibilitychange', function(){
    if (!document.hidden && Date.now() - lastFetch >= REFRESH_MS) refresh();
  });

  // Jam sidebar (berhenti saat tab tersembunyi)
  var clock = el('sb-clock');
  setInterval(function(){
    if (!document.hidden && clock) clock.textContent = new Date().toLocaleTimeString('id-ID');
  }, 1000);
})();
</script>
</body>
</html>