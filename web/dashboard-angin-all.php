<?php
date_default_timezone_set('Asia/Jakarta');
require_once 'db.php';

// ── PENGATURAN PERFORMA ───────────────────────────────────────────────
define('CACHE_TTL',   30);  // detik: hasil query disimpan & dipakai bersama semua pengunjung
define('REFRESH_SEC', 60);  // detik: interval auto-refresh di browser
define('CHART_MENIT', 5);   // grafik diringkas: rata-rata per N menit (statistik tetap dari data penuh)

// Kompres output (HTML/JSON) jika server belum mengompres sendiri
if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler');
}

$today   = date('Y-m-d');
$tgl_esc = mysqli_real_escape_string($conn, $today);

$kebun_list = [
    'ajinembah'  => ['label'=>'Ajinembah', 'sensor_tbl'=>'datasensor_ajinembah', 'warna'=>'#D97B29'],
    'dokan'      => ['label'=>'Dokan',     'sensor_tbl'=>'datasensor_dokan',     'warna'=>'#2E7D9A'],
    'nagalingga' => ['label'=>'Nagalingga','sensor_tbl'=>'datasensor_nagalingga','warna'=>'#5C7A2E'],
    'portibi'    => ['label'=>'Portibi',   'sensor_tbl'=>'datasensor_portibi',   'warna'=>'#7B4DA0'],
    'smik'       => ['label'=>'SMIK',      'sensor_tbl'=>'datasensor_smik',      'warna'=>'#C0392B'],
];

// ── AMBIL DATA ANGIN PER KEBUN ─────────────────────────────────────────
// Filter tanggal pakai range (bukan DATE()) agar index (idHardware, dateTime) terpakai
function ambilDataAngin($conn, $tbl, $tgl) {
    $range = "dateTime >= '{$tgl} 00:00:00' AND dateTime < DATE_ADD('{$tgl}', INTERVAL 1 DAY)";
    $dirs8 = ['U','TL','T','TG','S','BD','B','BL'];

    // --- Kecepatan angin ---
    $kec_last = null; $kec_max = 0; $kec_sum = 0; $kec_cnt = 0;
    $bucket = []; // [index_bucket => [jumlah, banyak]] untuk grafik
    $bm = CHART_MENIT;
    // Konversi: raw register × 0.1 = m/s (sesuai firmware ESP32 Greensense)
    $r = mysqli_query($conn, "
        SELECT HOUR(dateTime) as hh, MINUTE(dateTime) as mm,
               CAST(s1 AS DECIMAL(10,4)) * 0.1 as kec
        FROM {$tbl}
        WHERE idHardware='KecAngin'
          AND {$range}
          AND s1 IS NOT NULL
          AND s1 BETWEEN 0 AND 300
        GROUP BY DATE_FORMAT(dateTime,'%Y-%m-%d %H:%i')
        ORDER BY dateTime ASC
    ");
    if ($r) {
        while ($row = mysqli_fetch_assoc($r)) {
            $v = max((float)$row['kec'], 0);
            $kec_last = $v;
            if ($v > $kec_max) $kec_max = $v;
            $kec_sum += $v; $kec_cnt++;
            $b = (int)floor(((int)$row['hh'] * 60 + (int)$row['mm']) / $bm);
            if (!isset($bucket[$b])) $bucket[$b] = [0.0, 0];
            $bucket[$b][0] += $v;
            $bucket[$b][1]++;
        }
        mysqli_free_result($r);
    }
    $kec_avg = $kec_cnt > 0 ? round($kec_sum / $kec_cnt, 1) : 0;

    // Titik grafik: rata-rata per bucket, diletakkan di awal bucket
    $kec_points = [];
    foreach ($bucket as $b => $sv) {
        $kec_points[] = ['x' => round($b * $bm / 60, 4), 'y' => round($sv[0] / $sv[1], 2)];
    }

    // --- Arah angin ---
    $sektor = array_fill(0, 8, 0);
    $arah_last_deg = null; $arah_last_label = '—'; $row_arah = 0;
    $r2 = mysqli_query($conn, "
        SELECT CAST(s2 AS DECIMAL(6,1)) as arah
        FROM {$tbl}
        WHERE idHardware='ArahAngin'
          AND {$range}
        GROUP BY DATE_FORMAT(dateTime,'%Y-%m-%d %H:%i')
        ORDER BY dateTime ASC
    ");
    if ($r2) {
        while ($row = mysqli_fetch_assoc($r2)) {
            $deg = (float)$row['arah'];
            $sektor[(int)(($deg + 22.5) / 45) % 8]++;
            $arah_last_deg = $deg;
            $row_arah++;
        }
        mysqli_free_result($r2);
    }
    if ($arah_last_deg !== null) {
        $arah_last_label = $dirs8[(int)(($arah_last_deg + 22.5) / 45) % 8];
        $arah_last_deg   = round($arah_last_deg, 0);
    }

    return [
        'kec_last'       => $kec_last,
        'kec_max'        => round($kec_max, 1),
        'kec_avg'        => $kec_avg,
        'arah_last_deg'  => $arah_last_deg,
        'arah_last_label'=> $arah_last_label,
        'kec_points'     => $kec_points,
        'sektor'         => $sektor,
        'row_kec'        => $kec_cnt,
        'row_arah'       => $row_arah,
    ];
}

// ── AMBIL DATA SEMUA KEBUN (dengan cache bersama) ─────────────────────
// Berapapun jumlah pengunjung, database hanya di-query maksimal 1x per CACHE_TTL.
function ambilSemuaAngin($conn, $kebun_list, $tgl) {
    $cache_file = sys_get_temp_dir() . '/angin_all_' . $tgl . '.json';
    if (is_file($cache_file) && (time() - filemtime($cache_file)) < CACHE_TTL) {
        $c = json_decode((string)@file_get_contents($cache_file), true);
        if (is_array($c) && isset($c['kebun'])) return $c;
    }
    $data = [];
    foreach ($kebun_list as $id => $cfg) {
        $data[$id] = ambilDataAngin($conn, $cfg['sensor_tbl'], $tgl);
    }
    $out = ['tanggal' => $tgl, 'generated' => date('H:i:s'), 'kebun' => $data];
    // Tulis atomik (tmp lalu rename) agar pengunjung lain tidak membaca file setengah jadi
    $tmp = $cache_file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($out)) !== false) @rename($tmp, $cache_file);
    return $out;
}

// ── ENDPOINT JSON (harus sebelum output HTML) ──────────────────────────
// ?ajax=1          → semua kebun sekaligus (dipakai auto-refresh halaman ini)
// ?api=1&kebun=xx  → satu kebun (tetap ada untuk kompatibilitas)
if (isset($_GET['ajax']) || isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $tgl_req = preg_replace('/[^0-9\-]/', '', $_GET['tanggal'] ?? $today);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_req)) $tgl_req = $today;
    $all = ambilSemuaAngin($conn, $kebun_list, mysqli_real_escape_string($conn, $tgl_req));
    if (isset($_GET['ajax'])) { echo json_encode($all); exit; }
    $kebun_id = preg_replace('/[^a-z]/', '', $_GET['kebun'] ?? '');
    echo isset($all['kebun'][$kebun_id]) ? json_encode($all['kebun'][$kebun_id]) : '{}';
    exit;
}

$all        = ambilSemuaAngin($conn, $kebun_list, $tgl_esc);
$data_kebun = $all['kebun'];
$HARI_ID  = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];
$BULAN_ID = ['','Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$hari_id  = $HARI_ID[(int)date('w')] . ', ' . (int)date('j') . ' ' . $BULAN_ID[(int)date('n')] . ' ' . date('Y');
// Satu format angka: 1 desimal
function ms($v) { return $v === null ? '—' : number_format((float)$v, 1, '.', ''); }
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<meta name="color-scheme" content="light">
<title>Monitor Angin — Semua Kebun</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap">
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<style>
/* ── TOKENS ──────────────────────────────────────────────
   Desain dipoles 15 Des 2026 dengan panduan "unslop" (heydamir, CC BY 4.0), sama dengan index.php:
   permukaan abu netral, oranye hanya untuk kecepatan saat ini, grafik, panah kompas & arah dominan. */
:root{
  --acc:#EA580C; --acc-ink:#C2410C;
  --bg:#F5F5F5; --card:#FFFFFF; --raised:#F4F4F5; --soft:#FAFAFA;
  --text:#171717; --text2:#525252; --muted:#737373;
  --line:rgba(23,23,23,.09);
  --sidebar-w:220px;
  --sb-bg:#141415; --sb-raised:#232325; --sb-line:rgba(237,237,237,.08);
  --sb-txt:#EDEDED; --sb-txt2:#A1A1A6; --sb-muted:#85858B;
  --ease:cubic-bezier(.22,1,.36,1);
  color-scheme:light;
}
*{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);color:var(--text);font-family:'Inter',-apple-system,sans-serif;display:flex;min-height:100vh;-webkit-font-smoothing:antialiased;}
.ico{width:16px;height:16px;flex-shrink:0;fill:none;stroke:currentColor;stroke-width:1.5;stroke-linecap:round;stroke-linejoin:round;}
a:focus-visible{outline:2px solid var(--acc);outline-offset:2px;}

/* ── SIDEBAR (sama dengan index.php) ───────── */
.sidebar{width:var(--sidebar-w);flex-shrink:0;background:var(--sb-bg);display:flex;flex-direction:column;position:fixed;top:0;left:0;bottom:0;z-index:200;overflow-y:auto;}
.sb-brand{padding:20px 20px 16px;border-bottom:1px solid var(--sb-line);display:flex;align-items:flex-start;gap:10px;}
.sb-logo{color:var(--acc);display:flex;padding-top:1px;}
.sb-logo .ico{width:18px;height:18px;}
.sb-title{font-size:14px;font-weight:600;color:var(--sb-txt);line-height:1.3;}
.sb-sub  {font-size:12px;color:var(--sb-muted);margin-top:2px;}
.sb-live{margin:16px 16px 0;display:flex;align-items:center;gap:8px;font-size:12px;color:var(--sb-txt2);}
.dot-live{width:6px;height:6px;border-radius:50%;background:var(--acc);flex-shrink:0;}
.sb-datetime{margin:4px 16px 0;padding-left:14px;}
.sb-date{font-size:12px;color:var(--sb-txt);font-weight:500;}
.sb-time{font-size:12px;color:var(--sb-muted);margin-top:2px;font-variant-numeric:tabular-nums;}
.sb-nav-label{font-size:12px;color:var(--sb-muted);font-weight:500;padding:24px 20px 8px;}
.sb-nav-item{display:flex;align-items:center;gap:10px;height:34px;padding:0 20px;cursor:pointer;transition:background-color .15s var(--ease);border-left:2px solid transparent;text-decoration:none;color:var(--sb-txt2);}
.sb-nav-item:hover{background:var(--sb-raised);}
.sb-nav-item.active{background:var(--sb-raised);border-left-color:var(--acc);color:var(--sb-txt);}
.sb-dot{width:8px;height:8px;border-radius:50%;flex-shrink:0;}
.sb-nav-name{font-size:13px;color:var(--sb-txt);font-weight:500;}
.sb-nav-val{font-size:12px;color:var(--sb-muted);margin-left:auto;font-variant-numeric:tabular-nums;}
.sb-footer{margin-top:auto;padding:16px 20px;border-top:1px solid var(--sb-line);font-size:11px;color:var(--sb-muted);line-height:1.6;}

/* ── MAIN ──────────────────────────────────── */
.main{margin-left:var(--sidebar-w);flex:1;min-width:0;display:flex;flex-direction:column;}
.topbar{background:var(--card);border-bottom:1px solid var(--line);padding:0 28px;height:56px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100;}
.topbar-title{font-size:15px;font-weight:600;color:var(--text);}
.topbar-sub  {font-size:12px;color:var(--muted);margin-top:2px;}
.tb-pill{display:flex;align-items:center;gap:8px;background:var(--raised);border:1px solid var(--line);border-radius:6px;padding:4px 10px;font-size:12px;color:var(--text2);font-variant-numeric:tabular-nums;}

/* ── GRID ──────────────────────────────────── */
.cards-outer{padding:24px 28px 36px;flex:1;}
.cards-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:22px;}
.cards-grid .kebun-card:last-child:nth-child(odd){grid-column:1/-1;max-width:calc(50% - 11px);margin:0 auto;width:100%;}

/* ── CARD ──────────────────────────────────── */
.kebun-card{background:var(--card);border-radius:16px;border:1px solid var(--line);box-shadow:0 1px 2px rgba(0,0,0,.05);overflow:hidden;display:flex;flex-direction:column;}
.card-header{display:flex;align-items:center;justify-content:space-between;padding:14px 18px 13px;border-bottom:1px solid var(--line);background:var(--card);}
.ch-left{display:flex;align-items:center;gap:10px;}
.kebun-dot{width:8px;height:8px;border-radius:50%;background:var(--kebun-color,#ccc);flex-shrink:0;}
.kebun-name{font-size:15px;font-weight:600;color:var(--text);}
.card-body{padding:16px 18px 0;flex:1;}

/* Kecepatan saat ini: satu angka beraksen per kartu */
.kj-hero{display:flex;align-items:flex-end;justify-content:space-between;padding-bottom:14px;border-bottom:1px solid var(--line);margin-bottom:14px;}
.kj-left .kj-lbl{font-size:11px;line-height:11px;font-weight:500;color:var(--muted);margin-bottom:3px;}
.kj-left .kj-val{font-size:clamp(30px,3.8vw,44px);font-weight:600;line-height:1;color:var(--acc);font-variant-numeric:tabular-nums;letter-spacing:-.02em;}
.kj-left .kj-unit{font-size:11px;line-height:13px;color:var(--muted);margin-top:3px;}
.kj-right{text-align:right;}
.kj-sensor{font-family:ui-monospace,Consolas,monospace;font-size:11px;color:var(--muted);}

/* Stat boxes */
.stat-row{display:flex;gap:8px;margin-bottom:14px;}
.stat-box{flex:1;border-radius:8px;padding:8px 6px;text-align:center;background:var(--card);border:1px solid var(--line);}
.stat-box .s-lbl{font-size:11px;line-height:12px;color:var(--muted);font-weight:500;}
.stat-box .s-val{font-size:13px;font-weight:600;margin-top:3px;color:var(--text);font-variant-numeric:tabular-nums;}
.stat-box .s-unit{font-size:10px;font-weight:400;color:var(--muted);}

/* Arah angin: kompas */
.arah-hero{display:flex;align-items:center;gap:16px;background:var(--soft);border:1px solid var(--line);border-radius:12px;padding:14px 16px;margin-bottom:14px;}
.arah-compass{width:56px;height:56px;border-radius:50%;flex-shrink:0;background:var(--card);border:1px solid rgba(23,23,23,.14);display:flex;align-items:center;justify-content:center;position:relative;}
.arah-compass::before{content:'U';position:absolute;top:3px;left:50%;transform:translateX(-50%);font-size:8px;line-height:8px;font-weight:600;color:var(--muted);}
.arah-arrow-big{display:flex;color:var(--acc);transition:transform .4s var(--ease);}
.arah-arrow-big .ico{width:24px;height:24px;stroke-width:2;}
.arah-info{flex:1;}
.arah-deg-big{font-size:22px;font-weight:600;color:var(--text);font-variant-numeric:tabular-nums;line-height:1;}
.arah-label-big{font-size:12px;font-weight:500;color:var(--text2);margin-top:4px;}
.arah-label-full{font-size:11px;color:var(--muted);margin-top:1px;}

/* Chart */
.chart-wrap{position:relative;height:160px;width:100%;margin-bottom:14px;}

/* Histogram arah: abu, arah dominan beraksen */
.histogram-label{font-size:11px;line-height:11px;color:var(--muted);font-weight:500;margin-bottom:8px;}
.histogram-grid{display:grid;grid-template-columns:repeat(8,1fr);gap:4px;margin-bottom:16px;}
.hist-bar-wrap{display:flex;flex-direction:column;align-items:center;gap:2px;}
.hist-bar-outer{width:100%;height:48px;display:flex;align-items:flex-end;justify-content:center;}
.hist-bar{width:60%;border-radius:3px 3px 0 0;background:#D4D4D4;min-height:2px;transition:height .3s var(--ease),background-color .3s var(--ease);}
.hist-bar.dominan{background:var(--acc);}
.hist-dir{font-size:10px;line-height:12px;font-weight:500;color:var(--text2);}
.hist-cnt{font-size:9px;line-height:11px;color:var(--muted);font-variant-numeric:tabular-nums;}

/* Card footer */
.card-footer{border-top:1px solid var(--line);padding:10px 18px;display:flex;align-items:center;justify-content:space-between;background:var(--card);}
.last-update{font-size:11px;color:var(--muted);font-variant-numeric:tabular-nums;}
.btn-detail{font-size:12px;font-weight:500;color:var(--text);background:var(--card);border:1px solid rgba(23,23,23,.16);border-radius:8px;padding:4px 12px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:4px;transition:background-color .15s var(--ease),border-color .15s var(--ease);}
.btn-detail:hover{background:var(--raised);border-color:rgba(23,23,23,.24);}
.btn-detail svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-width:1.5;stroke-linecap:round;stroke-linejoin:round;color:var(--muted);}
.btn-detail.belum{color:var(--muted);cursor:default;border-style:dashed;}
.btn-detail.belum:hover{background:var(--card);}

.page-footer{text-align:center;padding:16px;font-size:11px;color:var(--muted);border-top:1px solid var(--line);font-variant-numeric:tabular-nums;}

/* ── RESPONSIVE ────────────────────────────── */
@media(max-width:960px){
  .sidebar{width:64px;}
  .sb-title,.sb-sub,.sb-live,.sb-datetime,.sb-nav-label,.sb-nav-name,.sb-nav-val,.sb-footer{display:none;}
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
  .histogram-grid{grid-template-columns:repeat(4,1fr);}
}
</style>
</head>
<body>

<!-- SIDEBAR -->
<aside class="sidebar">
  <div class="sb-brand">
    <div class="sb-logo"><svg class="ico" viewBox="0 0 24 24"><path d="M17.7 7.7a2.5 2.5 0 1 1 1.8 4.3H2M9.6 4.6A2 2 0 1 1 11 8H2M12.6 19.4A2 2 0 1 0 14 16H2"/></svg></div>
    <div>
      <div class="sb-title">Angin</div>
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
<?php foreach ($kebun_list as $id => $cfg):
    $d = $data_kebun[$id];
    $kec_sb = $d['kec_last'] !== null ? ms($d['kec_last']).' m/s' : '—';
?>
  <a class="sb-nav-item" href="#card-<?= $id ?>">
    <span class="sb-dot" style="background:<?= $cfg['warna'] ?>"></span>
    <span class="sb-nav-name"><?= $cfg['label'] ?></span>
    <span class="sb-nav-val" id="sb-kec-<?= $id ?>"><?= $kec_sb ?></span>
  </a>
<?php endforeach; ?>

  <div class="sb-nav-label">Halaman</div>
  <a class="sb-nav-item" href="index.php">
    <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
    <span class="sb-nav-name">Radiasi matahari</span>
  </a>
  <a class="sb-nav-item active" href="dashboard-angin-all.php">
    <svg class="ico" viewBox="0 0 24 24"><path d="M17.7 7.7a2.5 2.5 0 1 1 1.8 4.3H2M9.6 4.6A2 2 0 1 1 11 8H2M12.6 19.4A2 2 0 1 0 14 16H2"/></svg>
    <span class="sb-nav-name">Angin</span>
  </a>

  <div class="sb-footer">
    Dimuat <?= date('H:i:s') ?>
  </div>
</aside>

<!-- MAIN -->
<div class="main">
  <div class="topbar">
    <div>
      <div class="topbar-title">Kecepatan &amp; arah angin hari ini</div>
      <div class="topbar-sub"><?= $hari_id ?></div>
    </div>
    <div class="topbar-right" style="display:flex;align-items:center;gap:8px;">
      <div class="tb-pill">
        <span class="dot-live"></span>
        <span id="globalStatus">Diperbarui <?= date('H:i') ?></span>
      </div>
    </div>
  </div>

  <div class="cards-outer">
  <div class="cards-grid">
<?php
$dir_names = ['Utara','Timur Laut','Timur','Tenggara','Selatan','Barat Daya','Barat','Barat Laut'];
$arrows8   = ['↑','↗','→','↘','↓','↙','←','↖'];

foreach ($kebun_list as $id => $cfg):
    $d     = $data_kebun[$id];
    $warna = $cfg['warna'];

    $arah_idx   = $d['arah_last_deg'] !== null ? (int)(($d['arah_last_deg'] + 22.5) / 45) % 8 : -1;
    $dir_full   = $arah_idx >= 0 ? $dir_names[$arah_idx] : '—';
    $rot_deg    = $d['arah_last_deg'] ?? 0; // rotasi panah ↑ sesuai derajat
?>
<div class="kebun-card" id="card-<?= $id ?>" style="--kebun-color:<?= $warna ?>">
  <div class="card-header">
    <div class="ch-left">
      <span class="kebun-dot"></span>
      <span class="kebun-name"><?= $cfg['label'] ?></span>
    </div>
  </div>
  <div class="card-body">

    <!-- Hero kecepatan -->
    <div class="kj-hero">
      <div class="kj-left">
        <div class="kj-lbl">Kecepatan angin saat ini</div>
        <div class="kj-val" id="kec-cur-<?= $id ?>"><?= ms($d['kec_last']) ?></div>
        <div class="kj-unit">m/s</div>
      </div>
      <div class="kj-right">
        <span class="kj-sensor" title="Sensor yang dipakai">KecAngin · ArahAngin</span>
      </div>
    </div>

    <!-- Stat max & avg -->
    <div class="stat-row">
      <div class="stat-box">
        <div class="s-lbl">Tertinggi</div>
        <div class="s-val" id="kec-max-<?= $id ?>"><?= ms($d['kec_max']) ?><span class="s-unit"> m/s</span></div>
      </div>
      <div class="stat-box">
        <div class="s-lbl">Rata-rata</div>
        <div class="s-val" id="kec-avg-<?= $id ?>"><?= ms($d['kec_avg']) ?><span class="s-unit"> m/s</span></div>
      </div>
      <div class="stat-box">
        <div class="s-lbl">Data</div>
        <div class="s-val" id="kec-cnt-<?= $id ?>"><?= $d['row_kec'] ?><span class="s-unit"> baris</span></div>
      </div>
    </div>

    <!-- Arah angin -->
    <div class="arah-hero">
      <div class="arah-compass">
        <span class="arah-arrow-big" id="arrow-<?= $id ?>" style="transform:rotate(<?= $rot_deg ?>deg)"><svg class="ico" viewBox="0 0 24 24"><path d="M12 20V4M6 10l6-6 6 6"/></svg></span>
      </div>
      <div class="arah-info">
        <div class="arah-deg-big" id="arah-deg-<?= $id ?>"><?= $d['arah_last_deg'] !== null ? $d['arah_last_deg'].'°' : '—' ?></div>
        <div class="arah-label-big" id="arah-lbl-<?= $id ?>"><?= $d['arah_last_label'] ?></div>
        <div class="arah-label-full" id="arah-full-<?= $id ?>"><?= $dir_full ?></div>
      </div>
    </div>

    <!-- Chart kecepatan -->
    <div class="chart-wrap">
      <canvas id="chart-<?= $id ?>"></canvas>
    </div>

    <!-- Histogram arah -->
    <div class="histogram-label">Sebaran arah angin hari ini (jumlah menit)</div>
    <div class="histogram-grid" id="hist-<?= $id ?>">
<?php
$max_s = max(array_merge($d['sektor'], [1]));
$dom_s = array_sum($d['sektor']) > 0 ? array_search(max($d['sektor']), $d['sektor']) : -1;
$dirs8 = ['U','TL','T','TG','S','BD','B','BL'];
foreach ($d['sektor'] as $si => $cnt):
    $pct = round($cnt / $max_s * 100);
?>
      <div class="hist-bar-wrap">
        <div class="hist-bar-outer">
          <div class="hist-bar<?= $si === $dom_s ? ' dominan' : '' ?>" id="hbar-<?= $id ?>-<?= $si ?>" style="height:<?= max($pct,2) ?>%"></div>
        </div>
        <div class="hist-dir"><?= $dirs8[$si] ?></div>
        <div class="hist-cnt" id="hcnt-<?= $id ?>-<?= $si ?>"><?= $cnt ?></div>
      </div>
<?php endforeach; ?>
    </div>

  </div>
  <div class="card-footer">
    <span class="last-update" id="upd-<?= $id ?>">Diperbarui <?= date('H:i:s') ?></span>
<?php if (!empty($cfg['detail_page'])): ?>
    <a class="btn-detail" href="<?= $cfg['detail_page'] ?>">
      Detail
      <svg viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
    </a>
<?php else: ?>
    <span class="btn-detail belum" title="Halaman detail angin belum tersedia">Detail belum ada</span>
<?php endif; ?>
  </div>
</div>

<?php endforeach; ?>
  </div><!-- .cards-grid -->
  </div><!-- .cards-outer -->

  <div class="page-footer">
    Monitor angin &nbsp;·&nbsp; <?= date('d/m/Y H:i') ?>
  </div>
</div><!-- .main -->

<?php
$init_kec = [];
foreach ($data_kebun as $id => $d) $init_kec[$id] = $d['kec_points'];
?>
<script>
(function(){
  var REFRESH_MS = <?= REFRESH_SEC * 1000 ?>;
  var TODAY      = <?= json_encode($today) ?>;
  var IDS        = <?= json_encode(array_keys($kebun_list)) ?>;
  var INIT_KEC   = <?= json_encode($init_kec) ?>;

  var DIRS8     = ['U','TL','T','TG','S','BD','B','BL'];
  var DIRS_FULL = ['Utara','Timur Laut','Timur','Tenggara','Selatan','Barat Daya','Barat','Barat Laut'];
  var ARROWS8   = ['↑','↗','→','↘','↓','↙','←','↖'];
  var UNIT      = '<span class="s-unit"> m/s</span>';
  function f1(v){ return Number(v).toFixed(1); }

  // ── Grafik (satu definisi untuk semua kartu) ──────────────
  var OPTS = {
    responsive:true, maintainAspectRatio:false, animation:false, parsing:false, normalized:true,
    plugins:{
      legend:{display:false},
      tooltip:{
        mode:'index', intersect:false,
        callbacks:{
          title:function(items){
            if (!items.length) return '';
            var xv=items[0].parsed.x, hh=Math.floor(xv), mm=Math.round((xv-hh)*60);
            return (hh<10?'0':'')+hh+':'+(mm<10?'0':'')+mm;
          },
          label:function(c){ return c.parsed.y!==null ? c.parsed.y.toFixed(1)+' m/s' : null; }
        }
      }
    },
    scales:{
      x:{type:'linear',min:0,max:24,
        ticks:{font:{size:9,family:'Inter'},color:'#737373',stepSize:4,callback:function(v){return(v<10?'0':'')+v+':00';}},
        grid:{color:'rgba(23,23,23,0.05)'}, border:{display:false}
      },
      y:{min:0,
        ticks:{font:{size:9,family:'Inter'},color:'#737373',callback:function(v){return v;}},
        grid:{color:'rgba(23,23,23,0.05)'}, border:{display:false}
      }
    }
  };
  var charts = {};
  function renderChart(id, pts) {
    var ch = charts[id];
    if (!ch) {
      var c = document.getElementById('chart-'+id);
      if (!c) return;
      charts[id] = new Chart(c, {
        type:'line',
        data:{datasets:[{
          data: pts, borderColor:'#EA580C', backgroundColor:'rgba(234,88,12,0.08)',
          fill:true, tension:0.3, pointRadius:0, borderWidth:1.5, spanGaps:true
        }]},
        options: OPTS
      });
    } else {
      ch.data.datasets[0].data = pts;
      ch.update('none');
    }
  }

  // ── Update tampilan kartu ─────────────────────────────────
  function el(id){ return document.getElementById(id); }

  function updateHistogram(id, sektor) {
    var maxS = Math.max.apply(null, sektor.concat([1]));
    var total = sektor.reduce(function(a,b){ return a+b; }, 0);
    var dom = total > 0 ? sektor.indexOf(Math.max.apply(null, sektor)) : -1;
    sektor.forEach(function(cnt, i) {
      var bar = el('hbar-'+id+'-'+i), lbl = el('hcnt-'+id+'-'+i);
      if (bar) { bar.style.height = Math.max(Math.round(cnt/maxS*100), 2)+'%'; bar.classList.toggle('dominan', i === dom); }
      if (lbl) lbl.textContent = cnt;
    });
  }

  function updateCard(id, d) {
    var e;
    if (d.kec_last !== null && (e = el('kec-cur-'+id))) e.textContent = f1(d.kec_last);
    if ((e = el('kec-max-'+id))) e.innerHTML = f1(d.kec_max) + UNIT;
    if ((e = el('kec-avg-'+id))) e.innerHTML = f1(d.kec_avg) + UNIT;
    if ((e = el('kec-cnt-'+id))) e.innerHTML = d.row_kec + '<span class="s-unit"> baris</span>';
    if (d.kec_last !== null && (e = el('sb-kec-'+id))) e.textContent = f1(d.kec_last) + ' m/s';

    if (d.arah_last_deg !== null) {
      var idx = Math.floor((d.arah_last_deg + 22.5) / 45) % 8;
      if ((e = el('arrow-'+id)))     e.style.transform = 'rotate('+d.arah_last_deg+'deg)';
      if ((e = el('arah-deg-'+id)))  e.textContent = d.arah_last_deg + '°';
      if ((e = el('arah-lbl-'+id)))  e.textContent = DIRS8[idx];
      if ((e = el('arah-full-'+id))) e.textContent = DIRS_FULL[idx];
    }
    if (d.kec_points) renderChart(id, d.kec_points);
    if (d.sektor)     updateHistogram(id, d.sektor);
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
      .then(function(r){ if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function(res){
        if (!res || !res.kebun) return;
        IDS.forEach(function(id){ if (res.kebun[id]) updateCard(id, res.kebun[id]); });
        var t = new Date().toLocaleTimeString('id-ID');
        IDS.forEach(function(id){ var u = el('upd-'+id); if (u) u.textContent = 'Diperbarui '+t; });
        if (statusEl) statusEl.textContent = 'Diperbarui '+t.slice(0,5);
      })
      .catch(function(){ if (statusEl) statusEl.textContent = 'Gagal memuat, mencoba lagi…'; })
      .then(function(){ busy = false; lastFetch = Date.now(); });
  }

  // Render awal dari data PHP (tanpa request tambahan; histogram sudah dirender PHP)
  IDS.forEach(function(id){ if (INIT_KEC[id]) renderChart(id, INIT_KEC[id]); });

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