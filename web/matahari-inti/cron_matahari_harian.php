<?php
// ─────────────────────────────────────────────────────────────────────
// CRON REKAP HARIAN MATAHARI — project baru
//
// Mengisi tabel MILIK PROJECT INI: rekap_matahari_<kebun> (dibuat otomatis),
// dengan nilai terkalibrasi sesuai config_matahari.php.
// Tabel lama matahari_harian_<kebun> & cron lama (sync-matahari-harian.php)
// TIDAK disentuh — keduanya tetap jalan untuk web lama, dan dipakai di sini
// hanya sebagai pembanding di output.
//
// Setiap jalan menghitung ulang LOOKBACK_HARI hari terakhir (data telat masuk).
// Jika tabel rekap masih kosong, otomatis diisi mulai RIWAYAT_DARI.
//
// Pemakaian (CLI):
//   php cron_matahari_harian.php                       → semua kebun AKTIF, otomatis
//   php cron_matahari_harian.php dokan                 → satu kebun, otomatis
//   php cron_matahari_harian.php dokan 2026-01-01      → hitung ulang dari tanggal itu s/d kemarin
//   php cron_matahari_harian.php dokan 2026-01-01 2026-03-31
//   tambahkan --dry-run untuk melihat hasil TANPA menulis ke database
//
// Crontab contoh (tiap hari 00:30 WIB):
//   30 0 * * * php /path/ke/cron_matahari_harian.php >> /var/log/rekap_matahari.log 2>&1
// ─────────────────────────────────────────────────────────────────────
require_once __DIR__ . '/matahari_lib.php';

$is_cli = (PHP_SAPI === 'cli');
if (!$is_cli) {
    // Lewat URL hanya jika CRON_KEY diisi dan cocok
    if (CRON_KEY === '' || !isset($_GET['key']) || !hash_equals(CRON_KEY, (string)$_GET['key'])) {
        http_response_code(403);
        exit("Forbidden\n");
    }
    header('Content-Type: text/plain; charset=utf-8');
}
@set_time_limit(0);

require_once __DIR__ . '/db.php';

// ── Argumen ───────────────────────────────────────────────────────────
if ($is_cli) {
    $args    = array_slice($argv, 1);
    $dry_run = in_array('--dry-run', $args, true);
    $args    = array_values(array_filter($args, function ($a) { return $a !== '--dry-run'; }));
    $arg_kebun  = isset($args[0]) ? $args[0] : 'all';
    $arg_dari   = isset($args[1]) ? $args[1] : null;
    $arg_sampai = isset($args[2]) ? $args[2] : null;
} else {
    $dry_run    = !empty($_GET['dry']);
    $arg_kebun  = isset($_GET['kebun'])  ? $_GET['kebun']  : 'all';
    $arg_dari   = isset($_GET['dari'])   ? $_GET['dari']   : null;
    $arg_sampai = isset($_GET['sampai']) ? $_GET['sampai'] : null;
}

$kemarin = tambahHari(date('Y-m-d'), -1);   // hari ini belum lengkap → tidak direkap

if ($arg_kebun === 'all') {
    $daftar = array_values(array_filter(array_keys(KEBUN), 'kebunAktif'));
} elseif (kebunValid($arg_kebun)) {
    $daftar = array($arg_kebun);
} else {
    exit("Kebun tidak dikenal: {$arg_kebun}. Pilihan: all, " . implode(', ', array_keys(KEBUN)) . "\n");
}
foreach (array($arg_dari, $arg_sampai) as $t) {
    if ($t !== null && !tanggalValid($t)) exit("Format tanggal harus YYYY-MM-DD: {$t}\n");
}

echo '[' . date('Y-m-d H:i:s') . '] Rekap matahari' . ($dry_run ? ' (DRY RUN — tidak menulis)' : '') . "\n";

// ── Proses ────────────────────────────────────────────────────────────
foreach ($daftar as $kebun) {
    $tabel = tabelRekap($kebun);
    echo "\n=== {$kebun} → {$tabel} (kolom waktu: " . kolomWaktu($conn, $kebun) . ") ===\n";

    if (!$dry_run && !pastikanTabelRekap($conn, $kebun)) {
        echo "GAGAL membuat tabel {$tabel}: " . mysqli_error($conn) . "\n";
        continue;
    }

    if ($arg_dari !== null) {
        $mulai = $arg_dari;
    } else {
        $last = null;
        if (rekapAda($conn, $kebun) || !$dry_run) {
            $res  = mysqli_query($conn, "SELECT MAX(tanggal) AS t FROM {$tabel}");
            $last = $res ? mysqli_fetch_assoc($res)['t'] : null;
        }
        $mulai = $last ? min(tambahHari($last, 1), tambahHari($kemarin, -(LOOKBACK_HARI - 1))) : RIWAYAT_DARI;
    }
    $sampai = $arg_sampai !== null ? min($arg_sampai, $kemarin) : $kemarin;

    // Tabel lama hanya DIBACA sebagai pembanding
    $lama = bacaRekap($conn, $kebun, $mulai, $sampai, "matahari_harian_{$kebun}");

    $stmt = $dry_run ? null : mysqli_prepare($conn, "REPLACE INTO {$tabel}
        (tanggal, total_kJ_solrad, total_kJ_hitam, total_kJ_putih,
         max_solrad, max_hitam, max_putih, waktu_max_solrad)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");

    $n_tulis = 0;
    for ($tgl = $mulai; $tgl <= $sampai; $tgl = tambahHari($tgl, 1)) {
        if (tanggalDiabaikan($kebun, $tgl)) {
            // Anomali (config 'abaikan'): hapus dari tabel rekap project ini, jangan dihitung
            if (!$dry_run) mysqli_query($conn, "DELETE FROM {$tabel} WHERE tanggal = '{$tgl}'");
            echo "{$tgl}: diabaikan (anomali)
";
            continue;
        }
        $h = hitungHari($conn, $kebun, $tgl);
        if (!array_filter($h)) { echo "{$tgl}: tidak ada data\n"; continue; }

        // Susun nilai per kolom tabel (solrad / hitam / putih)
        $v = array('solrad' => array(0, 0), 'hitam' => array(0, 0), 'putih' => array(0, 0));
        foreach ($h as $hw => $r) {
            if ($r && isset(KOLOM_HW[$hw])) $v[KOLOM_HW[$hw]] = array($r['total_kJ'], $r['max']);
        }
        $waktu_max_s = !empty($h['Esp32Dokan']) ? $h['Esp32Dokan']['waktu_max'] : null;

        $info = sprintf('S: %.1f | H: %.1f | P: %.1f', $v['solrad'][0], $v['hitam'][0], $v['putih'][0]);
        if (isset($lama[$tgl])) {
            $o = $lama[$tgl];
            $info .= sprintf('   (web lama S: %.1f | H: %.1f | P: %.1f)',
                $o['total_kJ_solrad'], $o['total_kJ_hitam'], $o['total_kJ_putih']);
        }

        if ($dry_run) { echo "{$tgl}: {$info}\n"; continue; }

        mysqli_stmt_bind_param($stmt, 'sdddddds', $tgl,
            $v['solrad'][0], $v['hitam'][0], $v['putih'][0],
            $v['solrad'][1], $v['hitam'][1], $v['putih'][1], $waktu_max_s);
        if (mysqli_stmt_execute($stmt)) {
            $n_tulis++;
            echo "{$tgl}: {$info}\n";
        } else {
            echo "{$tgl}: GAGAL " . mysqli_stmt_error($stmt) . "\n";
        }
    }
    if ($stmt) mysqli_stmt_close($stmt);
    echo "→ {$kebun}: " . ($dry_run ? 'dry run selesai' : "{$n_tulis} hari ditulis ke {$tabel}") . " ({$mulai} s/d {$sampai})\n";
}
mysqli_close($conn);
