<?php
/**
 * Executive Financial & KPI Dashboard (v44).
 * Tabs:
 * - dashboard : Executive KPI, CAPEX Recovery, BEP Pelanggan, Cash Flow, Margins, Unit Economics, Aging
 * - capex     : CRUD Modal Awal Infrastruktur (OLT, Kabel, Tiang, Server, Perizinan)
 * - opex      : CRUD OPEX & HPP Bulanan (Bandwidth Upstream/NAP, Gaji, Listrik, Colocation, BHP 0.5%, USO 1.25%)
 * - cpe       : CRUD Inventaris CPE/ONT per pelanggan (CAC & depresiasi)
 * - settings  : Update status PSB/Putus/Biaya Pasang pelanggan & Parameter BEP (Admin Utama)
 */
if (app_scope_role() !== 'admin') {
    echo "<div class='ui-card p-10 text-center'><h2 class='m-0 text-xl font-bold'>Akses ditolak</h2><p class='mt-2 text-sm text-muted-foreground'>Halaman ini hanya untuk Admin dan Bendahara.</p></div>";
    return;
}

$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);
$user_id = (int)($_SESSION['user_id'] ?? 0);
$is_main_admin = (($_SESSION['user_role'] ?? '') === 'admin');
$action = (string)($_GET['action'] ?? '');
$tab = in_array($_GET['tab'] ?? '', ['dashboard', 'capex', 'opex', 'cpe', 'settings'], true) ? $_GET['tab'] : 'dashboard';

if (function_exists('cash_accounts_ensure')) {
    cash_accounts_ensure($db, $tenant_id);
}

$filter = executive_kpi_resolve_filter($_GET);
$period = $filter['period'];
$area = $filter['area'];
$sel_year = $filter['year'];
$sel_month = $filter['month'];
$base_qs = 'index.php?page=admin_executive_kpi&year=' . urlencode($sel_year) . '&month=' . urlencode($sel_month) . ($area !== '' ? '&area=' . urlencode($area) : '');
$redir_tab = function (string $t, string $key, string $val) use ($base_qs): void {
    header('Location: ' . $base_qs . '&tab=' . urlencode($t) . '&' . $key . '=' . urlencode($val));
    exit;
};

// ---------------------------------------------------------------------
// POST Handlers (PRG redirects + CSRF + audit_log)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== '') {
    $back_tab = in_array($_POST['back_tab'] ?? '', ['dashboard', 'capex', 'opex', 'cpe', 'settings'], true) ? $_POST['back_tab'] : 'dashboard';

    if ($action === 'save_params') {
        if (!$is_main_admin) $redir_tab('settings', 'err', 'Hanya Admin Utama yang dapat mengubah parameter BEP.');
        $extra_capex    = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['exec_extra_capex'] ?? '0')));
        $fixed_override = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['exec_fixed_cost_override'] ?? '0')));
        $var_pct        = max(0.0, min(85.0, (float)str_replace(',', '.', (string)($_POST['exec_variable_cost_pct'] ?? '0'))));
        $profit_target  = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['exec_profit_target'] ?? '0')));
        $db->prepare("UPDATE settings SET exec_extra_capex = ?, exec_fixed_cost_override = ?, exec_variable_cost_pct = ?, exec_profit_target = ? WHERE tenant_id = ?")
           ->execute([$extra_capex, $fixed_override, $var_pct, $profit_target, $tenant_id]);
        if (function_exists('audit_log')) audit_log($db, 'exec_kpi_params', 'settings', $tenant_id, 'Memperbarui parameter Executive KPI & BEP');
        $redir_tab($back_tab, 'msg', 'Parameter BEP & target laba berhasil disimpan.');
    }

    if ($action === 'save_capex') {
        $item_name = trim((string)($_POST['item_name'] ?? ''));
        $amount = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['amount'] ?? '0')));
        if ($item_name === '' || $amount <= 0) $redir_tab('capex', 'err', 'Nama item CAPEX dan nilai modal wajib diisi.');
        $category = trim((string)($_POST['category'] ?? 'Lainnya')) ?: 'Lainnya';
        $c_area = trim((string)($_POST['area'] ?? ''));
        $odp_id = max(0, (int)($_POST['odp_id'] ?? 0));
        $purchase_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['purchase_date'] ?? '') ? $_POST['purchase_date'] : date('Y-m-d');
        $useful_life = max(1, (int)($_POST['useful_life_months'] ?? 48));
        $salvage = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['salvage_value'] ?? '0')));
        $vendor = trim((string)($_POST['vendor'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $db->prepare("INSERT INTO fin_capex_items (tenant_id, item_name, category, area, odp_id, purchase_date, amount, useful_life_months, salvage_value, vendor, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$tenant_id, $item_name, $category, $c_area, $odp_id, $purchase_date, $amount, $useful_life, $salvage, $vendor, $notes, $user_id]);
        if (function_exists('audit_log')) audit_log($db, 'capex_create', 'fin_capex_items', $db->lastInsertId(), "Menambah CAPEX: $item_name (" . executive_kpi_rp($amount) . ")");
        $redir_tab('capex', 'msg', "Item CAPEX \"$item_name\" berhasil ditambahkan.");
    }

    if ($action === 'delete_capex') {
        if (!$is_main_admin) $redir_tab('capex', 'err', 'Hanya Admin Utama yang dapat menghapus item CAPEX.');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $db->prepare("DELETE FROM fin_capex_items WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
            if (function_exists('audit_log')) audit_log($db, 'capex_delete', 'fin_capex_items', $id, "Menghapus item CAPEX #$id");
        }
        $redir_tab('capex', 'msg', 'Item CAPEX telah dihapus.');
    }

    if ($action === 'save_opex') {
        $amount = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['amount'] ?? '0')));
        $category = trim((string)($_POST['category'] ?? ''));
        if ($category === '' || $amount <= 0) $redir_tab('opex', 'err', 'Kategori dan nominal OPEX/HPP wajib diisi.');
        $cost_group = in_array($_POST['cost_group'] ?? '', ['HPP', 'FIXED_OPEX', 'VARIABLE_OPEX'], true) ? $_POST['cost_group'] : 'FIXED_OPEX';
        $entry_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['entry_date'] ?? '') ? $_POST['entry_date'] : date('Y-m-d');
        $period_ym = substr($entry_date, 0, 7);
        $description = trim((string)($_POST['description'] ?? ''));
        $o_area = trim((string)($_POST['area'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $db->prepare("INSERT INTO fin_opex_entries (tenant_id, period_ym, entry_date, cost_group, category, description, amount, area, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$tenant_id, $period_ym, $entry_date, $cost_group, $category, $description, $amount, $o_area, $notes, $user_id]);
        if (function_exists('audit_log')) audit_log($db, 'opex_create', 'fin_opex_entries', $db->lastInsertId(), "Menambah $cost_group: $category (" . executive_kpi_rp($amount) . ")");
        $redir_tab('opex', 'msg', "Biaya $category berhasil dicatat.");
    }

    if ($action === 'auto_post_bhp_uso') {
        $target_ym = preg_match('/^\d{4}-\d{2}$/', $_POST['target_ym'] ?? '') ? $_POST['target_ym'] : date('Y-m');
        $t_from = $target_ym . '-01';
        $t_to   = date('Y-m-t', strtotime($t_from));
        $sc = cash_company_scope($db, $tenant_id);
        $rev_pay = executive_kpi_scalar($db, "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN invoices i ON i.id=p.invoice_id JOIN customers c ON c.id=i.customer_id WHERE p.tenant_id=? AND p.payment_date BETWEEN ? AND ? {$sc['c']}", [$tenant_id, $t_from . ' 00:00:00', $t_to . ' 23:59:59']);
        $rev_psb = executive_kpi_scalar($db, "SELECT COALESCE(SUM(COALESCE(c.installation_fee,0)),0) FROM customers c WHERE c.tenant_id=? AND c.type='customer' AND c.registration_date BETWEEN ? AND ? {$sc['c']}", [$tenant_id, $t_from, $t_to]);
        $rev = $rev_pay + $rev_psb;
        if ($rev <= 0) $redir_tab('opex', 'err', "Belum ada pendapatan kas pada periode $target_ym untuk menghitung BHP/USO.");

        $added = 0;
        foreach ([['BHP Telekomunikasi (0.5%)', round($rev * 0.005)], ['Kontribusi USO (1.25%)', round($rev * 0.0125)]] as [$cat, $amt]) {
            if ($amt <= 0) continue;
            $chk = $db->prepare("SELECT COUNT(*) FROM fin_opex_entries WHERE tenant_id = ? AND period_ym = ? AND category = ?");
            $chk->execute([$tenant_id, $target_ym, $cat]);
            if ((int)$chk->fetchColumn() === 0) {
                $db->prepare("INSERT INTO fin_opex_entries (tenant_id, period_ym, entry_date, cost_group, category, description, amount, area, created_by) VALUES (?, ?, ?, 'HPP', ?, ?, ?, '', ?)")
                   ->execute([$tenant_id, $target_ym, $t_to, $cat, "Hitung otomatis dari omset $target_ym (" . executive_kpi_rp($rev) . ")", $amt, $user_id]);
                $added++;
            }
        }
        $redir_tab('opex', $added > 0 ? 'msg' : 'err', $added > 0 ? "BHP 0.5% & USO 1.25% periode $target_ym berhasil diposting ($added baris)." : "BHP & USO periode $target_ym sudah tercatat sebelumnya.");
    }

    if ($action === 'delete_opex') {
        if (!$is_main_admin) $redir_tab('opex', 'err', 'Hanya Admin Utama yang dapat menghapus entri OPEX/HPP.');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $db->prepare("DELETE FROM fin_opex_entries WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
            if (function_exists('audit_log')) audit_log($db, 'opex_delete', 'fin_opex_entries', $id, "Menghapus entri OPEX #$id");
        }
        $redir_tab('opex', 'msg', 'Entri OPEX/HPP telah dihapus.');
    }

    if ($action === 'save_cpe') {
        $model = trim((string)($_POST['model'] ?? ''));
        $unit_cost = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['unit_cost'] ?? '0')));
        if ($model === '' || $unit_cost <= 0) $redir_tab('cpe', 'err', 'Model CPE/ONT dan harga beli perangkat wajib diisi.');
        $serial = trim((string)($_POST['serial_number'] ?? ''));
        $brand = trim((string)($_POST['brand'] ?? ''));
        $purchase_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['purchase_date'] ?? '') ? $_POST['purchase_date'] : date('Y-m-d');
        $install_mat = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['install_material_cost'] ?? '0')));
        $life = max(1, (int)($_POST['useful_life_months'] ?? 36));
        $status = in_array($_POST['status'] ?? '', ['Stok', 'Terpasang', 'Rusak', 'Ditarik'], true) ? $_POST['status'] : 'Stok';
        $cust_id = max(0, (int)($_POST['customer_id'] ?? 0));
        $cpe_area = trim((string)($_POST['area'] ?? ''));
        $installed_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['installed_date'] ?? '') ? $_POST['installed_date'] : ($status === 'Terpasang' ? date('Y-m-d') : null);
        $notes = trim((string)($_POST['notes'] ?? ''));
        $db->prepare("INSERT INTO fin_cpe_inventory (tenant_id, serial_number, model, brand, purchase_date, unit_cost, install_material_cost, useful_life_months, status, customer_id, area, installed_date, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$tenant_id, $serial, $model, $brand, $purchase_date, $unit_cost, $install_mat, $life, $status, ($cust_id > 0 ? $cust_id : null), $cpe_area, $installed_date, $notes, $user_id]);
        if (function_exists('audit_log')) audit_log($db, 'cpe_create', 'fin_cpe_inventory', $db->lastInsertId(), "Menambah CPE/ONT: $model ($serial)");
        $redir_tab('cpe', 'msg', "Perangkat CPE/ONT \"$model\" berhasil ditambahkan.");
    }

    if ($action === 'delete_cpe') {
        if (!$is_main_admin) $redir_tab('cpe', 'err', 'Hanya Admin Utama yang dapat menghapus inventaris CPE/ONT.');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $db->prepare("DELETE FROM fin_cpe_inventory WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
            if (function_exists('audit_log')) audit_log($db, 'cpe_delete', 'fin_cpe_inventory', $id, "Menghapus CPE/ONT #$id");
        }
        $redir_tab('cpe', 'msg', 'Inventaris CPE/ONT telah dihapus.');
    }

    if ($action === 'save_churn_psb') {
        $cid = (int)($_POST['customer_id'] ?? 0);
        if ($cid <= 0) $redir_tab('settings', 'err', 'Pilih pelanggan terlebih dahulu.');
        $svc_status = in_array($_POST['service_status'] ?? '', ['Aktif', 'Isolir', 'Putus'], true) ? $_POST['service_status'] : 'Aktif';
        $inst_fee = max(0.0, (float)str_replace([',', ' '], ['', ''], (string)($_POST['installation_fee'] ?? '0')));
        $churn_date = ($svc_status === 'Putus')
            ? (preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['churn_date'] ?? '') ? $_POST['churn_date'] : date('Y-m-d'))
            : null;
        $db->prepare("UPDATE customers SET service_status = ?, installation_fee = ?, churn_date = ? WHERE id = ? AND tenant_id = ? AND type = 'customer'")
           ->execute([$svc_status, $inst_fee, $churn_date, $cid, $tenant_id]);
        if (function_exists('audit_log')) audit_log($db, 'customer_psb_churn', 'customers', $cid, "Update status=$svc_status, PSB=" . executive_kpi_rp($inst_fee));
        $redir_tab('settings', 'msg', 'Status layanan, biaya PSB, & tanggal churn pelanggan berhasil diperbarui.');
    }
}

// ---------------------------------------------------------------------
// Load KPI Data & Lists
// ---------------------------------------------------------------------
$areas = executive_kpi_list_areas($db, $tenant_id);
$data = executive_kpi_compute($db, $tenant_id, $period, $area);
$pf = $data['profit'];
$bep = $data['bep'];
$unit = $data['unit'];
$cf = $data['cashflow'];
$params = $data['params'];
$series = $data['series'];

$capex_list = [];
$opex_list = [];
$cpe_list = [];
$odp_list = [];
$cust_list = [];
$sc = cash_company_scope($db, $tenant_id);

if ($tab === 'capex') {
    $st = $db->prepare("SELECT x.*, a.name AS odp_name FROM fin_capex_items x LEFT JOIN infrastructure_assets a ON a.id = x.odp_id WHERE x.tenant_id = ?" . ($area !== '' ? " AND x.area = ?" : "") . " ORDER BY x.purchase_date DESC, x.id DESC");
    $st->execute($area !== '' ? [$tenant_id, $area] : [$tenant_id]);
    $capex_list = $st->fetchAll(PDO::FETCH_ASSOC);
    try {
        $odp_list = $db->query("SELECT id, name, type FROM infrastructure_assets WHERE tenant_id = $tenant_id ORDER BY type, name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
}
if ($tab === 'opex') {
    $st = $db->prepare("SELECT * FROM fin_opex_entries WHERE tenant_id = ? AND entry_date BETWEEN ? AND ?" . ($area !== '' ? " AND area = ?" : "") . " ORDER BY entry_date DESC, id DESC");
    $st->execute($area !== '' ? [$tenant_id, $period['from'], $period['to'], $area] : [$tenant_id, $period['from'], $period['to']]);
    $opex_list = $st->fetchAll(PDO::FETCH_ASSOC);
}
if ($tab === 'cpe' || $tab === 'settings') {
    $st_c = $db->prepare("SELECT c.id, c.name, c.customer_code, c.area, c.package_name, COALESCE(c.service_status,'Aktif') AS service_status, COALESCE(c.installation_fee,0) AS installation_fee, c.churn_date, c.registration_date FROM customers c WHERE c.tenant_id = ? AND c.type = 'customer' {$sc['c']} ORDER BY c.name ASC");
    $st_c->execute([$tenant_id]);
    $cust_list = $st_c->fetchAll(PDO::FETCH_ASSOC);
}
if ($tab === 'cpe') {
    $st = $db->prepare("SELECT i.*, c.name AS customer_name, c.customer_code FROM fin_cpe_inventory i LEFT JOIN customers c ON c.id = i.customer_id WHERE i.tenant_id = ?" . ($area !== '' ? " AND i.area = ?" : "") . " ORDER BY i.id DESC");
    $st->execute($area !== '' ? [$tenant_id, $area] : [$tenant_id]);
    $cpe_list = $st->fetchAll(PDO::FETCH_ASSOC);
}

$api_url = 'index.php?page=api_executive_kpi&year=' . urlencode($sel_year) . '&month=' . urlencode($sel_month) . ($area !== '' ? '&area=' . urlencode($area) : '');
$bulan_opts = [
    'all' => 'Setahun Penuh', '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember',
];
$cur_y = (int)date('Y');
$year_opts = range($cur_y - 3, $cur_y + 1);

$fmt_delta = function (?float $d, bool $invert = false): string {
    if ($d === null) return '<span class="text-[11px] text-muted-foreground">vs periode lalu: —</span>';
    $good = $invert ? ($d <= 0) : ($d >= 0);
    $cls = $good ? 'text-signal' : 'text-danger';
    $arrow = $d > 0 ? '▲' : ($d < 0 ? '▼' : '•');
    return '<span class="text-xs font-semibold ' . $cls . '">' . $arrow . ' ' . ($d > 0 ? '+' : '') . str_replace('.', ',', (string)$d) . '%</span>';
};
$capex_bar_w = min(100, max(0, (float)$bep['capex_progress_pct']));
$bep_bar_w   = min(100, max(0, (float)$bep['progress_pct']));
?>

<style>
    @media print {
        .no-print { display: none !important; }
        .ui-card { break-inside: avoid; box-shadow: none !important; border-color: #cbd5e1 !important; }
    }
</style>

<!-- Header -->
<div class="mb-4 flex flex-wrap items-start justify-between gap-3">
    <div>
        <h2 class="m-0 text-xl font-bold sm:text-2xl">Executive Financial &amp; KPI Dashboard</h2>
        <p class="m-0 mt-1 text-sm text-muted-foreground">
            Periode: <strong class="text-foreground"><?= htmlspecialchars($period['label']) ?></strong>
            &middot; Area/POP: <strong class="text-foreground"><?= $area !== '' ? htmlspecialchars($area) : 'Semua Area' ?></strong>
        </p>
    </div>
    <div class="no-print flex flex-wrap items-center gap-2">
        <a href="<?= htmlspecialchars($api_url) ?>" target="_blank" rel="noopener" class="ui-btn ui-btn-sm ui-btn-outline" title="Buka JSON API Real-time">
            <i class="fas fa-database"></i> JSON API
        </a>
        <button type="button" class="ui-btn ui-btn-sm ui-btn-primary" onclick="window.print()">
            <i class="fas fa-print"></i> Cetak / PDF
        </button>
    </div>
</div>

<!-- Navigation Tabs -->
<div class="no-print mb-4 flex flex-wrap gap-1.5 border-b border-solid border-border pb-3">
    <?php
    $tabs = [
        'dashboard' => ['Dashboard KPI', 'fas fa-chart-area'],
        'capex'     => ['CAPEX & Aset', 'fas fa-server'],
        'opex'      => ['OPEX & HPP', 'fas fa-wallet'],
        'cpe'       => ['Inventaris CPE/ONT', 'fas fa-box'],
        'settings'  => ['PSB, Churn & Parameter', 'fas fa-sliders-h'],
    ];
    foreach ($tabs as $tk => [$tl, $ti]):
        $is_act = ($tab === $tk);
    ?>
        <a href="<?= htmlspecialchars($base_qs . '&tab=' . $tk) ?>" class="ui-btn ui-btn-sm <?= $is_act ? 'ui-btn-primary' : 'ui-btn-outline' ?>">
            <i class="<?= $ti ?>"></i> <?= $tl ?>
        </a>
    <?php endforeach; ?>
</div>

<!-- Global Filter Bar (Bulan / Tahun / Area POP) -->
<form method="GET" class="no-print ui-card mb-4 flex flex-wrap items-end gap-3 p-3.5">
    <input type="hidden" name="page" value="admin_executive_kpi">
    <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
    <label class="block">
        <span class="mb-1 block text-[11px] font-semibold text-muted-foreground">Bulan</span>
        <select name="month" class="form-control h-9 text-xs">
            <?php foreach ($bulan_opts as $mk => $ml): ?>
                <option value="<?= $mk ?>" <?= $sel_month === $mk ? 'selected' : '' ?>><?= $ml ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="block">
        <span class="mb-1 block text-[11px] font-semibold text-muted-foreground">Tahun</span>
        <select name="year" class="form-control h-9 text-xs">
            <?php foreach ($year_opts as $y): ?>
                <option value="<?= $y ?>" <?= (string)$sel_year === (string)$y ? 'selected' : '' ?>><?= $y ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="block min-w-[180px] flex-1 sm:flex-none">
        <span class="mb-1 block text-[11px] font-semibold text-muted-foreground">Filter Area / POP</span>
        <select name="area" class="form-control h-9 text-xs">
            <option value="">Semua Area / POP</option>
            <?php foreach ($areas as $a): ?>
                <option value="<?= htmlspecialchars($a) ?>" <?= $area === $a ? 'selected' : '' ?>><?= htmlspecialchars($a) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary h-9"><i class="fas fa-filter"></i> Terapkan</button>
    <?php if ($area !== ''): ?>
        <a href="index.php?page=admin_executive_kpi&tab=<?= urlencode($tab) ?>&year=<?= urlencode($sel_year) ?>&month=<?= urlencode($sel_month) ?>" class="ui-btn ui-btn-sm ui-btn-outline h-9">Reset Area</a>
    <?php endif; ?>
</form>

<?php if (!empty($_GET['msg'])): ?>
    <div class="no-print mb-4 flex items-center gap-2 rounded-lg border border-solid border-signal/30 bg-signal-soft px-4 py-2.5 text-sm font-medium text-signal">
        <i class="fas fa-check-circle"></i> <?= htmlspecialchars((string)$_GET['msg']) ?>
    </div>
<?php endif; ?>
<?php if (!empty($_GET['err'])): ?>
    <div class="no-print mb-4 flex items-center gap-2 rounded-lg border border-solid border-danger/30 bg-danger-soft px-4 py-2.5 text-sm font-medium text-danger">
        <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars((string)$_GET['err']) ?>
    </div>
<?php endif; ?>

<?php if ($tab === 'dashboard'): ?>
    <!-- Dedicated CAPEX Recovery Progress Banner -->
    <section class="ui-card mb-4 p-5 <?= $bep['is_capex_bep'] ? 'bento-tone-signal' : 'bento-tone-primary' ?>">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h3 class="m-0 text-base font-bold">CAPEX Recovery Progress (Menuju BEP Investasi)</h3>
                    <span class="ui-badge <?= $bep['total_capex'] <= 0 ? 'ui-badge-muted' : ($bep['is_capex_bep'] ? 'ui-badge-success' : 'ui-badge-warning') ?>">
                        <?= $bep['total_capex'] <= 0 ? 'Belum Ada Data CAPEX' : ($bep['is_capex_bep'] ? 'BALIK MODAL (BEP)' : 'PROSES PEMULIHAN') ?>
                    </span>
                </div>
                <p class="m-0 mt-1 text-xs text-muted-foreground">Rumus: <strong>(Akumulasi Net Cash Flow &divide; Total CAPEX) &times; 100%</strong> &middot; Sejak <?= htmlspecialchars($params['fin_opening_date'] ?: 'awal pencatatan') ?></p>
            </div>
            <div class="text-right">
                <div class="text-3xl font-extrabold tabular-nums <?= $bep['is_capex_bep'] ? 'text-signal' : 'text-primary' ?>">
                    <?= str_replace('.', ',', (string)$bep['capex_progress_pct']) ?>%
                </div>
                <div class="text-[11px] font-medium text-muted-foreground">
                    <?php if ($bep['is_capex_bep']): ?>
                        Payback period tercapai
                    <?php elseif ($bep['payback_months_left'] !== null): ?>
                        ETA Payback: <strong class="text-foreground"><?= $bep['payback_months_left'] ?> bln (<?= htmlspecialchars($bep['payback_eta_label']) ?>)</strong>
                    <?php else: ?>
                        Butuh surplus kas bulanan
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="my-3.5 h-4 w-full overflow-hidden rounded-full bg-muted">
            <div class="h-full rounded-full transition-all <?= $bep['is_capex_bep'] ? 'bg-signal' : 'bg-primary' ?>" style="width: <?= $capex_bar_w ?>%;"></div>
        </div>

        <div class="grid grid-cols-2 gap-3 text-xs lg:grid-cols-4">
            <div class="rounded-lg border border-solid border-border bg-background/80 p-2.5">
                <div class="text-muted-foreground">Total CAPEX</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums"><?= executive_kpi_rp($bep['total_capex']) ?></div>
                <div class="text-[10px] text-muted-foreground">Item: <?= executive_kpi_short_rp($bep['capex_items_total']) ?> · Aset: <?= executive_kpi_short_rp($bep['infra_assets_total']) ?> · CPE: <?= executive_kpi_short_rp($bep['cpe_assets_total']) ?></div>
            </div>
            <div class="rounded-lg border border-solid border-border bg-background/80 p-2.5">
                <div class="text-muted-foreground">Akumulasi Net Cash Flow</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums <?= $bep['cum_net_profit'] >= 0 ? 'text-signal' : 'text-danger' ?>"><?= executive_kpi_rp($bep['cum_net_profit'], true) ?></div>
                <div class="text-[10px] text-muted-foreground">Masuk <?= executive_kpi_short_rp($bep['cum_cash_in']) ?> &minus; Keluar <?= executive_kpi_short_rp($bep['cum_cash_out']) ?></div>
            </div>
            <div class="rounded-lg border border-solid border-border bg-background/80 p-2.5">
                <div class="text-muted-foreground">Sisa Modal Belum Kembali</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums"><?= executive_kpi_rp($bep['capex_remaining']) ?></div>
                <div class="text-[10px] text-muted-foreground">Sudah kembali: <?= executive_kpi_rp($bep['capex_recovered']) ?></div>
            </div>
            <div class="rounded-lg border border-solid border-border bg-background/80 p-2.5">
                <div class="text-muted-foreground">ROI Kumulatif</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums <?= ($bep['roi_pct'] ?? 0) >= 0 ? 'text-signal' : 'text-danger' ?>">
                    <?= $bep['roi_pct'] !== null ? str_replace('.', ',', (string)$bep['roi_pct']) . '%' : '—' ?>
                </div>
                <div class="text-[10px] text-muted-foreground">Depresiasi/bln: <?= executive_kpi_rp($bep['monthly_depreciation']) ?></div>
            </div>
        </div>
    </section>

    <!-- Primary KPI Summary Cards -->
    <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <!-- BEP Pelanggan Bulanan -->
        <div class="ui-card p-4">
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-semibold text-muted-foreground">BEP Pelanggan Bulanan</span>
                <span class="ui-badge <?= $bep['is_operating_bep'] ? 'ui-badge-success' : 'ui-badge-danger' ?>"><?= $bep['is_operating_bep'] ? 'BEP' : 'Belum' ?></span>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-extrabold tabular-nums"><?= $bep['bep_customers'] > 0 ? number_format($bep['bep_customers'], 0) : '—' ?></span>
                <span class="text-xs text-muted-foreground">vs <?= $unit['active_customers'] ?> aktif</span>
            </div>
            <div class="my-2 h-2 w-full overflow-hidden rounded-full bg-muted">
                <div class="h-full rounded-full <?= $bep['is_operating_bep'] ? 'bg-signal' : 'bg-danger' ?>" style="width: <?= $bep_bar_w ?>%;"></div>
            </div>
            <div class="text-[11px] leading-snug text-muted-foreground">
                Fixed OPEX <?= executive_kpi_short_rp($bep['monthly_fixed_cost']) ?> &divide; (ARPU <?= executive_kpi_short_rp($unit['arpu']) ?> &minus; Var <?= executive_kpi_short_rp($bep['var_cost_per_customer']) ?>)
                <?php if ($bep['negative_cm_warning']): ?><br><strong class="text-danger">Margin kontribusi negatif!</strong><?php endif; ?>
            </div>
        </div>

        <!-- Net Operating Cash Flow -->
        <div class="ui-card p-4">
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-semibold text-muted-foreground">Net Operating Cash Flow</span>
                <span class="ui-badge <?= $cf['status'] === 'surplus' ? 'ui-badge-success' : ($cf['status'] === 'deficit' ? 'ui-badge-danger' : 'ui-badge-muted') ?>">
                    <?= $cf['status'] === 'surplus' ? 'Surplus' : ($cf['status'] === 'deficit' ? 'Defisit' : 'Impas') ?>
                </span>
            </div>
            <div class="mt-2 text-2xl font-extrabold tabular-nums <?= $cf['net_cash_flow'] >= 0 ? 'text-primary' : 'text-danger' ?>">
                <?= executive_kpi_rp($cf['net_cash_flow'], true) ?>
            </div>
            <div class="mt-1.5 text-[11px] text-muted-foreground">
                Masuk: <strong class="text-foreground"><?= executive_kpi_rp($cf['cash_in']) ?></strong> (PSB <?= executive_kpi_short_rp($cf['psb_fees_in']) ?>)<br>
                Keluar: <strong class="text-foreground"><?= executive_kpi_rp($cf['cash_out']) ?></strong> &middot; Saldo Kas: <?= executive_kpi_short_rp($cf['total_cash']) ?>
            </div>
        </div>

        <!-- Gross Margin & Net Profit Margin -->
        <div class="ui-card p-4">
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-semibold text-muted-foreground">Gross &amp; Net Profit Margin</span>
                <span class="ui-badge <?= $pf['status'] === 'profit' ? 'ui-badge-success' : ($pf['status'] === 'loss' ? 'ui-badge-danger' : 'ui-badge-muted') ?>">
                    <?= $pf['label'] ?>
                </span>
            </div>
            <div class="mt-2 flex items-baseline gap-3">
                <div>
                    <div class="text-[10px] text-muted-foreground">Gross</div>
                    <div class="text-xl font-extrabold tabular-nums text-foreground"><?= str_replace('.', ',', (string)$pf['gross_margin_pct']) ?>%</div>
                </div>
                <div class="h-7 w-px bg-border"></div>
                <div>
                    <div class="text-[10px] text-muted-foreground">Net Margin</div>
                    <div class="text-xl font-extrabold tabular-nums <?= $pf['net_profit'] >= 0 ? 'text-signal' : 'text-danger' ?>"><?= str_replace('.', ',', (string)$pf['net_margin_pct']) ?>%</div>
                </div>
            </div>
            <div class="mt-1.5 text-[11px] text-muted-foreground">
                Laba Bersih: <strong class="<?= $pf['net_profit'] >= 0 ? 'text-signal' : 'text-danger' ?>"><?= executive_kpi_rp($pf['net_profit'], true) ?></strong>
                <?= $fmt_delta($pf['delta_net_profit']) ?>
            </div>
        </div>

        <!-- MRR vs Realized Cash & Collection Rate -->
        <div class="ui-card p-4">
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-semibold text-muted-foreground">MRR vs Realized Cash</span>
                <span class="ui-badge <?= ($cf['collection_rate_pct'] ?? 0) >= 85 ? 'ui-badge-success' : 'ui-badge-warning' ?>">
                    <?= $cf['collection_rate_pct'] !== null ? str_replace('.', ',', (string)$cf['collection_rate_pct']) . '% Lunas' : '—' ?>
                </span>
            </div>
            <div class="mt-2 text-xl font-extrabold tabular-nums text-foreground"><?= executive_kpi_rp($cf['realized_cash']) ?></div>
            <div class="mt-1 text-[11px] text-muted-foreground">
                Tagihan terbit: <strong class="text-foreground"><?= executive_kpi_rp($cf['billed_total']) ?></strong><br>
                MRR Aktif: <strong class="text-foreground"><?= executive_kpi_rp($unit['total_mrr']) ?>/bln</strong>
            </div>
        </div>
    </div>

    <!-- Unit Economics ISP Strip -->
    <section class="ui-card mb-4 p-4">
        <div class="mb-2.5 flex flex-wrap items-center justify-between gap-2">
            <h3 class="m-0 text-sm font-bold">Unit Economics ISP &amp; Pertumbuhan Pelanggan</h3>
            <span class="text-[11px] text-muted-foreground">CPE/ONT: <?= $unit['cpe_installed'] ?> terpasang &middot; <?= $unit['cpe_stock'] ?> stok &middot; <?= $unit['cpe_broken'] ?> rusak</span>
        </div>
        <div class="grid grid-cols-2 gap-3 text-xs sm:grid-cols-3 lg:grid-cols-6">
            <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5">
                <div class="text-muted-foreground">ARPU</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums"><?= executive_kpi_rp($unit['arpu']) ?></div>
            </div>
            <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5">
                <div class="text-muted-foreground">CAC Rata-rata (CPE)</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums"><?= $unit['cac_avg'] > 0 ? executive_kpi_rp($unit['cac_avg']) : '—' ?></div>
            </div>
            <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5">
                <div class="text-muted-foreground">PSB Baru</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums text-signal">+<?= $unit['psb_count'] ?></div>
            </div>
            <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5">
                <div class="text-muted-foreground">Putus (Churn)</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums <?= $unit['churn_count'] > 0 ? 'text-danger' : '' ?>">-<?= $unit['churn_count'] ?></div>
            </div>
            <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5">
                <div class="text-muted-foreground">Net Growth</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums <?= $unit['net_subscriber_growth'] >= 0 ? 'text-primary' : 'text-danger' ?>">
                    <?= ($unit['net_subscriber_growth'] >= 0 ? '+' : '') . $unit['net_subscriber_growth'] ?> pel.
                </div>
            </div>
            <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5">
                <div class="text-muted-foreground">Churn Rate</div>
                <div class="mt-0.5 text-sm font-extrabold tabular-nums <?= $unit['churn_rate_pct'] > 5 ? 'text-danger' : '' ?>"><?= str_replace('.', ',', (string)$unit['churn_rate_pct']) ?>%</div>
            </div>
        </div>
    </section>

    <!-- Charts -->
    <div class="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
        <section class="ui-card p-5">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Cash In vs Cash Out &amp; Garis BEP</h3>
                    <p class="m-0 mt-0.5 text-xs text-muted-foreground">Tren <?= count($series) ?> bulan terakhir<?= $area !== '' ? ' — Area ' . htmlspecialchars($area) : '' ?>.</p>
                </div>
                <div class="flex items-center gap-3 text-[11px] text-muted-foreground">
                    <span class="inline-flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-sm" style="background:#2563eb;"></span>Cash In</span>
                    <span class="inline-flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-sm" style="background:#94a3b8;"></span>Cash Out</span>
                    <span class="inline-flex items-center gap-1"><span class="inline-block h-0.5 w-3" style="background:#dc2626;"></span>BEP</span>
                </div>
            </div>
            <?= executive_kpi_bep_svg($series, (float)$bep['bep_monthly_rp']) ?>
        </section>

        <section class="ui-card p-5">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Net Operating Cash Flow &amp; Saldo Kas</h3>
                    <p class="m-0 mt-0.5 text-xs text-muted-foreground">Surplus (hijau) / Defisit (merah) &amp; tren saldo kas perusahaan.</p>
                </div>
                <div class="flex items-center gap-3 text-[11px] text-muted-foreground">
                    <span class="inline-flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-sm" style="background:#10b981;"></span>Surplus</span>
                    <span class="inline-flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-sm" style="background:#ef4444;"></span>Defisit</span>
                    <span class="inline-flex items-center gap-1"><span class="inline-block h-0.5 w-3" style="background:#1e3a8a;"></span>Saldo Kas</span>
                </div>
            </div>
            <?= executive_kpi_cashflow_svg($series) ?>
        </section>
    </div>

    <!-- P&L Detail + Aging Receivables -->
    <div class="mb-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
        <!-- Ringkasan Laba Rugi (Bandwidth, BHP 0.5%, USO 1.25%, Depresiasi Aset+CPE) -->
        <section class="ui-card p-5">
            <h3 class="m-0 mb-3 text-[15px] font-bold">Rincian Laba Rugi &amp; Margin</h3>
            <div class="space-y-1.5 text-sm">
                <div class="flex justify-between py-0.5">
                    <span class="text-muted-foreground">Pendapatan Kas (Invoice + PSB)</span>
                    <strong class="tabular-nums"><?= executive_kpi_rp($pf['revenue']) ?></strong>
                </div>
                <div class="flex justify-between pl-4 text-xs text-muted-foreground">
                    <span>HPP (Bandwidth Upstream &amp; Lainnya)</span>
                    <span class="tabular-nums">-<?= executive_kpi_rp($pf['opex_entries_hpp']) ?></span>
                </div>
                <div class="flex justify-between pl-4 text-xs text-muted-foreground">
                    <span>BHP Telekomunikasi (0,5%) &amp; USO (1,25%) <?= $pf['bhp_uso_is_auto'] ? '<em>(otomatis)</em>' : '' ?></span>
                    <span class="tabular-nums">-<?= executive_kpi_rp($pf['bhp_amount'] + $pf['uso_amount']) ?></span>
                </div>
                <div class="flex justify-between rounded-md bg-muted/40 px-2.5 py-1.5 font-semibold">
                    <span>Laba Kotor (Gross Margin <?= str_replace('.', ',', (string)$pf['gross_margin_pct']) ?>%)</span>
                    <span class="tabular-nums"><?= executive_kpi_rp($pf['gross_profit'], true) ?></span>
                </div>
                <div class="flex justify-between py-0.5 text-xs text-muted-foreground">
                    <span>OPEX Operasional (Tetap + Variabel + Pengeluaran)</span>
                    <span class="tabular-nums">-<?= executive_kpi_rp($pf['opex_entries_fixed'] + $pf['opex_entries_var'] + $pf['legacy_expenses']) ?></span>
                </div>
                <div class="flex justify-between py-0.5 text-xs text-muted-foreground">
                    <span>Penyusutan CAPEX &amp; Aset</span>
                    <span class="tabular-nums">-<?= executive_kpi_rp($pf['dep_capex_monthly'] * $period['months']) ?></span>
                </div>
                <div class="flex justify-between py-0.5 text-xs text-muted-foreground">
                    <span>Penyusutan Inventaris CPE / ONT</span>
                    <span class="tabular-nums">-<?= executive_kpi_rp($pf['dep_cpe_monthly'] * $period['months']) ?></span>
                </div>
                <div class="flex justify-between py-0.5 text-xs text-muted-foreground">
                    <span>Estimasi PPh Final (<?= str_replace('.', ',', (string)$params['fin_tax_rate']) ?>%)</span>
                    <span class="tabular-nums">-<?= executive_kpi_rp($pf['tax']) ?></span>
                </div>
                <div class="flex justify-between border-t-2 border-solid border-border pt-2 text-base font-extrabold">
                    <span>Laba / Rugi Bersih (<?= str_replace('.', ',', (string)$pf['net_margin_pct']) ?>%)</span>
                    <span class="tabular-nums <?= $pf['net_profit'] >= 0 ? 'text-signal' : 'text-danger' ?>"><?= executive_kpi_rp($pf['net_profit'], true) ?></span>
                </div>
            </div>
        </section>

        <!-- Aging Receivables Summary (1-7, 8-30, >30 Hari) -->
        <section class="ui-card p-5">
            <div class="mb-3 flex items-center justify-between gap-2">
                <h3 class="m-0 text-[15px] font-bold">Aging Receivables (Piutang Menunggak)</h3>
                <a href="index.php?page=admin_receivables" class="no-print text-xs font-semibold text-primary">Detail &rarr;</a>
            </div>
            <div class="grid grid-cols-3 gap-2.5 text-xs">
                <div class="rounded-xl border border-solid border-border bg-background p-3">
                    <div class="font-semibold text-muted-foreground">1–7 Hari</div>
                    <div class="mt-1 text-base font-extrabold tabular-nums text-foreground"><?= executive_kpi_rp($cf['bucket_1_7']) ?></div>
                    <div class="text-[10.5px] text-muted-foreground"><?= $cf['cnt_1_7'] ?> tagihan</div>
                </div>
                <div class="rounded-xl border border-solid border-accent/40 bg-accent-soft/40 p-3">
                    <div class="font-semibold text-accent-ink">8–30 Hari</div>
                    <div class="mt-1 text-base font-extrabold tabular-nums text-accent-ink"><?= executive_kpi_rp($cf['bucket_8_30']) ?></div>
                    <div class="text-[10.5px] text-muted-foreground"><?= $cf['cnt_8_30'] ?> tagihan</div>
                </div>
                <div class="rounded-xl border border-solid border-danger/40 bg-danger-soft/50 p-3">
                    <div class="font-semibold text-danger">&gt; 30 Hari</div>
                    <div class="mt-1 text-base font-extrabold tabular-nums text-danger"><?= executive_kpi_rp($cf['bucket_over_30']) ?></div>
                    <div class="text-[10.5px] text-muted-foreground"><?= $cf['cnt_over_30'] ?> tagihan</div>
                </div>
            </div>
            <div class="mt-3 rounded-lg border border-solid border-border bg-muted/30 p-3 text-xs">
                <div class="flex justify-between py-0.5">
                    <span class="text-muted-foreground">Total Piutang Berjalan (termasuk belum jatuh tempo)</span>
                    <strong class="tabular-nums"><?= executive_kpi_rp($cf['ar_total']) ?> (<?= $cf['ar_count'] ?> inv)</strong>
                </div>
                <div class="flex justify-between py-0.5">
                    <span class="text-muted-foreground">Belum Jatuh Tempo</span>
                    <span class="tabular-nums"><?= executive_kpi_rp($cf['ar_not_due']) ?> (<?= $cf['ar_not_due_n'] ?> inv)</span>
                </div>
                <div class="flex justify-between py-0.5">
                    <span class="text-muted-foreground">Burn Rate &amp; Cash Runway</span>
                    <strong class="tabular-nums"><?= executive_kpi_rp($cf['avg_monthly_burn']) ?>/bln &middot; <?= $cf['runway_months'] !== null ? str_replace('.', ',', (string)$cf['runway_months']) . ' bln' : '∞' ?></strong>
                </div>
            </div>
        </section>
    </div>

    <!-- Tabel Status Piutang Pelanggan (Filterable by Aging Bucket) -->
    <section class="ui-card mb-4 overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-solid border-border p-4">
            <div>
                <h3 class="m-0 text-[15px] font-bold">Tabel Status Piutang Pelanggan</h3>
                <p class="m-0 mt-0.5 text-xs text-muted-foreground">Menampilkan hingga 60 tagihan belum lunas terlama.</p>
            </div>
            <div class="no-print flex flex-wrap gap-1.5" id="arFilterRow">
                <button type="button" class="ui-btn ui-btn-xs ui-btn-primary" data-ar-btn="all" onclick="filterAgingTable('all')">Semua</button>
                <button type="button" class="ui-btn ui-btn-xs ui-btn-outline" data-ar-btn="1_7" onclick="filterAgingTable('1_7')">1–7 Hari</button>
                <button type="button" class="ui-btn ui-btn-xs ui-btn-outline" data-ar-btn="8_30" onclick="filterAgingTable('8_30')">8–30 Hari</button>
                <button type="button" class="ui-btn ui-btn-xs ui-btn-outline" data-ar-btn="over_30" onclick="filterAgingTable('over_30')">&gt; 30 Hari</button>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="ui-table w-full text-sm">
                <thead>
                    <tr>
                        <th>Pelanggan</th>
                        <th>Area</th>
                        <th>Paket</th>
                        <th>Jatuh Tempo</th>
                        <th>Aging</th>
                        <th class="text-right">Sisa Piutang</th>
                    </tr>
                </thead>
                <tbody id="arTableBody">
                    <?php if (empty($cf['debtors'])): ?>
                        <tr><td colspan="6" class="py-8 text-center text-xs text-muted-foreground">Tidak ada piutang menunggak pada cakupan ini.</td></tr>
                    <?php else: foreach ($cf['debtors'] as $d):
                        $b_cls = $d['bucket'] === 'over_30' ? 'ui-badge-danger' : ($d['bucket'] === '8_30' ? 'ui-badge-warning' : 'ui-badge-muted');
                    ?>
                        <tr data-ar-bucket="<?= htmlspecialchars($d['bucket']) ?>">
                            <td>
                                <div class="font-semibold text-foreground"><?= htmlspecialchars($d['name']) ?></div>
                                <div class="text-[11px] font-mono text-muted-foreground"><?= htmlspecialchars($d['customer_code']) ?></div>
                            </td>
                            <td class="text-xs"><?= htmlspecialchars($d['area']) ?></td>
                            <td class="text-xs"><?= htmlspecialchars($d['package_name']) ?></td>
                            <td class="text-xs tabular-nums"><?= date('d/m/Y', strtotime($d['due_date'])) ?></td>
                            <td>
                                <span class="ui-badge <?= $b_cls ?>"><?= htmlspecialchars($d['bucket_label']) ?><?= $d['days_overdue'] > 0 ? ' (' . $d['days_overdue'] . ' hr)' : '' ?></span>
                            </td>
                            <td class="text-right font-bold tabular-nums text-danger"><?= executive_kpi_rp($d['remaining']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Monthly Executive Recap Table -->
    <section class="ui-card overflow-hidden">
        <div class="border-b border-solid border-border p-4">
            <h3 class="m-0 text-[15px] font-bold">Rekapitulasi Bulanan Eksekutif</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="ui-table w-full text-sm">
                <thead>
                    <tr>
                        <th>Bulan</th>
                        <th class="text-right">Cash In</th>
                        <th class="text-right">Cash Out</th>
                        <th class="text-right">Net Cash Flow</th>
                        <th class="text-right">Est. Laba Bersih</th>
                        <th class="text-right">Collection Rate</th>
                        <th class="text-center">BEP</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_reverse($series) as $m): ?>
                        <tr>
                            <td class="font-semibold"><?= htmlspecialchars($m['label_long']) ?></td>
                            <td class="text-right tabular-nums"><?= executive_kpi_rp($m['revenue']) ?></td>
                            <td class="text-right tabular-nums text-muted-foreground"><?= executive_kpi_rp($m['expenses']) ?></td>
                            <td class="text-right font-semibold tabular-nums <?= $m['net_cash_flow'] >= 0 ? 'text-signal' : 'text-danger' ?>"><?= executive_kpi_rp($m['net_cash_flow'], true) ?></td>
                            <td class="text-right font-bold tabular-nums <?= $m['net_profit'] >= 0 ? 'text-signal' : 'text-danger' ?>"><?= executive_kpi_rp($m['net_profit'], true) ?></td>
                            <td class="text-right tabular-nums"><?= $m['rate'] !== null ? str_replace('.', ',', (string)$m['rate']) . '%' : '—' ?></td>
                            <td class="text-center"><span class="ui-badge <?= $m['bep_reached'] ? 'ui-badge-success' : 'ui-badge-danger' ?>"><?= $m['bep_reached'] ? 'BEP' : 'Belum' ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php elseif ($tab === 'capex'): ?>
    <!-- TAB 2: CAPEX & ASET -->
    <section class="ui-card mb-5 p-5">
        <h3 class="m-0 mb-3 text-base font-bold">Tambah Item CAPEX (Modal Awal Infrastruktur)</h3>
        <form method="POST" action="index.php?page=admin_executive_kpi&action=save_capex" class="grid grid-cols-1 gap-3 md:grid-cols-4">
            <?= csrf_field() ?>
            <input type="hidden" name="back_tab" value="capex">
            <label class="block md:col-span-2">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama Item / Investasi *</span>
                <input type="text" name="item_name" class="form-control h-9" required placeholder="Contoh: OLT ZTE C320 + Kabel FO 24 Core">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Kategori CAPEX</span>
                <select name="category" class="form-control h-9">
                    <?php foreach (EXEC_CAPEX_CATEGORIES as $cc): ?><option value="<?= htmlspecialchars($cc) ?>"><?= htmlspecialchars($cc) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Beli *</span>
                <input type="date" name="purchase_date" class="form-control h-9" value="<?= date('Y-m-d') ?>" required>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Nilai CAPEX (Rp) *</span>
                <input type="number" name="amount" min="1" step="1000" class="form-control h-9" required>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Umur Ekonomis (Bulan)</span>
                <input type="number" name="useful_life_months" min="1" max="240" class="form-control h-9" value="48">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Area / POP</span>
                <select name="area" class="form-control h-9">
                    <option value="">Umum / Seluruh Area</option>
                    <?php foreach ($areas as $a): ?><option value="<?= htmlspecialchars($a) ?>" <?= $area === $a ? 'selected' : '' ?>><?= htmlspecialchars($a) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Relasi ODP / Aset</span>
                <select name="odp_id" class="form-control h-9">
                    <option value="0">— Tidak terkait —</option>
                    <?php foreach ($odp_list as $o): ?><option value="<?= (int)$o['id'] ?>">[<?= htmlspecialchars($o['type']) ?>] <?= htmlspecialchars($o['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="block md:col-span-2">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Vendor / Supplier</span>
                <input type="text" name="vendor" class="form-control h-9" placeholder="Opsional">
            </label>
            <label class="block md:col-span-2">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Catatan</span>
                <input type="text" name="notes" class="form-control h-9" placeholder="Opsional">
            </label>
            <div class="md:col-span-4 flex justify-end">
                <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-plus"></i> Simpan CAPEX</button>
            </div>
        </form>
    </section>

    <section class="ui-card overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-solid border-border p-4">
            <h3 class="m-0 text-sm font-bold">Daftar CAPEX (<?= count($capex_list) ?> item &middot; Total <?= executive_kpi_rp($bep['capex_items_total']) ?>)</h3>
            <span class="text-xs text-muted-foreground">Aset Infrastruktur lama: <?= executive_kpi_rp($bep['infra_assets_total']) ?> &middot; CPE: <?= executive_kpi_rp($bep['cpe_assets_total']) ?></span>
        </div>
        <div class="overflow-x-auto">
            <table class="ui-table w-full text-sm">
                <thead><tr><th>Tanggal</th><th>Item &amp; Kategori</th><th>Area / ODP</th><th class="text-right">Nilai Modal</th><th class="text-right">Depresiasi/Bln</th><th class="text-right">Aksi</th></tr></thead>
                <tbody>
                    <?php if (empty($capex_list)): ?>
                        <tr><td colspan="6" class="py-8 text-center text-xs text-muted-foreground">Belum ada catatan CAPEX khusus.</td></tr>
                    <?php else: foreach ($capex_list as $x):
                        $dep_m = round(max(0, (float)$x['amount'] - (float)$x['salvage_value']) / max(1, (int)$x['useful_life_months']));
                    ?>
                        <tr>
                            <td class="text-xs tabular-nums"><?= date('d/m/Y', strtotime($x['purchase_date'])) ?></td>
                            <td>
                                <div class="font-semibold"><?= htmlspecialchars($x['item_name']) ?></div>
                                <div class="text-[11px] text-muted-foreground"><?= htmlspecialchars($x['category']) ?><?= !empty($x['vendor']) ? ' · ' . htmlspecialchars($x['vendor']) : '' ?></div>
                            </td>
                            <td class="text-xs"><?= htmlspecialchars($x['area'] ?: 'Umum') ?><?= !empty($x['odp_name']) ? ' · ' . htmlspecialchars($x['odp_name']) : '' ?></td>
                            <td class="text-right font-bold tabular-nums"><?= executive_kpi_rp((float)$x['amount']) ?></td>
                            <td class="text-right text-xs tabular-nums text-muted-foreground"><?= executive_kpi_rp($dep_m) ?> (<?= (int)$x['useful_life_months'] ?> bln)</td>
                            <td class="text-right">
                                <?php if ($is_main_admin): ?>
                                    <form method="POST" action="index.php?page=admin_executive_kpi&action=delete_capex" class="inline" onsubmit="return confirm('Hapus item CAPEX ini?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
                                        <button type="submit" class="ui-btn ui-btn-xs ui-btn-outline text-danger"><i class="fas fa-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php elseif ($tab === 'opex'): ?>
    <!-- TAB 3: OPEX & HPP BULANAN -->
    <section class="ui-card mb-5 p-5">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h3 class="m-0 text-base font-bold">Catat OPEX &amp; HPP Bulanan</h3>
            <form method="POST" action="index.php?page=admin_executive_kpi&action=auto_post_bhp_uso" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="target_ym" value="<?= htmlspecialchars(substr($period['to'], 0, 7)) ?>">
                <button type="submit" class="ui-btn ui-btn-xs ui-btn-outline"><i class="fas fa-magic"></i> Auto-Posting BHP 0.5% &amp; USO 1.25% (<?= htmlspecialchars(substr($period['to'], 0, 7)) ?>)</button>
            </form>
        </div>
        <form method="POST" action="index.php?page=admin_executive_kpi&action=save_opex" class="grid grid-cols-1 gap-3 md:grid-cols-4">
            <?= csrf_field() ?>
            <input type="hidden" name="back_tab" value="opex">
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Kelompok Biaya</span>
                <select name="cost_group" class="form-control h-9">
                    <option value="HPP">HPP (Bandwidth / BHP / USO)</option>
                    <option value="FIXED_OPEX" selected>OPEX Tetap (Gaji / Listrik / Colo)</option>
                    <option value="VARIABLE_OPEX">OPEX Variabel (Maint / Komisi)</option>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Kategori Biaya *</span>
                <select name="category" class="form-control h-9">
                    <?php foreach (EXEC_OPEX_CATEGORIES as $grp => $cats): ?>
                        <optgroup label="<?= htmlspecialchars($grp) ?>">
                            <?php foreach ($cats as $ct): ?><option value="<?= htmlspecialchars($ct) ?>"><?= htmlspecialchars($ct) ?></option><?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal *</span>
                <input type="date" name="entry_date" class="form-control h-9" value="<?= htmlspecialchars(substr($period['to'], 0, 7) === date('Y-m') ? date('Y-m-d') : $period['from']) ?>" required>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Nominal (Rp) *</span>
                <input type="number" name="amount" min="1" step="1000" class="form-control h-9" required>
            </label>
            <label class="block md:col-span-2">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Keterangan</span>
                <input type="text" name="description" class="form-control h-9" placeholder="Contoh: Bandwidth NAP 1 Gbps / Gaji Teknisi">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Area / POP</span>
                <select name="area" class="form-control h-9">
                    <option value="">Umum / Seluruh Area</option>
                    <?php foreach ($areas as $a): ?><option value="<?= htmlspecialchars($a) ?>" <?= $area === $a ? 'selected' : '' ?>><?= htmlspecialchars($a) ?></option><?php endforeach; ?>
                </select>
            </label>
            <div class="flex items-end">
                <button type="submit" class="ui-btn ui-btn-primary h-9 w-full"><i class="fas fa-plus"></i> Simpan Biaya</button>
            </div>
        </form>
    </section>

    <section class="ui-card overflow-hidden">
        <div class="border-b border-solid border-border p-4">
            <h3 class="m-0 text-sm font-bold">Daftar OPEX &amp; HPP Periode <?= htmlspecialchars($period['label']) ?> (Total <?= executive_kpi_rp($pf['opex_entries_total']) ?>)</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="ui-table w-full text-sm">
                <thead><tr><th>Tanggal</th><th>Kelompok</th><th>Kategori &amp; Keterangan</th><th>Area</th><th class="text-right">Nominal</th><th class="text-right">Aksi</th></tr></thead>
                <tbody>
                    <?php if (empty($opex_list)): ?>
                        <tr><td colspan="6" class="py-8 text-center text-xs text-muted-foreground">Belum ada entri OPEX/HPP pada periode ini. (Pengeluaran lama di menu Pengeluaran tetap ikut dihitung otomatis.)</td></tr>
                    <?php else: foreach ($opex_list as $o):
                        $g_cls = $o['cost_group'] === 'HPP' ? 'ui-badge-warning' : ($o['cost_group'] === 'FIXED_OPEX' ? 'ui-badge-muted' : 'ui-badge-danger');
                    ?>
                        <tr>
                            <td class="text-xs tabular-nums"><?= date('d/m/Y', strtotime($o['entry_date'])) ?></td>
                            <td><span class="ui-badge <?= $g_cls ?>"><?= htmlspecialchars($o['cost_group']) ?></span></td>
                            <td>
                                <div class="font-semibold"><?= htmlspecialchars($o['category']) ?></div>
                                <?php if (!empty($o['description'])): ?><div class="text-[11px] text-muted-foreground"><?= htmlspecialchars($o['description']) ?></div><?php endif; ?>
                            </td>
                            <td class="text-xs"><?= htmlspecialchars($o['area'] ?: 'Umum') ?></td>
                            <td class="text-right font-bold tabular-nums"><?= executive_kpi_rp((float)$o['amount']) ?></td>
                            <td class="text-right">
                                <?php if ($is_main_admin): ?>
                                    <form method="POST" action="index.php?page=admin_executive_kpi&action=delete_opex" class="inline" onsubmit="return confirm('Hapus entri biaya ini?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                                        <button type="submit" class="ui-btn ui-btn-xs ui-btn-outline text-danger"><i class="fas fa-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php elseif ($tab === 'cpe'): ?>
    <!-- TAB 4: INVENTARIS CPE / ONT -->
    <section class="ui-card mb-5 p-5">
        <h3 class="m-0 mb-3 text-base font-bold">Tambah Inventaris CPE / ONT (CAC &amp; Depresiasi Per Pelanggan)</h3>
        <form method="POST" action="index.php?page=admin_executive_kpi&action=save_cpe" class="grid grid-cols-1 gap-3 md:grid-cols-4">
            <?= csrf_field() ?>
            <input type="hidden" name="back_tab" value="cpe">
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Model / Tipe ONT *</span>
                <input type="text" name="model" class="form-control h-9" required placeholder="Contoh: ZTE F609 v3">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Brand / Merek</span>
                <input type="text" name="brand" class="form-control h-9" placeholder="ZTE / Huawei / Fiberhome">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Serial Number (SN)</span>
                <input type="text" name="serial_number" class="form-control h-9 font-mono" placeholder="ZTEGC1234567">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Status</span>
                <select name="status" class="form-control h-9">
                    <option value="Terpasang">Terpasang</option>
                    <option value="Stok">Stok</option>
                    <option value="Ditarik">Ditarik</option>
                    <option value="Rusak">Rusak</option>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Harga Beli Unit (Rp) *</span>
                <input type="number" name="unit_cost" min="1" step="1000" class="form-control h-9" required value="250000">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Material Pasang / Dropcore (Rp)</span>
                <input type="number" name="install_material_cost" min="0" step="1000" class="form-control h-9" value="100000">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Pelanggan Terkait</span>
                <select name="customer_id" class="form-control h-9">
                    <option value="0">— Stok / Belum dipasang —</option>
                    <?php foreach ($cust_list as $c): ?><option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['name']) ?> (<?= htmlspecialchars($c['customer_code'] ?: '#' . $c['id']) ?>)</option><?php endforeach; ?>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Area / POP</span>
                <select name="area" class="form-control h-9">
                    <option value="">Umum</option>
                    <?php foreach ($areas as $a): ?><option value="<?= htmlspecialchars($a) ?>" <?= $area === $a ? 'selected' : '' ?>><?= htmlspecialchars($a) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Beli</span>
                <input type="date" name="purchase_date" class="form-control h-9" value="<?= date('Y-m-d') ?>">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Pasang</span>
                <input type="date" name="installed_date" class="form-control h-9" value="<?= date('Y-m-d') ?>">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Umur Ekonomis (Bulan)</span>
                <input type="number" name="useful_life_months" min="1" max="120" class="form-control h-9" value="36">
            </label>
            <div class="flex items-end">
                <button type="submit" class="ui-btn ui-btn-primary h-9 w-full"><i class="fas fa-plus"></i> Simpan CPE</button>
            </div>
        </form>
    </section>

    <section class="ui-card overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-solid border-border p-4">
            <h3 class="m-0 text-sm font-bold">Inventaris CPE/ONT (<?= count($cpe_list) ?> unit)</h3>
            <span class="text-xs text-muted-foreground">CAC Rata-rata: <strong><?= executive_kpi_rp($unit['cac_avg']) ?></strong> &middot; Depresiasi/bln: <strong><?= executive_kpi_rp($pf['dep_cpe_monthly']) ?></strong></span>
        </div>
        <div class="overflow-x-auto">
            <table class="ui-table w-full text-sm">
                <thead><tr><th>Model &amp; SN</th><th>Status</th><th>Pelanggan &amp; Area</th><th class="text-right">Total CAC Unit</th><th class="text-right">Depresiasi/Bln</th><th class="text-right">Aksi</th></tr></thead>
                <tbody>
                    <?php if (empty($cpe_list)): ?>
                        <tr><td colspan="6" class="py-8 text-center text-xs text-muted-foreground">Belum ada data inventaris CPE/ONT.</td></tr>
                    <?php else: foreach ($cpe_list as $cp):
                        $tot = (float)$cp['unit_cost'] + (float)$cp['install_material_cost'];
                        $dm = round($tot / max(1, (int)$cp['useful_life_months']));
                        $s_cls = $cp['status'] === 'Terpasang' ? 'ui-badge-success' : ($cp['status'] === 'Rusak' ? 'ui-badge-danger' : 'ui-badge-muted');
                    ?>
                        <tr>
                            <td>
                                <div class="font-semibold"><?= htmlspecialchars($cp['model']) ?><?= !empty($cp['brand']) ? ' (' . htmlspecialchars($cp['brand']) . ')' : '' ?></div>
                                <div class="text-[11px] font-mono text-muted-foreground"><?= htmlspecialchars($cp['serial_number'] ?: '-') ?></div>
                            </td>
                            <td><span class="ui-badge <?= $s_cls ?>"><?= htmlspecialchars($cp['status']) ?></span></td>
                            <td class="text-xs"><?= htmlspecialchars($cp['customer_name'] ?: '-') ?><?= !empty($cp['area']) ? ' · ' . htmlspecialchars($cp['area']) : '' ?></td>
                            <td class="text-right font-bold tabular-nums"><?= executive_kpi_rp($tot) ?></td>
                            <td class="text-right text-xs tabular-nums text-muted-foreground"><?= executive_kpi_rp($dm) ?></td>
                            <td class="text-right">
                                <?php if ($is_main_admin): ?>
                                    <form method="POST" action="index.php?page=admin_executive_kpi&action=delete_cpe" class="inline" onsubmit="return confirm('Hapus perangkat CPE ini?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$cp['id'] ?>">
                                        <button type="submit" class="ui-btn ui-btn-xs ui-btn-outline text-danger"><i class="fas fa-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

<?php else: ?>
    <!-- TAB 5: PSB, CHURN & PARAMETER BEP -->
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <section class="ui-card p-5">
            <h3 class="m-0 mb-1 text-base font-bold">Kelola Biaya PSB &amp; Status Churn Pelanggan</h3>
            <p class="m-0 mb-3 text-xs text-muted-foreground">Data ini otomatis menghitung <strong>Net Operating Cash Flow</strong> (biaya pasang baru), <strong>Churn Rate</strong>, dan <strong>Net Subscriber Growth</strong>.</p>
            <form method="POST" action="index.php?page=admin_executive_kpi&action=save_churn_psb" class="space-y-3">
                <?= csrf_field() ?>
                <input type="hidden" name="back_tab" value="settings">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Pilih Pelanggan *</span>
                    <select name="customer_id" class="form-control h-9" required>
                        <option value="">— Pilih pelanggan —</option>
                        <?php foreach ($cust_list as $c): ?>
                            <option value="<?= (int)$c['id'] ?>">
                                <?= htmlspecialchars($c['name']) ?> [<?= htmlspecialchars($c['service_status']) ?>] — PSB <?= executive_kpi_rp((float)$c['installation_fee']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Status Layanan</span>
                        <select name="service_status" class="form-control h-9">
                            <option value="Aktif">Aktif</option>
                            <option value="Isolir">Isolir</option>
                            <option value="Putus">Putus (Churn)</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Biaya Pasang / PSB (Rp)</span>
                        <input type="number" name="installation_fee" min="0" step="10000" class="form-control h-9" value="150000">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal Putus (jika Churn)</span>
                        <input type="date" name="churn_date" class="form-control h-9" value="<?= date('Y-m-d') ?>">
                    </label>
                </div>
                <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Update Status &amp; PSB</button>
            </form>
        </section>

        <?php if ($is_main_admin): ?>
        <section id="execParamPanel" class="ui-card p-5">
            <h3 class="m-0 mb-1 text-base font-bold">Parameter BEP &amp; Target Eksekutif</h3>
            <p class="m-0 mb-3 text-xs text-muted-foreground">Biarkan <strong>0</strong> untuk perhitungan otomatis dari tabel CAPEX, OPEX, CPE, aset, dan modal disetor.</p>
            <form method="POST" action="index.php?page=admin_executive_kpi&action=save_params" class="space-y-3">
                <?= csrf_field() ?>
                <input type="hidden" name="back_tab" value="settings">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Biaya Tetap Override / Bln (Rp)</span>
                        <input type="number" name="exec_fixed_cost_override" min="0" step="10000" class="form-control h-9" value="<?= (float)$params['exec_fixed_cost_override'] ?>">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Biaya Variabel Tambahan (%)</span>
                        <input type="number" name="exec_variable_cost_pct" min="0" max="85" step="0.1" class="form-control h-9" value="<?= (float)$params['exec_variable_cost_pct'] ?>">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">CAPEX Tambahan Manual (Rp)</span>
                        <input type="number" name="exec_extra_capex" min="0" step="100000" class="form-control h-9" value="<?= (float)$params['exec_extra_capex'] ?>">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Target Laba Bersih / Bln (Rp)</span>
                        <input type="number" name="exec_profit_target" min="0" step="100000" class="form-control h-9" value="<?= (float)$params['exec_profit_target'] ?>">
                    </label>
                </div>
                <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Simpan Parameter</button>
            </form>
        </section>
        <?php endif; ?>
    </div>
<?php endif; ?>

<script>
function filterAgingTable(bucket) {
    document.querySelectorAll('#arFilterRow [data-ar-btn]').forEach(function (btn) {
        var active = btn.getAttribute('data-ar-btn') === bucket;
        btn.classList.toggle('ui-btn-primary', active);
        btn.classList.toggle('ui-btn-outline', !active);
    });
    document.querySelectorAll('#arTableBody tr[data-ar-bucket]').forEach(function (tr) {
        var b = tr.getAttribute('data-ar-bucket');
        tr.hidden = !(bucket === 'all' || b === bucket);
    });
}
</script>
