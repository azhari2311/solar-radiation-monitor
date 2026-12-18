<?php
// Halaman detail sensor tambahan Dokan: Solrad (idHardware Esp32Dokan).
// Kode & konfigurasi ada di ../matahari-inti/ (satu untuk semua kebun). Faktor kalibrasi di config_matahari.php.
const KEBUN_LOKAL    = array('dokan');
const URL_ASET       = '../matahari-inti/assets/';
const SENSOR_PAKSA   = 'Esp32Dokan';
const LABEL_SENSOR   = 'Solrad';
const API_HALAMAN    = 'api_solrad_dokan.php';
const CATATAN_SENSOR = 'Sensor tambahan Esp32Dokan: hanya merekam pukul 08:00–17:59, jadi totalnya lebih kecil dari MatahariH.';
require __DIR__ . '/../matahari-inti/matahari.php';
