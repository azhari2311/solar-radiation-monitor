<?php
// Halaman detail sensor tambahan Ajinembah: MatahariP.
// Kode & konfigurasi ada di ../matahari-inti/ (satu untuk semua kebun). Faktor kalibrasi di config_matahari.php.
const KEBUN_LOKAL    = array('ajinembah');
const URL_ASET       = '../matahari-inti/assets/';
const SENSOR_PAKSA   = 'MatahariP';
const LABEL_SENSOR   = 'MatahariP';
const API_HALAMAN    = 'api_putih_ajinembah.php';
const CATATAN_SENSOR = 'Sensor tambahan MatahariP (pembanding MatahariH).';
require __DIR__ . '/../matahari-inti/matahari.php';
