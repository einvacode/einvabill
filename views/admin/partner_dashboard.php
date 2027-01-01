<?php
// Dashboard Mitra: per-partner customer count and billing (paid / unpaid) for admin.
if (app_scope_role() !== 'admin') {
    echo "<div class='ui-card p-10 text-center'><h2 class='m-0 text-xl font-bold'>Akses ditolak</h2></div>"; return;
}
$tenant_id = intval($_SESSION['tenant_id'] ?? 1);
$req_action = $_GET['action'] ?? '';

// Handle POST: Save partner BHP & USO settings
if ($req_action === 'save_levy_settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $cid = intval($_POST['customer_id'] ?? 0);
    $pid = intval($_POST['partner_user_id'] ?? 0);
    $period_back = $_POST['period'] ?? date('Y-m');
    $redirect = $_POST['redirect'] ?? 'dashboard';
    $bhp_active = !empty($_POST['bhp_active']) ? 1 : 0;
    $uso_active = !empty($_POST['uso_active']) ? 1 : 0;
    $bhp_rate = max(0.0, min(100.0, floatval(str_replace(',', '.', (string)($_POST['bhp_rate'] ?? 0.5)))));
    $uso_rate = max(0.0, min(100.0, floatval(str_replace(',', '.', (string)($_POST['uso_rate'] ?? 1.25)))));
    $omset_basis = function_exists('partner_levy_normalize_basis') ? partner_levy_normalize_basis($_POST['omset_basis'] ?? 'billed') : 'billed';
    $has_pks_fields = array_key_exists('pks_number', $_POST) || array_key_exists('pks_start_date', $_POST) || array_key_exists('pks_end_date', $_POST);
    $pks_number = trim((string)($_POST['pks_number'] ?? ''));
    $pks_start_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($_POST['pks_start_date'] ?? ''))) ? trim((string)$_POST['pks_start_date']) : '';
    $pks_end_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($_POST['pks_end_date'] ?? ''))) ? trim((string)$_POST['pks_end_date']) : '';

    $saved = false;
    if ($cid > 0) {
        if ($has_pks_fields) {
            $st = $db->prepare("UPDATE customers SET bhp_active=?, uso_active=?, bhp_rate=?, uso_rate=?, omset_basis=?, pks_number=?, pks_start_date=?, pks_end_date=? WHERE id=? AND tenant_id=? AND type='partner'");
            $saved = $st->execute([$bhp_active, $uso_active, $bhp_rate, $uso_rate, $omset_basis, $pks_number, $pks_start_date, $pks_end_date, $cid, $tenant_id]);
        } else {
            $st = $db->prepare("UPDATE customers SET bhp_active=?, uso_active=?, bhp_rate=?, uso_rate=?, omset_basis=? WHERE id=? AND tenant_id=? AND type='partner'");
            $saved = $st->execute([$bhp_active, $uso_active, $bhp_rate, $uso_rate, $omset_basis, $cid, $tenant_id]);
        }
    }
    $qs = $redirect === 'detail'
        ? 'index.php?page=admin_partner_dashboard&action=detail&' . ($pid > 0 ? 'id=' . $pid : 'cid=' . $cid) . '&period=' . urlencode($period_back)
        : 'index.php?page=admin_partner_dashboard&period=' . urlencode($period_back);
    header('Location: ' . $qs . ($saved ? '&msg=levy_saved' : '&msg=levy_err&err=' . urlencode('Data POP mitra belum terhubung.')));
    exit;
}

// Handle POST: Generate / sync accumulated ISP invoice (Bandwidth + BHP + USO)
if ($req_action === 'generate_levy_invoice' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $cid = intval($_POST['customer_id'] ?? 0);
    $pid = intval($_POST['partner_user_id'] ?? 0);
    $levy_period = trim((string)($_POST['period'] ?? date('Y-m')));
    if (!preg_match('/^\d{4}-\d{2}$/', $levy_period)) $levy_period = date('Y-m');
    $due_date = trim((string)($_POST['due_date'] ?? ''));
    $raw_omset = trim((string)($_POST['manual_omset'] ?? ''));
    $manual_omset = ($raw_omset !== '') ? max(0.0, floatval(preg_replace('/[^0-9.]/', '', str_replace(',', '.', $raw_omset)))) : null;
    $redirect = $_POST['redirect'] ?? 'dashboard';

    $res = partner_create_or_sync_isp_invoice($db, $tenant_id, $cid, $levy_period, $due_date !== '' ? $due_date : null, $manual_omset);
    $qs = $redirect === 'detail'
        ? 'index.php?page=admin_partner_dashboard&action=detail&' . ($pid > 0 ? 'id=' . $pid : 'cid=' . $cid) . '&period=' . urlencode($levy_period)
        : 'index.php?page=admin_partner_dashboard&period=' . urlencode($levy_period);
    if (!empty($res['ok'])) {
        header('Location: ' . $qs . '&msg=levy_ok&mode=' . urlencode($res['mode']));
    } else {
        header('Location: ' . $qs . '&msg=levy_err&err=' . urlencode($res['error'] ?? 'Gagal menerbitkan tagihan.'));
    }
    exit;
}

// Helper: cascade-delete partner end-customers (Admin only)
$pd_cascade_delete_customers = function (array $cust_ids) use ($db, $tenant_id): void {
    foreach (array_chunk($cust_ids, 200) as $chunk) {
        $cph = implode(',', array_fill(0, count($chunk), '?'));
        $db->prepare("DELETE FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?)")
           ->execute(array_merge($chunk, [$tenant_id]));
        $db->prepare("DELETE FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?)")
           ->execute(array_merge($chunk, [$tenant_id]));
        $db->prepare("DELETE FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?")
           ->execute(array_merge($chunk, [$tenant_id]));
        $db->prepare("DELETE FROM customers WHERE id IN ($cph) AND tenant_id = ? AND type = 'customer'")
           ->execute(array_merge($chunk, [$tenant_id]));
    }
};

// Handle POST: Delete a single partner end-customer (Main Admin only)
if ($req_action === 'delete_partner_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_SESSION['user_role'] ?? '') !== 'admin') {
        header('Location: index.php?page=admin_partner_dashboard&msg=forbidden_role');
        exit;
    }
    $pid = intval($_POST['partner_user_id'] ?? 0);
    $cid = intval($_POST['customer_id'] ?? 0);
    $period_back = $_POST['period'] ?? date('Y-m');
    $back_url = 'index.php?page=admin_partner_dashboard&action=detail&id=' . $pid . '&period=' . urlencode($period_back);

    $st_chk = $db->prepare("SELECT id, name, customer_code FROM customers WHERE id = ? AND created_by = ? AND tenant_id = ? AND type = 'customer' LIMIT 1");
    $st_chk->execute([$cid, $pid, $tenant_id]);
    $target = $st_chk->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        header('Location: ' . $back_url . '&msg=levy_err&err=' . urlencode('Pelanggan mitra tidak ditemukan.'));
        exit;
    }

    $db->beginTransaction();
    try {
        $pd_cascade_delete_customers([$cid]);
        $db->commit();
        if (function_exists('audit_log')) {
            audit_log($db, 'customer_delete', 'customers', $cid, 'Admin menghapus pelanggan mitra ' . ($target['name'] ?? '-') . ' (' . ($target['customer_code'] ?? '-') . ') beserta tagihan & pembayaran', ['partner_user_id' => $pid]);
        }
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        header('Location: ' . $back_url . '&msg=levy_err&err=' . urlencode('Gagal menghapus pelanggan: ' . $e->getMessage()));
        exit;
    }
    header('Location: ' . $back_url . '&msg=cust_deleted');
    exit;
}

// Handle POST: Bulk delete selected partner end-customers (Main Admin only)
if ($req_action === 'bulk_delete_partner_customers' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_SESSION['user_role'] ?? '') !== 'admin') {
        header('Location: index.php?page=admin_partner_dashboard&msg=forbidden_role');
        exit;
    }
    $pid = intval($_POST['partner_user_id'] ?? 0);
    $period_back = $_POST['period'] ?? date('Y-m');
    $back_url = 'index.php?page=admin_partner_dashboard&action=detail&id=' . $pid . '&period=' . urlencode($period_back);
    $raw_ids = array_values(array_unique(array_filter(array_map('intval', $_POST['ids'] ?? []), fn($v) => $v > 0)));
    if (empty($raw_ids)) {
        header('Location: ' . $back_url);
        exit;
    }

    $ph = implode(',', array_fill(0, count($raw_ids), '?'));
    $st_own = $db->prepare("SELECT id FROM customers WHERE id IN ($ph) AND created_by = ? AND tenant_id = ? AND type = 'customer'");
    $st_own->execute(array_merge($raw_ids, [$pid, $tenant_id]));
    $owned_ids = array_map('intval', $st_own->fetchAll(PDO::FETCH_COLUMN));
    if (empty($owned_ids)) {
        header('Location: ' . $back_url . '&msg=levy_err&err=' . urlencode('Tidak ada pelanggan mitra valid yang dipilih.'));
        exit;
    }

    $db->beginTransaction();
    try {
        $pd_cascade_delete_customers($owned_ids);
        $db->commit();
        if (function_exists('audit_log')) {
            audit_log($db, 'customer_delete', 'customers', null, 'Admin menghapus ' . count($owned_ids) . ' pelanggan mitra terpilih (akun #' . $pid . ') beserta tagihan & pembayaran', ['partner_user_id' => $pid, 'count' => count($owned_ids)]);
        }
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        header('Location: ' . $back_url . '&msg=levy_err&err=' . urlencode('Gagal menghapus pelanggan: ' . $e->getMessage()));
        exit;
    }
    header('Location: ' . $back_url . '&msg=cust_bulk_deleted&count=' . count($owned_ids));
    exit;
}

// Handle POST: Delete ALL end-customers of one partner (Main Admin only, requires typing HAPUS)
if ($req_action === 'delete_all_partner_customers' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_SESSION['user_role'] ?? '') !== 'admin') {
        header('Location: index.php?page=admin_partner_dashboard&msg=forbidden_role');
        exit;
    }
    $pid = intval($_POST['partner_user_id'] ?? 0);
    $period_back = $_POST['period'] ?? date('Y-m');
    $back_url = 'index.php?page=admin_partner_dashboard&action=detail&id=' . $pid . '&period=' . urlencode($period_back);
    if (strtoupper(trim((string)($_POST['confirm_text'] ?? ''))) !== 'HAPUS') {
        header('Location: ' . $back_url . '&msg=confirm_failed');
        exit;
    }

    $st_all = $db->prepare("SELECT id FROM customers WHERE created_by = ? AND tenant_id = ? AND type = 'customer'");
    $st_all->execute([$pid, $tenant_id]);
    $owned_ids = array_map('intval', $st_all->fetchAll(PDO::FETCH_COLUMN));
    if (empty($owned_ids)) {
        header('Location: ' . $back_url);
        exit;
    }

    $db->beginTransaction();
    try {
        $pd_cascade_delete_customers($owned_ids);
        $db->commit();
        if (function_exists('audit_log')) {
            audit_log($db, 'customer_delete', 'customers', null, 'Admin menghapus seluruh pelanggan mitra (akun #' . $pid . ', total ' . count($owned_ids) . ' pelanggan) beserta tagihan & pembayaran', ['partner_user_id' => $pid, 'count' => count($owned_ids)]);
        }
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        header('Location: ' . $back_url . '&msg=levy_err&err=' . urlencode('Gagal menghapus semua pelanggan: ' . $e->getMessage()));
        exit;
    }
    header('Location: ' . $back_url . '&msg=cust_all_deleted&count=' . count($owned_ids));
    exit;
}

// Period: a month (YYYY-MM, matched against invoice due dates) or 'all'.
$period = $_GET['period'] ?? date('Y-m');
if ($period !== 'all' && !preg_match('/^\d{4}-\d{2}$/', $period)) $period = date('Y-m');
$period_sql = $period === 'all' ? '' : " AND strftime('%Y-%m', i.due_date) = :period";
$bulan_id = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$month_label = function (string $ym) use ($bulan_id): string { return $bulan_id[(int)substr($ym, 5, 2)] . ' ' . substr($ym, 0, 4); };
$period_label = $period === 'all' ? 'semua periode' : 'jatuh tempo ' . $month_label($period);

// A "mitra" is a POP customer record (type 'partner'), the same thing the main
// dashboard counts. Its login account (users.role = 'partner') is optional:
// only accounts can register their own customers in the system. Accounts not
// linked to any POP record are listed too so nothing is hidden.
$partners = $db->prepare("SELECT c.id AS customer_id, c.name AS pop_name, c.customer_code AS pop_code, c.address AS pop_address,
        c.monthly_fee AS pop_fee, c.package_name AS pop_package, c.billing_date AS pop_billing_date,
        c.bhp_active, c.uso_active, c.bhp_rate, c.uso_rate, c.omset_basis,
        c.pks_number, c.pks_start_date, c.pks_end_date,
        u.id AS id, u.name AS name
    FROM customers c LEFT JOIN users u ON u.customer_id = c.id AND u.role = 'partner' AND u.tenant_id = :t
    WHERE c.type = 'partner' AND c.tenant_id = :t
    UNION ALL
    SELECT NULL, NULL, NULL, NULL, 0, NULL, NULL, 0, 0, 0.5, 1.25, 'billed', NULL, NULL, NULL, u.id, u.name FROM users u
    WHERE u.role = 'partner' AND u.tenant_id = :t
      AND (u.customer_id IS NULL OR u.customer_id NOT IN (SELECT id FROM customers WHERE type = 'partner' AND tenant_id = :t))
    ORDER BY 2, 17");
$partners->execute([':t' => $tenant_id]);
$partners = $partners->fetchAll(PDO::FETCH_ASSOC);

// Invoices of the partner's own customers (what the partner collects, accounting for partial payments).
$q_cust_inv = $db->prepare("SELECT
        COALESCE(SUM(CASE WHEN i.status = 'Lunas' THEN i.amount - COALESCE(i.discount,0) ELSE COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0) END), 0) AS paid_amt,
        SUM(CASE WHEN i.status = 'Lunas' THEN 1 ELSE 0 END) AS paid_n,
        COALESCE(SUM(CASE WHEN i.status <> 'Lunas' THEN MAX(0, (i.amount - COALESCE(i.discount,0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)) ELSE 0 END), 0) AS unpaid_amt,
        SUM(CASE WHEN i.status <> 'Lunas' THEN 1 ELSE 0 END) AS unpaid_n,
        COUNT(DISTINCT CASE WHEN i.status <> 'Lunas' THEN i.customer_id END) AS unpaid_cust
    FROM invoices i JOIN customers c ON c.id = i.customer_id
    WHERE c.created_by = :uid AND c.tenant_id = :tenant $period_sql" . exclude_external_invoices_sql('i', 'c'));

// Collective invoices billed to the partner itself (what the partner owes the company, accounting for partial payments).
$q_pop_inv = $db->prepare("SELECT
        COALESCE(SUM(CASE WHEN i.status = 'Lunas' THEN i.amount - COALESCE(i.discount,0) ELSE COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0) END), 0) AS paid_amt,
        COALESCE(SUM(CASE WHEN i.status <> 'Lunas' THEN MAX(0, (i.amount - COALESCE(i.discount,0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)) ELSE 0 END), 0) AS unpaid_amt,
        SUM(CASE WHEN i.status <> 'Lunas' THEN 1 ELSE 0 END) AS unpaid_n
    FROM invoices i WHERE i.customer_id = :cid AND i.tenant_id = :tenant $period_sql" . exclude_external_invoices_sql('i', ''));

$q_cust = $db->prepare("SELECT COUNT(*) AS total,
        SUM(CASE WHEN strftime('%Y-%m', registration_date) = :month THEN 1 ELSE 0 END) AS new_n,
        COALESCE(SUM(monthly_fee), 0) AS mrr
    FROM customers WHERE created_by = :uid AND tenant_id = :tenant AND type = 'customer'");

$rows = [];
$tot = ['partners' => count(array_filter($partners, fn($p) => !empty($p['customer_id']))), 'orphans' => count(array_filter($partners, fn($p) => empty($p['customer_id']))), 'accounts' => count(array_filter($partners, fn($p) => !empty($p['id']) && !empty($p['customer_id']))), 'customers' => 0, 'paid' => 0, 'unpaid' => 0, 'pop_paid' => 0, 'pop_unpaid' => 0, 'bw_total' => 0, 'levy_total' => 0, 'acc_total' => 0];
foreach ($partners as $p) {
    $cust = ['total' => 0, 'new_n' => 0, 'mrr' => 0];
    $ci = ['paid_amt' => 0, 'paid_n' => 0, 'unpaid_amt' => 0, 'unpaid_n' => 0, 'unpaid_cust' => 0];
    if (!empty($p['id'])) {
        $q_cust->execute([':uid' => $p['id'], ':tenant' => $tenant_id, ':month' => $period === 'all' ? date('Y-m') : $period]);
        $cust = $q_cust->fetch(PDO::FETCH_ASSOC) ?: $cust;

        $params = [':uid' => $p['id'], ':tenant' => $tenant_id];
        if ($period !== 'all') $params[':period'] = $period;
        $q_cust_inv->execute($params);
        $ci = $q_cust_inv->fetch(PDO::FETCH_ASSOC) ?: $ci;
    }

    $pi = ['paid_amt' => 0, 'unpaid_amt' => 0, 'unpaid_n' => 0];
    if (!empty($p['customer_id'])) {
        $params = [':cid' => $p['customer_id'], ':tenant' => $tenant_id];
        if ($period !== 'all') $params[':period'] = $period;
        $q_pop_inv->execute($params);
        $pi = $q_pop_inv->fetch(PDO::FETCH_ASSOC) ?: $pi;
    }

    $billed = $ci['paid_amt'] + $ci['unpaid_amt'];
    $levy = function_exists('partner_levy_calculate')
        ? partner_levy_calculate($db, $tenant_id, $p, (int)($p['id'] ?? 0), $period, null, [
            'paid' => (float)$ci['paid_amt'],
            'unpaid' => (float)$ci['unpaid_amt'],
            'billed' => (float)$billed,
            'mrr' => (float)$cust['mrr'],
        ])
        : ['bandwidth_fee' => (float)($p['pop_fee'] ?? 0), 'bhp_active' => 0, 'uso_active' => 0, 'bhp_rate' => 0.5, 'uso_rate' => 1.25, 'bhp_amount' => 0, 'uso_amount' => 0, 'levy_total' => 0, 'grand_total' => (float)($p['pop_fee'] ?? 0), 'omset' => 0];

    $rows[] = array_merge($p, [
        'cust_total' => (int)$cust['total'], 'cust_new' => (int)$cust['new_n'], 'mrr' => (float)$cust['mrr'],
        'paid_amt' => (float)$ci['paid_amt'], 'paid_n' => (int)$ci['paid_n'],
        'unpaid_amt' => (float)$ci['unpaid_amt'], 'unpaid_n' => (int)$ci['unpaid_n'], 'unpaid_cust' => (int)$ci['unpaid_cust'],
        'rate' => $billed > 0 ? round($ci['paid_amt'] / $billed * 100) : null,
        'pop_paid' => (float)$pi['paid_amt'], 'pop_unpaid' => (float)$pi['unpaid_amt'], 'pop_unpaid_n' => (int)$pi['unpaid_n'],
        'levy' => $levy,
    ]);
    $tot['customers'] += (int)$cust['total'];
    $tot['paid'] += (float)$ci['paid_amt'];
    $tot['unpaid'] += (float)$ci['unpaid_amt'];
    $tot['pop_paid'] += (float)$pi['paid_amt'];
    $tot['pop_unpaid'] += (float)$pi['unpaid_amt'];
    $tot['bw_total'] += (float)$levy['bandwidth_fee'];
    $tot['levy_total'] += (float)$levy['levy_total'];
    $tot['acc_total'] += (float)$levy['grand_total'];
}
usort($rows, fn($a, $b) => [$b['unpaid_amt'], $b['cust_total']] <=> [$a['unpaid_amt'], $a['cust_total']]);

$tot_billed = $tot['paid'] + $tot['unpaid'];
$tot_rate = $tot_billed > 0 ? round($tot['paid'] / $tot_billed * 100) : null;
if (!function_exists('rp')) { function rp($n): string { return 'Rp ' . number_format((float)($n ?: 0), 0, ',', '.'); } }

// Month options: last 12 months plus any month that has partner invoices.
$months = [];
for ($i = 0; $i < 12; $i++) $months[] = date('Y-m', strtotime("first day of -$i month"));
$months = array_values(array_unique($months));

if (($_GET['action'] ?? '') === 'detail') { require __DIR__ . '/partner_detail.php'; return; }
?>

<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="m-0 text-xl font-bold sm:text-2xl">Dashboard mitra</h2>
            <p class="m-0 mt-1 text-sm text-muted-foreground">Jumlah pelanggan dan tagihan setiap mitra, <?= htmlspecialchars($period_label) ?>.</p>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <a href="index.php?page=admin_lko_report" class="ui-btn ui-btn-outline h-10"><i class="fas fa-landmark"></i> Laporan LKO Komdigi</a>
            <form method="get" class="flex items-end gap-2">
                <input type="hidden" name="page" value="admin_partner_dashboard">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Periode</span>
                    <select name="period" class="form-control h-10 w-[200px]" onchange="this.form.submit()">
                        <option value="all" <?= $period === 'all' ? 'selected' : '' ?>>Semua periode</option>
                        <?php foreach ($months as $m): ?>
                            <option value="<?= $m ?>" <?= $period === $m ? 'selected' : '' ?>><?= $month_label($m) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </form>
        </div>
    </div>

    <?php $pd_msg = $_GET['msg'] ?? ''; ?>
    <?php if ($pd_msg === 'levy_saved'): ?>
        <div class="ui-card mb-4 p-4 text-sm"><span class="font-semibold text-signal">Tersimpan.</span> Pengaturan BHP &amp; USO mitra berhasil diperbarui.</div>
    <?php elseif ($pd_msg === 'levy_ok'): ?>
        <div class="ui-card mb-4 p-4 text-sm"><span class="font-semibold text-signal">Berhasil.</span> Tagihan akumulasi mitra (Komitmen Bandwidth + BHP/USO) telah <?= (($_GET['mode'] ?? '') === 'updated') ? 'diperbarui' : 'diterbitkan' ?>.</div>
    <?php elseif ($pd_msg === 'levy_err'): ?>
        <div class="ui-card mb-4 border-danger/40 p-4 text-sm"><span class="font-semibold text-danger">Gagal.</span> <?= htmlspecialchars($_GET['err'] ?? 'Terjadi kesalahan saat memproses tagihan mitra.') ?></div>
    <?php endif; ?>

    <div class="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="ui-card p-4 sm:p-5">
            <div class="text-xs font-medium text-muted-foreground">Total mitra</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= number_format($tot['partners']) ?></div>
            <div class="text-xs text-muted-foreground"><?= number_format($tot['accounts']) ?> punya akun &middot; <?= number_format($tot['customers']) ?> pelanggan tercatat<?= $tot['orphans'] > 0 ? ' &middot; ' . number_format($tot['orphans']) . ' akun belum terhubung ke POP' : '' ?></div>
        </div>
        <div class="ui-card p-4 sm:p-5">
            <div class="text-xs font-medium text-muted-foreground">Sudah bayar (omset pelanggan)</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal"><?= rp($tot['paid']) ?></div>
            <div class="text-xs text-muted-foreground"><?= $tot_rate === null ? 'Belum ada tagihan' : 'Tingkat tagih ' . $tot_rate . '%' ?></div>
        </div>
        <div class="ui-card p-4 sm:p-5">
            <div class="text-xs font-medium text-muted-foreground">Belum bayar (pelanggan mitra)</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums text-danger"><?= rp($tot['unpaid']) ?></div>
            <div class="text-xs text-muted-foreground">Piutang yang masih ditagih mitra</div>
        </div>
        <div class="ui-card p-4 sm:p-5">
            <div class="text-xs font-medium text-muted-foreground">Akumulasi kewajiban ke ISP</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums text-primary"><?= rp($tot['acc_total']) ?></div>
            <div class="text-xs text-muted-foreground">BW <?= rp($tot['bw_total']) ?> + BHP/USO <?= rp($tot['levy_total']) ?></div>
        </div>
    </div>

    <section class="ui-card overflow-hidden">
        <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
            <h3 class="m-0 text-[15px] font-bold">Rincian per mitra</h3>
            <p class="m-0 text-xs text-muted-foreground">Menampilkan omset pelanggan, estimasi BHP &amp; USO, serta akumulasi komitmen bandwidth ke ISP.</p>
        </div>
        <?php if (empty($rows)): ?>
            <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada data mitra. Tambahkan lewat menu Kemitraan (B2B).</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm">
                <thead>
                    <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                        <th class="min-w-[200px] px-4 py-2.5 font-semibold sm:px-5">Mitra</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Pelanggan</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Sudah bayar</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Belum bayar</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Tingkat tagih</th>
                        <th class="px-3 py-2.5 text-right font-semibold">BHP &amp; USO (Omset)</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Akumulasi ke ISP</th>
                        <th class="px-4 py-2.5 text-right font-semibold sm:px-5">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): $lv = $r['levy']; ?>
                    <tr class="border-t border-solid border-border">
                        <td class="px-4 py-3 align-top sm:px-5">
                            <div class="font-semibold"><?= htmlspecialchars($r['pop_name'] ?: $r['name']) ?></div>
                            <div class="text-xs text-muted-foreground"><?= !empty($r['pop_code']) ? htmlspecialchars($r['pop_code']) . ' &middot; ' : '' ?><?= !empty($r['id']) ? ($r['pop_name'] ? 'akun ' . htmlspecialchars($r['name']) : 'Akun belum terhubung ke data POP') : 'Belum punya akun mitra' ?></div>
                            <?php if (!empty($r['customer_id']) && function_exists('partner_pks_status')):
                                $pks_st = partner_pks_status($r['pks_number'] ?? '', $r['pks_start_date'] ?? '', $r['pks_end_date'] ?? '');
                            ?>
                                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                    <span class="ui-badge <?= $pks_st['badge'] ?>"><?= htmlspecialchars($pks_st['label']) ?></span>
                                    <?php if (!empty($r['pks_number'])): ?><span class="text-[11px] text-muted-foreground"><?= htmlspecialchars($r['pks_number']) ?></span><?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap">
                            <div class="font-semibold"><?= number_format($r['cust_total']) ?></div>
                            <div class="text-xs text-muted-foreground"><?= $r['cust_new'] > 0 ? '+' . $r['cust_new'] . ' baru' : ($r['cust_total'] > 0 ? 'Est. ' . rp($r['mrr']) . '/bln' : 'Belum ada pelanggan') ?></div>
                        </td>
                        <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap">
                            <div class="font-semibold text-signal"><?= rp($r['paid_amt']) ?></div>
                            <div class="text-xs text-muted-foreground"><?= number_format($r['paid_n']) ?> tagihan</div>
                        </td>
                        <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap">
                            <div class="font-semibold <?= $r['unpaid_amt'] > 0 ? 'text-danger' : '' ?>"><?= rp($r['unpaid_amt']) ?></div>
                            <div class="text-xs text-muted-foreground"><?= $r['unpaid_n'] > 0 ? number_format($r['unpaid_n']) . ' tagihan, ' . number_format($r['unpaid_cust']) . ' pelanggan' : 'Tidak ada tunggakan' ?></div>
                        </td>
                        <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap">
                            <?php if ($r['rate'] === null): ?>
                                <span class="text-muted-foreground">-</span>
                            <?php else: ?>
                                <span class="ui-badge <?= $r['rate'] >= 90 ? 'ui-badge-signal' : ($r['rate'] >= 60 ? 'ui-badge-accent' : 'ui-badge-danger') ?>"><?= $r['rate'] ?>%</span>
                            <?php endif; ?>
                        </td>
                        <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap">
                            <?php if (empty($lv['bhp_active']) && empty($lv['uso_active'])): ?>
                                <span class="text-xs text-muted-foreground">Nonaktif</span>
                            <?php else: ?>
                                <div class="font-semibold text-accent-ink"><?= rp($lv['levy_total']) ?></div>
                                <div class="text-[11px] text-muted-foreground">
                                    <?= $lv['bhp_active'] ? 'BHP ' . partner_levy_fmt_rate($lv['bhp_rate']) . '%' : '' ?><?= ($lv['bhp_active'] && $lv['uso_active']) ? ' + ' : '' ?><?= $lv['uso_active'] ? 'USO ' . partner_levy_fmt_rate($lv['uso_rate']) . '%' : '' ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap">
                            <?php if (empty($r['customer_id'])): ?>
                                <span class="text-xs text-muted-foreground">Belum ada POP</span>
                            <?php else: ?>
                                <div class="font-bold text-primary"><?= rp($lv['grand_total']) ?></div>
                                <div class="text-[11px] text-muted-foreground">BW <?= rp($lv['bandwidth_fee']) ?><?= $lv['levy_total'] > 0 ? ' + Pung. ' . rp($lv['levy_total']) : '' ?></div>
                                <?php if (($r['pop_paid'] + $r['pop_unpaid']) > 0): ?>
                                    <div class="text-[11px] <?= $r['pop_unpaid'] > 0 ? 'text-danger' : 'text-signal' ?>">Tagihan: <?= $r['pop_unpaid'] > 0 ? 'Belum ' . rp($r['pop_unpaid']) : 'Lunas' ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3 align-top sm:px-5">
                            <div class="flex flex-wrap justify-end gap-1.5">
                                <a class="ui-btn ui-btn-sm ui-btn-primary" href="index.php?page=admin_partner_dashboard&action=detail&<?= !empty($r['id']) ? 'id=' . intval($r['id']) : 'cid=' . intval($r['customer_id']) ?>&period=<?= urlencode($period) ?>" title="Detail pelanggan mitra"><i class="fas fa-eye"></i><span class="hidden sm:inline">Detail</span></a>
                                <?php if (!empty($r['customer_id']) && $period !== 'all'): ?>
                                    <form method="POST" action="index.php?page=admin_partner_dashboard&action=generate_levy_invoice" class="inline" onsubmit="return confirm('Terbitkan atau perbarui tagihan akumulasi ISP (<?= rp($lv['grand_total']) ?>) untuk <?= htmlspecialchars(addslashes($r['pop_name'] ?: $r['name'])) ?> periode <?= htmlspecialchars($period) ?>?')">
<?= csrf_field() ?>
                                        <input type="hidden" name="customer_id" value="<?= intval($r['customer_id']) ?>">
                                        <input type="hidden" name="partner_user_id" value="<?= intval($r['id'] ?? 0) ?>">
                                        <input type="hidden" name="period" value="<?= htmlspecialchars($period) ?>">
                                        <input type="hidden" name="redirect" value="dashboard">
                                        <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline" title="Terbitkan / update tagihan akumulasi ISP"><i class="fas fa-file-invoice-dollar"></i><span class="hidden sm:inline">Terbitkan</span></button>
                                    </form>
                                <?php endif; ?>
                                <?php if (!empty($r['customer_id'])): ?>
                                    <a class="ui-btn ui-btn-sm ui-btn-outline" href="index.php?page=admin_customers&action=details&id=<?= intval($r['customer_id']) ?>" title="Tagihan kolektif mitra"><i class="fas fa-handshake"></i></a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="border-t border-solid border-border bg-muted text-sm font-semibold">
                        <td class="px-4 py-3 sm:px-5">Total</td>
                        <td class="px-3 py-3 text-right tabular-nums"><?= number_format($tot['customers']) ?></td>
                        <td class="px-3 py-3 text-right tabular-nums text-signal"><?= rp($tot['paid']) ?></td>
                        <td class="px-3 py-3 text-right tabular-nums <?= $tot['unpaid'] > 0 ? 'text-danger' : '' ?>"><?= rp($tot['unpaid']) ?></td>
                        <td class="px-3 py-3 text-right tabular-nums"><?= $tot_rate === null ? '-' : $tot_rate . '%' ?></td>
                        <td class="px-3 py-3 text-right tabular-nums text-accent-ink"><?= rp($tot['levy_total']) ?></td>
                        <td class="px-3 py-3 text-right tabular-nums text-primary"><?= rp($tot['acc_total']) ?></td>
                        <td class="px-4 py-3 sm:px-5"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
