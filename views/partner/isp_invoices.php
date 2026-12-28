<?php
// Partner view for ISP Invoices
$user_id = intval($_SESSION['user_id']);
$stmt_u = $db->prepare("SELECT customer_id FROM users WHERE id = ?");
$stmt_u->execute([$user_id]);
$u = $stmt_u->fetch();
$partner_cid = $u['customer_id'] ?? 0;

if (!$partner_cid) {
    echo "<div class='ui-card px-5 py-10 text-center'>
            <h3 class='m-0 text-lg font-bold'>Akun belum tertaut</h3>
            <p class='m-0 mt-1 text-sm text-muted-foreground'>Akun mitra Anda belum ditautkan ke data pelanggan pusat sebagai reseller.</p>
          </div>";
    return;
}

// Date filter
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$filter_status = $_GET['filter_status'] ?? 'belum';
$sort_date = $_GET['sort_date'] ?? 'desc';

$params = [$partner_cid];
$date_where = '';
if ($date_from && $date_to) {
    $date_where = " AND i.due_date BETWEEN ? AND ? ";
    $params[] = $date_from;
    $params[] = $date_to;
} elseif ($date_from) {
    $date_where = " AND i.due_date >= ? ";
    $params[] = $date_from;
} elseif ($date_to) {
    $date_where = " AND i.due_date <= ? ";
    $params[] = $date_to;
}

$status_where = '';
if ($filter_status === 'lunas') $status_where = " AND i.status = 'Lunas'";
elseif ($filter_status === 'belum') $status_where = " AND i.status = 'Belum Lunas'";

// Fetch stats (accounting for partial payments / cicilan)
$stmt_stats = $db->prepare("
    SELECT
        COUNT(*) as total,
        SUM(CASE WHEN i.status='Lunas' THEN 1 ELSE 0 END) as lunas,
        SUM(CASE WHEN i.status='Belum Lunas' THEN 1 ELSE 0 END) as belum,
        COALESCE(SUM(CASE WHEN i.status='Lunas' THEN (i.amount - COALESCE(i.discount,0)) ELSE COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0) END),0) as total_lunas,
        COALESCE(SUM(CASE WHEN i.status='Belum Lunas' THEN MAX(0, (i.amount - COALESCE(i.discount,0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)) ELSE 0 END),0) as total_belum
    FROM invoices i WHERE i.customer_id = ? $date_where $status_where
");
$stmt_stats->execute($params);
$partner_stats = $stmt_stats->fetch();

$order_sql = ($sort_date === 'asc') ? 'ASC' : 'DESC';

$stmt_inv = $db->prepare("
    SELECT i.*, c.name,
           COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0) as paid_amount
    FROM invoices i
    JOIN customers c ON i.customer_id = c.id
    WHERE c.id = ? $date_where $status_where
    ORDER BY i.due_date $order_sql, i.id DESC
");
$stmt_inv->execute($params);
$partner_invoices = $stmt_inv->fetchAll();

$tenant_id_p = intval($_SESSION['tenant_id'] ?? 1);
$st_pc = $db->prepare("SELECT * FROM customers WHERE id = ? AND tenant_id = ? LIMIT 1");
$st_pc->execute([$partner_cid, $tenant_id_p]);
$partner_cust = $st_pc->fetch(PDO::FETCH_ASSOC) ?: null;
$cur_levy = ($partner_cust && function_exists('partner_levy_calculate'))
    ? partner_levy_calculate($db, $tenant_id_p, $partner_cust, $user_id, date('Y-m'))
    : null;
$inv_items_map = function_exists('partner_invoice_items_map')
    ? partner_invoice_items_map($db, array_column($partner_invoices, 'id'))
    : [];
?>

<!-- Page header -->
<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h2 class="m-0 text-xl font-bold sm:text-2xl">Tagihan kemitraan saya ke ISP</h2>
        <p class="m-0 mt-1 text-sm text-muted-foreground">Riwayat tagihan bulanan dari ISP pusat untuk akun reseller Anda.</p>
    </div>
</div>

<!-- Stats -->
<div class="mb-5 grid grid-cols-2 gap-3">
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Total tunggakan</div>
        <div class="mt-1 text-xl font-extrabold tabular-nums text-danger sm:text-2xl">Rp <?= number_format($partner_stats['total_belum'], 0, ',', '.') ?></div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Total terbayar</div>
        <div class="mt-1 text-xl font-extrabold tabular-nums text-signal sm:text-2xl">Rp <?= number_format($partner_stats['total_lunas'], 0, ',', '.') ?></div>
    </div>
</div>

<?php if ($cur_levy):
    $my_pks = function_exists('partner_pks_status')
        ? partner_pks_status($partner_cust['pks_number'] ?? '', $partner_cust['pks_start_date'] ?? '', $partner_cust['pks_end_date'] ?? '')
        : null;
?>
<section class="ui-card mb-5 p-4 sm:p-5">
    <div class="mb-3 flex flex-wrap items-start justify-between gap-2">
        <div>
            <h3 class="m-0 text-[15px] font-bold">Estimasi Kewajiban Bulan Ini (<?= htmlspecialchars($cur_levy['period_label']) ?>)</h3>
            <p class="m-0 mt-0.5 text-xs text-muted-foreground">Akumulasi komitmen bandwidth dengan BHP &amp; USO dari <?= htmlspecialchars(strtolower($cur_levy['omset_basis_label'])) ?>.</p>
            <?php if ($my_pks):
                $my_pks_doc = (function_exists('pks_find_latest_for_partner') && !empty($partner_cust['id']))
                    ? pks_find_latest_for_partner($db, $tenant_id, (int)$partner_cust['id'])
                    : null;
            ?>
                <div class="mt-1.5 flex flex-wrap items-center gap-2 text-xs">
                    <span class="ui-badge <?= $my_pks['badge'] ?>"><?= htmlspecialchars($my_pks['label']) ?></span>
                    <span class="font-medium text-foreground">No. PKS: <?= htmlspecialchars($partner_cust['pks_number'] ?: '-') ?></span>
                    <span class="text-muted-foreground">(<?= htmlspecialchars($my_pks['period_text']) ?>)</span>
                    <?php if ($my_pks_doc): ?>
                        <a href="index.php?page=pks_print&id=<?= (int)$my_pks_doc['id'] ?>" target="_blank" rel="noopener" class="ui-btn ui-btn-xs ui-btn-outline"><i class="fas fa-print"></i> Lihat / Cetak PKS</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <span class="ui-badge ui-badge-muted"><?= htmlspecialchars($partner_cust['package_name'] ?: 'Komitmen Bandwidth') ?></span>
    </div>
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-lg border border-solid border-border bg-background p-3">
            <div class="text-[11px] font-medium text-muted-foreground">Komitmen Bandwidth</div>
            <div class="mt-1 text-base font-extrabold tabular-nums"><?= partner_levy_rp($cur_levy['bandwidth_fee']) ?></div>
        </div>
        <div class="rounded-lg border border-solid border-border bg-background p-3">
            <div class="text-[11px] font-medium text-muted-foreground">Omset Bulan Ini</div>
            <div class="mt-1 text-base font-extrabold tabular-nums"><?= partner_levy_rp($cur_levy['omset']) ?></div>
        </div>
        <div class="rounded-lg border border-solid border-border bg-background p-3">
            <div class="text-[11px] font-medium text-muted-foreground">BHP <?= partner_levy_fmt_rate($cur_levy['bhp_rate']) ?>% + USO <?= partner_levy_fmt_rate($cur_levy['uso_rate']) ?>%</div>
            <div class="mt-1 text-base font-extrabold tabular-nums text-accent-ink"><?= partner_levy_rp($cur_levy['levy_total']) ?></div>
            <div class="text-[10px] text-muted-foreground">
                <?= $cur_levy['bhp_active'] ? 'BHP ' . partner_levy_rp($cur_levy['bhp_amount']) : 'BHP nonaktif' ?> &middot;
                <?= $cur_levy['uso_active'] ? 'USO ' . partner_levy_rp($cur_levy['uso_amount']) : 'USO nonaktif' ?>
            </div>
        </div>
        <div class="rounded-lg border border-solid border-primary/40 bg-primary-soft p-3">
            <div class="text-[11px] font-semibold text-primary">Total Akumulasi ke ISP</div>
            <div class="mt-1 text-base font-extrabold tabular-nums text-primary"><?= partner_levy_rp($cur_levy['grand_total']) ?></div>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- Filter Form -->
<form method="GET" class="ui-card mb-5 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_1fr_auto] lg:items-end">
    <input type="hidden" name="page" value="partner_isp_invoices">
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Dari tanggal jatuh tempo</span>
        <input type="date" name="date_from" class="form-control w-full" value="<?= htmlspecialchars($date_from) ?>">
    </label>
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Sampai tanggal</span>
        <input type="date" name="date_to" class="form-control w-full" value="<?= htmlspecialchars($date_to) ?>">
    </label>
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Status pembayaran</span>
        <select name="filter_status" class="form-control w-full">
            <option value="semua" <?= $filter_status === 'semua' ? 'selected' : '' ?>>Semua status</option>
            <option value="belum" <?= $filter_status === 'belum' ? 'selected' : '' ?>>Belum lunas</option>
            <option value="lunas" <?= $filter_status === 'lunas' ? 'selected' : '' ?>>Lunas terbayar</option>
        </select>
    </label>
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Urutan</span>
        <select name="sort_date" class="form-control w-full">
            <option value="desc" <?= $sort_date === 'desc' ? 'selected' : '' ?>>Terbaru</option>
            <option value="asc" <?= $sort_date === 'asc' ? 'selected' : '' ?>>Terlama</option>
        </select>
    </label>
    <div class="flex gap-2">
        <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-filter"></i> Cari</button>
        <a href="index.php?page=partner_isp_invoices" class="ui-btn ui-btn-outline filter-reset-btn" title="Reset filter"><i class="fas fa-redo"></i></a>
    </div>
</form>

<!-- Data List -->
<?php if(empty($partner_invoices)): ?>
    <div class="ui-card px-5 py-10 text-center text-sm text-muted-foreground">
        <div class="font-semibold text-foreground">Tidak ada tagihan ditemukan</div>
        <div class="mt-1">Silakan ubah filter atau hubungi ISP pusat jika ada kendala.</div>
    </div>
<?php else: ?>
    <!-- Desktop Mode -->
    <section class="ui-card overflow-hidden desktop-only">
        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm">
                <thead>
                    <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                        <th class="px-4 py-2.5 font-semibold">Nomor invoice</th>
                        <th class="px-4 py-2.5 font-semibold">Jatuh tempo</th>
                        <th class="px-4 py-2.5 font-semibold">Nominal</th>
                        <th class="px-4 py-2.5 font-semibold">Status</th>
                        <th class="px-4 py-2.5 text-right font-semibold">Opsi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($partner_invoices as $p_inv):
                        $net_isp = max(0, floatval($p_inv['amount']) - floatval($p_inv['discount'] ?? 0));
                        $paid_isp = floatval($p_inv['paid_amount'] ?? 0);
                        $sisa_isp = ($p_inv['status'] == 'Lunas') ? 0 : max(0, $net_isp - $paid_isp);
                        $is_cicil_isp = ($p_inv['status'] != 'Lunas' && $paid_isp > 0);
                        $p_lines = $inv_items_map[(int)$p_inv['id']] ?? [];
                    ?>
                    <tr class="border-t border-solid border-border">
                        <td class="px-4 py-3 font-semibold tabular-nums">
                            <div>#<?= str_pad($p_inv['id'], 5, "0", STR_PAD_LEFT) ?></div>
                            <?php if (!empty($p_lines)): ?>
                                <div class="mt-1 space-y-0.5 text-[11px] font-normal text-muted-foreground">
                                    <?php foreach ($p_lines as $ln): ?>
                                        <div>&bull; <?= htmlspecialchars($ln['description']) ?>: <span class="font-semibold text-foreground tabular-nums">Rp <?= number_format((float)$ln['amount'], 0, ',', '.') ?></span></div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3 tabular-nums text-muted-foreground"><?= date('d/m/Y', strtotime($p_inv['due_date'])) ?></td>
                        <td class="px-4 py-3 tabular-nums whitespace-nowrap">
                            <div class="font-bold <?= $p_inv['status'] == 'Lunas' ? 'text-signal' : ($is_cicil_isp ? 'text-danger' : 'text-foreground') ?>">
                                <?= $is_cicil_isp ? 'Sisa Rp ' . number_format($sisa_isp, 0, ',', '.') : 'Rp ' . number_format($net_isp, 0, ',', '.') ?>
                            </div>
                            <?php if ($is_cicil_isp): ?>
                                <div class="text-xs text-muted-foreground">Tagihan Rp <?= number_format($net_isp, 0, ',', '.') ?> · <span class="font-semibold text-signal">Dicicil Rp <?= number_format($paid_isp, 0, ',', '.') ?></span></div>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3">
                            <span class="ui-badge <?= $p_inv['status'] == 'Lunas' ? 'ui-badge-signal' : ($is_cicil_isp ? 'ui-badge-accent' : 'ui-badge-danger') ?>"><?= $p_inv['status'] == 'Lunas' ? 'Lunas' : ($is_cicil_isp ? 'Cicilan' : htmlspecialchars($p_inv['status'])) ?></span>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <a href="index.php?page=invoice_print&id=<?= $p_inv['id'] ?>" class="ui-btn ui-btn-sm ui-btn-outline" title="Cetak"><i class="fas fa-print"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Mobile Mode -->
    <div class="mobile-only">
        <?php foreach($partner_invoices as $p_inv):
            $net_isp = max(0, floatval($p_inv['amount']) - floatval($p_inv['discount'] ?? 0));
            $paid_isp = floatval($p_inv['paid_amount'] ?? 0);
            $sisa_isp = ($p_inv['status'] == 'Lunas') ? 0 : max(0, $net_isp - $paid_isp);
            $is_cicil_isp = ($p_inv['status'] != 'Lunas' && $paid_isp > 0);
            $p_lines = $inv_items_map[(int)$p_inv['id']] ?? [];
        ?>
        <div class="ui-card mb-3 p-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <div class="text-xs text-muted-foreground">Nomor invoice</div>
                    <div class="text-[15px] font-bold tabular-nums">#INV-<?= str_pad($p_inv['id'], 5, "0", STR_PAD_LEFT) ?></div>
                </div>
                <span class="ui-badge <?= $p_inv['status'] == 'Lunas' ? 'ui-badge-signal' : ($is_cicil_isp ? 'ui-badge-accent' : 'ui-badge-danger') ?>"><?= $p_inv['status'] == 'Lunas' ? 'Lunas' : ($is_cicil_isp ? 'Cicilan' : htmlspecialchars($p_inv['status'])) ?></span>
            </div>
            <?php if (!empty($p_lines)): ?>
                <div class="mt-2 space-y-0.5 border-t border-solid border-border pt-2 text-[11px] text-muted-foreground">
                    <?php foreach ($p_lines as $ln): ?>
                        <div class="flex justify-between gap-2"><span><?= htmlspecialchars($ln['description']) ?></span><span class="font-semibold text-foreground tabular-nums">Rp <?= number_format((float)$ln['amount'], 0, ',', '.') ?></span></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="mt-3 grid grid-cols-2 gap-3 border-t border-solid border-border pt-3">
                <div>
                    <div class="text-xs text-muted-foreground">Tanggal jatuh tempo</div>
                    <div class="text-sm font-semibold tabular-nums"><?= date('d/m/Y', strtotime($p_inv['due_date'])) ?></div>
                    <?php if ($is_cicil_isp): ?>
                        <div class="mt-1 text-xs font-semibold text-signal">Sudah dicicil: Rp <?= number_format($paid_isp, 0, ',', '.') ?></div>
                    <?php endif; ?>
                </div>
                <div class="text-right">
                    <div class="text-xs text-muted-foreground"><?= $is_cicil_isp ? 'Sisa tagihan' : 'Total tagihan' ?></div>
                    <div class="text-[15px] font-bold tabular-nums <?= $p_inv['status'] == 'Lunas' ? 'text-signal' : ($is_cicil_isp ? 'text-danger' : 'text-foreground') ?>">Rp <?= number_format($is_cicil_isp ? $sisa_isp : $net_isp, 0, ',', '.') ?></div>
                    <?php if ($is_cicil_isp): ?>
                        <div class="text-[11px] text-muted-foreground">Dari Rp <?= number_format($net_isp, 0, ',', '.') ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="mt-3">
                <a href="index.php?page=invoice_print&id=<?= $p_inv['id'] ?>" class="ui-btn ui-btn-outline w-full"><i class="fas fa-print"></i> Cetak struk pembayaran</a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
