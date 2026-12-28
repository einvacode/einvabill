<?php
// Ambil profil perusahaan berdasarkan Tenant dari Invoice
$t_id = intval($invoice['tenant_id'] ?? 1);
$company = $db->query("SELECT * FROM settings WHERE tenant_id = $t_id")->fetch();

// Fallback jika settings tenant tidak ditemukan
if (!$company) {
    $company = $db->query("SELECT * FROM settings WHERE id = 1")->fetch();
}

// 1. Defensive: if invoice doesn't already include customer fields, try to populate them
// We do this BEFORE branding override so we know who the owner (created_by) is.
if (empty($invoice['name']) && !empty($invoice['customer_id'])) {
    try {
        $cstmt = $db->prepare("SELECT id, name, address, contact, package_name, type, created_by FROM customers WHERE id = ? LIMIT 1");
        $cstmt->execute([intval($invoice['customer_id'])]);
        $custRow = $cstmt->fetch();
        if ($custRow) {
            foreach (['name','address','contact','package_name','type','created_by'] as $k) {
                if (empty($invoice[$k]) && isset($custRow[$k])) $invoice[$k] = $custRow[$k];
            }
        }
    } catch (Exception $e) { /* ignore */ }
}

// 2. Branding Override for Partners (with Salam T3 official PT ISP mode)
$isp_official = $company;
$t3_partner_badge = null;
$t3_official_enabled = isset($isp_official['t3_official_receipt']) ? !empty($isp_official['t3_official_receipt']) : true;
$t3_use_isp_bank = !empty($isp_official['t3_use_isp_bank']);
$pop_pks_number = '';

// If this invoice is billed directly to a partner POP record, display its PKS number
if (($invoice['type'] ?? '') === 'partner' && !empty($invoice['customer_id'])) {
    try {
        $st_pks = $db->prepare("SELECT pks_number FROM customers WHERE id = ? LIMIT 1");
        $st_pks->execute([intval($invoice['customer_id'])]);
        $pop_pks_number = trim((string)($st_pks->fetchColumn() ?: ''));
    } catch (Exception $e) {}
}

$effective_owner_id = intval($invoice['created_by'] ?? ($invoice['customer_owner'] ?? 0));

if ($effective_owner_id != 0) {
    $partner_brand = $db->query("SELECT role, name, customer_id, brand_name, brand_logo, brand_qris, brand_address, brand_contact, brand_bank, brand_rekening FROM users WHERE id = $effective_owner_id")->fetch();
    
    if ($partner_brand && $partner_brand['role'] === 'partner') {
        $partner_pks = '';
        if (!empty($partner_brand['customer_id'])) {
            try {
                $st_ppks = $db->prepare("SELECT pks_number FROM customers WHERE id = ? LIMIT 1");
                $st_ppks->execute([intval($partner_brand['customer_id'])]);
                $partner_pks = trim((string)($st_ppks->fetchColumn() ?: ''));
            } catch (Exception $e) {}
        }

        if ($t3_official_enabled) {
            // Salam T3: Keep official PT ISP identity & logo as primary operator.
            $t3_partner_badge = [
                'name' => !empty($partner_brand['brand_name']) ? $partner_brand['brand_name'] : ($partner_brand['name'] ?? ''),
                'contact' => $partner_brand['brand_contact'] ?? '',
                'address' => $partner_brand['brand_address'] ?? '',
                'pks_number' => $partner_pks,
            ];
            if (!$t3_use_isp_bank) {
                if (!empty($partner_brand['brand_qris'])) $company['company_qris'] = $partner_brand['brand_qris'];
                if (!empty($partner_brand['brand_bank'])) $company['company_bank'] = $partner_brand['brand_bank'];
                if (!empty($partner_brand['brand_rekening'])) $company['company_rekening'] = $partner_brand['brand_rekening'];
                if (!empty($partner_brand['brand_bank']) || !empty($partner_brand['brand_rekening'])) {
                    $company['bank_account'] = '';
                }
            }
        } else {
            // Legacy partner-branded mode (logo still follows ISP policy)
            $company['company_name'] = !empty($partner_brand['brand_name']) ? $partner_brand['brand_name'] : '';
            $company['company_address'] = !empty($partner_brand['brand_address']) ? $partner_brand['brand_address'] : '';
            $company['company_contact'] = !empty($partner_brand['brand_contact']) ? $partner_brand['brand_contact'] : '';
            $company['company_qris'] = !empty($partner_brand['brand_qris']) ? $partner_brand['brand_qris'] : '';
            $company['company_bank'] = !empty($partner_brand['brand_bank']) ? $partner_brand['brand_bank'] : '';
            $company['company_rekening'] = !empty($partner_brand['brand_rekening']) ? $partner_brand['brand_rekening'] : '';
            $company['bank_account'] = '';
        }
    }
}

$format = $_GET['format'] ?? 'thermal'; // thermal or a4

// Detect if this invoice was created via the quick-invoice flow:
// - customer_id absent (0) OR customers.type == 'note' (temporary note customer)
$is_quick_invoice = in_array($invoice['created_via'] ?? '', ['external', 'quick'], true);
try {
    if (!$is_quick_invoice) {
        $cid = intval($invoice['customer_id'] ?? 0);
        if ($cid <= 0) {
            $is_quick_invoice = true;
        } else {
            $cust = $db->prepare("SELECT type FROM customers WHERE id = ?");
            $cust->execute([$cid]);
            $c = $cust->fetch();
            if ($c && ($c['type'] === 'note' || $c['type'] === 'temp')) $is_quick_invoice = true;
        }
    }
} catch (Exception $e) {}

// External / quick invoices are always standalone and never carry arrears from prior invoices.
if ($is_quick_invoice) {
    $tunggakan = 0;
    $tunggakan_bulan = 0;
}

// Ensure paid_on_invoice is calculated even if print.php was included from customer_portal.php
if (!isset($paid_on_invoice)) {
    $paid_on_invoice = 0;
    try {
        $p_sum_st = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?");
        $p_sum_st->execute([intval($invoice['id'] ?? 0)]);
        $paid_on_invoice = floatval($p_sum_st->fetchColumn() ?: 0);
        if (!isset($payment_info) && ($paid_on_invoice > 0 || ($invoice['status'] ?? '') === 'Lunas')) {
            $pstmt = $db->prepare("SELECT amount, payment_date FROM payments WHERE invoice_id = ? ORDER BY payment_date DESC, id DESC LIMIT 1");
            $pstmt->execute([intval($invoice['id'] ?? 0)]);
            $payment_info = $pstmt->fetch();
            $bulan_bayar = (($invoice['status'] ?? '') === 'Lunas' ? 'Pelunasan ' : 'Cicilan ') . (!empty($invoice['due_date']) ? date('F Y', strtotime($invoice['due_date'])) : '-');
        }
    } catch (Exception $e) {}
}
$inv_net_amount = max(0, floatval($invoice['amount'] ?? 0) - floatval($invoice['discount'] ?? 0));
$inv_remaining = (($invoice['status'] ?? '') === 'Lunas') ? 0 : max(0, $inv_net_amount - $paid_on_invoice);
$is_partial_paid = (($invoice['status'] ?? '') !== 'Lunas' && $paid_on_invoice > 0);

// Define Status Text Logic
$status_label = strtoupper($invoice['status'] ?? 'BELUM LUNAS');
if (($invoice['status'] ?? '') === 'Lunas') {
    $status_label = ($tunggakan > 0) ? 'LUNAS (MASIH ADA TUNGGAKAN LAIN)' : 'LUNAS (SEPENUHNYA)';
} elseif ($is_partial_paid) {
    $status_label = 'CICILAN (BELUM LUNAS)';
}

// Navigation & format-switch URLs for the sticky .no-print toolbar
$home_url = app_home_url();
if (($_GET['page'] ?? '') === 'customer_portal') {
    $default_back = $home_url;
} elseif (in_array($_SESSION['user_role'] ?? '', ['admin', 'bendahara'], true)) {
    $default_back = $is_quick_invoice ? 'index.php?page=admin_create_invoice&tab=history' : 'index.php?page=admin_invoices';
} elseif (($_SESSION['user_role'] ?? '') === 'partner') {
    $default_back = 'index.php?page=partner_collection';
} else {
    $default_back = $home_url;
}
$back_url = app_print_back_url($default_back);

$build_format_url = function (string $target_format) use ($back_url): string {
    $params = $_GET;
    $params['format'] = $target_format;
    $params['back'] = $back_url;
    $params['autoprint'] = '0';
    return 'index.php?' . http_build_query($params);
};
$thermal_url = $build_format_url('thermal');
$a4_url = $build_format_url('a4');
$autoprint = ($_GET['autoprint'] ?? '1') !== '0';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Struk Pembayaran / Nota Tagihan</title>
    <style>
        :root { --primary: #3b82f6; }
        * { box-sizing: border-box; }
        .print-toolbar {
            position: sticky;
            top: 0;
            z-index: 100;
            background: #ffffff;
            border-bottom: 1px solid #e2e8f0;
            padding: max(10px, env(safe-area-inset-top)) 12px 10px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            color: #0f172a;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06);
        }
        .print-toolbar-inner {
            max-width: 820px;
            margin: 0 auto;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }
        .pt-group {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
        }
        .pt-btn {
            min-height: 38px;
            padding: 6px 12px;
            border-radius: 8px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #0f172a;
            font-size: 13px;
            font-weight: 600;
            font-family: inherit;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            line-height: 1.2;
        }
        .pt-btn:hover { background: #f8fafc; border-color: #94a3b8; }
        .pt-btn:active { background: #f1f5f9; }
        .pt-btn-back { background: #f8fafc; }
        .pt-btn-ghost { color: #334155; }
        .pt-btn-primary {
            background: #2563eb;
            border-color: #2563eb;
            color: #ffffff;
        }
        .pt-btn-primary:hover { background: #1d4ed8; border-color: #1d4ed8; }
        .pt-seg {
            display: inline-flex;
            background: #f1f5f9;
            padding: 3px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
        }
        .pt-seg a {
            min-height: 30px;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            color: #475569;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
        }
        .pt-seg a.active {
            background: #ffffff;
            color: #0f172a;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
        }
        .print-wrapper {
            padding: 16px 12px 32px;
        }

        <?php if($format == 'thermal'): ?>
        @import url('https://fonts.googleapis.com/css2?family=Courier+Prime:wght@400;700&display=swap');
        body {
            font-family: 'Courier Prime', monospace;
            background: #e2e8f0;
            color: #000;
            margin: 0;
            padding: 0;
        }
        .print-container {
            width: 100%;
            max-width: 350px;
            margin: 0 auto;
            background: #fff;
            padding: 20px;
            box-shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1);
        }
        .text-center { text-align: center; }
        .divider { border-bottom: 1px dashed #000; margin: 15px 0; }
        .flex-between { display: flex; justify-content: space-between; }
        .mb-2 { margin-bottom: 8px; }
        <?php else: ?>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@400;600;700&display=swap');
        body {
            font-family: 'Outfit', sans-serif;
            background: #f1f5f9;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        .print-container {
            width: 100%;
            max-width: 800px;
            margin: 0 auto;
            background: #fff;
            padding: 30px;
            box-shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1);
            border-radius: 8px;
        }
        .text-center { text-align: center; }
        .header { display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:15px; margin-bottom:15px; }
        .invoice-title { font-size:28px; font-weight:800; color: #3b82f6; line-height:1; }
        .divider { border-bottom: 1px solid #f1f5f9; margin: 15px 0; }
        .flex-between { display: flex; justify-content: space-between; }
        .mb-2 { margin-bottom: 8px; }
        .details-grid { display:grid; grid-template-columns:1fr 1fr; gap:15px; }
        .total-box { background:var(--primary); color:white; padding:15px; border-radius:8px; margin-top:10px; display:flex; justify-content:space-between; font-size:18px; font-weight:bold; }
        <?php endif; ?>

        @media print {
            @page { margin: 1cm; size: A4; }
            .no-print { display: none !important; }
            body { margin: 0; padding: 0; background: #fff; }
            .print-wrapper { padding: 0 !important; margin: 0 !important; }
            .print-container { box-shadow: none; max-width: 100%; border:none; padding:0; }
            .total-box { -webkit-print-color-adjust: exact; print-color-adjust: exact; background-color: #3b82f6 !important; color: white !important; }
        }
    </style>
</head>
<body>
    <nav class="print-toolbar no-print" aria-label="Navigasi cetak">
        <div class="print-toolbar-inner">
            <div class="pt-group">
                <a href="<?= htmlspecialchars($back_url) ?>" class="pt-btn pt-btn-back">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5"/><path d="m12 19-7-7 7-7"/></svg>
                    Kembali
                </a>
                <?php if ($home_url !== $back_url): ?>
                <a href="<?= htmlspecialchars($home_url) ?>" class="pt-btn pt-btn-ghost">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                    Halaman Utama
                </a>
                <?php endif; ?>
            </div>
            <div class="pt-group">
                <div class="pt-seg" role="group" aria-label="Format cetak">
                    <a href="<?= htmlspecialchars($thermal_url) ?>" class="<?= $format === 'thermal' ? 'active' : '' ?>">Thermal</a>
                    <a href="<?= htmlspecialchars($a4_url) ?>" class="<?= $format !== 'thermal' ? 'active' : '' ?>">A4</a>
                </div>
                <button type="button" class="pt-btn pt-btn-primary" onclick="window.print()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                    Cetak
                </button>
            </div>
        </div>
    </nav>
    <div class="print-wrapper">
    <div class="print-container">
        <?php if($format == 'thermal'): ?>
            <!-- Layaout Thermal -->
            <div class="text-center mb-2">
                <?php if(!empty($company['company_logo'])): 
                    $logo_src = preg_match('/^http/', $company['company_logo']) ? $company['company_logo'] : '/' . str_replace(' ', '%20', $company['company_logo']);
                ?>
                    <img src="<?= $logo_src ?>" style="max-height:60px; margin-bottom:5px;">
                    <br>
                <?php endif; ?>
                <strong style="font-size:18px;"><?= htmlspecialchars($company['company_name']) ?></strong><br>
                <?php if(!empty($company['company_tagline'])): ?><span style="font-size:12px;"><?= htmlspecialchars($company['company_tagline']) ?></span><br><?php endif; ?>
                <?php if(!empty($company['isp_license_number'])): ?><span style="font-size:10px;">Izin Komdigi: <?= htmlspecialchars($company['isp_license_number']) ?></span><br><?php endif; ?>
                <?php
                    $print_kbli_line = function_exists('isp_kbli_licenses_summary') ? isp_kbli_licenses_summary($company) : '';
                    if ($print_kbli_line !== ''):
                ?>
                    <span style="font-size:9px; color:#475569;"><?= htmlspecialchars($print_kbli_line) ?></span><br>
                <?php endif; ?>
                <span style="font-size:12px;">Telp/WA: <?= htmlspecialchars($company['company_contact']) ?></span><br>
                <span style="font-size:11px;"><?= htmlspecialchars($company['company_address']) ?></span>
                <?php if ($t3_partner_badge && !empty($t3_partner_badge['name'])): ?>
                    <div style="margin-top:6px; padding-top:4px; border-top:1px dotted #94a3b8; font-size:10px;">
                        <strong>Mitra Resmi:</strong> <?= htmlspecialchars($t3_partner_badge['name']) ?>
                        <?php if (!empty($t3_partner_badge['pks_number'])): ?><br>No. PKS: <?= htmlspecialchars($t3_partner_badge['pks_number']) ?><?php endif; ?>
                        <?php if (!empty($t3_partner_badge['contact'])): ?><br>CS Mitra: <?= htmlspecialchars($t3_partner_badge['contact']) ?><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            
            <div class="divider"></div>
            
            <div class="mb-2" style="font-size:12px;">
                Nomor: INV-<?= str_pad($invoice['id'], 5, "0", STR_PAD_LEFT) ?><br>
                Tanggal: <?= date('d/m/Y', strtotime($invoice['created_at'])) ?><br>
                Jatuh Tempo: <?= (!empty($invoice['due_date']) ? date('d/m/Y', strtotime($invoice['due_date'])) : '-') ?><br>
                Dicetak: <?= date('d/m/Y H:i') ?>
            </div>
            
            <div class="divider"></div>
            
            <div class="mb-2" style="font-size:12px;">
                <strong>Nama:</strong> <?= htmlspecialchars($invoice['name']) ?><br>
                <?php if(!empty($invoice['billing_company'])): ?>
                    <strong>Perusahaan:</strong> <?= htmlspecialchars($invoice['billing_company']) ?><br>
                <?php endif; ?>
                <?php if($pop_pks_number !== ''): ?>
                    <strong>No. PKS:</strong> <?= htmlspecialchars($pop_pks_number) ?><br>
                <?php endif; ?>
                <?php if(!empty($invoice['billing_npwp'])): ?>
                    <strong>NPWP:</strong> <?= htmlspecialchars($invoice['billing_npwp']) ?><br>
                <?php endif; ?>
                <?php if(empty($invoice_items) && !empty($invoice['package_name'])): ?>
                    <strong>Paket:</strong> <?= htmlspecialchars($invoice['package_name']) ?><br>
                <?php endif; ?>
                <?php
                    $inv_addr = $invoice['billing_address'] ?? $invoice['address'] ?? '';
                    $inv_phone = $invoice['billing_phone'] ?? $invoice['contact'] ?? '';
                    $inv_email = $invoice['billing_email'] ?? '';
                ?>
                <?php if($inv_addr): ?>
                    <strong>Alamat:</strong> <?= htmlspecialchars($inv_addr) ?><br>
                <?php elseif($invoice['address']): ?>
                    <strong>Alamat:</strong> <?= htmlspecialchars($invoice['address']) ?><br>
                <?php endif; ?>
                <?php if($inv_phone): ?>
                    <strong>Telp/WA:</strong> <?= htmlspecialchars($inv_phone) ?><br>
                <?php endif; ?>
                <?php if($inv_email): ?>
                    <strong>Email:</strong> <?= htmlspecialchars($inv_email) ?><br>
                <?php endif; ?>
            </div>
            
            <div class="divider"></div>

            <?php if(!empty($invoice_items)): ?>
                <div style="font-size:12px; margin-bottom:10px;">
                    <div style="display:flex; font-weight:700; border-bottom:1px dashed #000; padding-bottom:6px;">
                        <div style="flex:1; min-width:120px;">KETERANGAN</div>
                        <div style="flex:0 0 22%; text-align:right;">HARGA</div>
                        <div style="flex:0 0 12%; text-align:center;">JML</div>
                        <div style="flex:0 0 22%; text-align:right;">TOTAL</div>
                    </div>
                    <?php foreach($invoice_items as $item): ?>
                        <?php
                            $qty = intval($item['qty'] ?? $item['quantity'] ?? 1);
                            $unit = isset($item['unit_price']) ? floatval($item['unit_price']) : (isset($item['unit']) ? floatval($item['unit']) : null);
                            if (empty($unit)) {
                                $unit = ($qty > 0) ? round(floatval($item['amount']) / $qty) : floatval($item['amount']);
                            }
                            $line_total = floatval($item['amount']);
                        ?>
                        <div style="display:flex; padding:6px 0; border-bottom:1px dotted #ddd; align-items:center;">
                            <div style="flex:1; min-width:120px;"><?= htmlspecialchars($item['description']) ?></div>
                            <div style="flex:0 0 22%; text-align:right;">Rp <?= number_format($unit, 0, ',', '.') ?></div>
                            <div style="flex:0 0 12%; text-align:center;"><?= $qty ?></div>
                            <div style="flex:0 0 22%; text-align:right;">Rp <?= number_format($line_total, 0, ',', '.') ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="divider"></div>
            <?php endif; ?>

            <?php
                $customer_tax_summary = null;
                if (empty($invoice_items) && !empty($invoice['customer_id'])) {
                    try {
                        $cust_tax = $db->prepare("SELECT ppn_active, bhp_active, uso_active FROM customers WHERE id = ? LIMIT 1");
                        $cust_tax->execute([intval($invoice['customer_id'])]);
                        $cust_row = $cust_tax->fetch();
                        if ($cust_row) {
                            $customer_tax_summary = compute_customer_invoice_total_from_amount(floatval($invoice['amount']), $cust_row['ppn_active'] ?? 0, $cust_row['bhp_active'] ?? 0, $cust_row['uso_active'] ?? 0);
                        }
                    } catch (Exception $e) {
                        $customer_tax_summary = null;
                    }
                }
            ?>

            <?php if ($customer_tax_summary && !empty($customer_tax_summary['taxes'])): ?>
                <div class="mb-2 flex-between">
                    <span style="font-size:13px;">Nilai Layanan / Dasar:</span>
                    <span style="font-size:13px;">Rp <?= number_format($customer_tax_summary['base_amount'], 0, ',', '.') ?></span>
                </div>
                <?php foreach ($customer_tax_summary['taxes'] as $tax_item): ?>
                    <div class="mb-2 flex-between" style="color:#475569;">
                        <span style="font-size:12px;">Pajak <?= htmlspecialchars($tax_item['label']) ?> (<?= number_format($tax_item['rate'] * 100, 0, ',', '.') ?>%):</span>
                        <span style="font-size:12px;">Rp <?= number_format($tax_item['amount'], 0, ',', '.') ?></span>
                    </div>
                <?php endforeach; ?>
                <div class="divider"></div>
            <?php endif; ?>
              
            <div class="mb-2 flex-between">
                <span style="font-size:13px;">Tagihan Pelanggan:</span>
                <span style="font-size:13px;">Rp <?= number_format($invoice['amount'], 0, ',', '.') ?></span>
            </div>
            
            <?php if(($invoice['discount'] ?? 0) > 0): ?>
            <div class="mb-2 flex-between" style="color:red;">
                <span style="font-size:13px;">Potongan / Restitusi:</span>
                <span style="font-size:13px;">-Rp <?= number_format($invoice['discount'], 0, ',', '.') ?></span>
            </div>
            <?php endif; ?>

            <?php if($is_partial_paid): ?>
            <div class="mb-2 flex-between" style="color:#10b981;">
                <span style="font-size:13px;">Sudah Dicicil / Dibayar:</span>
                <span style="font-size:13px;">-Rp <?= number_format($paid_on_invoice, 0, ',', '.') ?></span>
            </div>
            <div class="mb-2 flex-between" style="color:#d97706; font-weight:bold;">
                <span style="font-size:13px;">Sisa Tagihan Ini:</span>
                <span style="font-size:13px;">Rp <?= number_format($inv_remaining, 0, ',', '.') ?></span>
            </div>
            <?php endif; ?>

            <?php if($tunggakan > 0): ?>
            <div class="mb-2 flex-between" style="color:red;">
                <span style="font-size:13px;">Sisa Tunggakan Lain:</span>
                <span style="font-size:13px;">Rp <?= number_format($tunggakan, 0, ',', '.') ?></span>
            </div>
            <?php endif; ?>
            
            <div class="divider"></div>
            <div class="mb-2 flex-between" style="font-weight:bold; font-size:16px;">
                <span><?= ($invoice['status'] === 'Lunas') ? 'TOTAL DIBAYAR:' : ($is_partial_paid ? 'SISA HARUS DIBAYAR:' : 'TOTAL HARUS:') ?></span>
                <span>Rp <?= number_format(($invoice['status'] === 'Lunas') ? $inv_net_amount : ($inv_remaining + $tunggakan), 0, ',', '.') ?></span>
            </div>
            <div class="divider"></div>
            
            <div class="mb-2" style="font-size:14px; font-weight:bold; text-align:center;">
                STATUS: <span style="color: <?= ($invoice['status'] === 'Lunas') ? '#10b981' : ($is_partial_paid ? '#d97706' : '#ef4444') ?>;"><?= $status_label ?></span>
            </div>
            
            <?php if(($invoice['status'] === 'Lunas' || $is_partial_paid) && $payment_info): ?>
            <div class="mb-2" style="font-size:12px; margin-top:5px;">
                Tanggal Bayar: <?= date('d/m/Y', strtotime($payment_info['payment_date'])) ?><br>
                Jam Bayar: <?= date('H:i:s', strtotime($payment_info['payment_date'])) ?> WIB<br>
                <?php if(!empty($payment_info['amount'])): ?>
                Nominal Bayar Terakhir: Rp <?= number_format($payment_info['amount'], 0, ',', '.') ?><br>
                <?php endif; ?>
                Ket: <?= htmlspecialchars($bulan_bayar) ?>
            </div>
            <?php endif; ?>

            <?php if($tunggakan > 0): ?>
            <div class="mb-2" style="font-size:11px; line-height:1.4; color:red;">
                *Terdapat sisa <?= $tunggakan_bulan; ?> bulan tunggakan lainnya yang belum lunas.
            </div>
            <?php endif; ?>
            
            <div class="divider"></div>
            
            <?php if(!$is_quick_invoice && (!empty($company['bank_account']) || !empty($company['company_qris']) || !empty($company['company_bank']))): ?>
            <div style="font-size:12px; margin-bottom:10px;">
                <?php if(!empty($company['company_bank']) && !empty($company['company_rekening'])): ?>
                    <div class="text-center" style="margin-top:10px; border:1px dashed #000; padding:8px; border-radius:5px;">
                        <strong>TRANSFER BANK:</strong><br>
                        <?= htmlspecialchars($company['company_bank']) ?>: <?= htmlspecialchars($company['company_rekening']) ?>
                    </div>
                <?php elseif(!empty($company['bank_account'])): ?>
                    <strong>PEMBAYARAN VIA TRANSFER:</strong><br>
                    <?= nl2br(htmlspecialchars($company['bank_account'])) ?><br>
                <?php endif; ?>

                <?php if(!empty($company['company_qris'])): ?>
                    <div class="text-center" style="margin-top:15px; margin-bottom:10px;">
                        <div style="font-size:10px; margin-bottom:5px; opacity:0.6;">SCAN QRIS PEMBAYARAN:</div>
                        <img src="<?= $company['company_qris'] ?>" style="max-height:150px; border:1px solid #ddd; padding:5px; border-radius:5px;">
                    </div>
                <?php endif; ?>
            </div>
            <div class="divider"></div>
            <?php endif; ?>

            <?php if(!empty($invoice['payment_instructions'])): ?>
            <div style="margin-top:10px; font-size:12px;">
                <strong>Instruksi Pembayaran:</strong><br>
                <?= nl2br(htmlspecialchars($invoice['payment_instructions'])) ?>
            </div>
            <div class="divider"></div>
            <?php endif; ?>

            <div class="text-center" style="font-size:12px; margin-top:20px;">
                <strong>TERIMA KASIH</strong><br>
                Telah Mempercayakan Koneksi Anda<br>
                Harap simpan struk ini sebagai bukti pembayaran yang sah.
            </div>

        <?php else: ?>
            <!-- Layaout A4 Compact -->
            <div class="header">
                <div style="display:flex; align-items:center; gap:15px;">
                    <?php if(!empty($company['company_logo'])): 
                        $logo_src = preg_match('/^http/', $company['company_logo']) ? $company['company_logo'] : '/' . str_replace(' ', '%20', $company['company_logo']);
                    ?>
                        <img src="<?= $logo_src ?>" style="max-height:60px; max-width:120px; object-fit:contain;">
                    <?php endif; ?>
                    <div>
                        <div style="font-size:20px; font-weight:bold;"><?= htmlspecialchars($company['company_name']) ?></div>
                        <div style="color:#64748b; font-size:12px;"><?= htmlspecialchars($company['company_tagline'] ?? '') ?></div>
                        <?php if(!empty($company['isp_license_number'])): ?>
                            <div style="color:#1e40af; font-size:11px; font-weight:600; margin-top:2px;">Izin Komdigi: <?= htmlspecialchars($company['isp_license_number']) ?></div>
                        <?php endif; ?>
                        <?php
                            $print_kbli_a4 = function_exists('isp_kbli_licenses_summary') ? isp_kbli_licenses_summary($company) : '';
                            if ($print_kbli_a4 !== ''):
                        ?>
                            <div style="color:#475569; font-size:10px; margin-top:1px;"><?= htmlspecialchars($print_kbli_a4) ?></div>
                        <?php endif; ?>
                        <div style="margin-top:5px; font-size:12px; color:#475569; max-width:280px; line-height:1.3;">
                            <?= htmlspecialchars($company['company_address']) ?><br>
                            Telp. <?= htmlspecialchars($company['company_contact']) ?>
                        </div>
                        <?php if ($t3_partner_badge && !empty($t3_partner_badge['name'])): ?>
                            <div style="margin-top:6px; display:inline-block; padding:3px 8px; border-radius:4px; background:#eff6ff; border:1px solid #bfdbfe; font-size:11px; color:#1e3a8a;">
                                <strong>Mitra Resmi:</strong> <?= htmlspecialchars($t3_partner_badge['name']) ?><?= !empty($t3_partner_badge['pks_number']) ? ' &middot; PKS: ' . htmlspecialchars($t3_partner_badge['pks_number']) : '' ?>
                                <?php if (!empty($t3_partner_badge['contact'])): ?><span style="color:#475569;"> (CS: <?= htmlspecialchars($t3_partner_badge['contact']) ?>)</span><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div style="text-align:right;">
                    <div class="invoice-title">INVOICE</div>
                    <div style="font-size:14px; font-weight:bold; margin-top:5px;">#INV-<?= str_pad($invoice['id'], 5, "0", STR_PAD_LEFT) ?></div>
                    <div style="color:#64748b; font-size:11px; margin-top:2px;">Terbit: <?= (!empty($invoice['created_at']) ? date('d/m/Y', strtotime($invoice['created_at'])) : '-') ?></div>
                    <div style="color:#ef4444; font-weight:bold; font-size:11px; margin-top:2px;">Jatuh Tempo: <?= (!empty($invoice['due_date']) ? date('d/m/Y', strtotime($invoice['due_date'])) : '-') ?></div>
                </div>
            </div>

            <div class="details-grid">
                <div>
                    <div style="color:#64748b; margin-bottom:3px; font-size:12px; font-weight:bold;">Ditagihkan Kepada:</div>
                    <?php
                        $a4_addr  = !empty($invoice['billing_address']) ? $invoice['billing_address'] : ($invoice['address'] ?? '');
                        $a4_phone = !empty($invoice['billing_phone']) ? $invoice['billing_phone'] : ($invoice['contact'] ?? '');
                    ?>
                    <div style="font-size:16px; font-weight:bold;"><?= htmlspecialchars($invoice['name']) ?></div>
                    <?php if(!empty($invoice['billing_company'])): ?>
                        <div style="font-size:13px; font-weight:bold; color:#334155;"><?= htmlspecialchars($invoice['billing_company']) ?></div>
                    <?php endif; ?>
                    <?php if($pop_pks_number !== ''): ?>
                        <div style="font-size:12px; font-weight:600; color:#1e40af;">No. PKS: <?= htmlspecialchars($pop_pks_number) ?></div>
                    <?php endif; ?>
                    <div style="font-size:13px; color:#475569; margin-top:2px; white-space:pre-line;"><?= htmlspecialchars($a4_addr ?: '-') ?></div>
                    <div style="font-size:13px; color:#475569;">WA/Telp: <?= htmlspecialchars($a4_phone ?: '-') ?></div>
                    <?php if(!empty($invoice['billing_email'])): ?>
                        <div style="font-size:13px; color:#475569;">Email: <?= htmlspecialchars($invoice['billing_email']) ?></div>
                    <?php endif; ?>
                    <?php if(!empty($invoice['billing_npwp'])): ?>
                        <div style="font-size:13px; color:#475569;">NPWP: <?= htmlspecialchars($invoice['billing_npwp']) ?></div>
                    <?php endif; ?>
                </div>
                
                <div style="text-align:right;">
                    <?php if(($invoice['status'] === 'Lunas' || $is_partial_paid) && $payment_info): ?>
                        <div style="color:#64748b; margin-bottom:3px; font-size:11px; font-weight:bold;">Informasi Pembayaran:</div>
                        <div style="font-size:13px;">Bayar Terakhir: <?= date('d/m/Y H:i', strtotime($payment_info['payment_date'])) ?> WIB</div>
                        <?php if($is_partial_paid): ?>
                        <div style="font-size:13px; font-weight:bold; color:#10b981;">Sudah Dicicil: Rp <?= number_format($paid_on_invoice, 0, ',', '.') ?></div>
                        <?php endif; ?>
                        <div style="font-size:13px; font-weight:bold; color:#3b82f6;"><?= htmlspecialchars($bulan_bayar) ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <div style="margin-top:10px; display:flex; justify-content:flex-end; gap:20px; align-items:center;">
                <div style="text-align:right; font-size:13px; color:#475569;">
                    <div><strong>Dibuat Oleh:</strong></div>
                    <div><?= htmlspecialchars($invoice['issued_by_name'] ?? ($_SESSION['user_name'] ?? '-')) ?></div>
                </div>
            </div>

            <table style="width:100%; margin-top:20px; border-collapse:collapse; font-size:14px;">
                <thead>
                    <tr style="background:#f8fafc; border-bottom:1px solid #cbd5e1;">
                        <th style="padding:10px; text-align:left;">Deskripsi</th>
                        <th style="padding:10px; text-align:center; width:90px;">Jumlah</th>
                        <th style="padding:10px; text-align:right; width:140px;">Harga Satuan</th>
                        <th style="padding:10px; text-align:right; width:160px;">Total Harga</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($invoice_items)): ?>
                        <tr>
                            <td style="padding:12px 10px; border-bottom:1px solid #e2e8f0;"><?= !empty($invoice['package_name']) ? 'Layanan Internet: <strong>' . htmlspecialchars($invoice['package_name']) . '</strong>' : 'Tagihan' ?></td>
                            <td style="padding:12px 10px; border-bottom:1px solid #e2e8f0; text-align:center;">1</td>
                            <td style="padding:12px 10px; border-bottom:1px solid #e2e8f0; text-align:right;">Rp <?= number_format($invoice['amount'], 0, ',', '.') ?></td>
                            <td style="padding:12px 10px; border-bottom:1px solid #e2e8f0; text-align:right; font-weight:bold;">Rp <?= number_format($invoice['amount'], 0, ',', '.') ?></td>
                        </tr>
                    <?php else: ?>
                        <?php foreach($invoice_items as $item): ?>
                            <?php
                                $qty = intval($item['qty'] ?? $item['quantity'] ?? 1);
                                $unit = isset($item['unit_price']) ? floatval($item['unit_price']) : (isset($item['unit']) ? floatval($item['unit']) : null);
                                if (empty($unit)) {
                                    $unit = ($qty > 0) ? round(floatval($item['amount']) / $qty) : floatval($item['amount']);
                                }
                                $line_total = floatval($item['amount']);
                            ?>
                            <tr>
                                <td style="padding:8px 10px; border-bottom:1px solid #e2e8f0;"><?= htmlspecialchars($item['description']) ?></td>
                                <td style="padding:8px 10px; border-bottom:1px solid #e2e8f0; text-align:center;"><?= $qty ?></td>
                                <td style="padding:8px 10px; border-bottom:1px solid #e2e8f0; text-align:right;">Rp <?= number_format($unit, 0, ',', '.') ?></td>
                                <td style="padding:8px 10px; border-bottom:1px solid #e2e8f0; text-align:right; font-weight:bold;">Rp <?= number_format($line_total, 0, ',', '.') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <div style="margin-top:20px; display:flex; justify-content:flex-end;">
                <div style="width:300px; font-size:13px;">
                    <div style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #f1f5f9;">
                        <div style="color:#64748b;">Tagihan Utama</div>
                        <div style="font-weight:bold;">Rp <?= number_format($invoice['amount'], 0, ',', '.') ?></div>
                    </div>
                    <?php if(($invoice['discount'] ?? 0) > 0): ?>
                    <div style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #f1f5f9; color:#f59e0b;">
                        <div>Diskon / Restitusi</div>
                        <div style="font-weight:bold;">-Rp <?= number_format($invoice['discount'], 0, ',', '.') ?></div>
                    </div>
                    <?php endif; ?>
                    <?php if($is_partial_paid): ?>
                    <div style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #f1f5f9; color:#10b981;">
                        <div>Sudah Dicicil / Dibayar</div>
                        <div style="font-weight:bold;">-Rp <?= number_format($paid_on_invoice, 0, ',', '.') ?></div>
                    </div>
                    <div style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #f1f5f9; color:#d97706;">
                        <div>Sisa Tagihan Ini</div>
                        <div style="font-weight:bold;">Rp <?= number_format($inv_remaining, 0, ',', '.') ?></div>
                    </div>
                    <?php endif; ?>
                    <?php if($tunggakan > 0): ?>
                    <div style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #f1f5f9; color:#ef4444;">
                        <div>Sisa Tunggakan Lawas</div>
                        <div style="font-weight:bold;">Rp <?= number_format($tunggakan, 0, ',', '.') ?></div>
                    </div>
                    <?php endif; ?>
                    <div class="total-box">
                        <div style="font-size:14px; opacity:0.9;"><?= ($invoice['status'] === 'Lunas') ? 'TOTAL AKHIR' : ($is_partial_paid ? 'SISA TAGIHAN' : 'TOTAL AKHIR') ?></div>
                        <div>Rp <?= number_format(($invoice['status'] === 'Lunas') ? $inv_net_amount : ($inv_remaining + $tunggakan), 0, ',', '.') ?></div>
                    </div>
                </div>
            </div>
            
            <div style="margin-top:15px; text-align:right; font-size:16px; font-weight:900;">
                STATUS: 
                <?php if($invoice['status'] == 'Lunas'): ?>
                    <span style="color:#10b981; border:2px solid #10b981; padding:4px 15px; border-radius:8px; display:inline-block;"><?= $status_label ?></span>
                <?php elseif($is_partial_paid): ?>
                    <span style="color:#d97706; border:2px solid #d97706; padding:4px 15px; border-radius:8px; display:inline-block;"><?= $status_label ?></span>
                <?php else: ?>
                    <span style="color:#ef4444; border:2px solid #ef4444; padding:4px 15px; border-radius:8px; display:inline-block;">UNPAID / BELUM LUNAS</span>
                <?php endif; ?>
            </div>

            <?php if($tunggakan > 0): ?>
            <div style="margin-top:15px; padding:10px; background:rgba(239, 68, 68, 0.05); border:1px solid rgba(239, 68, 68, 0.2); border-radius:6px; color:#ef4444; font-size:12px;">
                <strong><svg style="width:13px;height:13px;vertical-align:-2px;margin-right:3px;display:inline-block;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.3 3.9 1.8 18.5A2 2 0 0 0 3.5 21.5h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4.5M12 17h.01"/></svg> CATATAN:</strong> Terdapat tunggakan <strong><?= $tunggakan_bulan; ?> Bulan</strong> sebelumnya (Rp <?= number_format($tunggakan, 0, ',', '.') ?>). Dokumen ini mengacu pada satu periode tagihan berjalan.
            </div>
            <?php endif; ?>

            <?php if(!$is_quick_invoice && (!empty($company['company_bank']) || !empty($company['company_qris']) || !empty($company['bank_account']))): ?>
            <div style="margin-top:20px; padding:20px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px;">
                <div style="display:flex; gap:30px; align-items:center;">
                    <div style="flex:1;">
                        <?php if(!empty($company['company_bank']) && !empty($company['company_rekening'])): ?>
                            <div style="font-weight:800; font-size:11px; color:#64748b; text-transform:uppercase; margin-bottom:8px;">Pembayaran via Transfer:</div>
                            <div style="background:#fff; border:1px solid #e2e8f0; padding:12px; border-radius:10px;">
                                <div style="font-size:14px; font-weight:800; color:#0f172a;"><?= htmlspecialchars($company['company_bank']) ?></div>
                                <div style="font-size:20px; font-weight:900; color:#3b82f6; letter-spacing:1px; margin-top:2px;"><?= htmlspecialchars($company['company_rekening']) ?></div>
                                <div style="font-size:12px; color:#94a3b8; margin-top:4px;">Atas Nama: <?= htmlspecialchars($company['company_name']) ?></div>
                            </div>
                        <?php elseif(!empty($company['bank_account'])): ?>
                            <div style="font-weight:800; font-size:11px; color:#64748b; text-transform:uppercase; margin-bottom:8px;">Metode Pembayaran:</div>
                            <div style="color:#475569; font-size:14px; line-height:1.4;">
                                <?= nl2br(htmlspecialchars($company['bank_account'])) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if(!empty($company['company_qris'])): ?>
                    <div style="text-align:center; padding:12px; background:#fff; border-radius:12px; border:1px solid #e2e8f0; box-shadow: 0 2px 4px rgba(0,0,0,0.02);">
                        <div style="font-weight:800; font-size:10px; color:#64748b; margin-bottom:8px; text-transform:uppercase;">Scan QRIS:</div>
                        <img src="<?= $company['company_qris'] ?>" style="height:120px; width:120px; object-fit:contain;">
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if(!empty($invoice['payment_instructions'])): ?>
            <div style="margin-top:18px; padding:12px; background:#fff8e6; border:1px solid #f1e7c8; border-radius:8px; font-size:13px;">
                <strong>Instruksi Pembayaran:</strong><br>
                <?= nl2br(htmlspecialchars($invoice['payment_instructions'])) ?>
            </div>
            <?php endif; ?>

            <div style="margin-top:25px; text-align:center; color:#94a3b8; font-size:11px;">
                <strong>TERIMA KASIH</strong> — Dokumen digital sah diterbitkan oleh <?= htmlspecialchars($company['company_name']) ?>
            </div>
        <?php endif; ?>
    </div>
    </div>
    
    <?php if ($autoprint): ?>
    <script>
        window.addEventListener('load', function() {
            setTimeout(function() { window.print(); }, 150);
        });
    </script>
    <?php endif; ?>
</body>
</html>
