# Solar Radiation Monitor — IoT Monitoring Radiasi Matahari Multi-Kebun

Sistem IoT untuk memantau radiasi matahari di 5 kebun hortikultura secara real-time. Sistem ini juga menghitung **total energi matahari harian (kJ/m²)** yang dipakai sebagai dasar pengaturan penyiraman.

*IoT system that monitors solar radiation across 5 horticulture farms in real time and computes the daily solar energy total (kJ/m²) used to schedule irrigation. English summary below.*

---

## Arsitektur

```
Sensor piranometer ──RS485──► USR (gateway Modbus TCP)
                                    │  1× per menit per sensor
                                    ▼
                         Raspberry Pi di kebun
                         ├─ Node.js (modbus-serial) → MariaDB lokal
                         ├─ server-sync.js  → kirim data ke server pusat (retry, tandai "terkirim")
                         ├─ detak_raspi.php → heartbeat tiap 2 menit (status online & antrean)
                         └─ dashboard offline (web lokal, tetap jalan saat internet putus)
                                    │  HTTP + VPN ZeroTier (akses jarak jauh)
                                    ▼
                         Server pusat (PHP + MySQL)
                         ├─ matahari-inti/  → satu kode + satu konfigurasi untuk semua kebun
                         ├─ <kebun>/        → pembungkus tipis per kebun
                         ├─ cron harian     → rekap total kJ/m² per hari
                         └─ dashboard utama → semua kebun, status Raspi, halaman angin, login
```

## Fitur utama

- **Integrasi energi harian.** W/m² per menit diubah menjadi kJ/m² per hari, dihitung dalam jendela 06:00–24:00. Data yang terlambat masuk ditangani dengan menghitung ulang 3 hari terakhir.
- **Penanganan data kosong (mati listrik).** Jeda 5–60 menit dihitung dengan rata-rata nilai sebelum dan sesudahnya. Jeda lebih dari 1 jam tidak dihitung. Di grafik, bagian kosong diberi pita abu dan garis putus-putus. Sebelumnya, satu jeda 30 menit bisa membuat total harian meleset ±10%.
- **Kalibrasi terhadap sensor referensi.** Faktor kalibrasi berlaku per sensor dan per periode, dihitung dari data per menit yang dipasangkan dengan alat REF. Tanggal anomali bisa dikecualikan dari rekap.
- **Satu kode untuk banyak lokasi.** Server dan 5 Raspi memakai kode inti yang identik. Konfigurasi per kebun cukup di `config_matahari.php`.
- **Tahan gangguan internet.** Data tetap tersimpan di Raspi dan otomatis terkirim setelah koneksi kembali. Dashboard offline tetap bisa dibuka di jaringan kebun.
- **Pemantauan kesehatan perangkat.** Kartu status menampilkan Raspi online/offline, jam data terakhir, dan jumlah antrean data yang belum terkirim.
- **Optimasi kueri.** Rekap memakai kolom waktu yang berindeks: waktu hitung turun dari 4,3 detik menjadi 0,1 detik per hari, sehingga error 503 hilang.

## Teknologi

PHP 8 · MySQL / MariaDB · Node.js (modbus-serial, axios, pm2) · Chart.js · Raspberry Pi (Debian) · Modbus RTU/TCP · RS485 · ZeroTier VPN · cron · Apache

## Struktur repo

| Folder | Isi |
|---|---|
| `web/matahari-inti/` | Kode inti: library perhitungan, konfigurasi kebun & kalibrasi, dashboard per kebun, API JSON, cron rekap harian |
| `web/<kebun>/` | Pembungkus per kebun (menetapkan `KEBUN_LOKAL`, lalu memuat kode inti) |
| `web/index.php` | Dashboard utama semua kebun + status Raspi |
| `web/dashboard-angin-all.php` | Dashboard kecepatan & arah angin |
| `web/login.php`, `auth_utama.php` | Login berbasis sesi (tanpa database) |
| `web/heartbeat.php` | Penerima heartbeat dari Raspi |
| `raspi/` | Komponen di Raspberry Pi: sinkronisasi ke server, heartbeat, contoh konfigurasi dashboard offline |

Dashboard offline di Raspi memakai berkas yang **identik** dengan `web/matahari-inti/`, ditambah `raspi/dashboard/db.php` dan `config_lokal.php` (lihat `config_lokal.contoh.php`).

## Menjalankan

1. Atur koneksi database lewat environment variable: `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`.
2. Isi `CRON_KEY` di `web/matahari-inti/config_matahari.php`, lalu ganti user/password di `web/auth_utama.php`.
3. Rekap harian: `php web/matahari-inti/cron_matahari_harian.php <kebun> [tanggal_mulai]`.
4. Di Raspi: `DB_PASS=... SERVER_HOST=... pm2 start raspi/sync/server-sync.js`.

> Kredensial, alamat IP, dan domain asli sudah diganti dengan contoh. Program pembaca Modbus di Raspi tidak disertakan.

---

## English summary

An end-to-end IoT pipeline for monitoring solar radiation at five farms:

- **Edge:** RS485 pyranometers are read over Modbus TCP via a USR gateway by a Node.js service on a Raspberry Pi, once per minute, into a local MariaDB.
- **Sync:** a store-and-forward sync service pushes rows to a central PHP/MySQL server and only marks them sent once the server confirms. No data is lost during internet outages.
- **Analytics:** per-minute irradiance (W/m²) is integrated into daily energy (kJ/m²), with gap-aware interpolation, time-period calibration against a reference sensor, and nightly recap jobs.
- **Dashboards:** an online multi-farm dashboard with authentication and device-health monitoring (heartbeat, sync queue), plus an offline dashboard on every Raspberry Pi.
- **Operations:** five remote devices managed over a ZeroTier VPN, and a single shared codebase deployed to the server and every edge device.
