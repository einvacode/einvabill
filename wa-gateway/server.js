const express = require('express');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { Client, LocalAuth } = require('whatsapp-web.js');

const app = express();
app.use(express.json());
app.use(express.urlencoded({ extended: true }));

// ---------------------------------------------------------------------
// Access control
//
// The gateway is only ever called by wa_proxy.php on the same machine.
// It listens on loopback and requires a shared secret that is generated
// on first start and stored next to this file (.gateway_token). The PHP
// proxy reads the same file. Set WA_GATEWAY_HOST=0.0.0.0 only if PHP
// runs on another host, and then firewall port 3000 accordingly.
// ---------------------------------------------------------------------
const TOKEN_FILE = path.join(__dirname, '.gateway_token');
const AUTH_DIR = path.join(__dirname, '.wwebjs_auth');

// Timeouts to prevent stuck "Initializing" sessions and zombie Chromium RAM leaks
const INIT_TIMEOUT_MS = parseInt(process.env.WA_INIT_TIMEOUT_MS || String(120 * 1000), 10); // 2 min max to get QR or ready
const QR_NO_POLL_TIMEOUT_MS = parseInt(process.env.WA_QR_IDLE_MS || String(90 * 1000), 10); // 90s after user leaves QR page
const QR_MAX_LIFETIME_MS = parseInt(process.env.WA_QR_MAX_MS || String(5 * 60 * 1000), 10);  // 5 min max unscanned QR

let GATEWAY_TOKEN = process.env.WA_GATEWAY_TOKEN || '';
if (!GATEWAY_TOKEN) {
    try {
        GATEWAY_TOKEN = fs.readFileSync(TOKEN_FILE, 'utf8').trim();
    } catch (e) {
        GATEWAY_TOKEN = crypto.randomBytes(32).toString('hex');
        fs.writeFileSync(TOKEN_FILE, GATEWAY_TOKEN + '\n', { mode: 0o600 });
        console.log(`Token gateway baru dibuat di ${TOKEN_FILE}`);
    }
}

function timingSafeEqual(a, b) {
    const ba = Buffer.from(String(a));
    const bb = Buffer.from(String(b));
    return ba.length === bb.length && crypto.timingSafeEqual(ba, bb);
}

app.use((req, res, next) => {
    const given = req.get('X-Gateway-Token') || '';
    if (!given || !timingSafeEqual(given, GATEWAY_TOKEN)) {
        return res.status(401).json({ error: true, message: 'Unauthorized gateway request' });
    }
    next();
});

// Client ids are constrained to the format wa_proxy.php produces.
function safeCid(raw) {
    const cid = String(raw || 'admin');
    return /^[A-Za-z0-9_-]{1,64}$/.test(cid) ? cid : 'admin';
}

function sessionDir(cid) {
    return path.join(AUTH_DIR, 'session-' + cid);
}

function hasSavedSession(cid) {
    const dir = sessionDir(cid);
    try {
        return fs.existsSync(dir) && fs.readdirSync(dir).length > 0;
    } catch (e) {
        return false;
    }
}

function clearStaleLocks(cid) {
    const dir = sessionDir(cid);
    if (!fs.existsSync(dir)) return;
    for (const lockName of ['SingletonLock', 'SingletonCookie', 'SingletonSocket']) {
        const p = path.join(dir, lockName);
        try {
            if (fs.existsSync(p) || fs.lstatSync(p)) {
                fs.unlinkSync(p);
            }
        } catch (e) {
            // ignore missing or busy lock files
        }
    }
}

// Global Client Registry + Persistent Logs/Errors after instance cleanup
const clients = new Map();
const logsByCid = new Map();
const lastErrorByCid = new Map();

function pushLog(cid, msg) {
    const timestamp = new Date().toLocaleString('id-ID');
    let list = logsByCid.get(cid);
    if (!list) {
        list = [];
        logsByCid.set(cid, list);
    }
    list.push({ timestamp, msg });
    if (list.length > 50) list.shift();
    console.log(`[${cid}][${timestamp}] ${msg}`);
}

async function destroyInstance(cid, opts = {}) {
    const { removeSession = false, reason = '' } = opts;
    const instance = clients.get(cid);
    if (instance) {
        clients.delete(cid);
        if (instance.initTimer) clearTimeout(instance.initTimer);
        if (instance.qrWatchdog) clearInterval(instance.qrWatchdog);
        instance.destroying = true;
        if (reason) pushLog(cid, reason);
        try {
            await instance.client.destroy();
        } catch (e) {
            // Best-effort process kill if puppeteer browser survived destroy()
            try {
                const browser = instance.client?.pupBrowser;
                if (browser) await browser.close();
            } catch (_) {}
        }
    }

    if (removeSession) {
        // Brief delay so Chromium releases profile file handles cleanly
        await new Promise(r => setTimeout(r, 400));
        try {
            fs.rmSync(sessionDir(cid), { recursive: true, force: true });
            pushLog(cid, 'Folder sesi lokal dibersihkan.');
        } catch (e) {
            pushLog(cid, `Gagal hapus folder sesi: ${e.message}`);
        }
    }
}

// Helper: Get existing instance, or initialize a new one when requested
function getClientInstance(cid) {
    if (clients.has(cid)) return clients.get(cid);

    lastErrorByCid.delete(cid);
    clearStaleLocks(cid);

    const client = new Client({
        authStrategy: new LocalAuth({ clientId: cid, dataPath: AUTH_DIR }),
        puppeteer: {
            headless: true,
            args: [
                '--no-sandbox',
                '--disable-setuid-sandbox',
                '--disable-dev-shm-usage',
                '--disable-accelerated-2d-canvas',
                '--no-first-run',
                '--no-zygote',
                '--disable-gpu',
                '--disable-extensions',
                '--disable-background-networking',
                '--disable-default-apps',
                '--disable-sync',
                '--mute-audio'
            ]
        }
    });

    const now = Date.now();
    const instance = {
        cid,
        client,
        state: 'initializing', // initializing | qr | authenticated | ready
        isReady: false,
        lastQR: null,
        loadingPercent: null,
        loadingMsg: null,
        startedAt: now,
        qrShownAt: null,
        lastPollAt: now,
        destroying: false,
        initTimer: null,
        qrWatchdog: null,
        addLog: (msg) => pushLog(cid, msg)
    };

    clients.set(cid, instance);

    // Watchdog: if still stuck initializing after INIT_TIMEOUT_MS, kill and report error
    instance.initTimer = setTimeout(() => {
        if (clients.get(cid) !== instance || instance.destroying) return;
        if (instance.state === 'initializing' || instance.state === 'authenticated') {
            const detail = instance.state === 'authenticated'
                ? 'Timeout menunggu WhatsApp Web siap setelah autentikasi. Klik Reset Sesi untuk scan ulang.'
                : 'Timeout inisialisasi perangkat (Chromium/WA Web terlalu lama merespons). Klik Reset Sesi untuk mencoba lagi.';
            lastErrorByCid.set(cid, detail);
            destroyInstance(cid, { reason: `Timeout: ${detail}` });
        }
    }, INIT_TIMEOUT_MS);

    // Watchdog: close unscanned QR browser if user closed the page or left it unscanned too long
    instance.qrWatchdog = setInterval(() => {
        if (clients.get(cid) !== instance || instance.destroying) return;
        if (instance.state !== 'qr') return;
        const idleMs = Date.now() - instance.lastPollAt;
        const lifeMs = instance.qrShownAt ? (Date.now() - instance.qrShownAt) : 0;
        if (idleMs > QR_NO_POLL_TIMEOUT_MS || lifeMs > QR_MAX_LIFETIME_MS) {
            destroyInstance(cid, {
                reason: 'Sesi QR ditutup otomatis karena tidak discan (menghemat RAM server).'
            });
        }
    }, 15000);

    client.on('loading_screen', (percent, message) => {
        if (instance.destroying) return;
        instance.loadingPercent = Number(percent) || 0;
        instance.loadingMsg = message || '';
        if (instance.loadingPercent === 0 || instance.loadingPercent === 50 || instance.loadingPercent >= 99) {
            instance.addLog(`Memuat WhatsApp Web (${instance.loadingPercent}%)...`);
        }
    });

    client.on('qr', (qr) => {
        if (instance.destroying) return;
        if (instance.initTimer) {
            clearTimeout(instance.initTimer);
            instance.initTimer = null;
        }
        instance.state = 'qr';
        instance.lastQR = qr;
        instance.isReady = false;
        if (!instance.qrShownAt) instance.qrShownAt = Date.now();
        instance.addLog('QR Code diperbarui, silakan scan...');
    });

    client.on('authenticated', () => {
        if (instance.destroying) return;
        instance.state = 'authenticated';
        instance.lastQR = null;
        instance.qrShownAt = null;
        instance.addLog('WhatsApp Terautentikasi, menyiapkan sesi...');
        // Start a fresh watchdog in case ready never fires after auth
        if (instance.initTimer) clearTimeout(instance.initTimer);
        instance.initTimer = setTimeout(() => {
            if (clients.get(cid) !== instance || instance.destroying || instance.isReady) return;
            const detail = 'Sesi terautentikasi namun gagal masuk ke status siap. Silakan Reset Sesi.';
            lastErrorByCid.set(cid, detail);
            destroyInstance(cid, { reason: `Timeout: ${detail}` });
        }, INIT_TIMEOUT_MS);
    });

    client.on('auth_failure', (msg) => {
        if (instance.destroying) return;
        const detail = `Autentikasi gagal (${msg || 'sesi kedaluwarsa'}). Silakan scan QR ulang.`;
        lastErrorByCid.set(cid, detail);
        destroyInstance(cid, { removeSession: true, reason: detail });
    });

    client.on('ready', () => {
        if (instance.destroying) return;
        if (instance.initTimer) {
            clearTimeout(instance.initTimer);
            instance.initTimer = null;
        }
        if (instance.qrWatchdog) {
            clearInterval(instance.qrWatchdog);
            instance.qrWatchdog = null;
        }
        instance.state = 'ready';
        instance.isReady = true;
        instance.lastQR = null;
        instance.loadingPercent = 100;
        lastErrorByCid.delete(cid);
        instance.addLog('GATEWAY READY: Berhasil Terhubung!');
    });

    client.on('disconnected', (reason) => {
        if (instance.destroying) return;
        const r = String(reason || 'UNKNOWN');
        const detail = `WhatsApp terputus (${r}).`;
        lastErrorByCid.set(cid, detail);
        destroyInstance(cid, {
            removeSession: r === 'LOGOUT' || r === 'NAVIGATION',
            reason: detail
        });
    });

    instance.addLog('Memulai inisialisasi perangkat...');
    client.initialize().catch(err => {
        if (instance.destroying) return;
        const detail = `Gagal inisialisasi: ${err.message}`;
        lastErrorByCid.set(cid, detail);
        destroyInstance(cid, { reason: detail });
    });

    return instance;
}

// API Endpoints
app.get('/status', (req, res) => {
    const cid = safeCid(req.query.cid);
    const wantInit = req.query.init === '1' || req.query.init === 'true';
    const forceRetry = req.query.retry === '1';

    let instance = clients.get(cid);

    if (!instance) {
        const lastErr = lastErrorByCid.get(cid) || null;
        // If there was an error and user didn't explicitly request retry, report the error instead of spinning infinitely
        if (lastErr && !forceRetry) {
            return res.json({
                connected: false,
                qr_available: false,
                state: 'error',
                error_detail: lastErr,
                message: lastErr
            });
        }
        // Only spawn Chromium if user is on the WA device page (init=1) OR already has a saved session
        if (wantInit || hasSavedSession(cid)) {
            instance = getClientInstance(cid);
        } else {
            return res.json({
                connected: false,
                qr_available: false,
                state: 'idle',
                needs_init: true,
                message: 'Belum terhubung'
            });
        }
    }

    if (wantInit) {
        instance.lastPollAt = Date.now();
    }

    let message = 'Initializing';
    if (instance.isReady) {
        message = 'Connected';
    } else if (instance.lastQR) {
        message = 'QR Ready';
    } else if (instance.state === 'authenticated') {
        message = 'Menyinkronkan sesi WhatsApp...';
    } else if (instance.loadingPercent !== null) {
        message = `Memuat WhatsApp Web (${instance.loadingPercent}%)`;
    } else {
        message = 'Menyiapkan browser sesi...';
    }

    res.json({
        connected: instance.isReady,
        qr_available: !!instance.lastQR,
        state: instance.state,
        loading_percent: instance.loadingPercent,
        message
    });
});

app.get('/qr', (req, res) => {
    const cid = safeCid(req.query.cid);
    const instance = clients.get(cid) || getClientInstance(cid);
    instance.lastPollAt = Date.now();
    res.json({ qr: instance.lastQR });
});

app.get('/logs', (req, res) => {
    const cid = safeCid(req.query.cid);
    res.json(logsByCid.get(cid) || []);
});

app.post('/send', async (req, res) => {
    const { phone, message } = req.body;
    const clientId = safeCid(req.body.cid);
    const instance = clients.get(clientId) || (hasSavedSession(clientId) ? getClientInstance(clientId) : null);

    if (!instance || !instance.isReady) {
        pushLog(clientId, `Gagal mengirim ke ${phone}: Perangkat belum siap`);
        return res.status(400).json({ error: true, message: 'Gateway belum siap' });
    }

    if (!phone || !message) {
        return res.status(400).json({ error: true, message: 'Nomor dan pesan wajib diisi' });
    }

    try {
        let formattedPhone = String(phone).replace(/[^0-9]/g, '');
        if (formattedPhone.startsWith('0')) {
            formattedPhone = '62' + formattedPhone.slice(1);
        }
        const target = formattedPhone + '@c.us';

        await instance.client.sendMessage(target, String(message));
        instance.addLog(`Pesan berhasil dikirim ke: ${formattedPhone}`);
        res.json({ error: false, message: 'Pesan terkirim' });
    } catch (err) {
        instance.addLog(`Error mengirim ke ${phone}: ${err.message}`);
        res.status(500).json({ error: true, message: 'Gagal mengirim: ' + err.message });
    }
});

app.post('/logout', async (req, res) => {
    const clientId = safeCid(req.body.cid);
    const instance = clients.get(clientId);
    lastErrorByCid.delete(clientId);

    try {
        if (instance && instance.isReady) {
            await instance.client.logout().catch(() => {});
        }
        await destroyInstance(clientId, {
            removeSession: true,
            reason: 'Sesi diputus manual oleh pengguna.'
        });
        res.json({ error: false, message: 'Logged out' });
    } catch (err) {
        await destroyInstance(clientId, { removeSession: true });
        res.status(500).json({ error: true, message: 'Gagal logout: ' + err.message });
    }
});

app.post('/reset', async (req, res) => {
    const clientId = safeCid(req.body.cid);
    const removeSession = req.body.clear_session !== false;
    lastErrorByCid.delete(clientId);

    try {
        await destroyInstance(clientId, {
            removeSession,
            reason: 'Sesi direset manual oleh pengguna.'
        });
        // Immediately spin up a fresh instance so QR appears right away
        getClientInstance(clientId);
        res.json({ error: false, message: 'Sesi berhasil direset, menyiapkan QR baru...' });
    } catch (err) {
        res.status(500).json({ error: true, message: 'Gagal reset sesi: ' + err.message });
    }
});

// Graceful shutdown: close all Chromium browsers cleanly to avoid stale SingletonLock files
async function shutdown(signal) {
    console.log(`Menerima ${signal}, menutup semua sesi WhatsApp...`);
    const activeIds = Array.from(clients.keys());
    await Promise.all(activeIds.map(id => destroyInstance(id, { reason: 'Server dimatikan.' })));
    process.exit(0);
}
process.on('SIGINT', () => shutdown('SIGINT'));
process.on('SIGTERM', () => shutdown('SIGTERM'));

const PORT = parseInt(process.env.WA_GATEWAY_PORT || '3000', 10);
const HOST = process.env.WA_GATEWAY_HOST || '127.0.0.1';
app.listen(PORT, HOST, () => {
    console.log(`WhatsApp Multi-Instance Gateway running on ${HOST}:${PORT}`);
});
