<?php
$site = $db->query("SELECT company_name, company_logo, company_address, company_contact, bank_account FROM settings WHERE id=1")->fetch();
$comp_name = $site['company_name'] ?: 'RT RW NET';
$comp_logo = $site['company_logo'] ?: 'assets/img/logo.png';
$bank_info = $site['bank_account'] ?: '-';

$customer = null;
$invoices = [];
$code_input = $_GET['code'] ?? '';

if ($code_input) {
    $cleaned_code = strtoupper(trim($code_input));
    $numeric_id = intval(preg_replace('/[^0-9]/', '', $cleaned_code));
    
    $stmt = $db->prepare("SELECT * FROM customers WHERE customer_code = ? OR id = ?");
    $stmt->execute([$cleaned_code, $numeric_id]);
    $customer = $stmt->fetch();
    
    if ($customer) {
        // Branding Override for Partners
        if (($customer['created_by'] ?? 0) != 0) {
            $partner_id = intval($customer['created_by']);
            $partner_brand = $db->query("SELECT brand_name, brand_logo, brand_address, brand_contact, brand_bank, brand_rekening FROM users WHERE id = $partner_id")->fetch();
            
            if ($partner_brand && !empty($partner_brand['brand_name'])) {
                $comp_name = $partner_brand['brand_name'];
                if (!empty($partner_brand['brand_logo'])) $comp_logo = $partner_brand['brand_logo'];
                if (!empty($partner_brand['brand_bank'])) $bank_info = $partner_brand['brand_bank'] . " " . $partner_brand['brand_rekening'];
            }
        }

        $invoices = $db->query("
            SELECT i.*,
                   COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0) as paid_amount
            FROM invoices i 
            WHERE i.customer_id = " . intval($customer['id']) . "
            AND (i.created_via IS NULL OR i.created_via NOT IN ('admin_manual', 'quick', 'external'))
            ORDER BY i.id DESC
        ")->fetchAll();
        
        // Handle Print Special Action from Portal
        if (isset($_GET['action']) && $_GET['action'] === 'print' && isset($_GET['id'])) {
            $inv_id = intval($_GET['id']);
            // Verify this invoice belongs to this search result (security)
            $invoice = null;
            foreach ($invoices as $inv) {
                if ($inv['id'] == $inv_id) {
                    $invoice = array_merge($inv, $customer); // Merge for printing template
                    break;
                }
            }
            
            if ($invoice) {
                require __DIR__ . '/print.php';
                exit;
            }
        }
    }
}

// Fetch Active Banners for Customers
$active_banners = $db->query("SELECT * FROM banners WHERE is_active = 1 AND target_role IN ('all', 'customer') ORDER BY created_at DESC")->fetchAll();

// PWA: the canonical code (as stored) is what the installed app remembers.
$pwa_code = $customer ? (string) ($customer['customer_code'] ?: $customer['id']) : '';
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Cek Tagihan - <?= htmlspecialchars($comp_name) ?></title>
<?= pwa_portal_head_tags($pwa_code !== '' ? $pwa_code : $code_input, $comp_name) ?>
<?php if ($code_input === ''): ?>
    <script>
    // Installed app / returning visitor: open the saved customer straight away.
    (function () {
        try {
            var p = new URLSearchParams(location.search);
            if (p.get('reset') === '1') { localStorage.removeItem('eb_portal_code'); return; }
            var saved = localStorage.getItem('eb_portal_code');
            if (saved && /^[A-Z0-9\-]{1,32}$/.test(saved)) {
                p.set('page', 'customer_portal');
                p.set('code', saved);
                location.replace(location.pathname + '?' + p.toString());
            }
        } catch (e) {}
    })();
    </script>
<?php endif; ?>
    <link rel="stylesheet" href="<?= asset_url('public/style.css') ?>">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">
    <style>
        html, body { overflow-x: clip; max-width: 100%; }
        .portal-container { width: 100%; max-width: 700px; margin: 0 auto; padding: 16px; min-height: 100vh; display: flex; flex-direction: column; justify-content: center; }
        .portal-info-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; font-size: 14px; color: var(--text-secondary); }
        .portal-info-grid > div { min-width: 0; overflow-wrap: break-word; }
        .portal-summary-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 20px; }
        .portal-summary-grid > div { min-width: 0; overflow-wrap: anywhere; }
        @media (max-width: 520px) {
            .portal-info-grid { grid-template-columns: minmax(0, 1fr); gap: 8px; font-size: 13px; }
            .portal-summary-grid { grid-template-columns: minmax(0, 1fr); gap: 8px; }
            .invoice-card { flex-wrap: wrap; gap: 10px; }
            .banner-item { flex-direction: column; align-items: flex-start !important; }
        }
        .portal-header { text-align: center; margin-bottom: 30px; }
        .portal-header h1 { font-size: 28px; font-weight: 700; background: linear-gradient(to right, var(--gradient-text-from), var(--gradient-text-to)); -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; margin-bottom: 8px; }
        .invoice-card { padding: 16px; border-radius: 12px; border: 1px solid var(--glass-border); margin-bottom: 10px; display: flex; justify-content: space-between; align-items: center; background: var(--hover-bg); transition: all 0.2s; }
        .invoice-card:hover { background: var(--nav-active-bg); }
        .pwa-install-card { display: none; padding: 16px 18px; margin-bottom: 20px; border-radius: 14px; border: 1px solid rgba(15,58,71,0.18); background: rgba(15,58,71,0.05); }
        .pwa-install-card.show { display: block; }
        .pwa-install-row { display: flex; align-items: center; gap: 14px; }
        .pwa-install-row img { width: 44px; height: 44px; border-radius: 10px; flex-shrink: 0; }
        .pwa-install-text { flex: 1; min-width: 0; }
        .pwa-install-text strong { display: block; font-size: 14px; color: var(--text-primary); }
        .pwa-install-text span { display: block; font-size: 12px; color: var(--text-secondary); line-height: 1.45; margin-top: 2px; }
        .pwa-install-actions { display: flex; gap: 8px; margin-top: 12px; justify-content: flex-end; flex-wrap: wrap; }
        .pwa-ios-steps { display: none; margin: 12px 0 0; padding-left: 18px; font-size: 12px; color: var(--text-secondary); line-height: 1.7; }
        .pwa-install-card.ios .pwa-ios-steps { display: block; }
        .pwa-install-card.ios [data-pwa-android] { display: none; }
        .portal-container { padding-top: max(16px, env(safe-area-inset-top)); padding-bottom: max(16px, env(safe-area-inset-bottom)); }
        @media (display-mode: standalone) {
            .portal-back-links { display: none !important; }
        }
    </style>
</head>
<body>
    <div class="portal-container">
        <div class="portal-header">
            <?php if(!empty($comp_logo)): ?>
                <div class="brand-logo-wrapper" style="height:60px; width:auto; margin-bottom:15px;">
                    <img src="<?= htmlspecialchars($comp_logo) ?>" alt="Logo">
                </div>
            <?php else: ?>
                <i class="fas fa-wifi" style="font-size:40px; color:var(--primary); margin-bottom:15px;"></i>
            <?php endif; ?>
            <h1><?= htmlspecialchars($comp_name) ?></h1>
            <p style="color:var(--text-secondary);">Portal Cek Tagihan Pelanggan</p>
        </div>

        <?php if(count($active_banners) > 0): ?>
        <div class="banner-container" style="margin-bottom:20px;">
            <?php foreach($active_banners as $banner): ?>
                <div class="glass-panel banner-item" style="padding:15px; border-radius:16px; border-left:4px solid var(--primary); display:flex; gap:15px; align-items:center; margin-bottom:12px; position:relative; overflow:hidden;">
                    <?php if($banner['image_path']): ?>
                        <div class="banner-img" style="flex-shrink:0;">
                            <img src="<?= $banner['image_path'] ?>" style="width:100px; height:60px; object-fit:cover; border-radius:10px; cursor:zoom-in;" onclick="openImagePreview(this.src)" title="Klik untuk perbesar">
                        </div>
                    <?php endif; ?>
                    <div class="banner-text">
                        <h4 style="margin:0 0 5px 0; color:var(--text-primary); font-size:14px; display:flex; align-items:center; gap:6px;">
                            <i class="fas fa-bullhorn" style="color:var(--primary); font-size:12px;"></i> <?= htmlspecialchars($banner['title']) ?>
                        </h4>
                        <p style="margin:0; font-size:12px; color:var(--text-secondary); line-height:1.5;"><?= nl2br(htmlspecialchars($banner['content'])) ?></p>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Form Cek -->
        <div class="glass-panel" style="padding:24px; margin-bottom:20px;">
            <form method="GET" style="display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap;">
                <input type="hidden" name="page" value="customer_portal">
                <div style="flex:1; min-width:200px;">
                    <label style="font-size:13px; color:var(--text-secondary); display:block; margin-bottom:6px;">
                        <i class="fas fa-id-card"></i> Masukkan ID Pelanggan Anda
                    </label>
                    <input type="text" name="code" class="form-control" value="<?= htmlspecialchars($code_input) ?>" 
                           placeholder="Masukkan kode pelanggan Anda" required 
                           style="text-transform:uppercase; font-family:monospace; font-size:18px; letter-spacing:2px; padding:14px 16px;">
                </div>
                <button type="submit" class="btn btn-primary" style="padding:14px 24px; white-space:nowrap;">
                    <i class="fas fa-search"></i> Cek Tagihan
                </button>
            </form>
        </div>

        <?php if($code_input && !$customer): ?>
            <script>try { if (localStorage.getItem('eb_portal_code') === <?= json_encode(strtoupper(trim($code_input))) ?>) localStorage.removeItem('eb_portal_code'); } catch (e) {}</script>
            <div class="glass-panel" style="padding:24px; text-align:center;">
                <i class="fas fa-times-circle" style="font-size:40px; color:var(--danger); margin-bottom:15px;"></i>
                <h3>ID Pelanggan Tidak Ditemukan</h3>
                <p style="color:var(--text-secondary); margin-top:8px;">Pastikan ID yang Anda masukkan benar. Hubungi admin jika Anda tidak mengetahui ID pelanggan Anda.</p>
            </div>
        <?php endif; ?>

        <?php if($customer): ?>
            <script>try { localStorage.setItem('eb_portal_code', <?= json_encode(strtoupper($pwa_code)) ?>); } catch (e) {}</script>

            <!-- Pasang aplikasi (PWA) -->
            <div id="pwaInstallCard" class="pwa-install-card" role="region" aria-label="Pasang aplikasi">
                <div class="pwa-install-row">
                    <img src="public/icons/icon-192.png" alt="">
                    <div class="pwa-install-text">
                        <strong>Pasang aplikasi cek tagihan di HP</strong>
                        <span>Buka tagihan Anda langsung dari layar utama, tanpa perlu mengetik ID lagi.</span>
                    </div>
                </div>
                <ol class="pwa-ios-steps">
                    <li>Ketuk tombol <strong>Bagikan</strong> <i class="fas fa-arrow-up-from-bracket"></i> di bawah layar Safari.</li>
                    <li>Pilih <strong>Tambah ke Layar Utama</strong>.</li>
                    <li>Ketuk <strong>Tambah</strong> di pojok kanan atas.</li>
                </ol>
                <div class="pwa-install-actions">
                    <button type="button" class="btn btn-ghost" style="padding:8px 14px; font-size:13px;" onclick="pwaPortalDismiss()">Nanti saja</button>
                    <button type="button" class="btn btn-primary" style="padding:8px 16px; font-size:13px;" data-pwa-android onclick="pwaPortalInstall()"><i class="fas fa-download"></i> Pasang</button>
                </div>
            </div>

            <!-- Info Pelanggan -->
            <div class="glass-panel" style="padding:24px; margin-bottom:20px;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:15px;">
                    <div>
                        <div style="font-size:20px; font-weight:700;"><?= htmlspecialchars($customer['name']) ?></div>
                        <div style="font-size:13px; color:var(--primary); font-family:monospace;"><?= htmlspecialchars($customer['customer_code']) ?></div>
                    </div>
                    <span class="badge badge-success" style="font-size:13px; padding:6px 14px;"><i class="fas fa-check-circle"></i> Aktif</span>
                </div>
                <div class="portal-info-grid">
                    <div><i class="fas fa-box" style="width:20px;"></i> <?= htmlspecialchars($customer['package_name']) ?></div>
                    <div><i class="fas fa-money-bill" style="width:20px;"></i> Rp <?= number_format($customer['monthly_fee'], 0, ',', '.') ?>/bulan</div>
                    <div><i class="fas fa-map-marker-alt" style="width:20px;"></i> <?= htmlspecialchars($customer['address'] ?: '-') ?></div>
                    <div><i class="fas fa-calendar" style="width:20px;"></i> Tagih tanggal <?= $customer['billing_date'] ?> setiap bulan</div>
                </div>
            </div>
            
            <!-- Link Pembayaran -->
            <?php if(!empty($bank_info)): ?>
            <div class="glass-panel" style="padding:20px; margin-bottom:20px; border:1px solid rgba(var(--primary-rgb), 0.2); background:rgba(var(--primary-rgb), 0.05); text-align:center;">
                <div style="font-size:11px; color:var(--text-secondary); text-transform:uppercase; letter-spacing:1px; margin-bottom:8px;">PEMBAYARAN TRANSFER KE:</div>
                <div style="font-size:20px; font-weight:800; color:var(--primary);"><?= htmlspecialchars($bank_info) ?></div>
            </div>
            <?php endif; ?>

            <!-- Ringkasan -->
            <?php
                $lunas = array_filter($invoices, fn($i) => $i['status'] === 'Lunas');
                $belum = array_filter($invoices, fn($i) => $i['status'] === 'Belum Lunas');
                $total_belum = array_sum(array_map(fn($i) => max(0, floatval($i['amount'] - ($i['discount'] ?? 0)) - floatval($i['paid_amount'] ?? 0)), $belum));
            ?>
            <div class="portal-summary-grid">
                <div class="glass-panel" style="padding:16px; text-align:center;">
                    <div style="font-size:16px; font-weight:800; color:var(--stat-value-color);">Rp <?= number_format($customer['monthly_fee'], 0, ',', '.') ?></div>
                    <div style="font-size:11px; color:var(--text-secondary); margin-top:4px;">Bulanan Paket · <?= htmlspecialchars($customer['package_name'] ?: 'Paket aktif') ?></div>
                </div>
                <div class="glass-panel" style="padding:16px; text-align:center;">
                    <div style="font-size:16px; font-weight:800; color:<?= $total_belum > 0 ? 'var(--danger)' : 'var(--success)' ?>;">Rp <?= number_format($total_belum, 0, ',', '.') ?></div>
                    <div style="font-size:11px; color:var(--text-secondary); margin-top:4px;"><?= $total_belum > 0 ? 'Tunggakan (' . count($belum) . ' tagihan belum lunas)' : 'Tidak ada tunggakan' ?></div>
                </div>
            </div>

            <?php if($total_belum > 0): ?>
            <div style="padding:12px 20px; background:rgba(239,68,68,0.1); border:1px solid rgba(239,68,68,0.3); border-radius:10px; margin-bottom:20px; text-align:center;">
                <div style="font-size:13px; color:var(--danger);">Sisa Tagihan Belum Lunas</div>
                <div style="font-size:28px; font-weight:800; color:var(--danger);">Rp <?= number_format($total_belum, 0, ',', '.') ?></div>
            </div>
            <?php endif; ?>

            <!-- Daftar Tagihan -->
            <div class="glass-panel" style="padding:20px;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:15px;">
                    <h4 style="margin:0;"><i class="fas fa-file-invoice-dollar"></i> Riwayat Tagihan</h4>
                    <?php if(count($invoices) > 0): ?>
                    <div style="display:flex; gap:6px; align-items:center; font-size:11px;">
                        <span class="badge badge-success" style="font-size:10px;"><?= count($lunas) ?> Lunas</span>
                        <span class="badge" style="background:rgba(239,68,68,0.15); color:var(--danger); border:1px solid rgba(239,68,68,0.3); font-size:10px;"><?= count($belum) ?> Belum Lunas</span>
                    </div>
                    <?php endif; ?>
                </div>
                <?php foreach($invoices as $inv):
                    $net_inv = floatval($inv['amount'] - ($inv['discount'] ?? 0));
                    $paid_inv = floatval($inv['paid_amount'] ?? 0);
                    $sisa_inv = ($inv['status'] === 'Lunas') ? 0 : max(0, $net_inv - $paid_inv);
                    $is_cicilan = ($inv['status'] !== 'Lunas' && $paid_inv > 0);
                ?>
                <div class="invoice-card">
                    <div>
                        <div style="font-weight:600; font-size:14px;">INV-<?= str_pad($inv['id'], 5, '0', STR_PAD_LEFT) ?></div>
                        <div style="font-size:12px; color:var(--text-secondary);">Jatuh tempo: <?= date('d/m/Y', strtotime($inv['due_date'])) ?></div>
                        <?php if($is_cicilan): ?>
                            <div style="font-size:11px; color:#10b981; margin-top:2px;">Sudah dicicil: Rp <?= number_format($paid_inv, 0, ',', '.') ?> · <strong style="color:var(--danger);">Sisa: Rp <?= number_format($sisa_inv, 0, ',', '.') ?></strong></div>
                        <?php endif; ?>
                    </div>
                    <div style="text-align:right; display:flex; flex-direction:column; align-items:flex-end; gap:8px;">
                        <div style="font-weight:700;">Rp <?= number_format($is_cicilan ? $sisa_inv : $net_inv, 0, ',', '.') ?></div>
                        <div style="display:flex; gap:6px;">
                            <?php if($inv['status'] === 'Lunas'): ?>
                                <span class="badge badge-success" style="font-size:10px;"><i class="fas fa-check"></i> Lunas</span>
                            <?php elseif($is_cicilan): ?>
                                <span class="badge" style="background:rgba(245,158,11,0.15); color:#d97706; border:1px solid rgba(245,158,11,0.3); font-size:10px;">Cicilan</span>
                            <?php else: ?>
                                <span class="badge" style="background:rgba(239,68,68,0.15); color:var(--danger); border:1px solid rgba(239,68,68,0.3); font-size:10px;">Belum Lunas</span>
                            <?php endif; ?>
                            <a href="index.php?page=customer_portal&code=<?= urlencode($code_input) ?>&action=print&id=<?= $inv['id'] ?>" class="btn btn-xs btn-ghost" style="padding:2px 8px; font-size:10px; border-radius:6px; border:1px solid var(--glass-border);">
                                <i class="fas fa-print"></i> Cetak
                            </a>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if(count($invoices) == 0): ?>
                <div style="text-align:center; padding:20px; color:var(--text-secondary);">Belum ada tagihan.</div>
                <?php endif; ?>
            </div>

            <div style="text-align:center; margin-top:16px;">
                <a href="index.php?page=customer_portal&reset=1" onclick="try{localStorage.removeItem('eb_portal_code')}catch(e){}" style="color:var(--text-secondary); text-decoration:none; font-size:13px;">
                    <i class="fas fa-exchange-alt"></i> Ganti ID pelanggan
                </a>
            </div>
        <?php endif; ?>

        <!-- Back Links -->
        <div class="portal-back-links" style="text-align:center; margin-top:20px;">
            <a href="index.php?page=landing" style="color:var(--text-secondary); text-decoration:none; font-size:13px;">
                <i class="fas fa-arrow-left"></i> Kembali ke Halaman Utama
            </a>
            &nbsp;&nbsp;|&nbsp;&nbsp;
            <a href="index.php?page=login" style="color:var(--text-secondary); text-decoration:none; font-size:13px;">
                <i class="fas fa-sign-in-alt"></i> Login Admin
            </a>
        </div>
    </div>

    <!-- Global Image Modal -->
    <div id="globalImageModal" class="image-modal" onclick="closeImagePreview()">
        <span class="image-modal-close" onclick="closeImagePreview()">&times;</span>
        <img id="modalImg" src="" alt="Preview">
    </div>

    <script>
    function openImagePreview(src) {
        const modal = document.getElementById('globalImageModal');
        const modalImg = document.getElementById('modalImg');
        modal.style.display = 'flex';
        modalImg.src = src;
        document.body.style.overflow = 'hidden'; 
    }

    function closeImagePreview() {
        document.getElementById('globalImageModal').style.display = 'none';
        document.body.style.overflow = 'auto';
    }

    /** PWA: service worker, install prompt (Android) and Add-to-Home-Screen hint (iOS). */
    (function () {
        var base = <?= json_encode(pwa_base_path()) ?>;
        var DISMISS_KEY = 'eb_portal_install_dismissed';
        var deferred = null;
        var card = document.getElementById('pwaInstallCard');

        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () {
                navigator.serviceWorker.register(base + 'sw.js', { scope: base }).catch(function () {});
            });
        }

        function isStandalone() {
            return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
        }
        function recentlyDismissed() {
            try {
                var t = parseInt(localStorage.getItem(DISMISS_KEY) || '0', 10);
                return t && (Date.now() - t) < 7 * 24 * 3600 * 1000;
            } catch (e) { return false; }
        }
        function showCard(ios) {
            if (!card || isStandalone() || recentlyDismissed()) return;
            card.classList.toggle('ios', !!ios);
            card.classList.add('show');
        }
        function hideCard() { if (card) card.classList.remove('show'); }

        window.addEventListener('beforeinstallprompt', function (e) {
            e.preventDefault();
            deferred = e;
            showCard(false);
        });
        window.addEventListener('appinstalled', function () { deferred = null; hideCard(); });

        window.pwaPortalInstall = function () {
            if (!deferred) return;
            deferred.prompt();
            deferred.userChoice.finally(function () { deferred = null; hideCard(); });
        };
        window.pwaPortalDismiss = function () {
            try { localStorage.setItem(DISMISS_KEY, String(Date.now())); } catch (e) {}
            hideCard();
        };

        // iPhone / iPad Safari never fires beforeinstallprompt: show the manual steps instead.
        var ua = navigator.userAgent || '';
        var isIOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        var isSafari = /Safari/i.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS/i.test(ua);
        if (isIOS && isSafari) showCard(true);
    })();
    </script>
</body>
</html>
