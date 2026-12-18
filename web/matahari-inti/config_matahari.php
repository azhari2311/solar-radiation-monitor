<?php
// ─────────────────────────────────────────────────────────────────────
// KONFIGURASI BERSAMA — Monitor Radiasi Matahari (semua kebun)
//
// SATU-SATUNYA tempat untuk mengatur kalibrasi & sensor per kebun.
// Dipakai oleh:
//   - cron_matahari_harian.php  (mengisi tabel rekap_matahari_<kebun>)
//   - matahari_lib.php          (dashboard matahari.php & api_matahari.php)
// Kalau faktor kalibrasi diubah, jalankan ulang cron untuk tanggal yang
// terdampak supaya tabel rekap ikut berubah (lihat petunjuk di cron).
// ─────────────────────────────────────────────────────────────────────
date_default_timezone_set('Asia/Jakarta');

// Pengaturan khusus instalasi (mis. Raspi kebun untuk mode offline).
// File ini TIDAK ada di server; lihat config_lokal.contoh.php.
if (is_file(__DIR__ . '/config_lokal.php')) require_once __DIR__ . '/config_lokal.php';
// Di SERVER, KEBUN_LOKAL ditetapkan oleh file pembungkus di folder kebun (/dokan/, /portibi/, ...).

// Kolom tabel rekap untuk tiap jenis sensor (skema matahari_harian_<kebun>)
const KOLOM_HW = array(
    'Esp32Dokan' => 'solrad',   // total_kJ_solrad, max_solrad
    'MatahariH'  => 'hitam',    // total_kJ_hitam,  max_hitam
    'MatahariP'  => 'putih',    // total_kJ_putih,  max_putih
);

// Tabel rekap MILIK PROJECT INI (terpisah dari matahari_harian_<kebun> milik web lama,
// yang tetap diisi cron lama dan tidak pernah disentuh project ini).
const PREFIX_REKAP  = 'rekap_matahari_';

const JAM_MULAI     = 6;    // jendela hitung harian: mulai 06:00 s/d tengah malam
const LOOKBACK_HARI = 3;    // cron selalu menghitung ulang N hari terakhir (data telat masuk)
const RIWAYAT_DARI  = '2026-01-01'; // awal diagram batang di dashboard
const CRON_KEY      = '';   // isi kunci acak panjang untuk memanggil cron lewat URL (?key=...); '' = hanya CLI

// ── Per kebun ─────────────────────────────────────────────────────────
// aktif       : true = diproses cron (mode 'all'). Aktifkan kebun setelah faktornya pasti.
// kalibrasi   : faktor pengali nilai mentah s1 (W/m²) per idHardware
// kolom_waktu : 'dateTime' | 'dateHardware' | 'auto'
// sensor      : sensor yang DITAMPILKAN di dashboard per periode (urut naik)
// cadangan    : tabel lama yang dicek jika datasensor_<kebun> kosong (opsional)
// abaikan     : tanggal anomali yang TIDAK direkap & tidak tampil di diagram batang (data mentah tetap ada)
const KEBUN = array(
    'dokan' => array(
        'label'       => 'Dokan',
        'aktif'       => true,
        'kalibrasi'   => array('Esp32Dokan' => 1.057, 'MatahariH' => 1.0, 'MatahariP' => 0.854),
        // Esp32Dokan 1.057 (sebelumnya 1.158): disamakan ke MatahariH x1.0 — rasio mentah H/E = 1,045–1,060 (21–22 Nov 2026).
        'kolom_waktu' => 'dateTime',
        'sensor'      => array(
            array('mulai' => '2000-01-01', 'hw' => 'Esp32Dokan'),
            array('mulai' => '2026-11-21', 'hw' => 'MatahariH'),
        ),
        'cadangan'    => array('datasensor', 'datasensorOld', 'datasensorOld2'),
    ),

    // ── Kebun di bawah: cek komentar masing-masing (SMIK masih salinan cron lama). ──
    'nagalingga' => array(
        'label'       => 'Nagalingga',
        'aktif'       => false,
        // Kalibrasi 15 Des 2026 dari tabel kalibrasi (REF-MatahariH) 5 Agu 2026 09:42–16:56,
        // satu-satunya hari REF di Nagalingga (korelasi per menit 0,94; 104 titik, nilai >1100 dibuang).
        // Faktor = jumlah REF / jumlah sensor = 0,9933 (median 1,010). Dulu 0,9609 (salinan cron lama).
        // Data waktu itu masih ESP32; sejak 15 Des 2026 lewat USR → uji ulang dengan REF bila bisa.
        // Nagalingga tidak memakai MatahariP (sejak USR hanya MatahariH, Hujan, ArahAngin, KecAngin).
        'kalibrasi'   => array('MatahariH' => 0.9933, 'MatahariP' => 0.823, 'Esp32Dokan' => 1.0),
        'kolom_waktu' => 'dateTime',
        'sensor'      => array(array('mulai' => '2000-01-01', 'hw' => 'MatahariH')),
    ),
    'portibi' => array(
        'label'       => 'Portibi',
        'aktif'       => false,
        // MatahariH per periode: s/d 18 Nov 2026 = sensor asli (ESP) x1.0235.
        // Mulai 19 Nov 2026 = sensor USR (saat kalibrasi 26–31 Okt disimpan sebagai 'MatahariP').
        // Kalibrasi 27–31 Okt 2026: rasio energi H_asli/USR mentah = 1,007 → 1,007 x 1,0235 ≈ 1,03.
        // (Rasio berubah menurut cahaya: ±1,03 saat redup, ±1,00 saat terik >800 W/m².)
        'kalibrasi'   => array(
            'MatahariH'  => array(
                array('mulai' => '2000-01-01', 'faktor' => 1.0235),
                array('mulai' => '2026-11-19', 'faktor' => 1.03),
            ),
            'MatahariP'  => 0.904,
            'Esp32Dokan' => 1.0,
        ),
        // dateTime (berindeks; 0,1 dtk vs 4,3 dtk per hari). Di server identik dengan dateHardware,
        // kecuali Jan 2026: 6.562 baris dateHardware kosong (27 Nov 2026).
        'kolom_waktu' => 'dateTime',
        'sensor'      => array(array('mulai' => '2000-01-01', 'hw' => 'MatahariH')),
        // 12 Nov: total hanya ±3.800 kJ (anomali) · 18 Nov: alat dicabut 10:42 · 26 Nov: dipasang lagi 11:30–16:10
        'abaikan'     => array('2026-11-12', '2026-11-18', '2026-11-26'),
    ),
    'smik' => array(
        'label'       => 'SMIK',
        'aktif'       => false,
        'kalibrasi'   => array('MatahariP' => 0.8209, 'MatahariH' => 1.102, 'Esp32Dokan' => 1.0),
        'kolom_waktu' => 'dateTime',
        'sensor'      => array(array('mulai' => '2000-01-01', 'hw' => 'MatahariP')),
    ),
    'ajinembah' => array(
        'label'       => 'Ajinembah',
        'aktif'       => false,
        // Kalibrasi 10 Agu 2026 vs REF-MatahariH (tabel kalibrasi, 09:58-15:46, 87 titik): faktor = jumlah REF / jumlah sensor.
        // Sebelumnya (salinan cron lama): MatahariH 0.9548, MatahariP 0.9248.
        'kalibrasi'   => array('MatahariH' => 1.0515, 'MatahariP' => 1.0089, 'Esp32Dokan' => 1.0),
        'kolom_waktu' => 'dateTime',   // sama dengan Raspi (KOLOM_WAKTU_LOKAL); dateHardware di server tidak berindeks (lihat Portibi 27 Nov)
        'sensor'      => array(array('mulai' => '2000-01-01', 'hw' => 'MatahariH')),
    ),
);
