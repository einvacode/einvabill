<?php
// Protection: Any logged-in user can access their own gateway
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php?page=login");
    exit;
}
?>

<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h2 class="m-0 text-xl font-bold sm:text-2xl"><?= ($_SESSION['user_role'] === 'admin' ? 'WhatsApp gateway' : 'Perangkat WhatsApp') ?></h2>
        <div id="admin-wa-status" class="mt-1 text-sm text-muted-foreground">Mengecek status...</div>
    </div>
    <div class="flex flex-wrap gap-2">
        <button type="button" id="btn-reset-wa" onclick="resetWA()" class="ui-btn ui-btn-outline"><i class="fas fa-rotate-right"></i> Reset sesi</button>
        <a href="index.php?page=<?= $_SESSION['user_role'] === 'admin' ? 'admin_dashboard' : ($_SESSION['user_role'] === 'partner' ? 'partner' : 'collector') ?>" class="ui-btn ui-btn-outline"><i class="fas fa-arrow-left"></i> Kembali</a>
    </div>
</div>

<div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
    <!-- QR Code Section -->
    <div class="ui-card p-5 text-center sm:p-6">
        <div id="qr-container" class="mb-4 inline-block min-h-[240px] min-w-[220px] max-w-full rounded-md border border-solid border-border bg-white p-4">
            <div id="qrcode" style="display:flex; justify-content:center; align-items:center; height:200px;">
                <div class="text-[13px] text-muted-foreground"><i class="fas fa-spinner fa-spin"></i> Memuat QR code...</div>
            </div>
        </div>

        <div id="wa-connection-tip" class="mx-auto max-w-[300px] text-[13px] leading-relaxed text-muted-foreground">
            <p class="m-0">Silakan scan QR code di atas menggunakan menu <strong>Perangkat tertaut</strong> pada WhatsApp HP Anda.</p>
            <p class="m-0 mt-2 text-xs">Jika QR tidak muncul lebih dari 1 menit, klik tombol <strong>Reset sesi</strong> di atas.</p>
        </div>

        <div id="wa-connected-box" class="p-5" style="display:none;">
            <div class="text-lg font-bold text-signal">Terhubung</div>
            <p class="m-0 mt-1 text-[13px] text-muted-foreground">Sistem siap mengirim tagihan otomatis.</p>
            <button type="button" onclick="logoutWA()" class="ui-btn ui-btn-sm ui-btn-outline text-danger mt-5"><i class="fas fa-sign-out-alt"></i> Putuskan koneksi</button>
        </div>
    </div>

    <!-- Info & Stats Section -->
    <div class="flex flex-col gap-4">
        <div class="ui-card p-5">
            <h3 class="m-0 mb-3 text-[15px] font-bold">Cara kerja gateway</h3>
            <ul class="m-0 pl-5 text-sm leading-relaxed text-muted-foreground">
                <li>Gateway berfungsi sebagai "WhatsApp Web" bagi sistem.</li>
                <li>Sistem tidak menyimpan nomor tujuan atau pesan selain untuk keperluan pengiriman sementara.</li>
                <li><strong>Setiap pesan masal akan diberikan jeda 10 detik otomatis</strong> untuk menjaga keamanan nomor Anda dari blokir.</li>
            </ul>
        </div>

        <div class="ui-card p-5">
            <h3 class="m-0 mb-3 text-[15px] font-bold">Aktivitas terakhir</h3>
            <style>
                #wa-logs { scrollbar-width: thin; }
                #wa-logs::-webkit-scrollbar { width: 6px; }
                #wa-logs::-webkit-scrollbar-thumb { background: #D9E0E2; border-radius: 3px; }
            </style>
            <div id="wa-logs" class="max-h-[200px] overflow-y-auto rounded-md bg-muted p-3 font-mono text-[11px] leading-relaxed text-foreground">
                <div class="text-muted-foreground">&gt; Menunggu aktivitas gateway...</div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
let qrcodeObj = null;
let currentQR = "";
let isRefreshingWA = false;

function escapeWaHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, ch => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[ch]));
}

/**
 * REFRESH GATEWAY STATUS
 * Standardized to use the WAApiProxy (wa_proxy.php)
 */
async function refreshGateway(retry = false) {
    if (isRefreshingWA) return;
    isRefreshingWA = true;

    const qrcodeEl = document.getElementById('qrcode');
    const logsEl = document.getElementById('wa-logs');
    const tipEl = document.getElementById('wa-connection-tip');
    const qrCont = document.getElementById('qr-container');
    const connBox = document.getElementById('wa-connected-box');
    const statusEl = document.getElementById('admin-wa-status');

    try {
        // 1. Fetch Status (with init=1 because user is on the WA Gateway page)
        const statusUrl = WAApiProxy + 'status&init=1' + (retry ? '&retry=1' : '') + '&cid=' + encodeURIComponent(WAGatewayCID);
        const response = await fetch(statusUrl);
        const data = await response.json();

        if (data.error) {
            currentQR = "";
            qrcodeObj = null;
            const errMsg = escapeWaHtml(data.debug?.curl_error || data.message || 'Node.js server not responding');
            qrcodeEl.innerHTML = `<div style="color:#ef4444; font-size:12px; font-weight:700; text-align:center;"><i class="fas fa-exclamation-triangle"></i> GATEWAY OFFLINE<br><span style="font-weight:400; opacity:0.7;">${errMsg}</span></div>`;
            statusEl.innerHTML = '<i class="fas fa-times-circle" style="color:#ef4444;"></i> <span style="color:#ef4444;">Gateway Offline</span>';
            if (typeof updateWAIndicators === 'function') updateWAIndicators(false);
            return;
        }

        if (typeof updateWAIndicators === 'function') updateWAIndicators(!!data.connected);

        if (data.connected) {
            currentQR = "";
            qrcodeObj = null;
            qrCont.style.display = 'none';
            tipEl.style.display = 'none';
            connBox.style.display = 'block';
            statusEl.innerHTML = '<i class="fas fa-check-circle" style="color:#10b981;"></i> <span style="color:#10b981;">Terhubung</span>';
        } else if (data.state === 'error') {
            currentQR = "";
            qrcodeObj = null;
            qrCont.style.display = 'inline-block';
            tipEl.style.display = 'block';
            connBox.style.display = 'none';
            const detail = escapeWaHtml(data.error_detail || data.message || 'Gagal menyiapkan sesi');
            qrcodeEl.innerHTML = `<div style="color:#ef4444; font-size:12px; text-align:center; padding:8px;">
                <div style="font-weight:700; margin-bottom:6px;"><i class="fas fa-exclamation-circle"></i> Sesi bermasalah</div>
                <div style="opacity:0.85; margin-bottom:12px; line-height:1.4;">${detail}</div>
                <button type="button" onclick="resetWA(true)" class="ui-btn ui-btn-sm ui-btn-primary"><i class="fas fa-rotate-right"></i> Muat ulang QR</button>
            </div>`;
            statusEl.innerHTML = '<i class="fas fa-exclamation-circle" style="color:#ef4444;"></i> <span style="color:#ef4444;">Perlu Reset Sesi</span>';
        } else {
            qrCont.style.display = 'inline-block';
            tipEl.style.display = 'block';
            connBox.style.display = 'none';

            if (data.qr_available) {
                const qrResp = await fetch(WAApiProxy + 'qr&cid=' + encodeURIComponent(WAGatewayCID));
                const qrData = await qrResp.json();

                if (qrData.qr && qrData.qr !== currentQR) {
                    currentQR = qrData.qr;
                    qrcodeEl.innerHTML = "";
                    qrcodeObj = new QRCode(qrcodeEl, {
                        text: currentQR,
                        width: 200,
                        height: 200,
                        colorDark: "#000000",
                        colorLight: "#ffffff",
                        correctLevel: QRCode.CorrectLevel.H
                    });
                }
                if (currentQR) {
                    statusEl.innerHTML = '<i class="fas fa-clock" style="color:#f59e0b;"></i> <span style="color:#f59e0b;">Menunggu Scan QR</span>';
                }
            } else {
                currentQR = "";
                qrcodeObj = null;
                const msg = escapeWaHtml(data.message || 'Mempersiapkan sesi');
                qrcodeEl.innerHTML = `<div style="color:#64748b; font-size:13px; text-align:center;"><i class="fas fa-spinner fa-spin"></i> Menyiapkan QR Code...<br><span style="font-size:11px; opacity:0.8;">${msg}</span></div>`;
                statusEl.innerHTML = `<i class="fas fa-hourglass-start" style="color:#f59e0b;"></i> <span style="color:#f59e0b;">${msg}</span>`;
            }
        }

        // 3. Fetch Logs
        const logResp = await fetch(WAApiProxy + 'logs&cid=' + encodeURIComponent(WAGatewayCID));
        const logData = await logResp.json();
        const logs = Array.isArray(logData) ? logData : (Array.isArray(logData?.logs) ? logData.logs : []);
        if (logs.length > 0) {
            const isAtBottom = logsEl.scrollHeight - logsEl.clientHeight <= logsEl.scrollTop + 20;
            logsEl.innerHTML = logs.slice(-20).map(l => `<div><span style="opacity:0.6;">[${escapeWaHtml(l.timestamp)}]</span> ${escapeWaHtml(l.msg)}</div>`).join('');
            if (isAtBottom) logsEl.scrollTop = logsEl.scrollHeight;
        }
    } catch (e) {
        currentQR = "";
        qrcodeObj = null;
        qrcodeEl.innerHTML = '<div style="color:#ef4444; font-size:12px; font-weight:700; text-align:center;"><i class="fas fa-exclamation-triangle"></i> PROXY ERROR<br><span style="font-weight:400; opacity:0.7;">Gagal menghubungi wa_proxy.php</span></div>';
        statusEl.innerHTML = '<i class="fas fa-times-circle" style="color:#ef4444;"></i> <span style="color:#ef4444;">Error</span>';
    } finally {
        isRefreshingWA = false;
    }
}

async function logoutWA() {
    if (!confirm('Apakah Anda yakin ingin memutuskan koneksi WhatsApp?')) return;
    try {
        const resp = await fetch(WAApiProxy + 'logout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ cid: WAGatewayCID })
        });
        const data = await resp.json();
        if (!data.error) {
            currentQR = "";
            qrcodeObj = null;
            refreshGateway(true);
        } else {
            alert(data.message || 'Gagal memutuskan koneksi.');
        }
    } catch (e) {
        alert('Gagal memutuskan koneksi. Proxy mungkin sedang offline.');
    }
}

async function resetWA(skipConfirm = false) {
    if (!skipConfirm && !confirm('Reset sesi WhatsApp? Sesi lama akan dibersihkan dan QR baru akan dibuat.')) return;
    const btn = document.getElementById('btn-reset-wa');
    const oldHtml = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Mereset...'; }
    try {
        const resp = await fetch(WAApiProxy + 'reset', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ cid: WAGatewayCID, clear_session: true })
        });
        const data = await resp.json();
        currentQR = "";
        qrcodeObj = null;
        if (data.error) {
            alert(data.message || 'Gagal mereset sesi.');
        } else {
            refreshGateway(true);
        }
    } catch (e) {
        alert('Gagal mereset sesi: ' + e.message);
    } finally {
        if (btn) { btn.disabled = false; btn.innerHTML = oldHtml; }
    }
}

// Poll every 4 seconds while tab is visible
let adminWaTimer = null;
function startAdminWaPoll() {
    if (!adminWaTimer) {
        refreshGateway();
        adminWaTimer = setInterval(() => refreshGateway(false), 4000);
    }
}
function stopAdminWaPoll() {
    if (adminWaTimer) {
        clearInterval(adminWaTimer);
        adminWaTimer = null;
    }
}
document.addEventListener('visibilitychange', () => document.hidden ? stopAdminWaPoll() : startAdminWaPoll());
startAdminWaPoll();
</script>
