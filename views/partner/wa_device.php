<?php
/**
 * Partner WhatsApp Device Management
 * Allows partner to scan WhatsApp Web and send messages to their customers
 */

if ($_SESSION['user_role'] !== 'partner') {
    header("Location: index.php?page=partner");
    exit;
}
?>

<!-- Page header -->
<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h2 class="m-0 text-xl font-bold sm:text-2xl">Perangkat WhatsApp saya</h2>
        <div id="partner-wa-status" class="mt-1 text-sm text-muted-foreground">Mengecek status...</div>
    </div>
    <div class="flex flex-wrap gap-2">
        <button type="button" id="btn-reset-wa" onclick="resetWA()" class="ui-btn ui-btn-outline"><i class="fas fa-rotate-right"></i> Reset sesi</button>
        <a href="index.php?page=partner" class="ui-btn ui-btn-outline"><i class="fas fa-arrow-left"></i> Kembali</a>
    </div>
</div>

<div class="grid gap-5 lg:grid-cols-2">
    <!-- QR Code Section -->
    <section class="ui-card p-5 text-center">
        <div id="qr-container" class="mb-4 inline-block min-h-[240px] min-w-[220px] max-w-full rounded-md border border-solid border-border bg-white p-5">
            <div id="qrcode" class="flex h-[200px] items-center justify-center">
                <div class="text-sm text-muted-foreground"><i class="fas fa-spinner fa-spin"></i> Memuat QR code...</div>
            </div>
        </div>

        <div id="wa-connection-tip" class="mx-auto max-w-[300px] text-sm leading-relaxed text-muted-foreground">
            <p class="m-0">Silakan scan QR code di atas menggunakan menu <strong class="text-foreground">Perangkat tertaut</strong> pada WhatsApp HP Anda.</p>
            <p class="m-0 mt-2 text-xs">Jika QR tidak muncul lebih dari 1 menit, klik tombol <strong class="text-foreground">Reset sesi</strong> di atas.</p>
        </div>

        <div id="wa-connected-box" class="p-5" style="display:none;">
            <h4 class="m-0 mb-2 text-lg font-bold text-signal">Terhubung</h4>
            <p class="m-0 text-sm text-muted-foreground">Anda sekarang bisa mengirim tagihan ke pelanggan melalui WhatsApp.</p>
            <button type="button" onclick="logoutWA()" class="ui-btn ui-btn-outline text-danger mt-5"><i class="fas fa-sign-out-alt"></i> Putuskan koneksi</button>
        </div>
    </section>

    <!-- Info & Stats Section -->
    <div class="flex flex-col gap-5">
        <section class="ui-card p-5">
            <h3 class="m-0 mb-3 text-[15px] font-bold">Cara kerja</h3>
            <ul class="m-0 list-disc pl-5 text-sm leading-relaxed text-muted-foreground">
                <li>Scan QR code untuk menghubungkan WhatsApp Anda dengan portal.</li>
                <li>Setelah terhubung, Anda bisa mengirim tagihan ke pelanggan melalui WhatsApp.</li>
                <li>Sistem otomatis menambahkan delay 10 detik antar pesan untuk keamanan nomor Anda.</li>
                <li>Koneksi aman: sistem tidak menyimpan password WhatsApp Anda.</li>
            </ul>
        </section>

        <section class="ui-card p-5">
            <h3 class="m-0 mb-3 text-[15px] font-bold">Aktivitas terakhir</h3>
            <div id="wa-logs" class="max-h-[200px] overflow-y-auto rounded-md bg-muted p-3 font-mono text-[11px] leading-relaxed text-foreground">
                <div class="text-muted-foreground">&gt; Menunggu aktivitas perangkat...</div>
            </div>
        </section>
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

async function refreshGateway(retry = false) {
    if (isRefreshingWA) return;
    isRefreshingWA = true;

    const qrcodeEl = document.getElementById('qrcode');
    const logsEl = document.getElementById('wa-logs');
    const tipEl = document.getElementById('wa-connection-tip');
    const qrCont = document.getElementById('qr-container');
    const connBox = document.getElementById('wa-connected-box');
    const statusEl = document.getElementById('partner-wa-status');

    try {
        const statusUrl = WAApiProxy + 'status&init=1' + (retry ? '&retry=1' : '') + '&cid=' + encodeURIComponent(WAGatewayCID);
        const response = await fetch(statusUrl);
        const data = await response.json();

        if (data.error) {
            currentQR = "";
            qrcodeObj = null;
            const errMsg = escapeWaHtml(data.debug?.curl_error || data.message || 'Node.js server not responding');
            qrcodeEl.innerHTML = `<div style="color:#ef4444; font-size:12px; font-weight:700; text-align:center;"><i class="fas fa-exclamation-triangle"></i> GATEWAY OFFLINE<br><span style="font-weight:400; opacity:0.8;">${errMsg}</span></div>`;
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
                const qrResponse = await fetch(WAApiProxy + 'qr&cid=' + encodeURIComponent(WAGatewayCID));
                const qrData = await qrResponse.json();

                if (qrData.qr && qrData.qr !== currentQR) {
                    currentQR = qrData.qr;
                    qrcodeEl.innerHTML = '';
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

        // Fetch logs (wa-gateway/server.js returns an array directly)
        const logsResponse = await fetch(WAApiProxy + 'logs&cid=' + encodeURIComponent(WAGatewayCID));
        const logsData = await logsResponse.json();
        const logs = Array.isArray(logsData) ? logsData : (Array.isArray(logsData?.logs) ? logsData.logs : []);
        if (logs.length > 0) {
            const isAtBottom = logsEl.scrollHeight - logsEl.clientHeight <= logsEl.scrollTop + 20;
            logsEl.innerHTML = logs.slice(-20).map(log =>
                `<div><span style="opacity:0.6;">[${escapeWaHtml(log.timestamp)}]</span> ${escapeWaHtml(log.msg)}</div>`
            ).join('');
            if (isAtBottom) logsEl.scrollTop = logsEl.scrollHeight;
        } else {
            logsEl.innerHTML = '<div class="text-muted-foreground">&gt; Tidak ada aktivitas</div>';
        }
    } catch (err) {
        currentQR = "";
        qrcodeObj = null;
        qrcodeEl.innerHTML = `<div style="color:#ef4444; font-size:12px; text-align:center;"><i class="fas fa-exclamation-circle"></i><br>Gagal Terhubung<br><span style="font-weight:400; opacity:0.7; font-size:11px;">${escapeWaHtml(err.message)}</span></div>`;
        statusEl.innerHTML = '<i class="fas fa-times-circle" style="color:#ef4444;"></i> <span style="color:#ef4444;">Error</span>';
    } finally {
        isRefreshingWA = false;
    }
}

async function logoutWA() {
    if (!confirm('Yakin ingin memutuskan koneksi WhatsApp?')) return;
    try {
        const response = await fetch(WAApiProxy + 'logout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ cid: WAGatewayCID })
        });
        const data = await response.json();
        if (!data.error) {
            currentQR = "";
            qrcodeObj = null;
            alert('Koneksi terputus. Silakan scan QR lagi untuk menghubungkan.');
            refreshGateway(true);
        } else {
            alert(data.message || 'Gagal memutuskan koneksi.');
        }
    } catch (err) {
        alert('Error: ' + err.message);
    }
}

async function resetWA(skipConfirm = false) {
    if (!skipConfirm && !confirm('Reset sesi WhatsApp Anda? Sesi lama akan dibersihkan dan QR baru akan dibuat.')) return;
    const btn = document.getElementById('btn-reset-wa');
    const oldHtml = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Mereset...'; }
    try {
        const response = await fetch(WAApiProxy + 'reset', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ cid: WAGatewayCID, clear_session: true })
        });
        const data = await response.json();
        currentQR = "";
        qrcodeObj = null;
        if (data.error) {
            alert(data.message || 'Gagal mereset sesi.');
        } else {
            refreshGateway(true);
        }
    } catch (err) {
        alert('Error: ' + err.message);
    } finally {
        if (btn) { btn.disabled = false; btn.innerHTML = oldHtml; }
    }
}

// Auto-refresh setiap 3 detik saat tab aktif
let partnerWaTimer = null;
function startPartnerWaPoll() {
    if (!partnerWaTimer) {
        refreshGateway();
        partnerWaTimer = setInterval(() => refreshGateway(false), 3000);
    }
}
function stopPartnerWaPoll() {
    if (partnerWaTimer) {
        clearInterval(partnerWaTimer);
        partnerWaTimer = null;
    }
}
document.addEventListener('visibilitychange', () => document.hidden ? stopPartnerWaPoll() : startPartnerWaPoll());
startPartnerWaPoll();
</script>
