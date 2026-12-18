<?php
require_once __DIR__ . '/matahari_lib.php';
ini_set('display_errors', 0);   // jangan tampilkan error ke pengunjung
ini_set('log_errors', 1);
error_reporting(E_ALL);

// Kebun dipilih lewat ?kebun=... (hanya yang terdaftar di config_matahari.php)
$kebun_id = isset($_GET['kebun']) ? $_GET['kebun'] : (defined('KEBUN_LOKAL') ? KEBUN_LOKAL[0] : 'dokan');
if (!kebunValid($kebun_id)) {
    http_response_code(404);
    exit('Kebun tidak dikenal. Pilihan: ' . htmlspecialchars(implode(', ', array_filter(array_keys(KEBUN), 'kebunValid'))));
}
require_once __DIR__ . '/db.php';

$kebun_label = labelKebun($kebun_id) . (defined('LABEL_SENSOR') ? ' — ' . LABEL_SENSOR : '');
$today       = date('Y-m-d');

// ── Data hari ini (sensor dipilih otomatis per tanggal) ───────────────
$detail_today = detailHari($conn, $kebun_id, $today);
$hw_today     = $detail_today['hardware'];
$harian       = $detail_today['harian'];
$radiasi      = $detail_today['radiasi'];

// ── Statistik (rata-rata hanya jam terang 06:00–19:00) ────────────────
$last_h = null; $avg_h = 0;
if (count($radiasi) > 0) {
    $last_h = end($radiasi)['h_wm2'];
    $valid  = array_column(array_filter($radiasi, function ($r) { return $r['jam'] < '19:00'; }), 'h_wm2');
    $avg_h  = count($valid) ? round(array_sum($valid) / count($valid), 1) : 0;
}

// ── Riwayat diagram batang (sensor per periode, lihat config) ─────────
$data_riwayat = riwayatHarian($conn, $kebun_id, RIWAYAT_DARI, $today);

// Warna per sensor: sensor terbaru oranye, sensor lama abu-abu
$sensor_list = daftarSensor($kebun_id);
$warna_hw    = array();
$palet_lama  = array('rgba(122,113,99,0.55)', 'rgba(76,140,92,0.6)', 'rgba(59,130,246,0.5)');
foreach (array_reverse($sensor_list) as $i => $s) {
    if (!isset($warna_hw[$s['hw']])) $warna_hw[$s['hw']] = $i === 0 ? 'rgba(217,123,41,0.85)' : $palet_lama[($i - 1) % 3];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>Monitor Radiasi — <?= $kebun_label ?></title>
<script src="<?= defined('URL_ASET') ? URL_ASET : 'assets/' ?>chart.umd.min.js"></script><!-- lokal: tetap jalan saat offline -->
<style>
  :root {
    --bg: #FAF6EE; --card: #FFFFFF; --text: #2B2620; --muted: #7A7163;
    --accent: #D97B29; --accent-dark: #B8611A; --line: #E8DFCB; --good: #4C8C5C;
  }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { background: var(--bg); color: var(--text);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    padding: 16px 20px; max-width: 1200px; margin: 0 auto; }
  @media (max-width:600px) { body { padding: 10px 12px; } }
  header { margin-bottom: 16px; text-align: center; }
  header h1 { font-size: clamp(20px,5vw,30px); font-weight: 800; }
  header p { color: var(--muted); font-size: 14px; margin-top: 2px; }
  .status-row { display:flex; justify-content:center; align-items:center; gap:8px; margin-top:10px; font-size:13px; color:var(--muted); }
  .dot { width:8px; height:8px; border-radius:50%; background:var(--good); display:inline-block; }
  .dot.offline { background:#C44; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:16px; padding:24px; margin-bottom:16px; }
  @media (max-width:480px) { .card { padding:14px; border-radius:12px; } }
  .main-total { text-align:center; padding:10px 0 18px; }
  .main-total .label { font-size:14px; color:var(--muted); font-weight:600; text-transform:uppercase; letter-spacing:.04em; }
  .main-total .value { font-size:clamp(36px,8vw,64px); font-weight:800; color:var(--accent-dark); line-height:1.1; margin-top:6px; }
  .main-total .unit { font-size:16px; color:var(--muted); margin-top:2px; }
  .sub-row { display:flex; gap:12px; justify-content:center; margin-bottom:16px; flex-wrap:wrap; }
  .sub-box { background:#FFF8EC; border:1px solid var(--line); border-radius:12px; padding:12px 20px; text-align:center; min-width:120px; flex:1; }
  .sub-box .s-label { font-size:11px; color:var(--muted); text-transform:uppercase; letter-spacing:.5px; }
  .sub-box .s-value { font-size:20px; font-weight:700; margin-top:4px; }
  @media (max-width:480px) { .sub-box .s-value { font-size:16px; } .sub-box { padding:10px 12px; min-width:80px; } }
  .btn-wide { display:block; width:100%; background:var(--accent); color:white; border:none; padding:14px; border-radius:12px; font-size:15px; font-weight:700; cursor:pointer; margin-top:4px; }
  .btn-wide:hover { background:var(--accent-dark); }
  .btn-wide.secondary { background:white; color:var(--accent-dark); border:2px solid var(--accent); }
  .hint { font-size:12px; color:var(--muted); margin-top:10px; text-align:center; }
  .legend-row { display:flex; gap:16px; justify-content:center; margin-top:8px; }
  .legend-row span { font-size:11px; color:var(--muted); display:flex; align-items:center; gap:5px; }
  .leg-dot { width:10px; height:10px; border-radius:2px; display:inline-block; }
  .jeda-info { font-size:11px; color:var(--muted); text-align:center; margin-top:6px; line-height:1.45; }
  .loading-wrap { text-align:center; padding:32px; color:var(--muted); font-size:13px; }
  .spinner { width:28px; height:28px; border:3px solid var(--line); border-top-color:var(--accent); border-radius:50%; animation:spin .8s linear infinite; margin:0 auto 10px; }
  @keyframes spin { to { transform:rotate(360deg); } }
  footer { text-align:center; color:var(--muted); font-size:12px; padding:16px 0; }

  /* Date picker */
  .date-picker-wrap { display:flex; align-items:center; gap:6px; justify-content:center; margin-top:10px; flex-wrap:wrap; }
  .date-picker-wrap input[type=date] { background:var(--bg); border:1.5px solid var(--line); border-radius:10px; padding:6px 10px; font-size:13px; font-family:inherit; color:var(--text); cursor:pointer; outline:none; }
  .date-picker-wrap input[type=date]:focus { border-color:var(--accent); }
  .btn-today { background:none; border:1.5px solid var(--line); border-radius:10px; padding:6px 12px; font-size:12px; color:var(--muted); cursor:pointer; font-family:inherit; }
  .btn-today:hover { border-color:var(--accent); color:var(--accent); }

  /* Layout swap */
  .page-wrap { display:flex; flex-direction:column; }
  .page-wrap.bar-mode #mainCard { order:2; }
  .page-wrap.bar-mode #btn3Bulan { order:1; }
  .page-wrap.bar-mode #monthlySection { order:0; }
  .page-wrap.bar-mode #barSwapBtn { display:flex; }
  #barSwapBtn { display:none; align-items:center; gap:6px; background:none; border:none; color:var(--accent-dark); font-size:13px; font-weight:700; cursor:pointer; padding:0 0 12px; }
  #barSwapBtn:hover { color:var(--accent); }

  /* Scrollable bar */
  .bar-scroll-wrap { overflow-x:auto; overflow-y:hidden; -webkit-overflow-scrolling:touch; cursor:grab; padding-bottom:6px; }
  .bar-scroll-wrap:active { cursor:grabbing; }
  .bar-scroll-wrap::-webkit-scrollbar { height:4px; }
  .bar-scroll-wrap::-webkit-scrollbar-track { background:var(--line); border-radius:4px; }
  .bar-scroll-wrap::-webkit-scrollbar-thumb { background:var(--accent); border-radius:4px; }

  /* Counter penyiraman */
  .counter-grid { display:grid; grid-template-columns:repeat(3,1fr); gap:10px; margin-top:16px; }
  @media(max-width:600px){ .counter-grid { grid-template-columns:repeat(2,1fr); } }
  .counter-card { background:#FFF8EC; border:1.5px solid var(--line); border-radius:12px; padding:12px; text-align:center; transition:border-color .2s; }
  .counter-card.active { border-color:var(--accent); background:#FFF3E0; }
  .counter-card.done   { border-color:var(--good); }
  .counter-card .c-label { font-size:10px; color:var(--muted); text-transform:uppercase; letter-spacing:.5px; font-weight:600; }
  .counter-card .c-waktu { font-size:10px; color:var(--muted); margin-bottom:6px; }
  .counter-card .c-value { font-size:20px; font-weight:800; color:var(--text); }
  .counter-card .c-unit  { font-size:10px; color:var(--muted); }
  .counter-card.done   .c-value { color:var(--good); }
  .counter-card.active .c-value { color:var(--accent-dark); }
</style>
</head>
<body>
<div class="page-wrap" id="pageWrap">

<header>
  <h1>☀️ Monitor Radiasi Matahari</h1>
  <p>Kebun <?= $kebun_label ?></p>
<?php if (defined('CATATAN_SENSOR')): ?>
  <p style="font-size:12px"><?= htmlspecialchars(CATATAN_SENSOR) ?></p>
<?php endif; ?>
  <div class="status-row">
    <span class="dot" id="statusDot"></span>
    <span id="statusText">Memuat data...</span>
  </div>
</header>

<!-- CARD UTAMA -->
<div class="card" id="mainCard">
  <button id="barSwapBtn" onclick="tutupDetailGrafik()">&#8592; Kembali ke Hari Ini</button>

  <div class="main-total">
    <div class="label" id="totalLabel">Total Hari Ini (<?= date('d M Y') ?>)</div>
    <div class="value" id="todayTotal"><?= $harian ? number_format($harian['total_kJ_hitam'],2,',','.') : '—' ?></div>
    <div class="unit">kJ &nbsp;<span style="font-size:11px;color:var(--good);font-weight:600" id="rtLabel">● Real-time</span></div>
    <div style="font-size:11px;color:var(--muted);margin-top:4px" id="lastUpdate">Update: <?= date('H:i:s') ?></div>
    <div style="font-size:11px;color:var(--muted);margin-top:2px">Sensor: <b id="hwLabel"><?= htmlspecialchars((string)$hw_today) ?></b></div>
  </div>

  <div class="sub-row">
    <div class="sub-box">
      <div class="s-label">Saat Ini</div>
      <div class="s-value" id="currentValue"><?= $last_h !== null ? $last_h : '—' ?> W/m²</div>
    </div>
    <div class="sub-box">
      <div class="s-label">Tertinggi</div>
      <div class="s-value" id="todayMax"><?= $harian ? $harian['max_hitam'] : '—' ?> W/m²</div>
    </div>
    <div class="sub-box">
      <div class="s-label">Rata-rata</div>
      <div class="s-value" id="todayAvg"><?= $avg_h ?> W/m²</div>
    </div>
  </div>

  <!-- Grafik kumulatif -->
  <div style="position:relative;height:min(420px,55vw);width:100%">
    <canvas id="todayChart"></canvas>
  </div>
  <div class="legend-row">
    <span><i class="leg-dot" style="background:#D97B29"></i> Kumulatif kJ</span>
  </div>
  <div class="jeda-info" id="jedaInfo" style="display:none"></div>

  <!-- Counter Penyiraman -->
  <div class="counter-grid" id="counterGrid">
    <div class="counter-card" id="c1"><div class="c-label">Sesi 1</div><div class="c-waktu">06:30 – 08:30</div><div class="c-value" id="cv1">—</div><div class="c-unit">kJ</div></div>
    <div class="counter-card" id="c2"><div class="c-label">Sesi 2</div><div class="c-waktu">08:30 – 10:30</div><div class="c-value" id="cv2">—</div><div class="c-unit">kJ</div></div>
    <div class="counter-card" id="c3"><div class="c-label">Sesi 3</div><div class="c-waktu">10:30 – 12:30</div><div class="c-value" id="cv3">—</div><div class="c-unit">kJ</div></div>
    <div class="counter-card" id="c4"><div class="c-label">Sesi 4</div><div class="c-waktu">12:30 – 14:30</div><div class="c-value" id="cv4">—</div><div class="c-unit">kJ</div></div>
    <div class="counter-card" id="c5"><div class="c-label">Sesi 5</div><div class="c-waktu">14:30 – 16:30</div><div class="c-value" id="cv5">—</div><div class="c-unit">kJ</div></div>
    <div class="counter-card" id="c6"><div class="c-label">Sesi 6</div><div class="c-waktu">16:30 – 18:30</div><div class="c-value" id="cv6">—</div><div class="c-unit">kJ</div></div>
  </div>

  <!-- Date picker — auto trigger -->
  <div class="date-picker-wrap">
    <input type="date" id="datePicker" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" onchange="pilihTanggal()">
    <button class="btn-today" onclick="kembaliHariIni()">Hari Ini</button>
  </div>
  <p class="hint" id="hintText">Grafik diperbarui otomatis setiap 30 detik.</p>
</div>

<!-- TOMBOL 3 BULAN -->
<button class="btn-wide secondary" id="btn3Bulan" onclick="toggleBulanan()">📊 Lihat Seluruh Riwayat</button>

<!-- GRAFIK 3 BULAN -->
<div class="card" id="monthlySection" style="display:none">
  <div class="section-title" style="font-size:16px;font-weight:700;text-align:center;margin-bottom:10px">Total Harian — Seluruh Riwayat</div>
  <div id="monthlyLoading" class="loading-wrap"><div class="spinner"></div>Memuat data...</div>
  <div id="monthlyChartWrap" style="display:none">
    <div class="bar-scroll-wrap" id="barScrollWrap">
      <div id="barInner" style="position:relative;">
        <canvas id="monthlyChart"></canvas>
      </div>
    </div>
  </div>
  <div class="legend-row" id="barLegend" style="display:none">
    <?php foreach (array_reverse($sensor_list) as $s): ?>
    <span><i class="leg-dot" style="background:<?= $warna_hw[$s['hw']] ?>"></i> <?= htmlspecialchars($s['hw']) ?><?= $s['mulai'] > '2000-01-01' ? ' (mulai ' . date('d M Y', strtotime($s['mulai'])) . ')' : '' ?></span>
    <?php endforeach; ?>
  </div>
  <p class="hint" id="barHint" style="display:none">← Geser untuk scroll · Klik batang untuk detail hari itu</p>
</div>

<footer>GreenSense · Kebun <?= $kebun_label ?> · Monitor Radiasi Matahari</footer>
</div>

<script>
const KEBUN       = <?= json_encode($kebun_id) ?>;
const API         = <?= json_encode(defined('API_HALAMAN') ? API_HALAMAN : 'api_matahari.php') ?>;
const INIT_TODAY  = <?= json_encode($radiasi) ?>;
const INIT_HARIAN = <?= json_encode($harian) ?>;
const INIT_90HARI = <?= json_encode($data_riwayat) ?>;
const RIWAYAT_DARI = '<?= RIWAYAT_DARI ?>';
const WARNA_HW    = <?= json_encode($warna_hw) ?>;
const REFRESH     = 30000;

// Waktu selalu mengikuti WIB (Asia/Jakarta), bukan UTC / zona browser
function waktuWIB() {
    var p = {};
    new Intl.DateTimeFormat('en-GB', { timeZone:'Asia/Jakarta', year:'numeric', month:'2-digit', day:'2-digit',
        hour:'2-digit', minute:'2-digit', second:'2-digit', hourCycle:'h23' })
        .formatToParts(new Date()).forEach(function(x) { p[x.type] = x.value; });
    return { tanggal: p.year + '-' + p.month + '-' + p.day,
             detik: parseInt(p.hour)*3600 + parseInt(p.minute)*60 + parseInt(p.second) };
}
const TODAY       = '<?= $today ?>';
const JEDA_DETIK  = <?= (int)JEDA_DETIK ?>;   // jeda > ini = data kosong (sama dengan matahari_lib.php)

// Energi satu interval: sama dengan energiInterval() di matahari_lib.php
function energiInterval(wPrev, w, iv) {
    if (iv <= 0 || iv > 3600) return 0;
    if (iv > JEDA_DETIK) return (wPrev + w) / 2 * iv / 1000;
    return w * iv / 1000;
}

let todayChart    = null;
let jedaAktif     = [];   // data kosong di grafik hari terpilih (dibaca plugin jedaBand)
let monthlyChart  = null;
let monthlyLoaded = false;
let bulananData   = [];
let bulananTampil = false;
let todayRadiasi  = [];
let autoTimer     = null;

// ── FORMAT ────────────────────────────────────────────────────────────
function fmt(n) {
    if (n === null || n === undefined) return '—';
    return parseFloat(n).toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2});
}
function fmtTgl(d) {
    return new Date(d + 'T00:00:00').toLocaleDateString('id-ID', {weekday:'long', day:'numeric', month:'long', year:'numeric'});
}

// ── COUNTER PENYIRAMAN ───────────────────────────────────────────────
var SESI = [
    { id:1, mulai:'06:30', sampai:'08:30' },
    { id:2, mulai:'08:30', sampai:'10:30' },
    { id:3, mulai:'10:30', sampai:'12:30' },
    { id:4, mulai:'12:30', sampai:'14:30' },
    { id:5, mulai:'14:30', sampai:'16:30' },
    { id:6, mulai:'16:30', sampai:'18:30' },
];

function detik(jam) {
    var p = jam.split(':');
    return parseInt(p[0])*3600 + parseInt(p[1])*60;
}

function hitungCounter(radiasi) {
    var wib    = waktuWIB();
    var nowDet = wib.detik;
    var isToday = document.getElementById('datePicker').value === wib.tanggal;

    var totals = [0,0,0,0,0,0];
    var prevT  = [null,null,null,null,null,null];
    var prevW  = [null,null,null,null,null,null];
    var batas  = [
        [detik('06:30'), detik('08:30')],
        [detik('08:30'), detik('10:30')],
        [detik('10:30'), detik('12:30')],
        [detik('12:30'), detik('14:30')],
        [detik('14:30'), detik('16:30')],
        [detik('16:30'), detik('18:30')],
    ];

    radiasi.forEach(function(r) {
        var pts  = r.jam.split(':');
        var rDet = parseInt(pts[0])*3600 + parseInt(pts[1])*60;
        var wm2  = r.h_wm2;
        for (var i = 0; i < 6; i++) {
            if (rDet >= batas[i][0] && rDet <= batas[i][1]) {
                if (wm2 !== null && prevT[i] !== null && prevW[i] !== null) {
                    totals[i] += energiInterval(prevW[i], wm2, rDet - prevT[i]);
                }
                if (wm2 !== null) { prevW[i] = wm2; prevT[i] = rDet; }
                else if (prevT[i] === null) prevT[i] = rDet;
            }
        }
    });

    for (var j = 0; j < 6; j++) {
        var el   = document.getElementById('cv' + (j+1));
        var card = document.getElementById('c'  + (j+1));
        if (!el || !card) continue;
        el.textContent = totals[j] > 0 ? totals[j].toFixed(1) : '0';
        card.classList.remove('active','done');
        if (!isToday) {
            card.classList.add('done');
        } else if (nowDet >= batas[j][1]) {
            card.classList.add('done');
        } else if (nowDet >= batas[j][0]) {
            card.classList.add('active');
        }
    }
}

// ── DATA KOSONG ───────────────────────────────────────────────────────
function jamDari(det) {
    var hh = Math.floor(det / 3600), mm = Math.floor((det % 3600) / 60);
    return (hh<10?'0':'')+hh+':'+(mm<10?'0':'')+mm;
}
// Keterangan di bawah grafik, mis. "Data kosong: 09:51–10:22 (31 mnt). Total di jam itu perkiraan."
function tampilJeda(jeda) {
    var el = document.getElementById('jedaInfo');
    if (!el) return;
    if (!jeda.length) { el.style.display = 'none'; el.textContent = ''; return; }
    var total = 0;
    var teks = jeda.map(function(j) { total += j.menit; return j.mulai + '–' + j.sampai + ' (' + j.menit + ' mnt)'; });
    el.textContent = 'Data kosong ' + (jeda.length > 1 ? total + ' mnt: ' : '') + teks.join(', ') +
        '. Biasanya karena listrik padam. Total di jam itu dihitung perkiraan (garis putus-putus).';
    el.style.display = '';
}

// ── RENDER GRAFIK KUMULATIF ───────────────────────────────────────────
function renderChart(radiasi) {
    // 1. Hitung kumulatif dari data radiasi (interval aktual)
    var kumArr = []; var kumTotal = 0;
    var pT = null; var pW = null;
    var jeda = [];   // data kosong: { a, b (detik), va, vb (kJ), mulai, sampai, menit }
    for (var i = 0; i < radiasi.length; i++) {
        var wm2 = radiasi[i].h_wm2;
        var pts = radiasi[i].jam.split(':');
        var det = parseInt(pts[0])*3600 + parseInt(pts[1])*60;
        var kumSebelum = kumTotal;
        if (wm2 !== null && pT !== null && pW !== null) {
            kumTotal += energiInterval(pW, wm2, det - pT);
            if (det - pT > JEDA_DETIK) {
                jeda.push({ a: pT, b: det, va: parseFloat(kumSebelum.toFixed(2)), vb: parseFloat(kumTotal.toFixed(2)),
                            mulai: jamDari(pT), sampai: radiasi[i].jam, menit: Math.round((det - pT) / 60) });
            }
        }
        kumArr.push({ det: det, val: parseFloat(kumTotal.toFixed(2)) });
        if (wm2 !== null) { pW = wm2; pT = det; }
        else if (pT === null) pT = det;
    }

    // 2. Buat titik anchor tetap: 06:00 dan 19:00, lalu gabung dengan titik data asli
    var anchorStart = 6 * 3600;
    var anchorEnd   = 19 * 3600;
    var firstDataDet = kumArr.length > 0 ? kumArr[0].det : -1;
    var lastDataDet  = kumArr.length > 0 ? kumArr[kumArr.length - 1].det : -1;

    var points = []; // { det, val } gabungan anchor + data asli
    points.push({ det: anchorStart, val: 0 }); // selalu mulai 0 di jam 06:00

    if (kumArr.length > 0) {
        // Titik tepat sebelum data pertama -> tetap 0 (biar garis datar dulu)
        if (firstDataDet > anchorStart) {
            points.push({ det: firstDataDet - 1, val: 0 });
        }
        // Semua titik data asli; di data kosong garis diputus (null)
        for (var i = 0; i < kumArr.length; i++) {
            if (i > 0 && kumArr[i].det - kumArr[i-1].det > JEDA_DETIK) {
                points.push({ det: (kumArr[i].det + kumArr[i-1].det) / 2, val: null });
            }
            points.push({ det: kumArr[i].det, val: kumArr[i].val });
        }
        // Setelah data terakhir -> putus (null), titik penanda saja
        if (lastDataDet < anchorEnd) {
            points.push({ det: lastDataDet + 1, val: null });
        }
    } else {
        points.push({ det: anchorEnd, val: 0 });
    }

    // 3. Buat label dari titik asli (format jam:menit)
    var fixedLabels = points.map(function(p) {
        var hh = Math.floor(p.det / 3600);
        var mm = Math.floor((p.det % 3600) / 60);
        return (hh<10?'0':'')+hh+':'+(mm<10?'0':'')+mm;
    });

    // Data dalam format {x: jam_desimal, y: nilai} agar sumbu X proporsional (linear)
    var xyData = points.map(function(p) {
        return { x: p.det / 3600, y: p.val };
    });

    // 4. Dataset pakai xyData (posisi X proporsional terhadap waktu asli)
    var datasets = [{
        label: 'Kumulatif kJ',
        data: xyData,
        borderColor: '#D97B29',
        backgroundColor: 'rgba(217,123,41,0.12)',
        fill: true, tension: 0.4, pointRadius: 0, borderWidth: 2.5, spanGaps: false,
    }];
    // Data kosong: garis putus-putus (nilai perkiraan) di antara dua titik
    if (jeda.length) {
        var putus = [];
        jeda.forEach(function(j) {
            putus.push({ x: j.a / 3600, y: j.va }, { x: j.b / 3600, y: j.vb }, { x: (j.b + 1) / 3600, y: null });
        });
        datasets.push({
            label: 'Data kosong (perkiraan)', data: putus,
            borderColor: '#A3A3A3', borderDash: [5, 4], borderWidth: 1.5,
            fill: false, tension: 0, pointRadius: 0, spanGaps: false,
        });
    }
    tampilJeda(jeda);
    jedaAktif = jeda;

    // Plugin pita abu di area data kosong
    var jedaBand = {
        id: 'jedaBand',
        beforeDatasetsDraw: function(chart) {
            if (!jedaAktif.length) return;
            var c = chart.ctx, xA = chart.scales.x, yA = chart.scales.y;
            c.save();
            jedaAktif.forEach(function(j) {
                var x1 = xA.getPixelForValue(j.a / 3600), x2 = xA.getPixelForValue(j.b / 3600);
                c.fillStyle = 'rgba(115,115,115,0.12)';
                c.fillRect(x1, yA.top, Math.max(x2 - x1, 2), yA.bottom - yA.top);
                if (x2 - x1 >= 34) {
                    c.fillStyle = '#737373'; c.font = '9px Arial'; c.textAlign = 'center';
                    c.fillText('kosong', (x1 + x2) / 2, yA.bottom - 6);
                }
            });
            c.restore();
        }
    };

    // Plugin garis vertikal titik penyiraman
    var siramLines = {
        id: 'siramLines',
        afterDraw: function(chart) {
            var ctx2  = chart.ctx;
            var xAxis = chart.scales.x;
            var yAxis = chart.scales.y;
            var titik = [8.5, 10.5, 12.5, 14.5, 16.5, 18.5];
            var label = ['S1','S2','S3','S4','S5','S6'];
            titik.forEach(function(jam, i) {
                if (jam < xAxis.min || jam > xAxis.max) return;
                var x = xAxis.getPixelForValue(jam);
                ctx2.save();
                ctx2.beginPath();
                ctx2.moveTo(x, yAxis.top);
                ctx2.lineTo(x, yAxis.bottom);
                ctx2.strokeStyle = 'rgba(59,130,246,0.5)';
                ctx2.lineWidth   = 1.5;
                ctx2.setLineDash([4, 3]);
                ctx2.stroke();
                ctx2.setLineDash([]);
                ctx2.fillStyle = '#3b82f6';
                ctx2.font = 'bold 9px Arial';
                ctx2.textAlign = 'center';
                ctx2.fillText(label[i], x, yAxis.top + 10);
                ctx2.restore();
            });
        }
    };

        var opts = {
        responsive: true, maintainAspectRatio: false, animation: false,
        plugins: { legend: { display: false }, tooltip: {
            mode: 'index', intersect: false,
            callbacks: {
                title: function(items) {
                    if (!items.length) return '';
                    var xVal = items[0].parsed.x;
                    var hh = Math.floor(xVal);
                    var mm = Math.round((xVal - hh) * 60);
                    return (hh<10?'0':'')+hh+':'+(mm<10?'0':'')+mm;
                },
                label: function(ctx) {
                    var v = ctx.parsed.y;
                    if (v === null) return null;
                    return v.toFixed(1) + ' kJ' + (ctx.datasetIndex === 1 ? ' (perkiraan, data kosong)' : '');
                }
            }
        }},
        scales: {
            x: { type: 'linear', min: 6, max: 19,
                ticks: { font:{size:9}, stepSize: 1,
                    callback: function(v) { return (v<10?'0':'')+v+':00'; }
                }
            },
            y: { min: 0, max: 25000,
                title: { display: true, text: 'kJ (kumulatif)', font:{size:10} },
                ticks: { font:{size:10}, callback: function(v) {
                    return v >= 1000 ? (v/1000)+'k' : v;
                }}
            }
        }
    };

    if (!todayChart) {
        var ctx = document.getElementById('todayChart').getContext('2d');
        todayChart = new Chart(ctx, { type:'line', data:{ datasets: datasets }, options: opts, plugins: [siramLines, jedaBand] });
    } else {
        todayChart.data.datasets = datasets;
        todayChart.update();
    }
}

// ── UPDATE STATISTIK UI ───────────────────────────────────────────────
function updateStats(h, radiasi, isToday, hardware) {
    document.getElementById('hwLabel').textContent    = hardware || h.hardware || '—';
    document.getElementById('todayTotal').textContent = fmt(h.total_kJ_hitam);
    document.getElementById('todayMax').textContent   = (h.max_hitam || '—') + ' W/m²';
    if (isToday && radiasi.length > 0) {
        var last = radiasi[radiasi.length - 1];
        document.getElementById('currentValue').textContent = (last.h_wm2 !== null ? last.h_wm2 : '—') + ' W/m²';
    } else {
        document.getElementById('currentValue').textContent = '— W/m²';
    }
    var valid = radiasi.filter(function(r) { return r.h_wm2 !== null && r.jam < '19:00'; }).map(function(r) { return r.h_wm2; });
    document.getElementById('todayAvg').textContent = valid.length
        ? (valid.reduce(function(a,b){return a+b;},0)/valid.length).toFixed(1)+' W/m²' : '—';
}

// ── LOAD GRAFIK (today/tanggal lain) ──────────────────────────────────
function loadAwal() {
    if (INIT_TODAY && INIT_TODAY.length > 0) {
        todayRadiasi = INIT_TODAY;
        updateStats(INIT_HARIAN || {}, todayRadiasi, true, <?= json_encode($hw_today) ?>);
        renderChart(todayRadiasi);
        hitungCounter(todayRadiasi);
        document.getElementById('statusDot').classList.remove('offline');
        document.getElementById('statusText').textContent = 'Data dari server · Auto refresh 30 detik';
        document.getElementById('lastUpdate').textContent = 'Update: <?= date('H:i:s') ?>';
    } else {
        muatGrafik(TODAY);
    }
}

async function muatGrafik(tanggal) {
    var isToday = tanggal === TODAY;
    try {
        var res = await fetch(API + '?action=detail&kebun=' + KEBUN + '&tanggal=' + tanggal);
        var d   = await res.json();
        todayRadiasi = d.radiasi || [];
        var h = d.harian || {};
        updateStats(h, todayRadiasi, isToday, d.hardware);
        renderChart(todayRadiasi);
        hitungCounter(todayRadiasi);
        if (isToday) {
            var waktu = new Date().toLocaleTimeString('id-ID');
            document.getElementById('statusDot').classList.remove('offline');
            document.getElementById('statusText').textContent = 'Terhubung · Refresh ' + waktu;
            // Tampilkan jam data terakhir dari sensor
            var dataAkhir = todayRadiasi.length > 0 ? todayRadiasi[todayRadiasi.length-1].jam : '-';
            document.getElementById('lastUpdate').textContent = 'Data terakhir: ' + dataAkhir + ' · Refresh: ' + waktu;
        }
    } catch(e) {
        document.getElementById('statusDot').classList.add('offline');
        document.getElementById('statusText').textContent = 'Gagal memuat data';
    }
}

// ── PILIH TANGGAL ─────────────────────────────────────────────────────
function pilihTanggal() {
    var tgl     = document.getElementById('datePicker').value;
    var isToday = tgl === TODAY;
    var d       = new Date(tgl + 'T00:00:00');
    var tglFmt  = d.toLocaleDateString('id-ID', {day:'numeric', month:'long', year:'numeric'});

    document.getElementById('totalLabel').textContent = isToday
        ? 'Total Hari Ini (' + tglFmt + ')' : 'Total ' + tglFmt;
    document.getElementById('rtLabel').style.display  = isToday ? '' : 'none';
    document.getElementById('hintText').textContent   = isToday
        ? 'Grafik diperbarui otomatis setiap 30 detik.' : 'Data tanggal ' + tglFmt;

    if (autoTimer) { clearInterval(autoTimer); autoTimer = null; }
    if (isToday)    autoTimer = setInterval(function() { muatGrafik(TODAY); }, REFRESH);

    muatGrafik(tgl);
}

function kembaliHariIni() {
    document.getElementById('datePicker').value = TODAY;
    pilihTanggal();
}

// ── GRAFIK 3 BULAN ────────────────────────────────────────────────────
async function toggleBulanan() {
    var section = document.getElementById('monthlySection');
    var btn     = document.getElementById('btn3Bulan');
    bulananTampil = !bulananTampil;

    if (!bulananTampil) {
        section.style.display = 'none';
        btn.textContent = '📊 Lihat Seluruh Riwayat';
        return;
    }

    section.style.display = 'block';
    btn.textContent = '✕ Tutup Grafik Riwayat';
    section.scrollIntoView({ behavior:'smooth', block:'start' });
    if (monthlyLoaded) return;

    try {
        if (INIT_90HARI && INIT_90HARI.length > 0) {
            bulananData = INIT_90HARI.map(function(v) {
                return { tanggal: v.tanggal, kj_hitam: v.total_kJ_hitam, hardware: v.hardware };
            });
        } else {
            var res     = await fetch(API+'?action=harian&kebun='+KEBUN+'&dari='+RIWAYAT_DARI+'&sampai='+TODAY);
            var d       = await res.json();
            bulananData = (Array.isArray(d.data) ? d.data : []).map(function(v) {
                return { tanggal: v.tanggal, kj_hitam: v.total_kJ_hitam, hardware: v.hardware };
            });
        }

        if (bulananData.length === 0) {
            document.getElementById('monthlyLoading').innerHTML = '<div>Tidak ada data</div>';
            return;
        }

        document.getElementById('monthlyLoading').style.display = 'none';
        document.getElementById('monthlyChartWrap').style.display = 'block';
        document.getElementById('barHint').style.display = 'block';
        document.getElementById('barLegend').style.display = 'flex';

        var n      = bulananData.length;
        var barW   = 36;
        var chartH = 320;
        var totalW = Math.max(n * barW * 2 + 80, document.getElementById('barScrollWrap').offsetWidth);

        var inner = document.getElementById('barInner');
        inner.style.width  = totalW + 'px';
        inner.style.height = chartH + 'px';

        var labels = bulananData.map(function(d) {
            return new Date(d.tanggal + 'T00:00:00').toLocaleDateString('id-ID', {day:'2-digit', month:'short', year:'2-digit'});
        });
        var valH = bulananData.map(function(d) { return d.kj_hitam; });
        // Warna batang beda per sensor
        var warna = bulananData.map(function(d) {
            return WARNA_HW[d.hardware] || 'rgba(122,113,99,0.55)';
        });

        if (monthlyChart) { monthlyChart.destroy(); monthlyChart = null; }
        var canvas = document.getElementById('monthlyChart');
        var ctx0 = canvas.getContext('2d');
        ctx0.clearRect(0, 0, canvas.width, canvas.height); // bersihkan canvas lama
        canvas.width  = totalW;
        canvas.height = chartH;
        canvas.style.width  = totalW + 'px';
        canvas.style.height = chartH + 'px';

        // Plugin label di atas batang
        var barLabelPlugin = {
            id: 'barLabels',
            afterDatasetsDraw: function(chart) {
                var c2 = chart.ctx;
                chart.data.datasets.forEach(function(ds, i) {
                    chart.getDatasetMeta(i).data.forEach(function(bar, idx) {
                        var val = ds.data[idx];
                        if (!val || isNaN(val)) return;
                        if (!bar || typeof bar.x !== 'number' || typeof bar.y !== 'number') return;
                        var lbl = val >= 1000 ? (val/1000).toFixed(1)+'k' : Math.round(val)+'';
                        c2.save();
                        c2.font = 'bold 8px Arial';
                        c2.fillStyle = '#555';
                        c2.textAlign = 'center';
                        c2.fillText(lbl, bar.x, bar.y - 4);
                        c2.restore();
                    });
                });
            }
        };

        monthlyChart = new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: { labels: labels, datasets: [
                { label:'Total kJ', data:valH, backgroundColor:warna, borderRadius:3, barThickness: barW }
            ]},
            options: {
                responsive: false, maintainAspectRatio: false, animation: false,
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: {
                        label: function(c) {
                            var row = bulananData[c.dataIndex];
                            var ket = row.tanggal === TODAY ? ' (berjalan)' : '';
                            return [fmt(c.parsed.y) + ' kJ' + ket, 'Sensor: ' + (row.hardware || '—')];
                        }
                    }}
                },
                scales: {
                    x: { ticks: { font:{size:9}, maxRotation:45, minRotation:45, autoSkip:false }},
                    y: { title: { display:true, text:'kJ', font:{size:10} },
                        ticks: { font:{size:10}, callback: function(v) { return v>=1000?(v/1000).toFixed(0)+'k':v; }}}
                },
                onClick: function(evt, els) {
                    if (els.length > 0) bukaBatangDetail(bulananData[els[0].index].tanggal);
                }
            },
            plugins: [barLabelPlugin]
        });

        setTimeout(function() {
            var wrap = document.getElementById('barScrollWrap');
            wrap.scrollLeft = wrap.scrollWidth;
        }, 150);

        monthlyLoaded = true;
    } catch(e) {
        document.getElementById('monthlyLoading').innerHTML = '<div style="color:#C44">Gagal memuat</div>';
    }
}

// ── KLIK BATANG — swap layout, grafik utama ganti data ────────────────
function bukaBatangDetail(tanggal) {
    document.getElementById('pageWrap').classList.add('bar-mode');
    document.getElementById('datePicker').value = tanggal;
    pilihTanggal();
    setTimeout(function() {
        document.getElementById('mainCard').scrollIntoView({ behavior:'smooth', block:'start' });
    }, 400);
}

function tutupDetailGrafik() {
    document.getElementById('pageWrap').classList.remove('bar-mode');
    document.getElementById('datePicker').value = TODAY;
    pilihTanggal();
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

// ── INIT ──────────────────────────────────────────────────────────────
loadAwal();
autoTimer = setInterval(function() { muatGrafik(TODAY); }, REFRESH);
</script>
</body>
</html>