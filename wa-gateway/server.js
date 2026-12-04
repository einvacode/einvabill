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
const AUTH_TIMEOUT_MS = parseInt(process.env.WA_AUTH_TIMEOUT_MS || String(180 * 1000), 10); // 3 min max to sync after auth
const QR_NO_POLL_TIMEOUT_MS = parseInt(process.env.WA_QR_IDLE_MS || String(90 * 1000), 10); // 90s after user leaves QR page
const QR_MAX_LIFETIME_MS = parseInt(process.env.WA_QR_MAX_MS || String(5 * 60 * 1000), 10);  // 5 min max unscanned QR

let GATEWAY_TOKEN = process.env.WA_GATEWAY_TOKEN || '';
if (!GATEWAY_TOKEN) {
    try {
        GATEWAY_TOKEN = fs.readFileSync(TOKEN_FILE, 'utf8').trim();
    } catch (e) {
        GATEWAY_TOKEN = crypto.randomBytes(32).toString('hex');
        // Readable by local web server user (e.g. www-data) while blocked from HTTP by .htaccess & router.php
        fs.writeFileSync(TOKEN_FILE, GATEWAY_TOKEN + '\n', { mode: 0o644 });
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

function pairedMarkerPath(cid) {
    return path.join(sessionDir(cid), '.paired');
}

function unpairedMarkerPath(cid) {
    return path.join(sessionDir(cid), '.unpaired');
}

function isSessionPaired(cid) {
    const dir = sessionDir(cid);
    try {
        if (!fs.existsSync(dir)) return false;
        if (fs.existsSync(pairedMarkerPath(cid))) return true;
        if (fs.existsSync(unpairedMarkerPath(cid))) return false;
        // Backwards compatibility for sessions created before .paired marker existed
        const waIdb = path.join(dir, 'Default', 'IndexedDB', 'https_web.whatsapp.com_0.indexeddb.leveldb');
        return fs.existsSync(waIdb);
    } catch (e) {
        return false;
    }
}

function markSessionPaired(cid) {
    try {
        const dir = sessionDir(cid);
        if (!fs.existsSync(dir)) fs.mkdirSync(dir, { recursive: true });
        try { fs.unlinkSync(unpairedMarkerPath(cid)); } catch (_) {}
        fs.writeFileSync(pairedMarkerPath(cid), String(Date.now()) + '\n');
    } catch (_) {}
}

function markSessionUnpaired(cid) {
    try {
        if (isSessionPaired(cid)) return;
        const dir = sessionDir(cid);
        if (!fs.existsSync(dir)) fs.mkdirSync(dir, { recursive: true });
        fs.writeFileSync(unpairedMarkerPath(cid), String(Date.now()) + '\n');
    } catch (_) {}
}

function hasSavedSession(cid) {
    return isSessionPaired(cid);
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

async function removeSessionDirSafe(cid) {
    const dir = sessionDir(cid);
    if (!fs.existsSync(dir)) return;
    // Retry briefly so Chromium finishes releasing profile file handles cleanly
    let lastErr = null;
    for (let attempt = 0; attempt < 5; attempt++) {
        await new Promise(r => setTimeout(r, attempt === 0 ? 400 : 500));
        try {
            fs.rmSync(dir, { recursive: true, force: true });
            pushLog(cid, 'Folder sesi lokal dibersihkan.');
            return;
        } catch (e) {
            lastErr = e;
        }
    }
    if (lastErr) {
        pushLog(cid, `Gagal hapus folder sesi: ${lastErr.message}`);
    }
}

// Global Client Registry + Persistent Logs/Errors + In-Flight Destruction Locks
const clients = new Map();
const logsByCid = new Map();
const lastErrorByCid = new Map();
const destroyingByCid = new Map();
const authRecoveryCountByCid = new Map();
const AUTH_STALL_RECOVER_MS = parseInt(process.env.WA_AUTH_RECOVER_MS || String(45 * 1000), 10); // 45s stuck after auth -> auto soft-reconnect once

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

    // Wait for any in-flight destruction on this cid so two cleanups never collide
    if (destroyingByCid.has(cid)) {
        try { await destroyingByCid.get(cid); } catch (_) {}
        if (removeSession) {
            await removeSessionDirSafe(cid);
        }
        return;
    }

    const job = (async () => {
        const instance = clients.get(cid);
        if (instance) {
            clients.delete(cid);
            if (instance.initTimer) clearTimeout(instance.initTimer);
            if (instance.qrWatchdog) clearInterval(instance.qrWatchdog);
            if (instance.authProbe) clearInterval(instance.authProbe);
            instance.destroying = true;
            if (reason) pushLog(cid, reason);

            const browser = instance.client?.pupBrowser;
            try {
                await Promise.race([
                    instance.client.destroy(),
                    new Promise((_, reject) => setTimeout(() => reject(new Error('destroy timeout')), 8000))
                ]);
            } catch (e) {
                try {
                    if (browser) await browser.close();
                } catch (_) {}
                try {
                    const proc = browser?.process?.();
                    if (proc && !proc.killed) proc.kill('SIGKILL');
                } catch (_) {}
            }
        }

        if (removeSession) {
            await removeSessionDirSafe(cid);
        }
    })();

    destroyingByCid.set(cid, job);
    try {
        await job;
    } finally {
        if (destroyingByCid.get(cid) === job) {
            destroyingByCid.delete(cid);
        }
    }
}

// Helper: Get existing instance, or initialize a new one when requested
function getClientInstance(cid) {
    if (destroyingByCid.has(cid)) return null;
    if (clients.has(cid)) return clients.get(cid);

    lastErrorByCid.delete(cid);
    clearStaleLocks(cid);
    markSessionUnpaired(cid);

    const webCacheMode = String(process.env.WA_WEB_CACHE || 'none').toLowerCase();
    const clientOptions = {
        authStrategy: new LocalAuth({ clientId: cid, dataPath: AUTH_DIR }),
        puppeteer: {
            headless: true,
            args: [
                '--no-sandbox',
                '--disable-setuid-sandbox',
                '--disable-dev-shm-usage',
                '--disable-accelerated-2d-canvas',
                '--no-first-run',
                '--disable-gpu',
                '--disable-extensions',
                '--disable-background-networking',
                '--disable-default-apps',
                '--disable-sync',
                '--mute-audio'
            ]
        }
    };
    // Avoid stale .wwebjs_cache HTML mismatches that cause authenticated -> ready hangs
    if (webCacheMode === 'none') {
        clientOptions.webVersionCache = { type: 'none' };
    }
    const client = new Client(clientOptions);

    const now = Date.now();
    const instance = {
        cid,
        client,
        state: 'initializing', // initializing | qr | authenticated | ready
        isReady: false,
        lastQR: null,
        phone: null,
        pushname: null,
        loadingPercent: null,
        loadingMsg: null,
        startedAt: now,
        authenticatedAt: null,
        lastProgressAt: now,
        qrShownAt: null,
        lastPollAt: now,
        destroying: false,
        browserWatchAttached: false,
        pageWatchAttached: false,
        pageErrorsLogged: 0,
        injectHintLogged: false,
        initTimer: null,
        qrWatchdog: null,
        authProbe: null,
        addLog: (msg) => pushLog(cid, msg)
    };

    function markInstanceReady(extra = {}) {
        if (instance.destroying || instance.isReady) return;
        markSessionPaired(cid);
        authRecoveryCountByCid.delete(cid);
        if (instance.initTimer) {
            clearTimeout(instance.initTimer);
            instance.initTimer = null;
        }
        if (instance.qrWatchdog) {
            clearInterval(instance.qrWatchdog);
            instance.qrWatchdog = null;
        }
        if (instance.authProbe) {
            clearInterval(instance.authProbe);
            instance.authProbe = null;
        }
        instance.state = 'ready';
        instance.isReady = true;
        instance.lastQR = null;
        instance.loadingPercent = 100;
        instance.phone = extra.phone || client.info?.wid?.user || null;
        instance.pushname = extra.pushname || client.info?.pushname || null;
        lastErrorByCid.delete(cid);
        const label = instance.phone ? ` (${instance.phone})` : '';
        const via = extra.via ? ` [${extra.via}]` : '';
        instance.addLog(`GATEWAY READY: Berhasil Terhubung${label}!${via}`);
    }

    function armInitTimeout(ms, authStage = false) {
        if (instance.initTimer) clearTimeout(instance.initTimer);
        instance.initTimer = setTimeout(() => {
            if (clients.get(cid) !== instance || instance.destroying || instance.isReady) return;
            if (instance.state === 'initializing' || instance.state === 'authenticated') {
                const detail = authStage || instance.state === 'authenticated'
                    ? 'Timeout menunggu WhatsApp Web siap setelah autentikasi. Pastikan whatsapp-web.js sudah v1.34.8 (jalankan "npm install" di wa-gateway) lalu coba Reset Sesi.'
                    : 'Timeout inisialisasi perangkat (Chromium/WA Web terlalu lama merespons). Klik Reset Sesi untuk mencoba lagi.';
                lastErrorByCid.set(cid, detail);
                destroyInstance(cid, {
                    removeSession: !isSessionPaired(cid),
                    reason: `Timeout: ${detail}`
                });
            }
        }, ms);
    }

    function attachBrowserCrashListener() {
        if (!instance.browserWatchAttached && client.pupBrowser) {
            instance.browserWatchAttached = true;
            client.pupBrowser.on('disconnected', () => {
                if (clients.get(cid) !== instance || instance.destroying) return;
                const detail = 'Browser WhatsApp berhenti mendadak (kemungkinan RAM server penuh). Klik Muat Ulang / Reset Sesi.';
                lastErrorByCid.set(cid, detail);
                destroyInstance(cid, { reason: detail });
            });
        }
        if (!instance.pageWatchAttached && client.pupPage) {
            instance.pageWatchAttached = true;
            client.pupPage.on('pageerror', (err) => {
                if (instance.destroying || instance.pageErrorsLogged >= 3) return;
                instance.pageErrorsLogged++;
                const msg = String(err?.message || err || '').slice(0, 140);
                if (msg) instance.addLog(`WA Web error: ${msg}`);
            });
        }
    }

    function startPostAuthProbe() {
        if (instance.authProbe) clearInterval(instance.authProbe);
        instance.authProbe = setInterval(async () => {
            if (clients.get(cid) !== instance || instance.destroying || instance.isReady) {
                if (instance.authProbe) { clearInterval(instance.authProbe); instance.authProbe = null; }
                return;
            }
            if (instance.state !== 'authenticated') return;

            attachBrowserCrashListener();
            const authElapsed = Date.now() - (instance.authenticatedAt || now);
            const idleProgress = Date.now() - (instance.lastProgressAt || now);

            // Inspect live WA Web state inside Puppeteer
            let diag = null;
            try {
                if (client.pupPage && !client.pupPage.isClosed()) {
                    diag = await Promise.race([
                        client.pupPage.evaluate(() => {
                            const hasStore = typeof window.Store !== 'undefined' && !!window.Store;
                            const hasWWebJS = typeof window.WWebJS !== 'undefined' && !!window.WWebJS;
                            const appState = hasStore && window.Store.AppState ? window.Store.AppState.state : null;
                            const hasSend = hasStore && !!(window.Store.SendMessage || window.Store.Msg);
                            const hasChatUI = !!document.querySelector('#pane-side, [data-testid="chat-list"]');
                            const wid = hasStore && window.Store.Conn && window.Store.Conn.wid ? window.Store.Conn.wid.user : null;
                            const pushname = hasStore && window.Store.Conn ? window.Store.Conn.pushname : null;
                            return { hasStore, hasWWebJS, appState, hasSend, hasChatUI, wid, pushname };
                        }),
                        new Promise((_, rej) => setTimeout(() => rej(new Error('probe timeout')), 3000))
                    ]);
                }
            } catch (_) {}

            if (clients.get(cid) !== instance || instance.destroying || instance.isReady) return;

            // Case 1: WA Web is already CONNECTED & WWebJS bridge is loaded, but ready event was missed
            if (diag && diag.hasWWebJS && diag.hasSend && (diag.appState === 'CONNECTED' || (diag.hasChatUI && authElapsed >= 15000))) {
                markInstanceReady({ phone: diag.wid, pushname: diag.pushname, via: 'auto-sync' });
                return;
            }

            // Case 2: Stuck after fresh QR scan (SPA reload race) -> soft-reconnect once WITHOUT losing saved session
            if (authElapsed >= AUTH_STALL_RECOVER_MS && idleProgress >= 20000) {
                const tries = authRecoveryCountByCid.get(cid) || 0;
                if (tries < 1) {
                    authRecoveryCountByCid.set(cid, tries + 1);
                    if (instance.authProbe) { clearInterval(instance.authProbe); instance.authProbe = null; }
                    instance.addLog('Sinkronisasi sesi tertahan, menyambung ulang otomatis (tanpa scan QR ulang)...');
                    await destroyInstance(cid, { removeSession: false });
                    getClientInstance(cid);
                    return;
                }
                if (diag && diag.hasChatUI && !diag.hasWWebJS && !instance.injectHintLogged) {
                    instance.injectHintLogged = true;
                    instance.addLog('WA Web sudah login tetapi modul injeksi tertahan. Jalankan "npm install" di wa-gateway lalu restart server.');
                }
            }
        }, 5000);
    }

    clients.set(cid, instance);

    // Watchdog: if still stuck initializing after INIT_TIMEOUT_MS, kill and report error
    armInitTimeout(INIT_TIMEOUT_MS, false);

    // Watchdog: close unscanned QR browser if user closed the page or left it unscanned too long
    instance.qrWatchdog = setInterval(() => {
        if (clients.get(cid) !== instance || instance.destroying) return;
        if (instance.state !== 'qr') return;
        const idleMs = Date.now() - instance.lastPollAt;
        const lifeMs = instance.qrShownAt ? (Date.now() - instance.qrShownAt) : 0;
        if (idleMs > QR_NO_POLL_TIMEOUT_MS || lifeMs > QR_MAX_LIFETIME_MS) {
            destroyInstance(cid, {
                removeSession: !isSessionPaired(cid),
                reason: 'Sesi QR ditutup otomatis karena tidak discan (menghemat RAM server).'
            });
        }
    }, 15000);

    client.on('loading_screen', (percent, message) => {
        if (instance.destroying) return;
        attachBrowserCrashListener();
        const pct = Number(percent) || 0;
        const progressed = instance.loadingPercent === null || pct > instance.loadingPercent;
        instance.loadingPercent = pct;
        instance.loadingMsg = message || '';
        if (progressed) {
            instance.lastProgressAt = Date.now();
        }
        // Give active loading screens fresh breathing room instead of killing mid-sync
        if (progressed && (instance.state === 'initializing' || instance.state === 'authenticated')) {
            armInitTimeout(instance.state === 'authenticated' ? AUTH_TIMEOUT_MS : INIT_TIMEOUT_MS, instance.state === 'authenticated');
        }
        if (pct === 0 || pct === 50 || pct >= 99) {
            instance.addLog(`Memuat WhatsApp Web (${pct}%)...`);
        }
    });

    client.on('qr', (qr) => {
        if (instance.destroying) return;
        attachBrowserCrashListener();
        if (instance.initTimer) {
            clearTimeout(instance.initTimer);
            instance.initTimer = null;
        }
        instance.state = 'qr';
        instance.lastQR = qr;
        instance.isReady = false;
        authRecoveryCountByCid.delete(cid);
        if (!instance.qrShownAt) instance.qrShownAt = Date.now();
        instance.addLog('QR Code diperbarui, silakan scan...');
    });

    client.on('authenticated', () => {
        if (instance.destroying) return;
        attachBrowserCrashListener();
        markSessionPaired(cid);
        instance.state = 'authenticated';
        instance.authenticatedAt = Date.now();
        instance.lastProgressAt = Date.now();
        instance.lastQR = null;
        instance.qrShownAt = null;
        instance.addLog('WhatsApp Terautentikasi, menyiapkan sesi...');
        // Start a fresh watchdog + post-auth probe in case ready event stalls after pairing
        armInitTimeout(AUTH_TIMEOUT_MS, true);
        startPostAuthProbe();
    });

    client.on('auth_failure', (msg) => {
        if (instance.destroying) return;
        authRecoveryCountByCid.delete(cid);
        const detail = `Autentikasi gagal (${msg || 'sesi kedaluwarsa'}). Silakan scan QR ulang.`;
        lastErrorByCid.set(cid, detail);
        destroyInstance(cid, { removeSession: true, reason: detail });
    });

    client.on('ready', () => {
        if (instance.destroying) return;
        attachBrowserCrashListener();
        markInstanceReady();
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
    client.initialize().then(() => {
        attachBrowserCrashListener();
    }).catch(err => {
        if (instance.destroying) return;
        const detail = `Gagal inisialisasi: ${err.message}`;
        lastErrorByCid.set(cid, detail);
        destroyInstance(cid, {
            removeSession: !isSessionPaired(cid),
            reason: detail
        });
    });

    return instance;
}

// API Endpoints
app.get('/status', (req, res) => {
    const cid = safeCid(req.query.cid);
    const wantInit = req.query.init === '1' || req.query.init === 'true';
    const forceRetry = req.query.retry === '1';

    // Never spawn a colliding Chromium while the previous session is still shutting down
    if (destroyingByCid.has(cid)) {
        return res.json({
            connected: false,
            qr_available: false,
            state: 'resetting',
            message: 'Membersihkan sesi lama...'
        });
    }

    let instance = clients.get(cid);

    // Detect silent browser crash (e.g. OOM killer on VPS)
    if (instance && !instance.destroying && instance.client?.pupBrowser && !instance.client.pupBrowser.isConnected()) {
        const detail = 'Browser WhatsApp berhenti mendadak. Klik Muat Ulang / Reset Sesi.';
        lastErrorByCid.set(cid, detail);
        destroyInstance(cid, { reason: detail });
        return res.json({
            connected: false,
            qr_available: false,
            state: 'error',
            error_detail: detail,
            message: detail
        });
    }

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
        // Only spawn Chromium if user is on the WA device page (init=1) OR already has a paired session
        if (wantInit || hasSavedSession(cid)) {
            instance = getClientInstance(cid);
            if (!instance) {
                return res.json({
                    connected: false,
                    qr_available: false,
                    state: 'resetting',
                    message: 'Membersihkan sesi lama...'
                });
            }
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
        phone: instance.phone || null,
        pushname: instance.pushname || null,
        message
    });
});

app.get('/qr', (req, res) => {
    const cid = safeCid(req.query.cid);
    if (destroyingByCid.has(cid)) {
        return res.json({ qr: null, state: 'resetting' });
    }
    const instance = clients.get(cid);
    if (instance) {
        instance.lastPollAt = Date.now();
    }
    res.json({ qr: instance ? instance.lastQR : null, state: instance ? instance.state : 'idle' });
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
        let target = formattedPhone + '@c.us';
        try {
            const numberId = await instance.client.getNumberId(formattedPhone);
            const serialized = numberId && (numberId._serialized || numberId.$1);
            if (serialized) {
                target = serialized;
            }
        } catch (_) {
            // Fall back to formattedPhone@c.us if getNumberId is unavailable
        }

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
    authRecoveryCountByCid.delete(clientId);

    try {
        if (instance && instance.isReady) {
            await Promise.race([
                instance.client.logout().catch(() => {}),
                new Promise(r => setTimeout(r, 5000))
            ]);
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
    authRecoveryCountByCid.delete(clientId);

    try {
        await destroyInstance(clientId, {
            removeSession,
            reason: 'Sesi direset manual oleh pengguna.'
        });
        // Immediately spin up a fresh instance only after full cleanup finished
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
