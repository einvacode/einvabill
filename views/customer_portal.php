<?php
$site = $db->query("SELECT company_name, company_logo, company_address, company_contact, bank_account FROM settings WHERE id=1")->fetch();
$comp_name = $site['company_name'] ?: 'RT RW NET';
$comp_logo = $site['company_logo'] ?: 'assets/img/logo.png';
$comp_address = trim((string)($site['company_address'] ?? ''));
$comp_contact = trim((string)($site['company_contact'] ?? ''));
$bank_info = $site['bank_account'] ?: '-';

$customer = null;
$invoices = [];
$lunas = [];
$belum = [];
$total_belum = 0;
$latest_invoice = null;
$wa_cs_url = '';
$wa_confirm_url = '';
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
                if (!empty($partner_brand['brand_address'])) $comp_address = trim((string)$partner_brand['brand_address']);
                if (!empty($partner_brand['brand_contact'])) $comp_contact = trim((string)$partner_brand['brand_contact']);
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

if ($customer) {
    $lunas = array_filter($invoices, fn($i) => $i['status'] === 'Lunas');
    $belum = array_filter($invoices, fn($i) => $i['status'] === 'Belum Lunas');
    $total_belum = array_sum(array_map(fn($i) => max(0, floatval($i['amount'] - ($i['discount'] ?? 0)) - floatval($i['paid_amount'] ?? 0)), $belum));
    $latest_invoice = $invoices[0] ?? null;

    $wa_digits = preg_replace('/[^0-9]/', '', $comp_contact);
    if ($wa_digits !== '') {
        $wa_phone = preg_replace('/^0/', '62', $wa_digits);
        $wa_cs_url = 'https://wa.me/' . $wa_phone . '?text=' . rawurlencode("Halo {$comp_name}, saya {$customer['name']} (ID: {$pwa_code}) ingin bertanya mengenai layanan internet saya.");
        $wa_confirm_url = 'https://wa.me/' . $wa_phone . '?text=' . rawurlencode("Halo {$comp_name}, saya {$customer['name']} (ID: {$pwa_code}) ingin konfirmasi pembayaran tagihan" . ($total_belum > 0 ? " sebesar Rp " . number_format($total_belum, 0, ',', '.') : "") . ".");
    }
}

/** Cohesive geometric inline SVG icons (stroke + subtle duotone accent). */
if (!function_exists('portal_icon')) {
function portal_icon(string $name, string $class = 'p-ico'): string {
    $paths = [
        'bill'         => '<rect class="ico-accent" x="4" y="3" width="16" height="18" rx="2.5"/><rect x="4" y="3" width="16" height="18" rx="2.5"/><path d="M8.5 8.5h7M8.5 12.5h7M8.5 16.5h4"/>',
        'bank'         => '<path class="ico-accent" d="M3 9.5 12 4l9 5.5H3Z"/><path d="M3 9.5 12 4l9 5.5H3Z"/><path d="M5.5 9.5V17M9.8 9.5V17M14.2 9.5V17M18.5 9.5V17M3 20h18M4 17h16"/>',
        'wifi'         => '<circle class="ico-accent" cx="12" cy="12" r="9"/><path d="M2.5 8.8a15.5 15.5 0 0 1 19 0"/><path d="M5.8 12.4a10.5 10.5 0 0 1 12.4 0"/><path d="M9.1 16a5.5 5.5 0 0 1 5.8 0"/><circle cx="12" cy="19.2" r="1" fill="currentColor" stroke="none"/>',
        'receipt'      => '<path class="ico-accent" d="M5 3h14v18l-2.3-1.6L14.3 21 12 19.4 9.7 21l-2.4-1.6L5 21V3Z"/><path d="M5 3h14v18l-2.3-1.6L14.3 21 12 19.4 9.7 21l-2.4-1.6L5 21V3Z"/><path d="M8.5 8h7M8.5 12h7M8.5 16h4"/>',
        'bell'         => '<path class="ico-accent" d="M18 9a6 6 0 0 0-12 0c0 5-2 6.5-2 6.5h16S18 14 18 9Z"/><path d="M18 9a6 6 0 0 0-12 0c0 5-2 6.5-2 6.5h16S18 14 18 9Z"/><path d="M10.2 19a2 2 0 0 0 3.6 0"/>',
        'chat'         => '<path class="ico-accent" d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.5 4v-4A2.5 2.5 0 0 1 4 13.5v-8Z"/><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.5 4v-4A2.5 2.5 0 0 1 4 13.5v-8Z"/><path d="M8.5 8.5h7M8.5 12h4.5"/>',
        'whatsapp'     => '<path class="ico-accent" d="M12 3a9 9 0 0 0-7.8 13.5L3 21l4.6-1.2A9 9 0 1 0 12 3Z"/><path d="M12 3a9 9 0 0 0-7.8 13.5L3 21l4.6-1.2A9 9 0 1 0 12 3Z"/><path d="M9.3 8.8c-.3-.6-.6-.6-.9-.6h-.7c-.2 0-.6.1-.9.5-.3.4-1 1-1 2.4s1.1 2.8 1.2 3c.1.2 2 3.1 4.9 4.2 2.4.9 2.9.8 3.4.7.5-.1 1.7-.7 1.9-1.4.2-.7.2-1.3.2-1.4-.1-.1-.3-.2-.7-.4l-1.9-.9c-.3-.1-.5-.2-.7.2l-.8 1c-.1.2-.3.2-.6.1-.3-.1-1.3-.5-2.4-1.5-.9-.8-1.5-1.8-1.7-2.1-.2-.3 0-.5.1-.6l.5-.6c.2-.2.2-.3.3-.5 0-.2 0-.4-.1-.5l-.8-1.8Z" fill="currentColor" stroke="none"/>',
        'print'        => '<path d="M6.5 9V3.5h11V9"/><rect x="3" y="9" width="18" height="8" rx="2"/><rect x="6.5" y="14" width="11" height="6.5" rx="1"/>',
        'copy'         => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a1.5 1.5 0 0 1-1.5-1.5V4.5A1.5 1.5 0 0 1 4 3h9a1.5 1.5 0 0 1 1.5 1.5V6"/>',
        'check'        => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.8-5"/>',
        'alert'        => '<circle cx="12" cy="12" r="9"/><path d="M12 8v4.5M12 16h.01"/>',
        'switch'       => '<path d="M7 7h12l-3-3M17 17H5l3 3"/>',
        'search'       => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.8-3.8"/>',
        'id-card'      => '<rect x="3" y="5" width="18" height="14" rx="2.5"/><circle cx="9" cy="11" r="2"/><path d="M6.2 16a3 3 0 0 1 5.6 0M14 10h4M14 14h3"/>',
        'download'     => '<path d="M12 4v11m0 0-4.2-4.2M12 15l4.2-4.2"/><path d="M4.5 19.5h15"/>',
        'share'        => '<path d="M12 3.5v11.5M12 3.5 8 7.5M12 3.5l4 4"/><path d="M7.5 11H6a2 2 0 0 0-2 2v5.5a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V13a2 2 0 0 0-2-2h-1.5"/>',
        'compass'      => '<circle cx="12" cy="12" r="9"/><polygon points="15.8 8.2 13.7 13.7 8.2 15.8 10.3 10.3 15.8 8.2"/>',
        'arrow-left'   => '<path d="M19 12H5m0 0 6-6m-6 6 6 6"/>',
        'login'        => '<path d="M14 4h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-4"/><path d="M10 16l4-4-4-4M14 12H4"/>',
        'inbox'        => '<path d="M4 13h4l1.5 2.5h5L16 13h4"/><path d="M5.5 5h13L20 13v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-5l1.5-8Z"/>',
        'x-circle'     => '<circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/>',
        'filter'       => '<path d="M4 6h16l-6.2 7.2V19l-3.6-1.8v-4L4 6Z"/>',
        'bell-off'     => '<path d="M9.5 19a2.5 2.5 0 0 0 5 0M4 4l16 16"/><path d="M8.5 5.1A6 6 0 0 1 18 9.5c0 2.5.4 4.1 1 5.1M6 10.2c-.2 2.4-.9 4-2 5.3h11.5"/>',
    ];
    $d = $paths[$name] ?? '';
    return '<svg class="' . htmlspecialchars($class, ENT_QUOTES) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}
}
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
    <style>
        .p-ico { width: 18px; height: 18px; flex-shrink: 0; display: inline-block; vertical-align: middle; }
        .p-ico-sm { width: 14px; height: 14px; }
        .p-ico-md { width: 21px; height: 21px; }
        .p-ico-lg { width: 26px; height: 26px; }
        .p-ico-xl { width: 38px; height: 38px; }
        .p-ico .ico-accent { fill: currentColor; opacity: 0.14; stroke: none; }
        .status-dot { width: 7px; height: 7px; border-radius: 50%; background: #4ade80; display: inline-block; flex-shrink: 0; box-shadow: 0 0 0 2px rgba(74,222,128,0.22); }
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
        .pwa-inline-bar { display: none; align-items: center; gap: 12px; padding: 12px 14px; margin-bottom: 18px; border-radius: 14px; border: 1px solid rgba(37,99,235,0.22); background: rgba(37,99,235,0.06); }
        .pwa-inline-bar.show { display: flex; }
        .pwa-inline-bar img { width: 38px; height: 38px; border-radius: 10px; flex-shrink: 0; }
        .pwa-inline-text { flex: 1; min-width: 0; }
        .pwa-inline-text strong { display: block; font-size: 13px; color: var(--text-primary); }
        .pwa-inline-text span { display: block; font-size: 11px; color: var(--text-secondary); line-height: 1.35; }
        .pwa-installed-toast { display: none; align-items: center; gap: 10px; padding: 12px 16px; margin-bottom: 18px; border-radius: 12px; border: 1px solid rgba(16,185,129,0.3); background: rgba(16,185,129,0.1); color: var(--success, #059669); font-size: 13px; font-weight: 600; }
        .pwa-installed-toast.show { display: flex; }
        .pwa-dialog { width: calc(100% - 24px); max-width: 420px; margin: auto; padding: 20px; border-radius: 18px; border: 1px solid var(--glass-border, rgba(15,23,42,0.12)); background: var(--card-bg, #ffffff); color: var(--text-primary, #0f172a); box-shadow: 0 20px 50px rgba(15,23,42,0.24); }
        .pwa-dialog:modal { overscroll-behavior: contain; }
        .pwa-dialog::backdrop { background: rgba(15,23,42,0.55); -webkit-backdrop-filter: blur(4px); backdrop-filter: blur(4px); overflow: hidden; overscroll-behavior: contain; }
        .pwa-dialog-head { display: flex; align-items: flex-start; gap: 12px; margin-bottom: 12px; }
        .pwa-dialog-head img { width: 48px; height: 48px; border-radius: 12px; flex-shrink: 0; }
        .pwa-dialog-title-wrap { flex: 1; min-width: 0; }
        .pwa-dialog-title-wrap h2 { margin: 0 0 4px; font-size: 16px; font-weight: 700; line-height: 1.3; color: var(--text-primary, #0f172a); }
        .pwa-dialog-title-wrap p { margin: 0; font-size: 12.5px; color: var(--text-secondary, #475569); line-height: 1.45; }
        .pwa-dialog-close { border: none; background: transparent; color: var(--text-secondary, #64748b); font-size: 22px; line-height: 1; padding: 2px 6px; border-radius: 8px; cursor: pointer; flex-shrink: 0; }
        .pwa-dialog-close:hover { background: var(--hover-bg, rgba(15,23,42,0.06)); color: var(--text-primary, #0f172a); }
        .pwa-dialog-body { margin-bottom: 16px; font-size: 13px; color: var(--text-secondary, #475569); line-height: 1.55; }
        .pwa-dialog-steps { margin: 0; padding-left: 18px; line-height: 1.7; }
        .pwa-dialog-note { margin: 0; padding: 10px 12px; border-radius: 10px; background: rgba(37,99,235,0.07); border: 1px solid rgba(37,99,235,0.16); color: var(--text-primary, #0f172a); font-size: 12.5px; }
        .pwa-copy-row { margin-top: 10px; }
        .pwa-dialog-actions { display: flex; justify-content: flex-end; align-items: center; gap: 8px; flex-wrap: wrap; }
        .pwa-dialog [data-pwa-mode], .pwa-dialog [data-pwa-native-btn], .pwa-dialog [data-pwa-ok-btn] { display: none; }
        .pwa-dialog[data-mode="native"] [data-pwa-mode="native"] { display: block; }
        .pwa-dialog[data-mode="ios"] [data-pwa-mode="ios"] { display: block; }
        .pwa-dialog[data-mode="ios-chrome"] [data-pwa-mode="ios-chrome"] { display: block; }
        .pwa-dialog[data-mode="ios-inapp"] [data-pwa-mode="ios-inapp"] { display: block; }
        .pwa-dialog[data-mode="inapp"] [data-pwa-mode="inapp"] { display: block; }
        .pwa-dialog[data-mode="manual"] [data-pwa-mode="manual"] { display: block; }
        .pwa-dialog[data-mode="native"] [data-pwa-native-btn] { display: inline-flex; }
        .pwa-dialog[data-mode="ios"] [data-pwa-ok-btn],
        .pwa-dialog[data-mode="ios-chrome"] [data-pwa-ok-btn],
        .pwa-dialog[data-mode="ios-inapp"] [data-pwa-ok-btn],
        .pwa-dialog[data-mode="inapp"] [data-pwa-ok-btn],
        .pwa-dialog[data-mode="manual"] [data-pwa-ok-btn] { display: inline-flex; }
        @media (max-width: 520px) {
            .pwa-dialog { margin: auto auto max(10px, env(safe-area-inset-bottom)) auto; width: calc(100% - 16px); max-width: 440px; border-radius: 18px; }
        }
        .portal-container { padding-top: max(16px, env(safe-area-inset-top)); padding-bottom: max(16px, env(safe-area-inset-bottom)); }
        @media (display-mode: standalone) {
            .portal-back-links, .pwa-inline-bar { display: none !important; }
        }

        /* ===== Mobile App Mode (Customer Loaded) ===== */
        body.portal-app-mode { background: #f1f5f9; color: #0f172a; margin: 0; }
        .portal-app-shell { width: 100%; max-width: 520px; margin: 0 auto; min-height: 100vh; padding-bottom: calc(82px + env(safe-area-inset-bottom)); position: relative; }
        .app-hero-band { background: linear-gradient(160deg, #0f172a 0%, #1e3a8a 65%, #1d4ed8 100%); color: #ffffff; padding: max(16px, env(safe-area-inset-top)) 16px 68px; border-radius: 0 0 26px 26px; box-shadow: 0 8px 24px rgba(15,23,42,0.18); }
        .app-topbar { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .app-brand { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .app-brand-logo { width: 36px; height: 36px; border-radius: 11px; background: #ffffff; display: grid; place-items: center; flex-shrink: 0; overflow: hidden; box-shadow: 0 2px 8px rgba(15,23,42,0.14); color: #1e3a8a; }
        .app-brand-logo img { width: 28px; height: 28px; object-fit: contain; display: block; }
        .app-brand-text { min-width: 0; }
        .app-brand-name { font-size: 15px; font-weight: 700; line-height: 1.2; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #ffffff; }
        .app-brand-sub { font-size: 11px; color: rgba(255,255,255,0.78); margin-top: 1px; }
        .app-topbar-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
        .app-status-pill { display: inline-flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 600; padding: 5px 10px; border-radius: 999px; background: rgba(255,255,255,0.14); color: #ffffff; border: 1px solid rgba(255,255,255,0.22); }
        .app-switch-btn { width: 32px; height: 32px; border-radius: 10px; display: grid; place-items: center; background: rgba(255,255,255,0.14); color: #ffffff; border: 1px solid rgba(255,255,255,0.22); text-decoration: none; transition: background 0.15s ease; }
        .app-switch-btn:hover { background: rgba(255,255,255,0.26); }

        .app-balance-card { margin: -50px 14px 14px; background: #ffffff; border-radius: 20px; padding: 18px; border: 1px solid rgba(15,23,42,0.06); box-shadow: 0 10px 30px rgba(15,23,42,0.08); position: relative; z-index: 2; }
        .app-cust-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; margin-bottom: 14px; }
        .app-cust-name { font-size: 18px; font-weight: 800; color: #0f172a; line-height: 1.25; }
        .app-cust-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 6px; }
        .app-id-chip { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; font-weight: 700; color: #1d4ed8; background: #eff6ff; border: 1px solid #bfdbfe; padding: 2px 8px; border-radius: 6px; letter-spacing: 0.4px; }
        .app-pkg-chip { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; color: #334155; background: #f1f5f9; padding: 2px 8px; border-radius: 6px; }

        .app-kpi-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .app-kpi-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px; padding: 12px; min-width: 0; }
        .app-kpi-box.is-danger { background: #fef2f2; border-color: #fecaca; }
        .app-kpi-box.is-success { background: #ecfdf5; border-color: #a7f3d0; }
        .app-kpi-label { font-size: 11px; font-weight: 600; color: #64748b; margin-bottom: 4px; }
        .app-kpi-val { font-size: 16px; font-weight: 800; color: #0f172a; line-height: 1.2; overflow-wrap: anywhere; }
        .app-kpi-box.is-danger .app-kpi-val { color: #dc2626; }
        .app-kpi-box.is-success .app-kpi-val { color: #059669; }
        .app-kpi-sub { font-size: 10.5px; color: #64748b; margin-top: 3px; line-height: 1.3; }
        .app-kpi-box.is-danger .app-kpi-sub { color: #b91c1c; }
        .app-kpi-box.is-success .app-kpi-sub { color: #047857; }

        .app-due-cta { margin-top: 12px; padding: 10px 12px; border-radius: 12px; background: #fef2f2; border: 1px solid #fecaca; display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
        .app-due-cta-text { font-size: 12px; color: #991b1b; font-weight: 600; display: flex; align-items: center; gap: 6px; }
        .app-due-cta-btn { border: none; background: #dc2626; color: #ffffff; font-size: 12px; font-weight: 700; padding: 7px 14px; border-radius: 9px; cursor: pointer; white-space: nowrap; }
        .app-due-cta-btn:hover { background: #b91c1c; }

        .app-pwa-slot { margin: 0 14px; }
        .app-pwa-slot .pwa-inline-bar { margin-bottom: 14px; background: #eff6ff; border-color: #bfdbfe; }
        .app-pwa-slot .pwa-installed-toast { margin-bottom: 14px; }

        .app-menu-card { margin: 0 14px 14px; background: #ffffff; border-radius: 18px; padding: 16px; border: 1px solid rgba(15,23,42,0.06); box-shadow: 0 4px 18px rgba(15,23,42,0.05); }
        .app-section-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 12px; }
        .app-section-title { margin: 0; font-size: 14px; font-weight: 700; color: #0f172a; letter-spacing: -0.01em; }
        .app-menu-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
        .app-menu-tile { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; padding: 12px 6px; border-radius: 14px; border: 1px solid #e2e8f0; background: #ffffff; color: #0f172a; text-decoration: none; cursor: pointer; position: relative; font-family: inherit; transition: all 0.18s ease; }
        .app-menu-tile:hover { background: #f8faff; border-color: #bfdbfe; }
        .app-menu-tile:hover .app-menu-icon { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
        .app-menu-tile.is-active { background: #f8faff; border-color: #2563eb; box-shadow: 0 2px 10px rgba(37,99,235,0.10); }
        .app-menu-icon { width: 42px; height: 42px; border-radius: 12px; display: grid; place-items: center; background: #f1f5f9; color: #1e293b; border: 1px solid rgba(15,23,42,0.05); transition: all 0.18s ease; }
        .app-menu-tile.is-active .app-menu-icon { background: #2563eb; color: #ffffff; border-color: #2563eb; }
        .app-menu-tile.is-active .app-menu-icon .ico-accent { opacity: 0.22; }
        .app-menu-label { font-size: 11.5px; font-weight: 600; text-align: center; line-height: 1.25; color: #1e293b; }
        .app-menu-badge { position: absolute; top: 6px; right: 6px; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; font-size: 10px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; color: #ffffff; line-height: 1; }
        .app-menu-badge.is-danger { background: #dc2626; }
        .app-menu-badge.is-primary { background: #2563eb; }

        .app-panel-wrap { margin: 0 14px 16px; background: #ffffff; border-radius: 18px; padding: 18px; border: 1px solid rgba(15,23,42,0.06); box-shadow: 0 4px 18px rgba(15,23,42,0.05); }
        [data-portal-panel][hidden] { display: none !important; }
        .inv-filter-row { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
        .inv-filter-btn { border: 1px solid #cbd5e1; background: #f8fafc; color: #475569; font-size: 11.5px; font-weight: 600; padding: 6px 12px; border-radius: 999px; cursor: pointer; font-family: inherit; transition: all 0.15s ease; }
        .inv-filter-btn:hover { border-color: #2563eb; color: #1d4ed8; }
        .inv-filter-btn.is-active { background: #2563eb; border-color: #2563eb; color: #ffffff; }
        .portal-app-mode .invoice-card { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px; padding: 14px; margin-bottom: 10px; }
        .portal-app-mode .invoice-card:hover { background: #eff6ff; border-color: #bfdbfe; }
        .portal-app-mode .invoice-card[hidden] { display: none !important; }
        .inv-empty-state { text-align: center; padding: 24px 12px; color: #64748b; font-size: 13px; }
        .inv-empty-state .p-ico { display: block; margin: 0 auto 8px; color: #94a3b8; }

        .app-bank-box { background: linear-gradient(135deg, #eff6ff 0%, #f8fafc 100%); border: 1px solid #bfdbfe; border-radius: 14px; padding: 16px; text-align: center; margin-bottom: 14px; }
        .app-bank-label { font-size: 11px; font-weight: 700; color: #1e40af; text-transform: uppercase; letter-spacing: 0.7px; margin-bottom: 6px; }
        .app-bank-value { font-size: 19px; font-weight: 800; color: #0f172a; overflow-wrap: anywhere; margin-bottom: 12px; }
        .app-bank-amount { display: inline-block; padding: 6px 12px; border-radius: 8px; background: #ffffff; border: 1px solid #e2e8f0; font-size: 12.5px; color: #334155; margin-bottom: 12px; }
        .app-pay-steps { margin: 0 0 14px; padding-left: 18px; font-size: 12.5px; color: #475569; line-height: 1.7; }

        .app-detail-list { display: flex; flex-direction: column; }
        .app-detail-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 10px 0; border-bottom: 1px solid #f1f5f9; font-size: 13px; }
        .app-detail-row:last-child { border-bottom: none; padding-bottom: 0; }
        .app-detail-key { color: #64748b; font-weight: 500; flex-shrink: 0; }
        .app-detail-val { color: #0f172a; font-weight: 600; text-align: right; overflow-wrap: anywhere; }

        .app-banner-item { display: flex; gap: 12px; align-items: flex-start; padding: 12px; border-radius: 14px; border: 1px solid #e2e8f0; border-left: 4px solid #2563eb; background: #f8fafc; margin-bottom: 10px; }
        .app-banner-item:last-child { margin-bottom: 0; }
        .app-banner-item img { width: 84px; height: 56px; object-fit: cover; border-radius: 8px; flex-shrink: 0; cursor: zoom-in; }
        .app-banner-item h5 { margin: 0 0 4px; font-size: 13.5px; font-weight: 700; color: #0f172a; }
        .app-banner-item p { margin: 0; font-size: 12px; color: #475569; line-height: 1.5; }
        @media (max-width: 420px) {
            .app-banner-item { flex-direction: column; }
            .app-banner-item img { width: 100%; height: 130px; }
        }

        .app-bottom-nav { position: fixed; bottom: 0; left: 50%; transform: translateX(-50%); width: 100%; max-width: 520px; background: rgba(255,255,255,0.96); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); border-top: 1px solid rgba(15,23,42,0.08); display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); padding: 8px 6px max(8px, env(safe-area-inset-bottom)); z-index: 40; box-shadow: 0 -4px 20px rgba(15,23,42,0.06); }
        .app-bottom-nav-item { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px; border: none; background: transparent; color: #64748b; font-size: 10.5px; font-weight: 600; padding: 4px 2px; border-radius: 10px; cursor: pointer; text-decoration: none; font-family: inherit; transition: color 0.15s ease; }
        .app-bottom-nav-item.is-active { color: #2563eb; }
        .app-bottom-nav-item.is-active .p-ico { transform: translateY(-1px); }
    </style>
</head>
<body class="<?= $customer ? 'portal-app-mode' : 'portal-lookup-mode' ?>">
<?php if (!$customer): ?>
    <div class="portal-container">
        <div class="portal-header">
            <?php if(!empty($comp_logo)): ?>
                <div class="brand-logo-wrapper" style="height:60px; width:auto; margin-bottom:15px;">
                    <img src="<?= htmlspecialchars($comp_logo) ?>" alt="Logo">
                </div>
            <?php else: ?>
                <div style="color:var(--primary); margin-bottom:15px; display:flex; justify-content:center;"><?= portal_icon('wifi', 'p-ico p-ico-xl') ?></div>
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
                            <img src="<?= htmlspecialchars($banner['image_path']) ?>" style="width:100px; height:60px; object-fit:cover; border-radius:10px; cursor:zoom-in;" onclick="openImagePreview(this.src)" title="Klik untuk perbesar">
                        </div>
                    <?php endif; ?>
                    <div class="banner-text">
                        <h4 style="margin:0 0 5px 0; color:var(--text-primary); font-size:14px; display:flex; align-items:center; gap:6px;">
                            <span style="color:var(--primary); display:inline-flex;"><?= portal_icon('bell', 'p-ico p-ico-sm') ?></span> <?= htmlspecialchars($banner['title']) ?>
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
                    <label style="font-size:13px; color:var(--text-secondary); display:flex; align-items:center; gap:6px; margin-bottom:6px;">
                        <?= portal_icon('id-card', 'p-ico p-ico-sm') ?> Masukkan ID Pelanggan Anda
                    </label>
                    <input type="text" name="code" class="form-control" value="<?= htmlspecialchars($code_input) ?>" 
                           placeholder="Masukkan kode pelanggan Anda" required 
                           style="text-transform:uppercase; font-family:monospace; font-size:18px; letter-spacing:2px; padding:14px 16px;">
                </div>
                <button type="submit" class="btn btn-primary" style="padding:14px 24px; white-space:nowrap; gap:7px;">
                    <?= portal_icon('search', 'p-ico p-ico-sm') ?> Cek Tagihan
                </button>
            </form>
        </div>

        <?php if($code_input && !$customer): ?>
            <script>try { if (localStorage.getItem('eb_portal_code') === <?= json_encode(strtoupper(trim($code_input))) ?>) localStorage.removeItem('eb_portal_code'); } catch (e) {}</script>
            <div class="glass-panel" style="padding:24px; text-align:center;">
                <div style="color:var(--danger); margin-bottom:12px; display:flex; justify-content:center;"><?= portal_icon('x-circle', 'p-ico p-ico-xl') ?></div>
                <h3>ID Pelanggan Tidak Ditemukan</h3>
                <p style="color:var(--text-secondary); margin-top:8px;">Pastikan ID yang Anda masukkan benar. Hubungi admin jika Anda tidak mengetahui ID pelanggan Anda.</p>
            </div>
        <?php endif; ?>

        <!-- Back Links -->
        <div class="portal-back-links" style="text-align:center; margin-top:20px;">
            <a href="index.php?page=landing" style="color:var(--text-secondary); text-decoration:none; font-size:13px; display:inline-flex; align-items:center; gap:5px;">
                <?= portal_icon('arrow-left', 'p-ico p-ico-sm') ?> Kembali ke Halaman Utama
            </a>
            &nbsp;&nbsp;|&nbsp;&nbsp;
            <a href="index.php?page=login" style="color:var(--text-secondary); text-decoration:none; font-size:13px; display:inline-flex; align-items:center; gap:5px;">
                <?= portal_icon('login', 'p-ico p-ico-sm') ?> Login Admin
            </a>
        </div>
    </div>
<?php else: ?>
    <script>try { localStorage.setItem('eb_portal_code', <?= json_encode(strtoupper($pwa_code)) ?>); } catch (e) {}</script>
    <div class="portal-app-shell">
        <!-- Header Biru Korporat -->
        <header class="app-hero-band">
            <div class="app-topbar">
                <div class="app-brand">
                    <div class="app-brand-logo">
                        <?php if(!empty($comp_logo)): ?>
                            <img src="<?= htmlspecialchars($comp_logo) ?>" alt="Logo">
                        <?php else: ?>
                            <?= portal_icon('wifi', 'p-ico') ?>
                        <?php endif; ?>
                    </div>
                    <div class="app-brand-text">
                        <div class="app-brand-name"><?= htmlspecialchars($comp_name) ?></div>
                        <div class="app-brand-sub">Portal Pelanggan</div>
                    </div>
                </div>
                <div class="app-topbar-actions">
                    <span class="app-status-pill"><span class="status-dot" aria-hidden="true"></span> Aktif</span>
                    <a href="index.php?page=customer_portal&reset=1" onclick="try{localStorage.removeItem('eb_portal_code')}catch(e){}" class="app-switch-btn" title="Ganti ID Pelanggan" aria-label="Ganti ID Pelanggan">
                        <?= portal_icon('switch', 'p-ico p-ico-sm') ?>
                    </a>
                </div>
            </div>
        </header>

        <!-- Kartu Ringkasan Pelanggan -->
        <section class="app-balance-card" aria-label="Ringkasan Pelanggan">
            <div class="app-cust-row">
                <div style="min-width:0;">
                    <div class="app-cust-name"><?= htmlspecialchars($customer['name']) ?></div>
                    <div class="app-cust-meta">
                        <span class="app-id-chip"><?= htmlspecialchars($customer['customer_code'] ?: $pwa_code) ?></span>
                        <span class="app-pkg-chip"><span style="color:#1d4ed8; display:inline-flex;"><?= portal_icon('wifi', 'p-ico p-ico-sm') ?></span><?= htmlspecialchars($customer['package_name'] ?: 'Paket aktif') ?></span>
                    </div>
                </div>
            </div>

            <div class="app-kpi-grid">
                <div class="app-kpi-box">
                    <div class="app-kpi-label">Bulanan Paket</div>
                    <div class="app-kpi-val">Rp <?= number_format($customer['monthly_fee'], 0, ',', '.') ?></div>
                    <div class="app-kpi-sub">Tagih tgl <?= intval($customer['billing_date']) ?> /bulan</div>
                </div>
                <div class="app-kpi-box <?= $total_belum > 0 ? 'is-danger' : 'is-success' ?>">
                    <div class="app-kpi-label">Tunggakan</div>
                    <div class="app-kpi-val">Rp <?= number_format($total_belum, 0, ',', '.') ?></div>
                    <div class="app-kpi-sub"><?= $total_belum > 0 ? count($belum) . ' tagihan belum lunas' : 'Tidak ada tunggakan' ?></div>
                </div>
            </div>

            <?php if($total_belum > 0): ?>
            <div class="app-due-cta">
                <span class="app-due-cta-text"><?= portal_icon('alert', 'p-ico p-ico-sm') ?> Ada <?= count($belum) ?> tagihan menunggu pembayaran</span>
                <button type="button" class="app-due-cta-btn" onclick="portalSwitchTab('payment')">Bayar Sekarang</button>
            </div>
            <?php endif; ?>
        </section>

        <!-- Pasang aplikasi (PWA): bar ringkas & dialog otomatis -->
        <div class="app-pwa-slot">
            <div id="pwaInstallBar" class="pwa-inline-bar" role="region" aria-label="Pasang aplikasi">
                <img src="public/icons/icon-192.png" alt="">
                <div class="pwa-inline-text">
                    <strong>Pasang aplikasi cek tagihan di HP</strong>
                    <span>Akses tagihan Anda langsung dari layar utama.</span>
                </div>
                <button type="button" class="btn btn-primary" style="padding:8px 14px; font-size:12.5px; white-space:nowrap; gap:6px;" onclick="pwaPortalOpenInstall()"><?= portal_icon('download', 'p-ico p-ico-sm') ?> Pasang</button>
            </div>

            <div id="pwaInstalledNotice" class="pwa-installed-toast" role="status">
                <?= portal_icon('check-circle', 'p-ico') ?>
                <span>Aplikasi cek tagihan berhasil dipasang di perangkat Anda.</span>
            </div>
        </div>

        <dialog id="pwaInstallDialog" class="pwa-dialog" closedby="any" aria-labelledby="pwaDialogTitle">
            <div class="pwa-dialog-head">
                <img src="public/icons/icon-192.png" alt="">
                <div class="pwa-dialog-title-wrap">
                    <h2 id="pwaDialogTitle">Pasang Aplikasi <?= htmlspecialchars($comp_name) ?></h2>
                    <p>Buka tagihan <strong><?= htmlspecialchars($customer['name']) ?></strong> langsung dari layar utama HP, tanpa perlu klik link atau ketik ID lagi.</p>
                </div>
                <button type="button" class="pwa-dialog-close" aria-label="Tutup" onclick="pwaPortalCloseDialog('dismiss')">&times;</button>
            </div>

            <div class="pwa-dialog-body">
                <div data-pwa-mode="native">
                    <p class="pwa-dialog-note">Pasang di layar utama agar tagihan lebih cepat diakses kapan saja.</p>
                </div>
                <div data-pwa-mode="ios">
                    <ol class="pwa-dialog-steps">
                        <li>Ketuk tombol <strong>Bagikan</strong> <?= portal_icon('share', 'p-ico p-ico-sm') ?> di bawah layar Safari.</li>
                        <li>Pilih <strong>Tambah ke Layar Utama</strong>.</li>
                        <li>Ketuk <strong>Tambah</strong> di pojok kanan atas.</li>
                    </ol>
                </div>
                <div data-pwa-mode="ios-chrome">
                    <ol class="pwa-dialog-steps">
                        <li>Ketuk ikon <strong>Bagikan</strong> <?= portal_icon('share', 'p-ico p-ico-sm') ?> di pojok kanan kolom alamat Chrome.</li>
                        <li>Pilih <strong>Tambahkan ke Layar Utama</strong>, lalu ketuk <strong>Tambah</strong>.</li>
                    </ol>
                    <div class="pwa-copy-row">
                        <button type="button" class="btn btn-ghost" style="padding:7px 12px; font-size:12px; border:1px solid var(--glass-border); gap:6px;" onclick="pwaPortalCopyLink(this)"><?= portal_icon('copy', 'p-ico p-ico-sm') ?> Salin Link</button>
                    </div>
                </div>
                <div data-pwa-mode="ios-inapp">
                    <ol class="pwa-dialog-steps">
                        <li>Ketuk ikon <strong>Safari</strong> <?= portal_icon('compass', 'p-ico p-ico-sm') ?> di pojok kanan bawah layar (atau menu buka di browser) untuk membuka di <strong>Safari</strong>.</li>
                        <li>Di Safari, ketuk <strong>Bagikan</strong> <?= portal_icon('share', 'p-ico p-ico-sm') ?> → <strong>Tambah ke Layar Utama</strong> → <strong>Tambah</strong>.</li>
                    </ol>
                    <div class="pwa-copy-row">
                        <button type="button" class="btn btn-ghost" style="padding:7px 12px; font-size:12px; border:1px solid var(--glass-border); gap:6px;" onclick="pwaPortalCopyLink(this)"><?= portal_icon('copy', 'p-ico p-ico-sm') ?> Salin Link</button>
                    </div>
                </div>
                <div data-pwa-mode="inapp">
                    <ol class="pwa-dialog-steps">
                        <li>Ketuk menu <strong>⋮</strong> di pojok kanan atas browser ini.</li>
                        <li>Pilih <strong>Buka di Chrome</strong>, lalu ketuk <strong>Pasang Sekarang</strong>.</li>
                    </ol>
                    <div class="pwa-copy-row">
                        <button type="button" class="btn btn-ghost" style="padding:7px 12px; font-size:12px; border:1px solid var(--glass-border); gap:6px;" onclick="pwaPortalCopyLink(this)"><?= portal_icon('copy', 'p-ico p-ico-sm') ?> Salin Link</button>
                    </div>
                </div>
                <div data-pwa-mode="manual">
                    <ol class="pwa-dialog-steps">
                        <li>Ketuk menu <strong>⋮</strong> di pojok kanan atas Chrome.</li>
                        <li>Pilih <strong>Tambahkan ke layar utama</strong> / <strong>Instal aplikasi</strong>, lalu ketuk <strong>Instal</strong>.</li>
                    </ol>
                </div>
            </div>

            <div class="pwa-dialog-actions">
                <button type="button" class="btn btn-ghost" style="padding:9px 14px; font-size:13px;" onclick="pwaPortalCloseDialog('dismiss')">Nanti saja</button>
                <button type="button" class="btn btn-primary" style="padding:9px 16px; font-size:13px; gap:6px;" data-pwa-native-btn onclick="pwaPortalInstall()" autofocus><?= portal_icon('download', 'p-ico p-ico-sm') ?> Pasang Sekarang</button>
                <button type="button" class="btn btn-primary" style="padding:9px 16px; font-size:13px;" data-pwa-ok-btn onclick="pwaPortalCloseDialog('dismiss')">Mengerti</button>
            </div>
        </dialog>

        <!-- Grid Menu Layanan 3x2 -->
        <section class="app-menu-card" aria-label="Menu Layanan">
            <div class="app-section-head">
                <h3 class="app-section-title">Menu Layanan</h3>
            </div>
            <div class="app-menu-grid">
                <button type="button" class="app-menu-tile is-active" data-portal-tab="invoices" aria-pressed="true" onclick="portalSwitchTab('invoices')">
                    <?php if(count($belum) > 0): ?>
                        <span class="app-menu-badge is-danger"><?= count($belum) ?></span>
                    <?php endif; ?>
                    <span class="app-menu-icon"><?= portal_icon('bill', 'p-ico p-ico-md') ?></span>
                    <span class="app-menu-label">Tagihan</span>
                </button>

                <button type="button" class="app-menu-tile" data-portal-tab="payment" aria-pressed="false" onclick="portalSwitchTab('payment')">
                    <span class="app-menu-icon"><?= portal_icon('bank', 'p-ico p-ico-md') ?></span>
                    <span class="app-menu-label">Transfer</span>
                </button>

                <button type="button" class="app-menu-tile" data-portal-tab="package" aria-pressed="false" onclick="portalSwitchTab('package')">
                    <span class="app-menu-icon"><?= portal_icon('wifi', 'p-ico p-ico-md') ?></span>
                    <span class="app-menu-label">Paket Saya</span>
                </button>

                <?php if($latest_invoice): ?>
                <a href="index.php?page=customer_portal&code=<?= urlencode($code_input) ?>&action=print&id=<?= intval($latest_invoice['id']) ?>" class="app-menu-tile">
                    <span class="app-menu-icon"><?= portal_icon('receipt', 'p-ico p-ico-md') ?></span>
                    <span class="app-menu-label">Nota Terbaru</span>
                </a>
                <?php else: ?>
                <button type="button" class="app-menu-tile" onclick="portalSwitchTab('invoices')">
                    <span class="app-menu-icon"><?= portal_icon('receipt', 'p-ico p-ico-md') ?></span>
                    <span class="app-menu-label">Nota Terbaru</span>
                </button>
                <?php endif; ?>

                <button type="button" class="app-menu-tile" data-portal-tab="info" aria-pressed="false" onclick="portalSwitchTab('info')">
                    <?php if(count($active_banners) > 0): ?>
                        <span class="app-menu-badge is-primary"><?= count($active_banners) ?></span>
                    <?php endif; ?>
                    <span class="app-menu-icon"><?= portal_icon('bell', 'p-ico p-ico-md') ?></span>
                    <span class="app-menu-label">Info &amp; Promo</span>
                </button>

                <?php if($wa_cs_url !== ''): ?>
                <a href="<?= htmlspecialchars($wa_cs_url) ?>" target="_blank" rel="noopener" class="app-menu-tile">
                    <span class="app-menu-icon"><?= portal_icon('whatsapp', 'p-ico p-ico-md') ?></span>
                    <span class="app-menu-label">Bantuan CS</span>
                </a>
                <?php else: ?>
                <button type="button" class="app-menu-tile" onclick="portalSwitchTab('package')">
                    <span class="app-menu-icon"><?= portal_icon('chat', 'p-ico p-ico-md') ?></span>
                    <span class="app-menu-label">Bantuan CS</span>
                </button>
                <?php endif; ?>
            </div>
        </section>

        <!-- Panel Dinamis -->
        <main class="app-panel-wrap" id="portalPanelWrap">
            <!-- Panel 1: Riwayat Tagihan -->
            <section data-portal-panel="invoices">
                <div class="app-section-head" style="flex-wrap:wrap;">
                    <h3 class="app-section-title">Riwayat Tagihan</h3>
                    <?php if(count($invoices) > 0): ?>
                    <div style="display:flex; gap:6px; align-items:center;">
                        <span class="badge badge-success" style="font-size:10px;"><?= count($lunas) ?> Lunas</span>
                        <span class="badge" style="background:rgba(239,68,68,0.12); color:#dc2626; border:1px solid rgba(239,68,68,0.3); font-size:10px;"><?= count($belum) ?> Belum Lunas</span>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if(count($invoices) > 0): ?>
                <div class="inv-filter-row" role="group" aria-label="Filter status tagihan">
                    <button type="button" class="inv-filter-btn is-active" data-filter="all" onclick="portalFilterInvoices('all')">Semua (<?= count($invoices) ?>)</button>
                    <button type="button" class="inv-filter-btn" data-filter="belum" onclick="portalFilterInvoices('belum')">Belum Lunas (<?= count($belum) ?>)</button>
                    <button type="button" class="inv-filter-btn" data-filter="lunas" onclick="portalFilterInvoices('lunas')">Lunas (<?= count($lunas) ?>)</button>
                </div>
                <?php endif; ?>

                <div id="invoiceListWrap">
                <?php foreach($invoices as $inv):
                    $net_inv = floatval($inv['amount'] - ($inv['discount'] ?? 0));
                    $paid_inv = floatval($inv['paid_amount'] ?? 0);
                    $sisa_inv = ($inv['status'] === 'Lunas') ? 0 : max(0, $net_inv - $paid_inv);
                    $is_cicilan = ($inv['status'] !== 'Lunas' && $paid_inv > 0);
                    $inv_status_key = ($inv['status'] === 'Lunas') ? 'lunas' : 'belum';
                ?>
                <div class="invoice-card" data-inv-status="<?= $inv_status_key ?>">
                    <div style="min-width:0;">
                        <div style="font-weight:700; font-size:13.5px; color:#0f172a;">INV-<?= str_pad($inv['id'], 5, '0', STR_PAD_LEFT) ?></div>
                        <div style="font-size:11.5px; color:#64748b; margin-top:2px;">Jatuh tempo: <?= date('d/m/Y', strtotime($inv['due_date'])) ?></div>
                        <?php if($is_cicilan): ?>
                            <div style="font-size:11px; color:#059669; margin-top:3px;">Sudah dicicil: Rp <?= number_format($paid_inv, 0, ',', '.') ?> · <strong style="color:#dc2626;">Sisa: Rp <?= number_format($sisa_inv, 0, ',', '.') ?></strong></div>
                        <?php endif; ?>
                    </div>
                    <div style="text-align:right; display:flex; flex-direction:column; align-items:flex-end; gap:7px;">
                        <div style="font-weight:800; font-size:14px; color:#0f172a;">Rp <?= number_format($is_cicilan ? $sisa_inv : $net_inv, 0, ',', '.') ?></div>
                        <div style="display:flex; gap:6px; align-items:center;">
                            <?php if($inv['status'] === 'Lunas'): ?>
                                <span class="badge badge-success" style="font-size:10px; display:inline-flex; align-items:center; gap:3px;"><?= portal_icon('check', 'p-ico p-ico-sm') ?> Lunas</span>
                            <?php elseif($is_cicilan): ?>
                                <span class="badge" style="background:rgba(245,158,11,0.15); color:#b45309; border:1px solid rgba(245,158,11,0.35); font-size:10px;">Cicilan</span>
                            <?php else: ?>
                                <span class="badge" style="background:rgba(239,68,68,0.12); color:#dc2626; border:1px solid rgba(239,68,68,0.3); font-size:10px;">Belum Lunas</span>
                            <?php endif; ?>
                            <a href="index.php?page=customer_portal&code=<?= urlencode($code_input) ?>&action=print&id=<?= intval($inv['id']) ?>" class="btn btn-xs btn-ghost" style="padding:3px 9px; font-size:10.5px; border-radius:6px; border:1px solid #cbd5e1; color:#334155; gap:4px;">
                                <?= portal_icon('print', 'p-ico p-ico-sm') ?> Cetak
                            </a>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
                </div>

                <?php if(count($invoices) == 0): ?>
                    <div class="inv-empty-state"><?= portal_icon('inbox', 'p-ico p-ico-lg') ?>Belum ada tagihan.</div>
                <?php else: ?>
                    <div id="invFilterEmpty" class="inv-empty-state" hidden><?= portal_icon('filter', 'p-ico p-ico-lg') ?>Tidak ada tagihan pada filter ini.</div>
                <?php endif; ?>
            </section>

            <!-- Panel 2: Informasi Pembayaran -->
            <section data-portal-panel="payment" hidden>
                <div class="app-section-head">
                    <h3 class="app-section-title">Informasi Pembayaran</h3>
                </div>

                <div class="app-bank-box">
                    <div class="app-bank-label">Transfer ke Rekening</div>
                    <div class="app-bank-value"><?= htmlspecialchars($bank_info) ?></div>
                    <?php if($total_belum > 0): ?>
                        <div class="app-bank-amount">Tunggakan saat ini: <strong style="color:#dc2626;">Rp <?= number_format($total_belum, 0, ',', '.') ?></strong></div>
                    <?php endif; ?>
                    <div style="display:flex; justify-content:center; gap:8px; flex-wrap:wrap;">
                        <button type="button" class="btn btn-primary" style="padding:8px 16px; font-size:12.5px; gap:6px;" onclick="portalCopyText(<?= htmlspecialchars(json_encode($bank_info), ENT_QUOTES) ?>, this)">
                            <?= portal_icon('copy', 'p-ico p-ico-sm') ?> Salin Rekening
                        </button>
                    </div>
                </div>

                <ol class="app-pay-steps">
                    <li>Transfer sesuai nominal tagihan belum lunas ke rekening di atas.</li>
                    <li>Simpan bukti transfer dan cantumkan ID Pelanggan <strong><?= htmlspecialchars($pwa_code) ?></strong>.</li>
                    <li>Kirim bukti transfer ke WhatsApp CS agar tagihan segera ditandai lunas.</li>
                </ol>

                <?php if($wa_confirm_url !== ''): ?>
                <a href="<?= htmlspecialchars($wa_confirm_url) ?>" target="_blank" rel="noopener" class="btn btn-success btn-block" style="padding:11px 16px; font-size:13.5px; border-radius:12px; gap:7px;">
                    <?= portal_icon('whatsapp', 'p-ico') ?> Konfirmasi via WhatsApp
                </a>
                <?php endif; ?>
            </section>

            <!-- Panel 3: Detail Layanan & Profil -->
            <section data-portal-panel="package" hidden>
                <div class="app-section-head">
                    <h3 class="app-section-title">Detail Layanan &amp; Profil</h3>
                </div>

                <div class="app-detail-list">
                    <div class="app-detail-row">
                        <span class="app-detail-key">Nama Pelanggan</span>
                        <span class="app-detail-val"><?= htmlspecialchars($customer['name']) ?></span>
                    </div>
                    <div class="app-detail-row">
                        <span class="app-detail-key">ID Pelanggan</span>
                        <span class="app-detail-val" style="font-family:ui-monospace,monospace; color:#1d4ed8;"><?= htmlspecialchars($customer['customer_code'] ?: $pwa_code) ?></span>
                    </div>
                    <div class="app-detail-row">
                        <span class="app-detail-key">Paket Aktif</span>
                        <span class="app-detail-val"><?= htmlspecialchars($customer['package_name'] ?: '-') ?></span>
                    </div>
                    <div class="app-detail-row">
                        <span class="app-detail-key">Biaya Bulanan</span>
                        <span class="app-detail-val">Rp <?= number_format($customer['monthly_fee'], 0, ',', '.') ?>/bulan</span>
                    </div>
                    <div class="app-detail-row">
                        <span class="app-detail-key">Tanggal Tagih</span>
                        <span class="app-detail-val">Tanggal <?= intval($customer['billing_date']) ?> setiap bulan</span>
                    </div>
                    <div class="app-detail-row">
                        <span class="app-detail-key">Alamat</span>
                        <span class="app-detail-val"><?= htmlspecialchars($customer['address'] ?: '-') ?></span>
                    </div>
                    <div class="app-detail-row">
                        <span class="app-detail-key">Penyedia Layanan</span>
                        <span class="app-detail-val"><?= htmlspecialchars($comp_name) ?></span>
                    </div>
                    <?php if($comp_address !== ''): ?>
                    <div class="app-detail-row">
                        <span class="app-detail-key">Alamat Kantor</span>
                        <span class="app-detail-val"><?= htmlspecialchars($comp_address) ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if($comp_contact !== ''): ?>
                    <div class="app-detail-row">
                        <span class="app-detail-key">Kontak CS</span>
                        <span class="app-detail-val"><?= htmlspecialchars($comp_contact) ?></span>
                    </div>
                    <?php endif; ?>
                </div>

                <div style="margin-top:16px; display:flex; gap:8px; flex-wrap:wrap;">
                    <a href="index.php?page=customer_portal&reset=1" onclick="try{localStorage.removeItem('eb_portal_code')}catch(e){}" class="btn btn-ghost btn-block" style="padding:10px 14px; font-size:13px; border:1px solid #cbd5e1; border-radius:11px; color:#334155; gap:6px;">
                        <?= portal_icon('switch', 'p-ico p-ico-sm') ?> Ganti ID Pelanggan
                    </a>
                </div>
            </section>

            <!-- Panel 4: Info & Promo -->
            <section data-portal-panel="info" hidden>
                <div class="app-section-head">
                    <h3 class="app-section-title">Pengumuman &amp; Promo</h3>
                </div>
                <?php if(count($active_banners) > 0): ?>
                    <?php foreach($active_banners as $banner): ?>
                    <div class="app-banner-item">
                        <?php if(!empty($banner['image_path'])): ?>
                            <img src="<?= htmlspecialchars($banner['image_path']) ?>" alt="<?= htmlspecialchars($banner['title']) ?>" onclick="openImagePreview(this.src)" title="Klik untuk perbesar">
                        <?php endif; ?>
                        <div style="min-width:0;">
                            <h5><?= htmlspecialchars($banner['title']) ?></h5>
                            <p><?= nl2br(htmlspecialchars($banner['content'])) ?></p>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="inv-empty-state"><?= portal_icon('bell-off', 'p-ico p-ico-lg') ?>Belum ada pengumuman terbaru.</div>
                <?php endif; ?>
            </section>
        </main>

        <!-- Back Links (disembunyikan dalam mode PWA terpasang) -->
        <div class="portal-back-links" style="text-align:center; padding:4px 16px 12px; font-size:12px;">
            <a href="index.php?page=landing" style="color:#64748b; text-decoration:none; display:inline-flex; align-items:center; gap:4px;"><?= portal_icon('arrow-left', 'p-ico p-ico-sm') ?> Halaman Utama</a>
            &nbsp;&nbsp;|&nbsp;&nbsp;
            <a href="index.php?page=login" style="color:#64748b; text-decoration:none; display:inline-flex; align-items:center; gap:4px;"><?= portal_icon('login', 'p-ico p-ico-sm') ?> Login Admin</a>
        </div>

        <!-- Navigasi Bawah -->
        <nav class="app-bottom-nav" aria-label="Navigasi utama">
            <button type="button" class="app-bottom-nav-item is-active" data-portal-tab="invoices" aria-pressed="true" onclick="portalSwitchTab('invoices')">
                <?= portal_icon('bill', 'p-ico') ?>
                <span>Tagihan</span>
            </button>
            <button type="button" class="app-bottom-nav-item" data-portal-tab="payment" aria-pressed="false" onclick="portalSwitchTab('payment')">
                <?= portal_icon('bank', 'p-ico') ?>
                <span>Bayar</span>
            </button>
            <button type="button" class="app-bottom-nav-item" data-portal-tab="package" aria-pressed="false" onclick="portalSwitchTab('package')">
                <?= portal_icon('wifi', 'p-ico') ?>
                <span>Paket</span>
            </button>
            <?php if($wa_cs_url !== ''): ?>
            <a href="<?= htmlspecialchars($wa_cs_url) ?>" target="_blank" rel="noopener" class="app-bottom-nav-item">
                <?= portal_icon('whatsapp', 'p-ico') ?>
                <span>Bantuan</span>
            </a>
            <?php else: ?>
            <button type="button" class="app-bottom-nav-item" data-portal-tab="info" aria-pressed="false" onclick="portalSwitchTab('info')">
                <?= portal_icon('bell', 'p-ico') ?>
                <span>Info</span>
            </button>
            <?php endif; ?>
        </nav>
    </div>
<?php endif; ?>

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

    /** Switch active customer portal panel from grid menu or bottom navigation. */
    window.portalSwitchTab = function (tabName) {
        var panels = document.querySelectorAll('[data-portal-panel]');
        var found = false;
        panels.forEach(function (panel) {
            var active = panel.getAttribute('data-portal-panel') === tabName;
            panel.hidden = !active;
            if (active) found = true;
        });
        if (!found) return;

        document.querySelectorAll('[data-portal-tab]').forEach(function (el) {
            var active = el.getAttribute('data-portal-tab') === tabName;
            el.classList.toggle('is-active', active);
            el.setAttribute('aria-pressed', active ? 'true' : 'false');
        });

        var wrap = document.getElementById('portalPanelWrap');
        if (wrap) {
            var rect = wrap.getBoundingClientRect();
            if (rect.top > window.innerHeight * 0.72 || rect.bottom < 80) {
                wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }
    };

    /** Filter invoice cards by status (all / belum / lunas). */
    window.portalFilterInvoices = function (filter) {
        document.querySelectorAll('.inv-filter-btn[data-filter]').forEach(function (btn) {
            btn.classList.toggle('is-active', btn.getAttribute('data-filter') === filter);
        });
        var visibleCount = 0;
        document.querySelectorAll('#invoiceListWrap .invoice-card[data-inv-status]').forEach(function (card) {
            var status = card.getAttribute('data-inv-status');
            var show = filter === 'all' || status === filter;
            card.hidden = !show;
            if (show) visibleCount++;
        });
        var emptyEl = document.getElementById('invFilterEmpty');
        if (emptyEl) emptyEl.hidden = visibleCount > 0;
    };

    var CHECK_ICON_SVG = '<svg class="p-ico p-ico-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';

    /** Copy arbitrary text (e.g. bank account) with temporary button feedback. */
    window.portalCopyText = function (text, btn) {
        var done = function () {
            if (!btn) return;
            var orig = btn.innerHTML;
            btn.innerHTML = CHECK_ICON_SVG + ' Tersalin!';
            setTimeout(function () { btn.innerHTML = orig; }, 2000);
        };
        var fallback = function () {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch (e) {}
            document.body.removeChild(ta);
            done();
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(fallback);
        } else {
            fallback();
        }
    };

    /** PWA: service worker, auto-open install dialog, inline bar and browser fallbacks. */
    (function () {
        var base = <?= json_encode(pwa_base_path()) ?>;
        var DISMISS_KEY = 'eb_portal_install_dismissed';
        var COOLDOWN_MS = 3 * 24 * 3600 * 1000;
        var deferred = null;
        var bar = document.getElementById('pwaInstallBar');
        var dialog = document.getElementById('pwaInstallDialog');
        var installedNotice = document.getElementById('pwaInstalledNotice');
        var autoOpenTimer = null;
        var fallbackTimer = null;
        var installed = false;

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
                return t && (Date.now() - t) < COOLDOWN_MS;
            } catch (e) { return false; }
        }
        function markDismissed() {
            try { localStorage.setItem(DISMISS_KEY, String(Date.now())); } catch (e) {}
        }
        function clearTimers() {
            if (autoOpenTimer) { clearTimeout(autoOpenTimer); autoOpenTimer = null; }
            if (fallbackTimer) { clearTimeout(fallbackTimer); fallbackTimer = null; }
        }

        var ua = navigator.userAgent || '';
        var isIOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        var isSafari = /Safari/i.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS/i.test(ua);
        var isIOSChrome = isIOS && /CriOS/i.test(ua);
        var isInAppBrowser = /WhatsApp|FBAN|FBAV|Instagram|Line\/|MicroMessenger|TikTok|;\s*wv\)/i.test(ua);

        function fallbackMode() {
            if (isIOS && isSafari) return 'ios';
            if (isIOSChrome) return 'ios-chrome';
            if (isIOS) return 'ios-inapp';
            if (isInAppBrowser) return 'inapp';
            return 'manual';
        }

        function openDialog(mode) {
            if (!dialog || installed || isStandalone()) return;
            dialog.dataset.mode = mode;
            if (!dialog.open) {
                try {
                    dialog.showModal();
                } catch (e) {
                    dialog.setAttribute('open', '');
                }
            }
        }

        function hideBar() {
            if (bar) bar.classList.remove('show');
        }

        if (isStandalone()) return;

        if (bar) bar.classList.add('show');

        if (dialog) {
            // Fallback for browsers without native closedby="any" (e.g. Safari)
            if (!('closedBy' in HTMLDialogElement.prototype)) {
                var pressedOutside = false;
                var outside = function (e) {
                    var r = dialog.getBoundingClientRect();
                    return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
                };
                dialog.addEventListener('pointerdown', function (e) { pressedOutside = outside(e); });
                dialog.addEventListener('pointerup', function (e) {
                    if (pressedOutside && outside(e)) dialog.close('dismiss');
                });
            }

            dialog.addEventListener('close', function () {
                var val = dialog.returnValue;
                if (val !== 'installed') markDismissed();
                dialog.returnValue = '';
            });
        }

        window.addEventListener('beforeinstallprompt', function (e) {
            e.preventDefault();
            deferred = e;
            clearTimers();
            if (!dialog || installed || isStandalone()) return;
            if (dialog.open) {
                dialog.dataset.mode = 'native';
                return;
            }
            if (!recentlyDismissed()) {
                autoOpenTimer = setTimeout(function () {
                    if (!dialog.open && !installed && deferred) openDialog('native');
                }, 400);
            }
        });

        window.addEventListener('appinstalled', function () {
            installed = true;
            deferred = null;
            clearTimers();
            hideBar();
            if (dialog && dialog.open) dialog.close('installed');
            if (installedNotice) installedNotice.classList.add('show');
        });

        window.pwaPortalOpenInstall = function () {
            if (deferred) {
                window.pwaPortalInstall();
                return;
            }
            openDialog(fallbackMode());
        };

        window.pwaPortalInstall = function () {
            if (!deferred) {
                openDialog(fallbackMode());
                return;
            }
            var promptEvent = deferred;
            deferred = null;
            promptEvent.prompt();
            promptEvent.userChoice.then(function (choice) {
                if (choice && choice.outcome === 'accepted') {
                    installed = true;
                    clearTimers();
                    hideBar();
                    if (dialog && dialog.open) dialog.close('installed');
                    if (installedNotice) installedNotice.classList.add('show');
                } else {
                    if (dialog && dialog.open) dialog.close('dismiss');
                }
            }).catch(function () {
                if (dialog && dialog.open) dialog.close('dismiss');
            });
        };

        window.pwaPortalCloseDialog = function (reason) {
            if (dialog && dialog.open) dialog.close(reason || 'dismiss');
        };

        window.pwaPortalCopyLink = function (btn) {
            var url = window.location.href;
            var done = function () {
                if (!btn) return;
                var orig = btn.innerHTML;
                btn.innerHTML = CHECK_ICON_SVG + ' Link tersalin!';
                setTimeout(function () { btn.innerHTML = orig; }, 2000);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(done).catch(function () {
                    fallbackCopy(url, done);
                });
            } else {
                fallbackCopy(url, done);
            }
        };

        function fallbackCopy(text, cb) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch (e) {}
            document.body.removeChild(ta);
            if (cb) cb();
        }

        // Auto-open on customer portal page when not recently dismissed.
        if (dialog && !recentlyDismissed()) {
            if (isIOS) {
                autoOpenTimer = setTimeout(function () {
                    if (!dialog.open && !installed) openDialog(fallbackMode());
                }, 700);
            } else {
                fallbackTimer = setTimeout(function () {
                    if (!dialog.open && !installed && !deferred) openDialog(fallbackMode());
                }, 1500);
            }
        }
    })();
    </script>
</body>
</html>
