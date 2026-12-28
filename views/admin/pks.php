<?php
/**
 * Admin / Bendahara: Manajemen PKS Kemitraan (Skema 1 — Komdigi Salam T3).
 *
 * Setiap PKS mengatur:
 * - Identitas resmi PT ISP (termasuk NIB, Izin ISP & KBLI 61101/61102/61104)
 * - Identitas Mitra & wilayah kerja sama
 * - Komitmen bandwidth tetap per bulan
 * - BHP Telekomunikasi & kontribusi USO bulanan dari omset (default basis: tagihan terbit,
 *   wajib dibayar baik pelanggan mitra sudah membayar maupun belum)
 * - Kepatuhan Salam T3 Komdigi (billing terpusat, nota resmi PT ISP, larangan sub-reseller)
 */
if (app_scope_role() !== 'admin') {
    echo "<div class='ui-card p-10 text-center'><h2 class='m-0 text-xl font-bold'>Akses ditolak</h2><p class='mt-2 text-sm text-muted-foreground'>Halaman ini hanya untuk Admin dan Bendahara.</p></div>";
    return;
}

$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);
$user_id = (int)($_SESSION['user_id'] ?? 0);
$is_main_admin = (($_SESSION['user_role'] ?? '') === 'admin');
$action = (string)($_GET['action'] ?? '');

// ---------------------------------------------------------------------
// POST Handlers (PRG redirects)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_pks') {
    $pks_id = (int)($_POST['pks_id'] ?? 0);
    $partner_cid = (int)($_POST['partner_customer_id'] ?? 0);
    $pks_number = trim((string)($_POST['pks_number'] ?? ''));
    $title = trim((string)($_POST['title'] ?? '')) ?: 'Perjanjian Kerja Sama Kemitraan Jasa Akses Internet (Salam T3)';
    $status = in_array($_POST['status'] ?? '', ['Aktif', 'Draft', 'Berakhir', 'Dibatalkan'], true) ? $_POST['status'] : 'Aktif';
    $signed_place = trim((string)($_POST['signed_place'] ?? ''));
    $signed_date = trim((string)($_POST['signed_date'] ?? '')) ?: date('Y-m-d');
    $start_date = trim((string)($_POST['start_date'] ?? ''));
    $duration_months = max(1, (int)($_POST['duration_months'] ?? 12));
    $end_date = trim((string)($_POST['end_date'] ?? ''));
    if ($end_date === '' && $start_date !== '' && strtotime($start_date)) {
        $end_date = date('Y-m-d', strtotime("+{$duration_months} months", strtotime($start_date)));
    }

    $second_party_name = trim((string)($_POST['second_party_name'] ?? ''));
    if ($pks_number === '' || $second_party_name === '' || $start_date === '' || $end_date === '') {
        header('Location: index.php?page=admin_pks&new=1&err=' . urlencode('Nomor PKS, Nama Pihak Kedua (Mitra), Tanggal Mulai, dan Tanggal Berakhir wajib diisi.'));
        exit;
    }

    // Validate partner belongs to this tenant when selected.
    if ($partner_cid > 0) {
        $st_chk = $db->prepare("SELECT COUNT(*) FROM customers WHERE id = ? AND tenant_id = ? AND type = 'partner'");
        $st_chk->execute([$partner_cid, $tenant_id]);
        if ((int)$st_chk->fetchColumn() === 0) {
            $partner_cid = 0;
        }
    }

    $omset_basis = function_exists('partner_levy_normalize_basis')
        ? partner_levy_normalize_basis($_POST['omset_basis'] ?? 'billed')
        : 'billed';
    $bw_fee = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['bandwidth_commitment_fee'] ?? '0')));
    $bhp_active = !empty($_POST['bhp_active']) ? 1 : 0;
    $bhp_rate = max(0.0, min(100.0, (float)str_replace(',', '.', (string)($_POST['bhp_rate'] ?? '0.5'))));
    $uso_active = !empty($_POST['uso_active']) ? 1 : 0;
    $uso_rate = max(0.0, min(100.0, (float)str_replace(',', '.', (string)($_POST['uso_rate'] ?? '1.25'))));
    $billing_due_day = max(1, min(28, (int)($_POST['billing_due_day'] ?? 10)));
    $late_penalty_pct = max(0.0, min(50.0, (float)str_replace(',', '.', (string)($_POST['late_penalty_pct'] ?? '0'))));
    $sla_uptime_pct = max(50.0, min(100.0, (float)str_replace(',', '.', (string)($_POST['sla_uptime_pct'] ?? '99.0'))));

    $payload = [
        'partner_customer_id'      => $partner_cid > 0 ? $partner_cid : null,
        'pks_number'               => $pks_number,
        'title'                    => $title,
        'status'                   => $status,
        'signed_place'             => $signed_place,
        'signed_date'              => $signed_date,
        'start_date'               => $start_date,
        'end_date'                 => $end_date,
        'duration_months'          => $duration_months,
        'first_party_signer_name'  => trim((string)($_POST['first_party_signer_name'] ?? '')),
        'first_party_signer_title' => trim((string)($_POST['first_party_signer_title'] ?? 'Direktur Utama')) ?: 'Direktur Utama',
        'first_party_company_name' => trim((string)($_POST['first_party_company_name'] ?? '')),
        'first_party_nib'          => trim((string)($_POST['first_party_nib'] ?? '')),
        'first_party_isp_license'  => trim((string)($_POST['first_party_isp_license'] ?? '')),
        'first_party_kbli_licenses'=> trim((string)($_POST['first_party_kbli_licenses'] ?? '')),
        'first_party_address'      => trim((string)($_POST['first_party_address'] ?? '')),
        'second_party_name'        => $second_party_name,
        'second_party_title'       => trim((string)($_POST['second_party_title'] ?? 'Pemilik / Pimpinan Mitra')) ?: 'Pemilik / Pimpinan Mitra',
        'second_party_company'     => trim((string)($_POST['second_party_company'] ?? '')),
        'second_party_nik_npwp'    => trim((string)($_POST['second_party_nik_npwp'] ?? '')),
        'second_party_address'     => trim((string)($_POST['second_party_address'] ?? '')),
        'second_party_phone'       => trim((string)($_POST['second_party_phone'] ?? '')),
        'second_party_area'        => trim((string)($_POST['second_party_area'] ?? '')),
        'bandwidth_package'        => trim((string)($_POST['bandwidth_package'] ?? '')),
        'bandwidth_capacity'       => trim((string)($_POST['bandwidth_capacity'] ?? '')),
        'bandwidth_commitment_fee' => $bw_fee,
        'bhp_active'               => $bhp_active,
        'bhp_rate'                 => $bhp_rate,
        'uso_active'               => $uso_active,
        'uso_rate'                 => $uso_rate,
        'omset_basis'              => $omset_basis,
        'billing_due_day'          => $billing_due_day,
        'late_penalty_pct'         => $late_penalty_pct,
        'sla_uptime_pct'           => $sla_uptime_pct,
        't3_centralized_billing'   => !empty($_POST['t3_centralized_billing']) ? 1 : 0,
        't3_official_receipt'      => !empty($_POST['t3_official_receipt']) ? 1 : 0,
        't3_no_subreseller'        => !empty($_POST['t3_no_subreseller']) ? 1 : 0,
        'bank_account_info'        => trim((string)($_POST['bank_account_info'] ?? '')),
        'custom_clauses'           => trim((string)($_POST['custom_clauses'] ?? '')),
    ];

    $now = date('Y-m-d H:i:s');
    if ($pks_id > 0) {
        $cols = array_keys($payload);
        $set_sql = implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ', updated_at = ?';
        $vals = array_values($payload);
        $vals[] = $now;
        $vals[] = $pks_id;
        $vals[] = $tenant_id;
        $db->prepare("UPDATE partner_pks_contracts SET $set_sql WHERE id = ? AND tenant_id = ?")->execute($vals);
        $saved_id = $pks_id;
        $msg_text = 'PKS berhasil diperbarui.';
        if (function_exists('audit_log')) {
            audit_log($db, 'update_pks', 'partner_pks_contracts', $saved_id, "Memperbarui PKS {$pks_number} ({$second_party_name})");
        }
    } else {
        $payload_ins = $payload;
        $payload_ins['tenant_id'] = $tenant_id;
        $payload_ins['created_by'] = $user_id;
        $payload_ins['updated_at'] = $now;
        $cols = array_keys($payload_ins);
        $ph = implode(', ', array_fill(0, count($cols), '?'));
        $db->prepare("INSERT INTO partner_pks_contracts (" . implode(', ', $cols) . ") VALUES ($ph)")->execute(array_values($payload_ins));
        $saved_id = (int)$db->lastInsertId();
        $msg_text = 'PKS baru berhasil dibuat.';
        if (function_exists('audit_log')) {
            audit_log($db, 'create_pks', 'partner_pks_contracts', $saved_id, "Membuat PKS {$pks_number} ({$second_party_name})");
        }
    }

    $synced = false;
    if (!empty($_POST['sync_partner']) && $partner_cid > 0 && $status === 'Aktif') {
        $synced = pks_sync_to_partner($db, $tenant_id, $payload);
    }
    if ($synced) {
        $msg_text .= ' Data komitmen bandwidth, BHP/USO & masa berlaku PKS telah disinkronkan ke profil Mitra.';
    }
    header('Location: index.php?page=admin_pks&msg=' . urlencode($msg_text));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'update_status') {
    $pks_id = (int)($_POST['pks_id'] ?? 0);
    $new_status = in_array($_POST['status'] ?? '', ['Aktif', 'Draft', 'Berakhir', 'Dibatalkan'], true) ? $_POST['status'] : '';
    if ($pks_id > 0 && $new_status !== '') {
        $db->prepare("UPDATE partner_pks_contracts SET status = ?, updated_at = ? WHERE id = ? AND tenant_id = ?")
           ->execute([$new_status, date('Y-m-d H:i:s'), $pks_id, $tenant_id]);
        if ($new_status === 'Aktif') {
            $st = $db->prepare("SELECT * FROM partner_pks_contracts WHERE id = ? AND tenant_id = ? LIMIT 1");
            $st->execute([$pks_id, $tenant_id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) pks_sync_to_partner($db, $tenant_id, $row);
        }
        if (function_exists('audit_log')) {
            audit_log($db, 'status_pks', 'partner_pks_contracts', $pks_id, "Mengubah status PKS #$pks_id menjadi $new_status");
        }
        header('Location: index.php?page=admin_pks&msg=' . urlencode("Status PKS diubah menjadi $new_status."));
        exit;
    }
    header('Location: index.php?page=admin_pks');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_pks') {
    if (!$is_main_admin) {
        header('Location: index.php?page=admin_pks&err=' . urlencode('Hanya Admin Utama yang dapat menghapus dokumen PKS.'));
        exit;
    }
    $pks_id = (int)($_POST['pks_id'] ?? 0);
    if ($pks_id > 0) {
        $st = $db->prepare("SELECT pks_number FROM partner_pks_contracts WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$pks_id, $tenant_id]);
        $num = (string)($st->fetchColumn() ?: ('#' . $pks_id));
        $db->prepare("DELETE FROM partner_pks_contracts WHERE id = ? AND tenant_id = ?")->execute([$pks_id, $tenant_id]);
        if (function_exists('audit_log')) {
            audit_log($db, 'delete_pks', 'partner_pks_contracts', $pks_id, "Menghapus PKS $num");
        }
        header('Location: index.php?page=admin_pks&msg=' . urlencode("PKS $num telah dihapus."));
        exit;
    }
    header('Location: index.php?page=admin_pks');
    exit;
}

// ---------------------------------------------------------------------
// Load Settings, Partners, and PKS Contracts
// ---------------------------------------------------------------------
$st_set = $db->prepare("SELECT * FROM settings WHERE tenant_id = ? LIMIT 1");
$st_set->execute([$tenant_id]);
$settings = $st_set->fetch(PDO::FETCH_ASSOC) ?: [];
$default_kbli = pks_build_kbli_summary($settings);

$st_partners = $db->prepare("
    SELECT c.*, u.brand_name, u.brand_address, u.brand_contact, u.name AS account_name
    FROM customers c
    LEFT JOIN users u ON u.customer_id = c.id AND u.role = 'partner' AND u.tenant_id = ?
    WHERE c.tenant_id = ? AND c.type = 'partner'
    ORDER BY c.name ASC
");
$st_partners->execute([$tenant_id, $tenant_id]);
$partners = $st_partners->fetchAll(PDO::FETCH_ASSOC);

$partner_map = [];
$partner_json = [];
foreach ($partners as $p) {
    $pid = (int)$p['id'];
    $partner_map[$pid] = $p;
    $partner_json[$pid] = [
        'id'            => $pid,
        'name'          => (string)($p['account_name'] ?: $p['name'] ?: ''),
        'company'       => (string)($p['brand_name'] ?: $p['company_name'] ?: $p['name'] ?: ''),
        'npwp'          => (string)($p['npwp'] ?? ''),
        'address'       => (string)($p['brand_address'] ?: $p['address'] ?: ''),
        'phone'         => (string)($p['brand_contact'] ?: $p['contact'] ?: ''),
        'area'          => (string)($p['area'] ?? ''),
        'package_name'  => (string)($p['package_name'] ?? ''),
        'monthly_fee'   => (float)($p['monthly_fee'] ?? 0),
        'billing_date'  => (int)($p['billing_date'] ?: 10),
        'bhp_active'    => !empty($p['bhp_active']) ? 1 : 0,
        'bhp_rate'      => (isset($p['bhp_rate']) && $p['bhp_rate'] !== '' && $p['bhp_rate'] !== null) ? (float)$p['bhp_rate'] : 0.5,
        'uso_active'    => !empty($p['uso_active']) ? 1 : 0,
        'uso_rate'      => (isset($p['uso_rate']) && $p['uso_rate'] !== '' && $p['uso_rate'] !== null) ? (float)$p['uso_rate'] : 1.25,
        'omset_basis'   => function_exists('partner_levy_normalize_basis') ? partner_levy_normalize_basis($p['omset_basis'] ?? 'billed') : 'billed',
        'pks_number'    => (string)($p['pks_number'] ?? ''),
        'pks_start'     => (string)($p['pks_start_date'] ?? ''),
        'pks_end'       => (string)($p['pks_end_date'] ?? ''),
    ];
}

$st_list = $db->prepare("SELECT * FROM partner_pks_contracts WHERE tenant_id = ? ORDER BY id DESC");
$st_list->execute([$tenant_id]);
$all_pks = $st_list->fetchAll(PDO::FETCH_ASSOC);

$kpi_total = count($all_pks);
$kpi_active = 0;
$kpi_expiring = 0;
$kpi_bw_total = 0.0;
foreach ($all_pks as &$row) {
    $eff = pks_effective_status($row);
    $row['_eff'] = $eff;
    if (in_array($eff['code'], ['active', 'expiring'], true)) {
        $kpi_active++;
        $kpi_bw_total += (float)($row['bandwidth_commitment_fee'] ?? 0);
    }
    if ($eff['code'] === 'expiring') {
        $kpi_expiring++;
    }
}
unset($row);

$filter_status = trim((string)($_GET['status'] ?? ''));
$filter_q = trim((string)($_GET['q'] ?? ''));
$filtered_pks = array_values(array_filter($all_pks, function ($r) use ($filter_status, $filter_q) {
    if ($filter_status !== '' && $r['_eff']['code'] !== $filter_status) return false;
    if ($filter_q !== '') {
        $hay = strtolower(($r['pks_number'] ?? '') . ' ' . ($r['second_party_name'] ?? '') . ' ' . ($r['second_party_company'] ?? '') . ' ' . ($r['second_party_area'] ?? ''));
        if (strpos($hay, strtolower($filter_q)) === false) return false;
    }
    return true;
}));

// Form state: create new or edit existing
$edit_id = (int)($_GET['edit'] ?? 0);
$preset_partner_id = (int)($_GET['partner_id'] ?? 0);
$show_form = (!empty($_GET['new']) || $edit_id > 0 || $preset_partner_id > 0);
$editing = null;
if ($edit_id > 0) {
    foreach ($all_pks as $r) {
        if ((int)$r['id'] === $edit_id) {
            $editing = $r;
            break;
        }
    }
}

$preset_partner = ($preset_partner_id > 0 && isset($partner_json[$preset_partner_id])) ? $partner_json[$preset_partner_id] : null;
$form = $editing ?: [
    'id'                       => 0,
    'partner_customer_id'      => $preset_partner ? $preset_partner['id'] : 0,
    'pks_number'               => ($preset_partner && $preset_partner['pks_number'] !== '') ? $preset_partner['pks_number'] : pks_generate_number($db, $tenant_id),
    'title'                    => 'Perjanjian Kerja Sama Kemitraan Jasa Akses Internet (Salam T3)',
    'status'                   => 'Aktif',
    'signed_place'             => '',
    'signed_date'              => date('Y-m-d'),
    'start_date'               => ($preset_partner && $preset_partner['pks_start'] !== '') ? $preset_partner['pks_start'] : date('Y-m-d'),
    'end_date'                 => ($preset_partner && $preset_partner['pks_end'] !== '') ? $preset_partner['pks_end'] : date('Y-m-d', strtotime('+12 months')),
    'duration_months'          => 12,
    'first_party_signer_name'  => '',
    'first_party_signer_title' => 'Direktur Utama',
    'first_party_company_name' => (string)($settings['company_name'] ?? ''),
    'first_party_nib'          => '',
    'first_party_isp_license'  => (string)($settings['isp_license_number'] ?? ''),
    'first_party_kbli_licenses'=> $default_kbli,
    'first_party_address'      => (string)($settings['company_address'] ?? ''),
    'second_party_name'        => $preset_partner ? $preset_partner['name'] : '',
    'second_party_title'       => 'Pemilik / Pimpinan Mitra',
    'second_party_company'     => $preset_partner ? $preset_partner['company'] : '',
    'second_party_nik_npwp'    => $preset_partner ? $preset_partner['npwp'] : '',
    'second_party_address'     => $preset_partner ? $preset_partner['address'] : '',
    'second_party_phone'       => $preset_partner ? $preset_partner['phone'] : '',
    'second_party_area'        => $preset_partner ? $preset_partner['area'] : '',
    'bandwidth_package'        => $preset_partner ? $preset_partner['package_name'] : '',
    'bandwidth_capacity'       => '',
    'bandwidth_commitment_fee' => $preset_partner ? $preset_partner['monthly_fee'] : 0,
    'bhp_active'               => 1,
    'bhp_rate'                 => $preset_partner ? $preset_partner['bhp_rate'] : 0.5,
    'uso_active'               => 1,
    'uso_rate'                 => $preset_partner ? $preset_partner['uso_rate'] : 1.25,
    'omset_basis'              => 'billed',
    'billing_due_day'          => $preset_partner ? max(1, min(28, $preset_partner['billing_date'])) : 10,
    'late_penalty_pct'         => 0,
    'sla_uptime_pct'           => 99.0,
    't3_centralized_billing'   => 1,
    't3_official_receipt'      => 1,
    't3_no_subreseller'        => 1,
    'bank_account_info'        => (string)($settings['bank_account'] ?? ''),
    'custom_clauses'           => '',
];
?>

<div class="mb-5 flex flex-wrap items-start justify-between gap-3">
    <div>
        <h2 class="m-0 text-xl font-bold sm:text-2xl">PKS Kemitraan (Komdigi Salam T3)</h2>
        <p class="m-0 mt-1 text-sm text-muted-foreground">Buat &amp; cetak dokumen PKS resmi sesuai skema Salam T3: <strong>komitmen bandwidth tetap + BHP &amp; USO bulanan dari omset</strong> (wajib dibayar baik pelanggan bayar maupun belum).</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        <a href="index.php?page=admin_partner_dashboard" class="ui-btn ui-btn-outline"><i class="fas fa-chart-pie"></i> Dashboard Mitra</a>
        <a href="index.php?page=admin_pks&new=1" class="ui-btn ui-btn-primary"><i class="fas fa-plus"></i> Buat PKS Baru</a>
    </div>
</div>

<?php if (!empty($_GET['msg'])): ?>
    <div class="mb-4 flex items-center gap-2 rounded-lg border border-solid border-signal/30 bg-signal-soft px-4 py-3 text-sm font-medium text-signal">
        <i class="fas fa-check-circle"></i> <?= htmlspecialchars((string)$_GET['msg']) ?>
    </div>
<?php endif; ?>
<?php if (!empty($_GET['err'])): ?>
    <div class="mb-4 flex items-center gap-2 rounded-lg border border-solid border-danger/30 bg-danger-soft px-4 py-3 text-sm font-medium text-danger">
        <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars((string)$_GET['err']) ?>
    </div>
<?php endif; ?>

<!-- KPI Summary -->
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Total Dokumen PKS</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= number_format($kpi_total, 0) ?></div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">PKS Aktif</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal"><?= number_format($kpi_active, 0) ?></div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Segera Berakhir (&le; 30 hr)</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums <?= $kpi_expiring > 0 ? 'text-accent-ink' : '' ?>"><?= number_format($kpi_expiring, 0) ?></div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Total Komitmen BW / Bln</div>
        <div class="mt-1 text-xl font-extrabold tabular-nums text-primary sm:text-2xl"><?= partner_levy_rp($kpi_bw_total) ?></div>
    </div>
</div>

<!-- Create / Edit Form Panel -->
<?php if ($show_form): ?>
<section class="ui-card mb-6 p-5 sm:p-6">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-solid border-border pb-3">
        <div>
            <h3 class="m-0 text-base font-bold"><?= $editing ? 'Edit PKS: ' . htmlspecialchars($editing['pks_number']) : 'Buat Dokumen PKS Kemitraan Baru' ?></h3>
            <p class="m-0 mt-0.5 text-xs text-muted-foreground">Pilih data Mitra agar identitas, paket bandwidth, dan tarif BHP/USO terisi otomatis.</p>
        </div>
        <a href="index.php?page=admin_pks" class="ui-btn ui-btn-sm ui-btn-outline"><i class="fas fa-times"></i> Tutup</a>
    </div>

    <form method="POST" action="index.php?page=admin_pks&action=save_pks" class="space-y-6">
        <?= csrf_field() ?>
        <input type="hidden" name="pks_id" value="<?= (int)($form['id'] ?? 0) ?>">

        <!-- Pilih Mitra -->
        <div class="rounded-lg border border-solid border-primary/25 bg-primary-soft/50 p-4">
            <label class="block">
                <span class="mb-1.5 block text-xs font-semibold text-foreground">Tautkan ke Data Mitra (Opsional — Auto Isi)</span>
                <select name="partner_customer_id" id="pksPartnerSelect" class="form-control" onchange="pksFillFromPartner(this.value)">
                    <option value="0">— Input Manual (Mitra Belum Ada di Sistem) —</option>
                    <?php foreach ($partners as $p): ?>
                        <option value="<?= (int)$p['id'] ?>" <?= (int)($form['partner_customer_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($p['name']) ?><?= !empty($p['customer_code']) ? ' (' . htmlspecialchars($p['customer_code']) . ')' : '' ?><?= !empty($p['area']) ? ' — ' . htmlspecialchars($p['area']) : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>

        <!-- 1. Nomor, Status & Masa Berlaku -->
        <div>
            <h4 class="mb-3 text-sm font-bold text-foreground">1. Nomor, Status &amp; Masa Berlaku PKS</h4>
            <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                <label class="block md:col-span-2">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nomor PKS *</span>
                    <input type="text" name="pks_number" class="form-control font-mono" value="<?= htmlspecialchars($form['pks_number']) ?>" required>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Status Dokumen</span>
                    <select name="status" class="form-control">
                        <?php foreach (['Aktif', 'Draft', 'Berakhir', 'Dibatalkan'] as $st_opt): ?>
                            <option value="<?= $st_opt ?>" <?= ($form['status'] ?? 'Aktif') === $st_opt ? 'selected' : '' ?>><?= $st_opt ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="block md:col-span-3">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Judul Perjanjian</span>
                    <input type="text" name="title" class="form-control" value="<?= htmlspecialchars($form['title']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Kota / Tempat Tanda Tangan</span>
                    <input type="text" name="signed_place" class="form-control" value="<?= htmlspecialchars($form['signed_place']) ?>" placeholder="Contoh: Surabaya">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Tanda Tangan</span>
                    <input type="date" name="signed_date" class="form-control" value="<?= htmlspecialchars($form['signed_date']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Durasi (Bulan)</span>
                    <input type="number" name="duration_months" id="pksDuration" min="1" max="120" class="form-control" value="<?= (int)($form['duration_months'] ?? 12) ?>" oninput="pksRecalcEndDate()">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Mulai Berlaku *</span>
                    <input type="date" name="start_date" id="pksStartDate" class="form-control" value="<?= htmlspecialchars($form['start_date']) ?>" required onchange="pksRecalcEndDate()">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Berakhir *</span>
                    <input type="date" name="end_date" id="pksEndDate" class="form-control" value="<?= htmlspecialchars($form['end_date']) ?>" required>
                </label>
            </div>
        </div>

        <!-- 2. Pihak Pertama (PT ISP) -->
        <div>
            <h4 class="mb-3 text-sm font-bold text-foreground">2. Pihak Pertama (PT ISP Resmi)</h4>
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Perusahaan (PT)</span>
                    <input type="text" name="first_party_company_name" class="form-control" value="<?= htmlspecialchars($form['first_party_company_name']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nomor Induk Berusaha (NIB)</span>
                    <input type="text" name="first_party_nib" class="form-control" value="<?= htmlspecialchars($form['first_party_nib']) ?>" placeholder="Contoh: 1234567890123">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Penandatangan (ISP)</span>
                    <input type="text" name="first_party_signer_name" class="form-control" value="<?= htmlspecialchars($form['first_party_signer_name']) ?>" placeholder="Nama Direktur Utama">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Jabatan Penandatangan (ISP)</span>
                    <input type="text" name="first_party_signer_title" class="form-control" value="<?= htmlspecialchars($form['first_party_signer_title']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nomor Izin Penyelenggaraan ISP</span>
                    <input type="text" name="first_party_isp_license" class="form-control" value="<?= htmlspecialchars($form['first_party_isp_license']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Alamat Kantor PT ISP</span>
                    <input type="text" name="first_party_address" class="form-control" value="<?= htmlspecialchars($form['first_party_address']) ?>">
                </label>
                <label class="block md:col-span-2">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nomor Izin KBLI (61101 / 61102 / 61104)</span>
                    <textarea name="first_party_kbli_licenses" rows="2" class="form-control" placeholder="Otomatis diambil dari Pengaturan Profil Perusahaan"><?= htmlspecialchars($form['first_party_kbli_licenses']) ?></textarea>
                </label>
            </div>
        </div>

        <!-- 3. Pihak Kedua (Mitra) -->
        <div>
            <h4 class="mb-3 text-sm font-bold text-foreground">3. Pihak Kedua (Mitra)</h4>
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Penandatangan Mitra *</span>
                    <input type="text" name="second_party_name" id="pksSecondName" class="form-control" value="<?= htmlspecialchars($form['second_party_name']) ?>" required placeholder="Nama lengkap penanggung jawab">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Jabatan Mitra</span>
                    <input type="text" name="second_party_title" class="form-control" value="<?= htmlspecialchars($form['second_party_title']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Usaha / Brand Mitra</span>
                    <input type="text" name="second_party_company" id="pksSecondCompany" class="form-control" value="<?= htmlspecialchars($form['second_party_company']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">NIK KTP / NPWP Mitra</span>
                    <input type="text" name="second_party_nik_npwp" id="pksSecondNpwp" class="form-control" value="<?= htmlspecialchars($form['second_party_nik_npwp']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">No. Telepon / WhatsApp Mitra</span>
                    <input type="text" name="second_party_phone" id="pksSecondPhone" class="form-control" value="<?= htmlspecialchars($form['second_party_phone']) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Wilayah Kerja Sama / POP</span>
                    <input type="text" name="second_party_area" id="pksSecondArea" class="form-control" value="<?= htmlspecialchars($form['second_party_area']) ?>" placeholder="Contoh: Kec. Wonokromo, Surabaya">
                </label>
                <label class="block md:col-span-2">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Alamat Lengkap Mitra</span>
                    <textarea name="second_party_address" id="pksSecondAddress" rows="2" class="form-control"><?= htmlspecialchars($form['second_party_address']) ?></textarea>
                </label>
            </div>
        </div>

        <!-- 4. Komitmen Bandwidth, BHP/USO & Kepatuhan T3 Komdigi -->
        <div>
            <h4 class="mb-3 text-sm font-bold text-foreground">4. Komitmen Bandwidth, BHP &amp; USO (Skema 1 — Salam T3 Komdigi)</h4>
            <div class="mb-3 rounded-lg border border-solid border-primary/25 bg-primary-soft/60 px-4 py-3 text-xs leading-relaxed text-foreground">
                <i class="fas fa-info-circle text-primary mr-1"></i>
                <strong>Ketentuan Wajib Skema 1:</strong> Mitra wajib membayar <strong>komitmen bandwidth tetap</strong> ditambah <strong>BHP Telekomunikasi &amp; kontribusi USO</strong> yang dihitung setiap bulan dari omset tagihan terbit (dan fallback MRR jika tagihan belum terbit) — <strong>baik pelanggan mitra sudah membayar maupun belum membayar</strong>.
            </div>
            <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Paket Bandwidth</span>
                    <input type="text" name="bandwidth_package" id="pksBwPkg" class="form-control" value="<?= htmlspecialchars($form['bandwidth_package']) ?>" placeholder="Contoh: Metro Dedicated 100M">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Kapasitas Bandwidth</span>
                    <input type="text" name="bandwidth_capacity" class="form-control" value="<?= htmlspecialchars($form['bandwidth_capacity']) ?>" placeholder="Contoh: 100 Mbps Dedicated (1:1)">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Komitmen Bandwidth Tetap / Bln (Rp)</span>
                    <input type="number" name="bandwidth_commitment_fee" id="pksBwFee" min="0" step="1000" class="form-control" value="<?= (float)($form['bandwidth_commitment_fee'] ?? 0) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Batas Tanggal Bayar Tiap Bulan</span>
                    <input type="number" name="billing_due_day" id="pksDueDay" min="1" max="28" class="form-control" value="<?= (int)($form['billing_due_day'] ?? 10) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">SLA Uptime (%)</span>
                    <input type="number" name="sla_uptime_pct" min="50" max="100" step="0.1" class="form-control" value="<?= (float)($form['sla_uptime_pct'] ?? 99.0) ?>">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Denda Keterlambatan (%/bln)</span>
                    <input type="number" name="late_penalty_pct" min="0" max="50" step="0.1" class="form-control" value="<?= (float)($form['late_penalty_pct'] ?? 0) ?>">
                </label>
            </div>

            <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-3">
                <div class="rounded-lg border border-solid border-border bg-muted/30 p-3">
                    <label class="flex cursor-pointer items-center gap-2 text-xs font-semibold">
                        <input type="checkbox" name="bhp_active" id="pksBhpActive" value="1" <?= !empty($form['bhp_active']) ? 'checked' : '' ?>>
                        <span>Aktifkan BHP Telekomunikasi</span>
                    </label>
                    <label class="mt-2 block">
                        <span class="mb-1 block text-[11px] text-muted-foreground">Tarif BHP (%)</span>
                        <input type="number" name="bhp_rate" id="pksBhpRate" min="0" max="100" step="0.01" class="form-control h-9" value="<?= (float)($form['bhp_rate'] ?? 0.5) ?>">
                    </label>
                </div>
                <div class="rounded-lg border border-solid border-border bg-muted/30 p-3">
                    <label class="flex cursor-pointer items-center gap-2 text-xs font-semibold">
                        <input type="checkbox" name="uso_active" id="pksUsoActive" value="1" <?= !empty($form['uso_active']) ? 'checked' : '' ?>>
                        <span>Aktifkan Kontribusi USO</span>
                    </label>
                    <label class="mt-2 block">
                        <span class="mb-1 block text-[11px] text-muted-foreground">Tarif USO (%)</span>
                        <input type="number" name="uso_rate" id="pksUsoRate" min="0" max="100" step="0.01" class="form-control h-9" value="<?= (float)($form['uso_rate'] ?? 1.25) ?>">
                    </label>
                </div>
                <div class="rounded-lg border border-solid border-border bg-muted/30 p-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-semibold">Basis Perhitungan Omset</span>
                        <select name="omset_basis" id="pksOmsetBasis" class="form-control h-9">
                            <option value="billed" <?= ($form['omset_basis'] ?? 'billed') === 'billed' ? 'selected' : '' ?>>Tagihan Terbit (Bayar &amp; Belum Bayar)</option>
                            <option value="mrr" <?= ($form['omset_basis'] ?? '') === 'mrr' ? 'selected' : '' ?>>Estimasi MRR Pelanggan Aktif</option>
                            <option value="paid" <?= ($form['omset_basis'] ?? '') === 'paid' ? 'selected' : '' ?>>Hanya Omset Terbayar</option>
                        </select>
                    </label>
                    <p class="m-0 mt-1.5 text-[11px] text-muted-foreground">Rekomendasi T3: <strong>Tagihan Terbit</strong>.</p>
                </div>
            </div>

            <div class="mt-3 grid grid-cols-1 gap-2 rounded-lg border border-solid border-border bg-background p-3 sm:grid-cols-3">
                <label class="flex cursor-pointer items-start gap-2 text-xs">
                    <input type="checkbox" name="t3_centralized_billing" value="1" class="mt-0.5" <?= !empty($form['t3_centralized_billing']) ? 'checked' : '' ?>>
                    <span><strong>Billing Terpusat</strong> di sistem resmi PT ISP</span>
                </label>
                <label class="flex cursor-pointer items-start gap-2 text-xs">
                    <input type="checkbox" name="t3_official_receipt" value="1" class="mt-0.5" <?= !empty($form['t3_official_receipt']) ? 'checked' : '' ?>>
                    <span><strong>Nota Resmi PT ISP</strong> pada pelanggan mitra</span>
                </label>
                <label class="flex cursor-pointer items-start gap-2 text-xs">
                    <input type="checkbox" name="t3_no_subreseller" value="1" class="mt-0.5" <?= !empty($form['t3_no_subreseller']) ? 'checked' : '' ?>>
                    <span><strong>Larangan Sub-Reseller</strong> tanpa izin tertulis</span>
                </label>
            </div>

            <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Rekening Pembayaran Resmi ISP</span>
                    <input type="text" name="bank_account_info" class="form-control" value="<?= htmlspecialchars($form['bank_account_info']) ?>" placeholder="Bank / No. Rekening / Atas Nama PT">
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Ketentuan Tambahan (Opsional)</span>
                    <textarea name="custom_clauses" rows="2" class="form-control" placeholder="Klausul khusus jika ada"><?= htmlspecialchars($form['custom_clauses']) ?></textarea>
                </label>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-solid border-border pt-4">
            <label class="flex cursor-pointer items-center gap-2 text-xs font-medium text-foreground">
                <input type="checkbox" name="sync_partner" value="1" checked>
                <span>Sinkronkan komitmen bandwidth, tarif BHP/USO &amp; masa berlaku PKS ke data Mitra</span>
            </label>
            <div class="flex gap-2">
                <a href="index.php?page=admin_pks" class="ui-btn ui-btn-outline">Batal</a>
                <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> <?= $editing ? 'Simpan Perubahan' : 'Simpan &amp; Terbitkan PKS' ?></button>
            </div>
        </div>
    </form>
</section>
<?php endif; ?>

<!-- Daftar PKS -->
<section class="ui-card overflow-hidden">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border p-4">
        <div class="flex flex-wrap gap-1.5">
            <?php
            $tabs = ['' => 'Semua', 'active' => 'Aktif', 'expiring' => 'Segera Berakhir', 'expired' => 'Kedaluwarsa', 'draft' => 'Draft'];
            foreach ($tabs as $tk => $tl):
                $active = ($filter_status === $tk);
                $url = 'index.php?page=admin_pks' . ($tk !== '' ? '&status=' . urlencode($tk) : '') . ($filter_q !== '' ? '&q=' . urlencode($filter_q) : '');
            ?>
                <a href="<?= htmlspecialchars($url) ?>" class="ui-btn ui-btn-xs <?= $active ? 'ui-btn-primary' : 'ui-btn-outline' ?>"><?= $tl ?></a>
            <?php endforeach; ?>
        </div>
        <form method="GET" class="flex items-center gap-2">
            <input type="hidden" name="page" value="admin_pks">
            <?php if ($filter_status !== ''): ?><input type="hidden" name="status" value="<?= htmlspecialchars($filter_status) ?>"><?php endif; ?>
            <input type="search" name="q" class="form-control h-9 w-52" placeholder="Cari nomor / mitra / area..." value="<?= htmlspecialchars($filter_q) ?>">
            <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline"><i class="fas fa-search"></i></button>
        </form>
    </div>

    <div class="overflow-x-auto">
        <table class="ui-table w-full text-sm">
            <thead>
                <tr>
                    <th>Nomor &amp; Tgl PKS</th>
                    <th>Mitra &amp; Wilayah</th>
                    <th>Masa Berlaku</th>
                    <th>Komitmen BW &amp; BHP/USO</th>
                    <th>Status</th>
                    <th class="text-right">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($filtered_pks)): ?>
                    <tr>
                        <td colspan="6" class="py-10 text-center text-sm text-muted-foreground">
                            Belum ada dokumen PKS yang sesuai. Klik <strong>Buat PKS Baru</strong> untuk membuat dokumen PKS sesuai ketentuan Salam T3 Komdigi.
                        </td>
                    </tr>
                <?php else: foreach ($filtered_pks as $row):
                    $eff = $row['_eff'];
                    $basis_short = ($row['omset_basis'] === 'paid') ? 'Omset Terbayar' : (($row['omset_basis'] === 'mrr') ? 'MRR Aktif' : 'Tagihan Terbit');
                    $levy_parts = [];
                    if (!empty($row['bhp_active'])) $levy_parts[] = 'BHP ' . partner_levy_fmt_rate((float)$row['bhp_rate']) . '%';
                    if (!empty($row['uso_active'])) $levy_parts[] = 'USO ' . partner_levy_fmt_rate((float)$row['uso_rate']) . '%';
                ?>
                    <tr>
                        <td class="align-top">
                            <div class="font-mono text-xs font-bold text-foreground"><?= htmlspecialchars($row['pks_number']) ?></div>
                            <div class="mt-0.5 text-[11px] text-muted-foreground">Ttd: <?= htmlspecialchars(pks_format_date_id($row['signed_date'] ?: $row['start_date'])) ?></div>
                        </td>
                        <td class="align-top">
                            <div class="font-semibold text-foreground"><?= htmlspecialchars($row['second_party_company'] ?: $row['second_party_name']) ?></div>
                            <div class="mt-0.5 text-xs text-muted-foreground">
                                <?= htmlspecialchars($row['second_party_name']) ?><?= !empty($row['second_party_area']) ? ' &middot; ' . htmlspecialchars($row['second_party_area']) : '' ?>
                            </div>
                        </td>
                        <td class="align-top text-xs">
                            <div class="font-medium text-foreground"><?= htmlspecialchars(pks_format_date_id($row['start_date'])) ?></div>
                            <div class="text-muted-foreground">s/d <?= htmlspecialchars(pks_format_date_id($row['end_date'])) ?></div>
                            <?php if ($eff['days_left'] !== null): ?>
                                <div class="mt-0.5 text-[11px] <?= $eff['days_left'] < 0 ? 'text-danger font-semibold' : ($eff['days_left'] <= 30 ? 'text-accent-ink font-semibold' : 'text-muted-foreground') ?>">
                                    <?= $eff['days_left'] < 0 ? 'Lewat ' . abs($eff['days_left']) . ' hari' : 'Sisa ' . $eff['days_left'] . ' hari' ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="align-top text-xs">
                            <div class="font-bold tabular-nums text-foreground"><?= partner_levy_rp((float)$row['bandwidth_commitment_fee']) ?><span class="font-normal text-muted-foreground">/bln</span></div>
                            <div class="mt-0.5 text-muted-foreground"><?= !empty($levy_parts) ? htmlspecialchars(implode(' + ', $levy_parts)) : 'Tanpa BHP/USO' ?> &middot; <?= $basis_short ?></div>
                        </td>
                        <td class="align-top">
                            <span class="ui-badge <?= $eff['badge'] ?>"><?= htmlspecialchars($eff['label']) ?></span>
                        </td>
                        <td class="align-top text-right">
                            <div class="inline-flex flex-wrap justify-end gap-1.5">
                                <a href="index.php?page=pks_print&id=<?= (int)$row['id'] ?>" target="_blank" rel="noopener" class="ui-btn ui-btn-xs ui-btn-primary" title="Cetak / Simpan PDF">
                                    <i class="fas fa-print"></i> Cetak
                                </a>
                                <a href="index.php?page=admin_pks&edit=<?= (int)$row['id'] ?>" class="ui-btn ui-btn-xs ui-btn-outline" title="Edit PKS">
                                    <i class="fas fa-edit"></i> Edit
                                </a>
                                <?php if ($is_main_admin): ?>
                                <form method="POST" action="index.php?page=admin_pks&action=delete_pks" class="inline" onsubmit="return confirm('Hapus dokumen PKS <?= htmlspecialchars(addslashes($row['pks_number'])) ?>?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="pks_id" value="<?= (int)$row['id'] ?>">
                                    <button type="submit" class="ui-btn ui-btn-xs ui-btn-outline text-danger" title="Hapus PKS"><i class="fas fa-trash"></i></button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<script>
window.PKS_PARTNERS = <?= json_encode($partner_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

function pksFillFromPartner(id) {
    var p = window.PKS_PARTNERS && window.PKS_PARTNERS[id];
    if (!p) return;
    var setVal = function (elId, val) {
        var el = document.getElementById(elId);
        if (el && val !== undefined && val !== null) el.value = val;
    };
    setVal('pksSecondName', p.name);
    setVal('pksSecondCompany', p.company);
    setVal('pksSecondNpwp', p.npwp);
    setVal('pksSecondPhone', p.phone);
    setVal('pksSecondArea', p.area);
    setVal('pksSecondAddress', p.address);
    setVal('pksBwPkg', p.package_name);
    setVal('pksBwFee', p.monthly_fee);
    setVal('pksDueDay', p.billing_date);
    setVal('pksBhpRate', p.bhp_rate);
    setVal('pksUsoRate', p.uso_rate);
    setVal('pksOmsetBasis', p.omset_basis || 'billed');
    var bhpChk = document.getElementById('pksBhpActive');
    if (bhpChk) bhpChk.checked = true;
    var usoChk = document.getElementById('pksUsoActive');
    if (usoChk) usoChk.checked = true;
}

function pksRecalcEndDate() {
    var startEl = document.getElementById('pksStartDate');
    var durEl = document.getElementById('pksDuration');
    var endEl = document.getElementById('pksEndDate');
    if (!startEl || !durEl || !endEl || !startEl.value) return;
    var months = parseInt(durEl.value || '12', 10);
    if (isNaN(months) || months < 1) return;
    var parts = startEl.value.split('-');
    if (parts.length !== 3) return;
    var dt = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
    dt.setMonth(dt.getMonth() + months);
    var y = dt.getFullYear();
    var m = String(dt.getMonth() + 1).padStart(2, '0');
    var d = String(dt.getDate()).padStart(2, '0');
    endEl.value = y + '-' + m + '-' + d;
}
</script>
