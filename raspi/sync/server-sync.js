/**
 * MODUL SINKRONISASI DATA SENSOR (GATEWAY CLIENT)
 * ------------------------------------------------
 * Deskripsi: Mengirim data lokal yang belum tersinkronisasi ke server pusat.
 * Platform : Node.js (Raspberry Pi)
 *
 * Konfigurasi bisa di-override lewat environment variable (lihat CONFIG),
 * jadi password/token tidak perlu ditulis di file ini.
 */

const mysql = require('mysql2/promise');
const axios = require('axios');

// --- KONFIGURASI ---------------------------------------------------------
const env = process.env;

const GATEWAY_LOCATION = env.GATEWAY_LOCATION || 'dokan'; // 'dokan', 'nagalingga', 'smik', 'portibi', 'ajinembah'
const SERVER_HOST      = env.SERVER_HOST      || 'example.com';
const SERVER_PORT      = Number(env.SERVER_PORT || 4000);
const SERVER_ENDPOINT  = `http://${SERVER_HOST}:${SERVER_PORT}/api/${GATEWAY_LOCATION}/sync-sensor`;

// Token opsional. Kalau diisi, dikirim di header "X-Sync-Token".
// Server yang belum memeriksa token akan mengabaikannya (aman dipasang duluan).
const SYNC_TOKEN = env.SYNC_TOKEN || '';

const DB_CONFIG = {
    host: env.DB_HOST || '127.0.0.1',
    user: env.DB_USER || 'root',
    password: env.DB_PASS || '',   // isi lewat environment variable DB_PASS
    database: env.DB_NAME || 'datasensor',
    timezone: '+07:00',
    dateStrings: true,
    connectionLimit: 2,
    waitForConnections: true,
};

const BATCH_LIMIT     = Number(env.BATCH_LIMIT || 50);   // jumlah data per pengiriman
const SYNC_INTERVAL   = Number(env.SYNC_INTERVAL || 10000); // jeda normal antar putaran (ms)
const CATCHUP_DELAY   = 1000;   // jeda saat masih ada antrean (batch penuh)
const MAX_ERROR_DELAY = 60000;  // jeda maksimum saat error berturut-turut
const HTTP_TIMEOUT    = 15000;

// --- STATE ---------------------------------------------------------------
const pool = mysql.createPool(DB_CONFIG);
let errorStreak = 0;
let stopping = false;
let timer = null;
let running = null; // Promise putaran yang sedang berjalan

/**
 * Satu putaran sinkronisasi.
 * Mengembalikan jumlah baris yang diambil dari antrean (untuk menentukan jeda berikutnya).
 */
async function executeSync() {
    // [1] Ambil data yang belum terkirim
    const [rows] = await pool.query(
        'SELECT * FROM datasensor WHERE statusSync = 0 ORDER BY id ASC LIMIT ?',
        [BATCH_LIMIT]
    );
    if (rows.length === 0) return 0;

    log(`Menemukan ${rows.length} data antrean.`);

    // [2] Kirim ke server pusat
    const headers = { 'Content-Type': 'application/json' };
    if (SYNC_TOKEN) headers['X-Sync-Token'] = SYNC_TOKEN;

    const response = await axios.post(SERVER_ENDPOINT, rows, { timeout: HTTP_TIMEOUT, headers });

    // [3] Validasi respon
    const body = response.data || {};
    if (!body.success) {
        log(`WARNING: Server merespons tetapi gagal menyimpan. Pesan: ${body.message}`);
        return rows.length;
    }
    if (!Array.isArray(body.saved_ids)) {
        log('WARNING: Respon server tidak berisi saved_ids yang valid, status lokal tidak diubah.');
        return rows.length;
    }

    // Hanya tandai id yang memang ada di batch ini
    const sentIds  = new Set(rows.map(r => r.id));
    const savedIds = body.saved_ids.map(Number).filter(id => sentIds.has(id));

    if (savedIds.length > 0) {
        await pool.query(
            'UPDATE datasensor SET statusSync = 1, dateSync = NOW() WHERE id IN (?)',
            [savedIds]
        );
        log(`SUKSES: ${savedIds.length}/${rows.length} data berhasil disinkronisasi.`);
    }
    if (savedIds.length < rows.length) {
        log(`WARNING: ${rows.length - savedIds.length} data tidak dikonfirmasi server, akan dicoba lagi.`);
    }
    return rows.length;
}

/**
 * Loop utama: putaran berikutnya baru dijadwalkan SETELAH putaran ini selesai,
 * jadi tidak mungkin ada dua putaran berjalan bersamaan (penyebab data ganda).
 */
async function loop() {
    let delay = SYNC_INTERVAL;
    try {
        running = executeSync();
        const count = await running;
        errorStreak = 0;
        // Batch penuh → kemungkinan masih ada antrean, lanjut cepat
        if (count >= BATCH_LIMIT) delay = CATCHUP_DELAY;
    } catch (error) {
        handleSyncError(error);
        errorStreak++;
        // Jeda bertambah saat error berturut-turut: 10s, 20s, 40s, maks 60s
        delay = Math.min(SYNC_INTERVAL * 2 ** (errorStreak - 1), MAX_ERROR_DELAY);
        log(`Mencoba lagi dalam ${Math.round(delay / 1000)} detik.`);
    } finally {
        running = null;
    }
    if (!stopping) timer = setTimeout(loop, delay);
}

/**
 * Penanganan error (debugging)
 */
function handleSyncError(error) {
    if (error.response) {
        log(`ERROR SERVER [${error.response.status}]: ${JSON.stringify(error.response.data)}`);
    } else if (error.request) {
        log(`ERROR KONEKSI: Tidak ada respon dari server ${SERVER_HOST}.`);
        log(`Detail Teknis: ${error.code} - ${error.message}`);
    } else {
        log(`SYSTEM ERROR: ${error.code || ''} ${error.message}`);
    }
}

/**
 * Log dengan waktu WIB (Asia/Jakarta), bukan UTC
 */
const fmtWIB = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Asia/Jakarta',
    year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
});
function log(message) {
    console.log(`[${fmtWIB.format(new Date())} WIB] ${message}`);
}

/**
 * Berhenti dengan rapi: tunggu putaran yang sedang jalan, lalu tutup koneksi DB
 */
async function shutdown(signal) {
    if (stopping) return;
    stopping = true;
    log(`Menerima ${signal}, menghentikan service...`);
    clearTimeout(timer);
    try { if (running) await running; } catch (_) { /* sudah dicatat di loop */ }
    await pool.end().catch(() => {});
    log('Service berhenti.');
    process.exit(0);
}
process.on('SIGINT',  () => shutdown('SIGINT'));
process.on('SIGTERM', () => shutdown('SIGTERM'));

// --- EKSEKUSI PROGRAM ----------------------------------------------------
console.log('=== SERVICE SINKRONISASI DATA SENSOR ===');
console.log(`Target Server : ${SERVER_ENDPOINT}`);
console.log(`Lokasi Sensor : ${GATEWAY_LOCATION}`);
console.log(`Token         : ${SYNC_TOKEN ? 'aktif' : 'tidak dipakai'}`);
console.log('Service berjalan...');

loop();
