<?php
// Detail of one partner for admin: its customers with billing status for the
// chosen period, plus the collective invoices billed to the partner.
// Included from partner_dashboard.php (which already validated admin role,
// $tenant_id, $period, $period_sql, $month_label, $period_label, $months, rp()).
// Addressed either by account (id = users.id) or by POP record (cid = customers.id).
$pid = intval($_GET['id'] ?? 0);
$cid = intval($_GET['cid'] ?? 0);
if ($pid > 0) {
    $st = $db->prepare("SELECT u.id, u.name, u.username, u.customer_id, c.name AS pop_name, c.customer_code AS pop_code, c.contact AS pop_contact, c.address AS pop_address, c.monthly_fee AS pop_fee, c.package_name AS pop_package, c.billing_date AS pop_billing_date, c.bhp_active, c.uso_active, c.bhp_rate, c.uso_rate, c.omset_basis, c.pks_number, c.pks_start_date, c.pks_end_date
        FROM users u LEFT JOIN customers c ON c.id = u.customer_id WHERE u.id = ? AND u.role = 'partner' AND u.tenant_id = ?");
    $st->execute([$pid, $tenant_id]);
} else {
    $st = $db->prepare("SELECT u.id, COALESCE(u.name, c.name) AS name, u.username, c.id AS customer_id, c.name AS pop_name, c.customer_code AS pop_code, c.contact AS pop_contact, c.address AS pop_address, c.monthly_fee AS pop_fee, c.package_name AS pop_package, c.billing_date AS pop_billing_date, c.bhp_active, c.uso_active, c.bhp_rate, c.uso_rate, c.omset_basis, c.pks_number, c.pks_start_date, c.pks_end_date
        FROM customers c LEFT JOIN users u ON u.customer_id = c.id AND u.role = 'partner' AND u.tenant_id = ?
        WHERE c.id = ? AND c.type = 'partner' AND c.tenant_id = ?");
    $st->execute([$tenant_id, $cid, $tenant_id]);
}
$partner = $st->fetch(PDO::FETCH_ASSOC);
if (!$partner) { echo "<div class='ui-card p-5 text-sm text-muted-foreground'>Mitra tidak ditemukan.</div>"; return; }
$pid = intval($partner['id'] ?? 0);
$has_account = $pid > 0;
$detail_url = 'index.php?page=admin_partner_dashboard&action=detail&' . ($has_account ? 'id=' . $pid : 'cid=' . intval($partner['customer_id']));

$search = trim((string)($_GET['search'] ?? ''));
$status_filter = in_array($_GET['status'] ?? '', ['lunas', 'belum', 'none']) ? $_GET['status'] : '';

// Customers of the partner with their invoices in the period (aggregated per customer, net of partial payments).
$sql = "SELECT c.id, c.name, c.customer_code, c.package_name, c.monthly_fee, c.contact, c.area, c.registration_date,
        COUNT(i.id) AS inv_n,
        COALESCE(SUM(CASE WHEN i.status = 'Lunas' THEN i.amount - COALESCE(i.discount,0) ELSE COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0) END), 0) AS paid_amt,
        COALESCE(SUM(CASE WHEN i.status <> 'Lunas' THEN MAX(0, (i.amount - COALESCE(i.discount,0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)) ELSE 0 END), 0) AS unpaid_amt,
        SUM(CASE WHEN i.status <> 'Lunas' THEN 1 ELSE 0 END) AS unpaid_n,
        MAX((SELECT MAX(p.payment_date) FROM payments p WHERE p.invoice_id = i.id)) AS last_paid,
        MIN(CASE WHEN i.status <> 'Lunas' THEN i.due_date END) AS oldest_due,
        (SELECT COALESCE(SUM(MAX(0, (x.amount - COALESCE(x.discount,0)) - COALESCE((SELECT SUM(p2.amount) FROM payments p2 WHERE p2.invoice_id = x.id), 0))), 0) FROM invoices x WHERE x.customer_id = c.id AND x.status <> 'Lunas'" . exclude_external_invoices_sql('x', '') . ") AS arrears_all
    FROM customers c
    LEFT JOIN invoices i ON i.customer_id = c.id AND i.tenant_id = :tenant $period_sql" . exclude_external_invoices_sql('i', '') . "
    WHERE c.created_by = :uid AND c.tenant_id = :tenant AND c.type = 'customer'";
$params = [':uid' => $pid, ':tenant' => $tenant_id];
if ($period !== 'all') $params[':period'] = $period;
if ($search !== '') { $sql .= " AND (c.name LIKE :q OR c.customer_code LIKE :q OR c.contact LIKE :q)"; $params[':q'] = '%' . $search . '%'; }
$sql .= " GROUP BY c.id ORDER BY unpaid_amt DESC, c.name ASC";
$customers = [];
if ($has_account) { $st = $db->prepare($sql); $st->execute($params); $customers = $st->fetchAll(PDO::FETCH_ASSOC); }

foreach ($customers as &$c) {
    $c['state'] = $c['unpaid_n'] > 0 ? 'belum' : ($c['paid_amt'] > 0 ? 'lunas' : 'none');
}
unset($c);
$all_customers = $customers;
if ($status_filter) $customers = array_values(array_filter($customers, fn($c) => $c['state'] === $status_filter));

$sum = ['n' => count($all_customers), 'paid' => 0, 'unpaid' => 0, 'lunas_n' => 0, 'belum_n' => 0, 'none_n' => 0, 'mrr' => 0, 'arrears' => 0];
foreach ($all_customers as $c) {
    $sum['paid'] += $c['paid_amt']; $sum['unpaid'] += $c['unpaid_amt']; $sum['mrr'] += (float)$c['monthly_fee']; $sum['arrears'] += $c['arrears_all'];
    $sum[$c['state'] . '_n']++;
}
$billed = $sum['paid'] + $sum['unpaid'];
$rate = $billed > 0 ? round($sum['paid'] / $billed * 100) : null;

// Collective invoices billed to the partner in the period.
$pop_invoices = [];
if (!empty($partner['customer_id'])) {
    $sql = "SELECT i.id, i.amount, COALESCE(i.discount,0) AS discount, i.due_date, i.status, i.created_at,
            COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0) AS paid_amt,
            (SELECT MAX(p.payment_date) FROM payments p WHERE p.invoice_id = i.id) AS paid_at
        FROM invoices i WHERE i.customer_id = :cid AND i.tenant_id = :tenant $period_sql" . exclude_external_invoices_sql('i', '') . " ORDER BY i.due_date DESC LIMIT 24";
    $params = [':cid' => $partner['customer_id'], ':tenant' => $tenant_id];
    if ($period !== 'all') $params[':period'] = $period;
    $st = $db->prepare($sql); $st->execute($params);
    $pop_invoices = $st->fetchAll(PDO::FETCH_ASSOC);
}
$pop_unpaid = array_sum(array_map(fn($i) => $i['status'] !== 'Lunas' ? max(0, ($i['amount'] - $i['discount']) - ($i['paid_amt'] ?? 0)) : 0, $pop_invoices));
$pop_paid = array_sum(array_map(fn($i) => $i['status'] === 'Lunas' ? ($i['amount'] - $i['discount']) : ($i['paid_amt'] ?? 0), $pop_invoices));

$base_url = 'index.php?page=admin_partner_dashboard&action=detail&id=' . $pid;
$fmt_date = fn($d) => $d ? date('d/m/Y', strtotime($d)) : '-';
$pop_items_map = function_exists('partner_invoice_items_map')
    ? partner_invoice_items_map($db, array_column($pop_invoices, 'id'))
    : [];
$levy_calc = function_exists('partner_levy_calculate')
    ? partner_levy_calculate($db, $tenant_id, $partner, $pid, $period, null, [
        'paid' => (float)$sum['paid'],
        'unpaid' => (float)$sum['unpaid'],
        'billed' => (float)$billed,
        'mrr' => (float)$sum['mrr'],
    ])
    : null;
$pd_msg = $_GET['msg'] ?? '';
$levy_due_default = '';
if ($period !== 'all' && !empty($partner['customer_id'])) {
    $ld = (int)date('t', strtotime($period . '-01'));
    $bd = min(max(1, (int)($partner['pop_billing_date'] ?: 10)), $ld);
    $levy_due_default = $period . '-' . str_pad((string)$bd, 2, '0', STR_PAD_LEFT);
}
$pks_info = function_exists('partner_pks_status')
    ? partner_pks_status($partner['pks_number'] ?? '', $partner['pks_start_date'] ?? '', $partner['pks_end_date'] ?? '')
    : ['code' => 'none', 'label' => 'Belum ada PKS', 'badge' => 'ui-badge-muted', 'days_left' => null, 'period_text' => '-'];
?>

<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <a href="index.php?page=admin_partner_dashboard&period=<?= urlencode($period) ?>" class="ui-btn ui-btn-sm ui-btn-outline mb-3"><i class="fas fa-arrow-left"></i> Dashboard mitra</a>
            <h2 class="m-0 text-xl font-bold sm:text-2xl"><?= htmlspecialchars($partner['name']) ?></h2>
            <p class="m-0 mt-1 text-sm text-muted-foreground">
                <?= htmlspecialchars($partner['pop_name'] ?: 'Belum terhubung ke data POP') ?><?= !empty($partner['pop_code']) ? ' &middot; ' . htmlspecialchars($partner['pop_code']) : '' ?><?= !empty($partner['pop_contact']) ? ' &middot; ' . htmlspecialchars($partner['pop_contact']) : '' ?>
                &middot; <?= $has_account ? 'akun <span class="font-medium text-foreground">' . htmlspecialchars($partner['username']) . '</span>' : '<span class="text-accent-ink">belum punya akun mitra</span>' ?>
            </p>
            <?php if (!empty($partner['customer_id'])):
                $latest_pks_doc = function_exists('pks_find_latest_for_partner')
                    ? pks_find_latest_for_partner($db, $tenant_id, (int)$partner['customer_id'])
                    : null;
            ?>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                    <span class="ui-badge <?= $pks_info['badge'] ?>"><?= htmlspecialchars($pks_info['label']) ?></span>
                    <span class="font-medium text-foreground">No. PKS: <?= htmlspecialchars($partner['pks_number'] ?: '-') ?></span>
                    <span class="text-muted-foreground">(<?= htmlspecialchars($pks_info['period_text']) ?>)</span>
                    <?php if ($latest_pks_doc): ?>
                        <a href="index.php?page=pks_print&id=<?= (int)$latest_pks_doc['id'] ?>" target="_blank" rel="noopener" class="ui-btn ui-btn-xs ui-btn-outline"><i class="fas fa-print"></i> Cetak PKS</a>
                    <?php endif; ?>
                    <a href="index.php?page=admin_pks&partner_id=<?= (int)$partner['customer_id'] ?>" class="ui-btn ui-btn-xs ui-btn-outline"><i class="fas fa-file-signature"></i> <?= $latest_pks_doc ? 'Kelola PKS' : 'Buat PKS' ?></a>
                </div>
            <?php endif; ?>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <?php if (!empty($partner['customer_id'])): ?>
                <a class="ui-btn ui-btn-outline" href="index.php?page=admin_customers&action=details&id=<?= intval($partner['customer_id']) ?>"><i class="fas fa-handshake"></i> Tagihan kolektif</a>
            <?php endif; ?>
            <?php if (($_SESSION['user_role'] ?? '') === 'admin' && $has_account): ?>
                <a class="ui-btn ui-btn-outline" href="index.php?page=partner_backup&partner_id=<?= $pid ?>"><i class="fas fa-shield-alt"></i> Backup &amp; Restore</a>
            <?php endif; ?>
            <form method="get" class="block">
                <input type="hidden" name="page" value="admin_partner_dashboard">
                <input type="hidden" name="action" value="detail">
                <input type="hidden" name="<?= $has_account ? 'id' : 'cid' ?>" value="<?= $has_account ? $pid : intval($partner['customer_id']) ?>">
                <?php if ($search !== ''): ?><input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>"><?php endif; ?>
                <?php if ($status_filter): ?><input type="hidden" name="status" value="<?= $status_filter ?>"><?php endif; ?>
                <select name="period" class="form-control h-10 w-full sm:w-[200px]" onchange="this.form.submit()" aria-label="Periode">
                    <option value="all" <?= $period === 'all' ? 'selected' : '' ?>>Semua periode</option>
                    <?php foreach ($months as $m): ?>
                        <option value="<?= $m ?>" <?= $period === $m ? 'selected' : '' ?>><?= $month_label($m) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <?php if ($pd_msg === 'levy_saved'): ?>
        <div class="ui-card mb-4 p-4 text-sm"><span class="font-semibold text-signal">Tersimpan.</span> Pengaturan BHP &amp; USO mitra berhasil diperbarui.</div>
    <?php elseif ($pd_msg === 'levy_ok'): ?>
        <div class="ui-card mb-4 p-4 text-sm"><span class="font-semibold text-signal">Berhasil.</span> Tagihan akumulasi mitra (Bandwidth + BHP/USO) telah <?= (($_GET['mode'] ?? '') === 'updated') ? 'diperbarui' : 'diterbitkan' ?>.</div>
    <?php elseif ($pd_msg === 'cust_deleted'): ?>
        <div class="ui-card mb-4 p-4 text-sm"><span class="font-semibold text-signal">Terhapus.</span> Pelanggan mitra beserta tagihan &amp; pembayarannya berhasil dihapus.</div>
    <?php elseif ($pd_msg === 'cust_bulk_deleted'): ?>
        <div class="ui-card mb-4 p-4 text-sm"><span class="font-semibold text-signal">Terhapus.</span> <?= intval($_GET['count'] ?? 0) ?> pelanggan mitra terpilih beserta tagihan &amp; pembayarannya berhasil dihapus.</div>
    <?php elseif ($pd_msg === 'cust_all_deleted'): ?>
        <div class="ui-card mb-4 p-4 text-sm"><span class="font-semibold text-signal">Terhapus.</span> Seluruh pelanggan mitra (<?= intval($_GET['count'] ?? 0) ?> pelanggan) berhasil dihapus.</div>
    <?php elseif ($pd_msg === 'confirm_failed'): ?>
        <div class="ui-card mb-4 border-danger/40 p-4 text-sm"><span class="font-semibold text-danger">Dibatalkan.</span> Konfirmasi tidak cocok — ketik tepat <strong>HAPUS</strong> untuk menghapus semua pelanggan mitra.</div>
    <?php elseif ($pd_msg === 'levy_err'): ?>
        <div class="ui-card mb-4 border-danger/40 p-4 text-sm"><span class="font-semibold text-danger">Gagal.</span> <?= htmlspecialchars($_GET['err'] ?? 'Terjadi kesalahan.') ?></div>
    <?php endif; ?>
    <?php $is_main_admin = (($_SESSION['user_role'] ?? '') === 'admin'); ?>

    <div class="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="ui-card p-4 sm:p-5">
            <div class="text-xs font-medium text-muted-foreground">Pelanggan mitra</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= number_format($sum['n']) ?></div>
            <div class="text-xs text-muted-foreground">Estimasi <?= rp($sum['mrr']) ?> / bulan</div>
        </div>
        <div class="ui-card p-4 sm:p-5">
            <div class="text-xs font-medium text-muted-foreground">Sudah bayar</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal"><?= rp($sum['paid']) ?></div>
            <div class="text-xs text-muted-foreground"><?= number_format($sum['lunas_n']) ?> pelanggan<?= $rate !== null ? ' &middot; tingkat tagih ' . $rate . '%' : '' ?></div>
        </div>
        <div class="ui-card p-4 sm:p-5">
            <div class="text-xs font-medium text-muted-foreground">Belum bayar</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums text-danger"><?= rp($sum['unpaid']) ?></div>
            <div class="text-xs text-muted-foreground"><?= number_format($sum['belum_n']) ?> pelanggan menunggak<?= $sum['none_n'] > 0 ? ' &middot; ' . number_format($sum['none_n']) . ' tanpa tagihan' : '' ?></div>
        </div>
        <div class="ui-card p-4 sm:p-5">
            <div class="text-xs font-medium text-muted-foreground">Kolektif ke perusahaan</div>
            <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= rp($pop_paid + $pop_unpaid) ?></div>
            <div class="text-xs <?= $pop_unpaid > 0 ? 'text-danger' : 'text-muted-foreground' ?>"><?= $pop_unpaid > 0 ? 'Belum lunas ' . rp($pop_unpaid) : ($pop_paid > 0 ? 'Semua lunas' : 'Belum ada tagihan') ?></div>
        </div>
    </div>

    <div class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_320px] xl:items-start">
        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Pelanggan mitra</h3>
                    <p class="m-0 text-xs text-muted-foreground">Status tagihan <?= htmlspecialchars($period_label) ?>. Diurutkan dari tunggakan terbesar.</p>
                </div>
                <form method="get" class="flex flex-wrap gap-2">
                    <input type="hidden" name="page" value="admin_partner_dashboard">
                    <input type="hidden" name="action" value="detail">
                    <input type="hidden" name="<?= $has_account ? 'id' : 'cid' ?>" value="<?= $has_account ? $pid : intval($partner['customer_id']) ?>">
                    <input type="hidden" name="period" value="<?= htmlspecialchars($period) ?>">
                    <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" class="form-control h-9 w-full text-sm sm:w-[180px]" placeholder="Nama, kode, atau HP">
                    <select name="status" class="form-control h-9 w-full text-sm sm:w-[150px]" onchange="this.form.submit()">
                        <option value="">Semua status</option>
                        <option value="lunas" <?= $status_filter === 'lunas' ? 'selected' : '' ?>>Sudah bayar</option>
                        <option value="belum" <?= $status_filter === 'belum' ? 'selected' : '' ?>>Belum bayar</option>
                        <option value="none" <?= $status_filter === 'none' ? 'selected' : '' ?>>Tanpa tagihan</option>
                    </select>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline">Cari</button>
                </form>
            </div>
            <?php if ($is_main_admin && $has_account && !empty($customers)): ?>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-solid border-border bg-muted/40 px-4 py-2.5 sm:px-5">
                <div class="text-xs text-muted-foreground"><span id="pdSelectedCount" class="font-semibold text-foreground">0</span> pelanggan dipilih</div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" id="pdBulkDeleteBtn" class="ui-btn ui-btn-sm ui-btn-outline text-danger" disabled onclick="pdSubmitBulkDelete()"><i class="fas fa-trash-alt"></i> Hapus terpilih</button>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-danger" onclick="document.getElementById('adminDeleteAllPartnerCustModal').style.display='flex'"><i class="fas fa-triangle-exclamation"></i> Hapus semua (<?= number_format($sum['n']) ?>)</button>
                </div>
            </div>
            <?php endif; ?>
            <?php if (empty($customers)): ?>
                <div class="px-5 py-10 text-center text-sm text-muted-foreground"><?= !$has_account ? 'Mitra ini belum punya akun login, jadi pelanggannya tidak tercatat di sistem. Buat akun mitra di menu Akses Pengguna dan hubungkan ke data POP ini.' : ($sum['n'] === 0 ? 'Mitra ini belum memiliki pelanggan.' : 'Tidak ada pelanggan yang cocok dengan filter.') ?></div>
            <?php else: ?>
            <?php if ($is_main_admin && $has_account): ?>
            <form id="pdBulkDeleteForm" method="POST" action="index.php?page=admin_partner_dashboard&action=bulk_delete_partner_customers">
<?= csrf_field() ?>
                <input type="hidden" name="partner_user_id" value="<?= $pid ?>">
                <input type="hidden" name="period" value="<?= htmlspecialchars($period) ?>">
            <?php endif; ?>
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                            <?php if ($is_main_admin && $has_account): ?>
                                <th class="w-10 px-4 py-2.5 sm:px-5"><input type="checkbox" id="pdSelectAll" aria-label="Pilih semua pelanggan"></th>
                            <?php endif; ?>
                            <th class="px-4 py-2.5 font-semibold <?= ($is_main_admin && $has_account) ? 'pl-1' : 'sm:px-5' ?>">Pelanggan</th>
                            <th class="px-3 py-2.5 font-semibold">Status</th>
                            <th class="px-3 py-2.5 text-right font-semibold">Sudah bayar</th>
                            <th class="px-3 py-2.5 text-right font-semibold">Belum bayar</th>
                            <th class="px-4 py-2.5 text-right font-semibold sm:px-5">Tunggakan total</th>
                            <?php if ($is_main_admin && $has_account): ?>
                                <th class="px-4 py-2.5 text-right font-semibold sm:px-5">Aksi</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($customers as $c): ?>
                        <tr class="border-t border-solid border-border">
                            <?php if ($is_main_admin && $has_account): ?>
                                <td class="px-4 py-3 align-top sm:px-5"><input type="checkbox" name="ids[]" value="<?= (int)$c['id'] ?>" class="pd-cust-cb" aria-label="Pilih <?= htmlspecialchars($c['name']) ?>"></td>
                            <?php endif; ?>
                            <td class="px-4 py-3 align-top <?= ($is_main_admin && $has_account) ? 'pl-1' : 'sm:px-5' ?>">
                                <div class="font-semibold"><?= htmlspecialchars($c['name']) ?></div>
                                <div class="text-xs text-muted-foreground"><?= htmlspecialchars($c['customer_code'] ?: '-') ?><?= !empty($c['contact']) ? ' &middot; ' . htmlspecialchars($c['contact']) : '' ?><?= !empty($c['area']) ? ' &middot; ' . htmlspecialchars($c['area']) : '' ?></div>
                                <div class="text-xs text-muted-foreground"><?= htmlspecialchars($c['package_name'] ?: 'Tanpa paket') ?> &middot; <span class="tabular-nums"><?= rp($c['monthly_fee']) ?></span>/bulan</div>
                            </td>
                            <td class="px-3 py-3 align-top whitespace-nowrap">
                                <?php if ($c['state'] === 'belum'): ?>
                                    <span class="ui-badge ui-badge-danger">Belum bayar</span>
                                    <div class="mt-1 text-xs text-muted-foreground">Jatuh tempo <?= $fmt_date($c['oldest_due']) ?></div>
                                <?php elseif ($c['state'] === 'lunas'): ?>
                                    <span class="ui-badge ui-badge-signal">Sudah bayar</span>
                                    <div class="mt-1 text-xs text-muted-foreground">Bayar <?= $fmt_date($c['last_paid']) ?></div>
                                <?php else: ?>
                                    <span class="ui-badge ui-badge-muted">Tanpa tagihan</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap <?= $c['paid_amt'] > 0 ? 'text-signal font-semibold' : 'text-muted-foreground' ?>"><?= rp($c['paid_amt']) ?></td>
                            <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap <?= $c['unpaid_amt'] > 0 ? 'text-danger font-semibold' : 'text-muted-foreground' ?>"><?= rp($c['unpaid_amt']) ?></td>
                            <td class="px-4 py-3 text-right align-top tabular-nums whitespace-nowrap sm:px-5 <?= $c['arrears_all'] > 0 ? 'font-semibold' : 'text-muted-foreground' ?>"><?= rp($c['arrears_all']) ?></td>
                            <?php if ($is_main_admin && $has_account): ?>
                                <td class="px-4 py-3 text-right align-top sm:px-5">
                                    <button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus pelanggan ini" onclick='pdDeleteSingle(<?= (int)$c['id'] ?>, <?= json_encode($c['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>)'>
                                        <i class="fas fa-trash"></i><span class="hidden sm:inline">Hapus</span>
                                    </button>
                                </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-solid border-border bg-muted text-sm font-semibold">
                            <td class="px-4 py-3 sm:px-5" colspan="<?= ($is_main_admin && $has_account) ? 3 : 2 ?>">Total <?= $status_filter || $search !== '' ? '(sesuai filter)' : '' ?></td>
                            <td class="px-3 py-3 text-right tabular-nums text-signal"><?= rp(array_sum(array_column($customers, 'paid_amt'))) ?></td>
                            <td class="px-3 py-3 text-right tabular-nums text-danger"><?= rp(array_sum(array_column($customers, 'unpaid_amt'))) ?></td>
                            <td class="px-4 py-3 text-right tabular-nums sm:px-5"><?= rp(array_sum(array_column($customers, 'arrears_all'))) ?></td>
                            <?php if ($is_main_admin && $has_account): ?><td></td><?php endif; ?>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <?php if ($is_main_admin && $has_account): ?>
            </form>
            <?php endif; ?>
            <?php endif; ?>
        </section>

        <aside class="grid gap-5">
            <?php if (!empty($partner['customer_id']) && $levy_calc): ?>
            <section class="ui-card p-4 sm:p-5">
                <h3 class="m-0 text-[15px] font-bold">BHP, USO &amp; Akumulasi Bandwidth</h3>
                <p class="m-0 mt-1 text-xs text-muted-foreground">Dasar: <?= htmlspecialchars($levy_calc['omset_basis_label']) ?> (<?= rp($levy_calc['omset']) ?>).</p>

                <dl class="m-0 mt-3 grid gap-2 text-xs">
                    <div class="flex justify-between gap-2"><dt class="text-muted-foreground">Komitmen Bandwidth</dt><dd class="m-0 font-semibold tabular-nums"><?= rp($levy_calc['bandwidth_fee']) ?></dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-muted-foreground">BHP (<?= partner_levy_fmt_rate($levy_calc['bhp_rate']) ?>%)</dt><dd class="m-0 font-semibold tabular-nums"><?= $levy_calc['bhp_active'] ? rp($levy_calc['bhp_amount']) : 'Nonaktif' ?></dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-muted-foreground">USO (<?= partner_levy_fmt_rate($levy_calc['uso_rate']) ?>%)</dt><dd class="m-0 font-semibold tabular-nums"><?= $levy_calc['uso_active'] ? rp($levy_calc['uso_amount']) : 'Nonaktif' ?></dd></div>
                    <div class="flex justify-between gap-2 border-t border-solid border-border pt-2 text-sm"><dt class="font-semibold text-foreground">Total Akumulasi ke ISP</dt><dd class="m-0 font-extrabold tabular-nums text-primary"><?= rp($levy_calc['grand_total']) ?></dd></div>
                </dl>

                <form method="POST" action="index.php?page=admin_partner_dashboard&action=save_levy_settings" class="mt-4 grid gap-2.5 border-t border-solid border-border pt-3">
<?= csrf_field() ?>
                    <input type="hidden" name="customer_id" value="<?= intval($partner['customer_id']) ?>">
                    <input type="hidden" name="partner_user_id" value="<?= $pid ?>">
                    <input type="hidden" name="period" value="<?= htmlspecialchars($period) ?>">
                    <input type="hidden" name="redirect" value="detail">
                    <div class="flex flex-wrap gap-3 text-xs">
                        <label class="inline-flex cursor-pointer items-center gap-1.5"><input type="checkbox" name="bhp_active" value="1" <?= !empty($levy_calc['bhp_active']) ? 'checked' : '' ?>> BHP aktif</label>
                        <label class="inline-flex cursor-pointer items-center gap-1.5"><input type="checkbox" name="uso_active" value="1" <?= !empty($levy_calc['uso_active']) ? 'checked' : '' ?>> USO aktif</label>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="block">
                            <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Tarif BHP (%)</span>
                            <input type="number" name="bhp_rate" class="form-control h-9 tabular-nums" step="0.01" min="0" max="100" value="<?= htmlspecialchars((string)$levy_calc['bhp_rate']) ?>">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Tarif USO (%)</span>
                            <input type="number" name="uso_rate" class="form-control h-9 tabular-nums" step="0.01" min="0" max="100" value="<?= htmlspecialchars((string)$levy_calc['uso_rate']) ?>">
                        </label>
                    </div>
                    <label class="block">
                        <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Dasar omset</span>
                        <select name="omset_basis" class="form-control h-9">
                            <option value="billed" <?= $levy_calc['omset_basis'] === 'billed' ? 'selected' : '' ?>>Tagihan terbit (lunas + belum lunas)</option>
                            <option value="mrr" <?= $levy_calc['omset_basis'] === 'mrr' ? 'selected' : '' ?>>Estimasi MRR pelanggan</option>
                            <option value="paid" <?= $levy_calc['omset_basis'] === 'paid' ? 'selected' : '' ?>>Hanya omset terbayar</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Nomor PKS</span>
                        <input type="text" name="pks_number" class="form-control h-9" value="<?= htmlspecialchars($partner['pks_number'] ?? '') ?>" placeholder="Contoh: PKS-001/2026">
                    </label>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="block">
                            <span class="mb-1 block text-[11px] font-medium text-muted-foreground">PKS Mulai</span>
                            <input type="date" name="pks_start_date" class="form-control h-9" value="<?= htmlspecialchars($partner['pks_start_date'] ?? '') ?>">
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-[11px] font-medium text-muted-foreground">PKS Berakhir</span>
                            <input type="date" name="pks_end_date" class="form-control h-9" value="<?= htmlspecialchars($partner['pks_end_date'] ?? '') ?>">
                        </label>
                    </div>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline w-full">Simpan aturan BHP/USO &amp; PKS</button>
                </form>

                <?php if ($period !== 'all'): ?>
                <form method="POST" action="index.php?page=admin_partner_dashboard&action=generate_levy_invoice" class="mt-3 grid gap-2.5 border-t border-solid border-border pt-3">
<?= csrf_field() ?>
                    <input type="hidden" name="customer_id" value="<?= intval($partner['customer_id']) ?>">
                    <input type="hidden" name="partner_user_id" value="<?= $pid ?>">
                    <input type="hidden" name="period" value="<?= htmlspecialchars($period) ?>">
                    <input type="hidden" name="redirect" value="detail">
                    <label class="block">
                        <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Omset manual (opsional)</span>
                        <input type="number" name="manual_omset" class="form-control h-9 tabular-nums" min="0" step="1" placeholder="Otomatis: <?= (int)round($levy_calc['omset']) ?>">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-[11px] font-medium text-muted-foreground">Jatuh tempo tagihan</span>
                        <input type="date" name="due_date" class="form-control h-9" value="<?= htmlspecialchars($levy_due_default) ?>">
                    </label>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary w-full" onclick="return confirm('Terbitkan atau perbarui tagihan akumulasi ISP untuk periode <?= htmlspecialchars($period) ?>?')">
                        <i class="fas fa-file-invoice-dollar"></i> Terbitkan / Update Tagihan
                    </button>
                </form>
                <?php else: ?>
                    <p class="m-0 mt-3 border-t border-solid border-border pt-3 text-xs text-muted-foreground">Pilih satu bulan pada filter periode di atas untuk menerbitkan tagihan akumulasi.</p>
                <?php endif; ?>
            </section>
            <?php endif; ?>

            <section class="ui-card overflow-hidden">
                <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
                    <h3 class="m-0 text-[15px] font-bold">Tagihan kolektif ke perusahaan</h3>
                    <p class="m-0 text-xs text-muted-foreground"><?= !empty($partner['pop_fee']) ? rp($partner['pop_fee']) . ' / bulan, tagih tanggal ' . intval($partner['pop_billing_date'] ?: 1) : 'Tagihan perusahaan ke mitra ini' ?>.</p>
                </div>
                <?php if (empty($pop_invoices)): ?>
                    <div class="px-5 py-8 text-center text-sm text-muted-foreground"><?= empty($partner['customer_id']) ? 'Akun mitra belum dihubungkan ke data POP.' : 'Tidak ada tagihan kolektif pada periode ini.' ?></div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <tbody>
                            <?php foreach ($pop_invoices as $inv):
                                $net = $inv['amount'] - $inv['discount'];
                                $p_amt = floatval($inv['paid_amt'] ?? 0);
                                $sisa_inv = $inv['status'] === 'Lunas' ? 0 : max(0, $net - $p_amt);
                                $is_cicil = ($inv['status'] !== 'Lunas' && $p_amt > 0);
                                $inv_lines = $pop_items_map[(int)$inv['id']] ?? [];
                            ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 align-top sm:px-5">
                                    <div class="font-medium tabular-nums">INV-<?= str_pad($inv['id'], 5, '0', STR_PAD_LEFT) ?></div>
                                    <div class="text-xs text-muted-foreground">Jatuh tempo <?= $fmt_date($inv['due_date']) ?><?= $inv['paid_at'] ? ' &middot; bayar ' . $fmt_date($inv['paid_at']) : '' ?></div>
                                    <?php if ($is_cicil): ?>
                                        <div class="mt-0.5 text-xs text-signal font-semibold">Dicicil <?= rp($p_amt) ?> &middot; <span class="text-danger">Sisa <?= rp($sisa_inv) ?></span></div>
                                    <?php endif; ?>
                                    <?php if (!empty($inv_lines)): ?>
                                        <div class="mt-1 space-y-0.5 text-[11px] text-muted-foreground">
                                            <?php foreach ($inv_lines as $ln): ?>
                                                <div>&bull; <?= htmlspecialchars($ln['description']) ?>: <span class="tabular-nums font-medium text-foreground"><?= rp($ln['amount']) ?></span></div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3 text-right align-top whitespace-nowrap sm:px-5">
                                    <div class="font-semibold tabular-nums"><?= rp($is_cicil ? $sisa_inv : $net) ?></div>
                                    <span class="ui-badge <?= $inv['status'] === 'Lunas' ? 'ui-badge-signal' : ($is_cicil ? 'ui-badge-accent' : 'ui-badge-danger') ?>"><?= $inv['status'] === 'Lunas' ? 'Lunas' : ($is_cicil ? 'Cicilan' : 'Belum lunas') ?></span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="ui-card p-4 sm:p-5">
                <h3 class="m-0 text-[15px] font-bold">Ringkasan</h3>
                <dl class="m-0 mt-3 grid gap-2 text-sm">
                    <div class="flex justify-between gap-3"><dt class="text-muted-foreground">Pelanggan</dt><dd class="m-0 font-medium tabular-nums"><?= number_format($sum['n']) ?></dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-muted-foreground">Sudah bayar</dt><dd class="m-0 font-medium tabular-nums"><?= number_format($sum['lunas_n']) ?></dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-muted-foreground">Belum bayar</dt><dd class="m-0 font-medium tabular-nums"><?= number_format($sum['belum_n']) ?></dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-muted-foreground">Tanpa tagihan</dt><dd class="m-0 font-medium tabular-nums"><?= number_format($sum['none_n']) ?></dd></div>
                    <div class="flex justify-between gap-3 border-t border-solid border-border pt-2"><dt class="text-muted-foreground">Tunggakan total (semua periode)</dt><dd class="m-0 font-semibold tabular-nums <?= $sum['arrears'] > 0 ? 'text-danger' : '' ?>"><?= rp($sum['arrears']) ?></dd></div>
                    <?php if (!empty($partner['pop_address'])): ?>
                    <div class="border-t border-solid border-border pt-2 text-xs text-muted-foreground"><?= htmlspecialchars($partner['pop_address']) ?></div>
                    <?php endif; ?>
                </dl>
            </section>
        </aside>
    </div>
</div>

<?php if ($is_main_admin && $has_account): ?>
<form id="pdSingleDeleteForm" method="POST" action="index.php?page=admin_partner_dashboard&action=delete_partner_customer" style="display:none;">
<?= csrf_field() ?>
    <input type="hidden" name="partner_user_id" value="<?= $pid ?>">
    <input type="hidden" name="customer_id" id="pdSingleDeleteCustId" value="">
    <input type="hidden" name="period" value="<?= htmlspecialchars($period) ?>">
</form>

<div id="adminDeleteAllPartnerCustModal" class="fixed inset-0 z-[1000] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
    <div class="ui-card w-full max-w-md p-5 sm:p-6">
        <div class="mb-3 flex items-start justify-between gap-3">
            <div>
                <h3 class="m-0 text-base font-bold text-danger">Hapus semua pelanggan mitra</h3>
                <p class="m-0 mt-1 text-xs text-muted-foreground">Akan menghapus permanen seluruh <strong><?= number_format($sum['n']) ?> pelanggan</strong> milik <strong><?= htmlspecialchars($partner['name']) ?></strong> beserta semua tagihan dan pembayarannya. Data POP mitra tidak ikut terhapus.</p>
            </div>
            <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('adminDeleteAllPartnerCustModal').style.display='none'" aria-label="Tutup">&times;</button>
        </div>
        <form method="POST" action="index.php?page=admin_partner_dashboard&action=delete_all_partner_customers" class="grid gap-3">
<?= csrf_field() ?>
            <input type="hidden" name="partner_user_id" value="<?= $pid ?>">
            <input type="hidden" name="period" value="<?= htmlspecialchars($period) ?>">
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Ketik <strong class="text-danger">HAPUS</strong> untuk konfirmasi</span>
                <input type="text" name="confirm_text" class="form-control" autocomplete="off" required placeholder="HAPUS">
            </label>
            <div class="flex justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('adminDeleteAllPartnerCustModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary" style="background:rgb(var(--c-danger));color:#fff;">Hapus permanen</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const selectAll = document.getElementById('pdSelectAll');
    const cbs = () => Array.from(document.querySelectorAll('.pd-cust-cb'));
    const countEl = document.getElementById('pdSelectedCount');
    const bulkBtn = document.getElementById('pdBulkDeleteBtn');

    function syncCount() {
        const checked = cbs().filter(cb => cb.checked).length;
        if (countEl) countEl.textContent = String(checked);
        if (bulkBtn) bulkBtn.disabled = checked === 0;
        if (selectAll && cbs().length > 0) {
            selectAll.checked = checked === cbs().length;
            selectAll.indeterminate = checked > 0 && checked < cbs().length;
        }
    }
    if (selectAll) {
        selectAll.addEventListener('change', function () {
            cbs().forEach(cb => { cb.checked = selectAll.checked; });
            syncCount();
        });
    }
    cbs().forEach(cb => cb.addEventListener('change', syncCount));
    syncCount();

    window.pdDeleteSingle = function (id, name) {
        if (!confirm('Hapus pelanggan "' + name + '" beserta seluruh tagihan dan pembayarannya? Tindakan ini tidak dapat dibatalkan.')) return;
        document.getElementById('pdSingleDeleteCustId').value = id;
        document.getElementById('pdSingleDeleteForm').submit();
    };
    window.pdSubmitBulkDelete = function () {
        const checked = cbs().filter(cb => cb.checked).length;
        if (checked <= 0) return;
        if (!confirm('Hapus ' + checked + ' pelanggan mitra terpilih beserta seluruh tagihan dan pembayarannya? Tindakan ini tidak dapat dibatalkan.')) return;
        document.getElementById('pdBulkDeleteForm').submit();
    };
})();
</script>
<?php endif; ?>
