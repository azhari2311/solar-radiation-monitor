<?php
// ─────────────────────────────────────────────────────────────────────
// Fungsi bersama — Monitor Radiasi Matahari (semua kebun)
// Rumus perhitungan HANYA ada di file ini, dipakai oleh cron dan
// dashboard, sehingga angka live hari ini = angka yang direkap cron.
// ─────────────────────────────────────────────────────────────────────
require_once __DIR__ . '/config_matahari.php';

// Error mysqli dicek manual (PHP 8.1+ default melempar exception)
mysqli_report(MYSQLI_REPORT_OFF);

// Jeda antar titik data lebih dari ini = "data kosong" (ditandai di grafik, dihitung rata-rata)
if (!defined('JEDA_DETIK')) define('JEDA_DETIK', 300);

// Di instalasi lokal (Raspi), hanya kebun di KEBUN_LOKAL yang tersedia
function kebunValid($k) {
    if (!is_string($k) || !isset(KEBUN[$k])) return false;
    return !defined('KEBUN_LOKAL') || in_array($k, KEBUN_LOKAL, true);
}

// Tabel data mentah: server = datasensor_<kebun>, Raspi bisa di-override (mis. 'datasensor')
function tabelData($k) {
    if (defined('TABEL_DATA_LOKAL') && isset(TABEL_DATA_LOKAL[$k])) return TABEL_DATA_LOKAL[$k];
    return "datasensor_{$k}";
}
function kebunAktif($k)   { return kebunValid($k) && !empty(KEBUN[$k]['aktif']); }
function tabelRekap($k)   { return PREFIX_REKAP . $k; }

// Apakah tabel rekap project ini sudah ada (dicek sekali per request)
function rekapAda($conn, $kebun) {
    static $cache = array();
    if (!isset($cache[$kebun])) {
        $r = mysqli_query($conn, "SHOW TABLES LIKE '" . tabelRekap($kebun) . "'");
        $cache[$kebun] = $r && mysqli_num_rows($r) > 0;
    }
    return $cache[$kebun];
}

// Buat tabel rekap project ini jika belum ada (dipanggil cron)
function pastikanTabelRekap($conn, $kebun) {
    $ok = mysqli_query($conn, "CREATE TABLE IF NOT EXISTS " . tabelRekap($kebun) . " (
        tanggal          DATE      NOT NULL PRIMARY KEY,
        total_kJ_solrad  DOUBLE    NOT NULL DEFAULT 0,
        total_kJ_hitam   DOUBLE    NOT NULL DEFAULT 0,
        total_kJ_putih   DOUBLE    NOT NULL DEFAULT 0,
        max_solrad       DOUBLE    NOT NULL DEFAULT 0,
        max_hitam        DOUBLE    NOT NULL DEFAULT 0,
        max_putih        DOUBLE    NOT NULL DEFAULT 0,
        waktu_max_solrad DATETIME  NULL,
        diperbarui       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) COMMENT='Rekap harian radiasi (project baru, terkalibrasi via config_matahari.php)'");
    return (bool)$ok;
}
function labelKebun($k)   { return KEBUN[$k]['label']; }

function tanggalValid($s) {
    $d = DateTime::createFromFormat('Y-m-d', (string)$s);
    return $d && $d->format('Y-m-d') === $s;
}

function tambahHari($tgl, $n) { return date('Y-m-d', strtotime("$tgl $n day")); }

// Tanggal anomali yang dikecualikan dari rekap & diagram (config: 'abaikan')
function tanggalDiabaikan($kebun, $tgl) {
    return !empty(KEBUN[$kebun]['abaikan']) && in_array($tgl, KEBUN[$kebun]['abaikan'], true);
}

// Faktor bisa berupa angka, atau daftar per periode (urut naik):
//   array(array('mulai' => '2000-01-01', 'faktor' => 1.0235), array('mulai' => '2026-11-19', 'faktor' => 1.03))
// Untuk daftar per periode, faktor yang dipakai = periode terakhir yang 'mulai' <= $tgl.
function faktorKalibrasi($kebun, $hw, $tgl = null) {
    $k = KEBUN[$kebun]['kalibrasi'];
    if (!isset($k[$hw])) return 1.0;
    if (!is_array($k[$hw])) return (float)$k[$hw];
    $tgl = $tgl ?: date('Y-m-d');
    $f = 1.0;
    foreach ($k[$hw] as $p) if ($tgl >= $p['mulai']) $f = (float)$p['faktor'];
    return $f;
}

// Sensor yang ditampilkan untuk tanggal tertentu.
// Halaman sensor tambahan (mis. Solrad Dokan, MatahariP Ajinembah) memaksa satu sensor
// lewat konstanta SENSOR_PAKSA di file pembungkusnya; cron tidak memakainya.
function sensorUntuk($kebun, $tgl) {
    if (defined('SENSOR_PAKSA')) return SENSOR_PAKSA;
    $hw = null;
    foreach (KEBUN[$kebun]['sensor'] as $s) if ($tgl >= $s['mulai']) $hw = $s['hw'];
    return $hw;
}

// Daftar sensor yang dipakai dashboard (untuk legenda diagram batang)
function daftarSensor($kebun) {
    if (defined('SENSOR_PAKSA')) return array(array('mulai' => '2000-01-01', 'hw' => SENSOR_PAKSA));
    $out = array();
    foreach (KEBUN[$kebun]['sensor'] as $s) $out[] = $s;
    return $out;
}

// Kolom waktu (dateTime / dateHardware), 'auto' dideteksi sekali per request
function kolomWaktu($conn, $kebun) {
    static $cache = array();
    if (isset($cache[$kebun])) return $cache[$kebun];
    $kw = KEBUN[$kebun]['kolom_waktu'];
    // Raspi bisa memaksa kolom waktu sendiri (mis. dateHardware di Raspi selalu kosong)
    if (defined('KOLOM_WAKTU_LOKAL') && isset(KOLOM_WAKTU_LOKAL[$kebun])) $kw = KOLOM_WAKTU_LOKAL[$kebun];
    if ($kw === 'auto') {
        $cek = mysqli_query($conn, "SELECT 1 FROM " . tabelData($kebun) . "
            WHERE dateHardware IS NOT NULL AND dateHardware > '2000-01-01' LIMIT 1");
        $kw = ($cek && mysqli_num_rows($cek) > 0) ? 'dateHardware' : 'dateTime';
    }
    if ($kw !== 'dateTime' && $kw !== 'dateHardware') $kw = 'dateTime';
    return $cache[$kebun] = $kw;
}

/**
 * Data per menit yang SUDAH dikalibrasi, untuk satu/lebih sensor pada satu hari.
 * Hasil: [ hw => [ ['jam'=>'HH:MM', 'w'=>float, 'wkt'=>'Y-m-d H:i:s'], ... ] ]
 * Jendela: JAM_MULAI:00 sampai tengah malam. Nilai negatif → 0, per menit diambil MAX.
 */
function ambilPerMenit($conn, $kebun, array $hws, $tgl, $tabel = null) {
    $tabel = $tabel ?: tabelData($kebun);
    $kw    = kolomWaktu($conn, $kebun);
    $mulai = sprintf('%s %02d:00:00', $tgl, JAM_MULAI);
    $akhir = tambahHari($tgl, 1) . ' 00:00:00';
    $in    = implode(',', array_fill(0, count($hws), '?'));

    $stmt = mysqli_prepare($conn, "
        SELECT idHardware AS hw,
               DATE_FORMAT({$kw}, '%H:%i') AS jam,
               MAX(GREATEST(s1, 0)) AS w,
               MIN({$kw}) AS wkt
        FROM {$tabel}
        WHERE idHardware IN ({$in}) AND {$kw} >= ? AND {$kw} < ?
        GROUP BY idHardware, jam
        ORDER BY jam ASC
    ");
    if (!$stmt) return array();
    $params = array_merge($hws, array($mulai, $akhir));
    mysqli_stmt_bind_param($stmt, str_repeat('s', count($params)), ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $out = array();
    while ($r = mysqli_fetch_assoc($res)) {
        $f = faktorKalibrasi($kebun, $r['hw'], $tgl);
        $out[$r['hw']][] = array('jam' => $r['jam'], 'w' => round((float)$r['w'] * $f, 4), 'wkt' => $r['wkt']);
    }
    mysqli_stmt_close($stmt);
    return $out;
}

/**
 * Integrasi W/m² × detik → kJ/m². Tiap titik dikali selisih waktu dari titik
 * sebelumnya; jeda > 1 jam tidak dihitung (sensor mati).
 */
function integrasi($rows) {
    $total = 0; $max = 0; $wkt_max = null; $prev = null; $w_prev = 0;
    foreach ($rows as $r) {
        $p   = explode(':', $r['jam']);
        $det = (int)$p[0] * 3600 + (int)$p[1] * 60;
        $w   = (float)$r['w'];
        if ($prev !== null) $total += energiInterval($w_prev, $w, $det - $prev);
        if ($w > $max) { $max = $w; $wkt_max = isset($r['wkt']) ? $r['wkt'] : null; }
        $prev = $det; $w_prev = $w;
    }
    return array('total_kJ' => round($total, 3), 'max' => round($max, 3), 'waktu_max' => $wkt_max);
}

/**
 * Energi (kJ/m²) satu interval antar titik data. Dipakai integrasi(), dashboard utama & JS halaman.
 * - interval normal (≤ JEDA_DETIK): nilai titik × interval (rumus lama, hasil tidak berubah)
 * - data kosong (> JEDA_DETIK s/d 1 jam): rata-rata titik sebelum & sesudah × interval (perkiraan)
 * - > 1 jam: tidak dihitung (sensor mati)
 */
function energiInterval($w_prev, $w, $iv) {
    if ($iv <= 0 || $iv > 3600) return 0;
    if ($iv > JEDA_DETIK) return ($w_prev + $w) / 2 * $iv / 1000;
    return $w * $iv / 1000;
}

/**
 * Daftar data kosong (jeda > JEDA_DETIK antar titik) untuk tanda di grafik.
 * $rows: [ ['jam'=>'HH:MM', ...], ... ] urut jam. Hasil: [ ['mulai'=>'HH:MM','sampai'=>'HH:MM','menit'=>n], ... ]
 * 'mulai' = titik terakhir sebelum kosong, 'sampai' = titik pertama sesudahnya.
 */
function cariJeda($rows) {
    $out = array(); $prev = null; $jam_prev = null;
    foreach ($rows as $r) {
        $p   = explode(':', $r['jam']);
        $det = (int)$p[0] * 3600 + (int)$p[1] * 60;
        if ($prev !== null && $det - $prev > JEDA_DETIK) {
            $out[] = array('mulai' => $jam_prev, 'sampai' => $r['jam'], 'menit' => (int)round(($det - $prev) / 60));
        }
        $prev = $det; $jam_prev = $r['jam'];
    }
    return $out;
}

// Hitung total semua sensor ber-kalibrasi untuk satu hari (dipakai cron)
function hitungHari($conn, $kebun, $tgl) {
    $hws  = array_keys(KEBUN[$kebun]['kalibrasi']);
    $data = ambilPerMenit($conn, $kebun, $hws, $tgl);
    $out  = array();
    foreach ($hws as $hw) {
        $out[$hw] = isset($data[$hw]) ? integrasi($data[$hw]) : null;
    }
    return $out;
}

// Radiasi per menit satu sensor untuk grafik: [ ['jam'=>'HH:MM','h_wm2'=>float], ... ]
function ambilRadiasi($conn, $kebun, $hw, $tgl) {
    $tabel = array(null);
    if (!empty(KEBUN[$kebun]['cadangan'])) $tabel = array_merge($tabel, KEBUN[$kebun]['cadangan']);
    foreach ($tabel as $t) {
        if ($t !== null) {
            $chk = mysqli_query($conn, "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $t) . "'");
            if (!$chk || mysqli_num_rows($chk) == 0) continue;
        }
        $d = ambilPerMenit($conn, $kebun, array($hw), $tgl, $t);
        if (!empty($d[$hw])) {
            return array_map(function ($r) {
                return array('jam' => $r['jam'], 'h_wm2' => round($r['w'], 2));
            }, $d[$hw]);
        }
    }
    return array();
}

// Baca tabel rekap: [ 'Y-m-d' => row ]
// $tabel default = tabel rekap project ini; cron memakai tabel lama hanya untuk perbandingan.
function bacaRekap($conn, $kebun, $dari, $sampai, $tabel = null) {
    $out = array();
    if ($dari > $sampai) return $out;
    if ($tabel === null) {
        if (!rekapAda($conn, $kebun)) return $out;
        $tabel = tabelRekap($kebun);
    }
    $stmt = mysqli_prepare($conn, "SELECT * FROM {$tabel}
        WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal ASC");
    if (!$stmt) return $out;
    mysqli_stmt_bind_param($stmt, 'ss', $dari, $sampai);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($r = mysqli_fetch_assoc($res)) $out[$r['tanggal']] = $r;
    mysqli_stmt_close($stmt);
    return $out;
}

function nilaiRekap($row, $hw) {
    $kol = KOLOM_HW[$hw];
    return array(
        'total_kJ' => round((float)$row["total_kJ_{$kol}"], 2),
        'max'      => round((float)$row["max_{$kol}"], 2),
    );
}

/**
 * Detail satu hari untuk dashboard.
 * Hari yang sudah direkap → dari tabel (sudah terkalibrasi, TIDAK dikali lagi).
 * Hari ini / belum direkap → dihitung langsung dengan rumus yang sama dengan cron.
 */
function detailHari($conn, $kebun, $tgl) {
    $hw       = sensorUntuk($kebun, $tgl);
    $today    = date('Y-m-d');
    $radiasi  = ambilRadiasi($conn, $kebun, $hw, $tgl);
    $harian   = null;

    if ($tgl < $today) {
        $rk = bacaRekap($conn, $kebun, $tgl, $tgl);
        if (isset($rk[$tgl])) {
            $v = nilaiRekap($rk[$tgl], $hw);
            $harian = array('total_kJ_hitam' => $v['total_kJ'], 'max_hitam' => $v['max'], 'sumber' => 'rekap');
        }
    }
    if ($harian === null && !empty($radiasi)) {
        $v = integrasi(array_map(function ($r) { return array('jam' => $r['jam'], 'w' => $r['h_wm2']); }, $radiasi));
        $harian = array('total_kJ_hitam' => round($v['total_kJ'], 2), 'max_hitam' => $v['max'], 'sumber' => 'langsung');
    }
    if ($harian !== null) {
        $harian['realtime'] = ($tgl === $today);
        $harian['hardware'] = $hw;
    }
    return array('hardware' => $hw, 'harian' => $harian, 'radiasi' => $radiasi);
}

/**
 * Total per hari untuk diagram batang.
 * Diambil dari tabel rekap; hari ini dan hari terakhir yang belum direkap
 * cron (maks LOOKBACK_HARI) dihitung langsung.
 */
function riwayatHarian($conn, $kebun, $dari, $sampai) {
    $today = date('Y-m-d');
    if ($sampai > $today) $sampai = $today;
    $rekap = bacaRekap($conn, $kebun, $dari, $sampai);
    $batas_live = tambahHari($today, -LOOKBACK_HARI);

    $data = array();
    for ($tgl = $dari; $tgl <= $sampai; $tgl = tambahHari($tgl, 1)) {
        $hw = sensorUntuk($kebun, $tgl);
        if ($hw === null || tanggalDiabaikan($kebun, $tgl)) continue;

        if ($tgl < $today && isset($rekap[$tgl])) {
            $v = nilaiRekap($rekap[$tgl], $hw);
            $sumber = 'rekap';
        } elseif ($tgl >= $batas_live) {
            $d = ambilPerMenit($conn, $kebun, array($hw), $tgl);
            if (empty($d[$hw])) continue;
            $v = integrasi($d[$hw]);
            $sumber = 'langsung';
        } else {
            continue;
        }
        $data[] = array(
            'tanggal'        => $tgl,
            'total_kJ_hitam' => round($v['total_kJ'], 2),
            'max_hitam'      => round($v['max'], 2),
            'hardware'       => $hw,
            'sumber'         => $sumber,
        );
    }
    return $data;
}
