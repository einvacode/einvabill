<?php
/**
 * Dashboard Admin
 * Ringkasan operasional dan keuangan. Semua angka dihitung oleh
 * get_dashboard_stats() dan bisa diperbarui lewat ?ajax=stats.
 */
$u_id = $_SESSION['user_id'];
$u_role = app_scope_role();
$tenant_id = $_SESSION['tenant_id'] ?? 1;

// --- SCOPE OPTIMIZATION ---
// Pre-calculate scoped user IDs to avoid repeated subqueries in SQLite
$partner_user_ids = $db->query("SELECT id FROM users WHERE role = 'partner' AND tenant_id = $tenant_id")->fetchAll(PDO::FETCH_COLUMN);
$partner_list_str = !empty($partner_user_ids) ? implode(',', $partner_user_ids) : '0';

$scope_where = ($u_role === 'admin') ? " AND (created_by NOT IN ($partner_list_str) OR created_by = 0 OR created_by IS NULL) " : " AND (created_by = $u_id) ";
$c_scope = ($u_role === 'admin') ? " AND (c.created_by NOT IN ($partner_list_str) OR c.created_by = 0 OR c.created_by IS NULL) " : " AND (c.created_by = $u_id) ";

// Add Tenant Scoping to base filters
$scope_where = " AND tenant_id = $tenant_id " . $scope_where;
$c_scope = " AND i.tenant_id = $tenant_id " . $c_scope;

// --- CONSOLIDATED STATS ENGINE ---
function get_dashboard_stats($db, $scope_where, $c_scope) {
    // 1. Customer & Revenue Stats
    $cust_stats = $db->query("
        SELECT
            SUM(CASE WHEN type='customer' THEN 1 ELSE 0 END) as retail_count,
            SUM(CASE WHEN type='customer' THEN monthly_fee ELSE 0 END) as retail_est,
            SUM(CASE WHEN type='partner' THEN 1 ELSE 0 END) as mitra_count,
            SUM(CASE WHEN type='partner' THEN monthly_fee ELSE 0 END) as mitra_est,
            SUM(CASE WHEN strftime('%Y-%m', registration_date) = strftime('%Y-%m', 'now') THEN 1 ELSE 0 END) as baru_count
        FROM customers
        WHERE 1=1 $scope_where
    ")->fetch();

    // 2. Unpaid (Piutang) Stats (net of partial payments / cicilan)
    $unpaid_stats = $db->query("
        SELECT
            SUM(CASE WHEN c.type='customer' THEN MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)) ELSE 0 END) as piutang_r,
            COUNT(DISTINCT CASE WHEN c.type='customer' THEN i.customer_id ELSE NULL END) as piutang_r_c,
            SUM(CASE WHEN c.type='partner' THEN MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)) ELSE 0 END) as piutang_m,
            COUNT(DISTINCT CASE WHEN c.type='partner' THEN i.customer_id ELSE NULL END) as piutang_m_c
        FROM invoices i
        JOIN customers c ON i.customer_id = c.id
        WHERE i.status='Belum Lunas' $c_scope
    ")->fetch();

    // 3. Collection (Koleksi) & Cash Flow Stats
    $cash_stats = $db->query("
        SELECT
            SUM(CASE WHEN c.type='customer' THEN p.amount ELSE 0 END) as koleksi_r,
            SUM(CASE WHEN c.type='partner' THEN p.amount ELSE 0 END) as koleksi_m,
            SUM(CASE WHEN c.type='customer' AND strftime('%Y-%m', p.payment_date) = strftime('%Y-%m', 'now') THEN p.amount ELSE 0 END) as cash_r,
            SUM(CASE WHEN c.type='partner' AND strftime('%Y-%m', p.payment_date) = strftime('%Y-%m', 'now') THEN p.amount ELSE 0 END) as cash_m
        FROM payments p
        JOIN invoices i ON p.invoice_id = i.id
        JOIN customers c ON i.customer_id = c.id
        WHERE 1=1 $c_scope
    ")->fetch();

    // 4. External Invoices (created via external integrations or quick temp customers)
    $tenant_id = $_SESSION['tenant_id'] ?? 1;
    $external_stats = $db->query("SELECT COUNT(*) as ext_count, COALESCE(SUM(i.amount - i.discount),0) as ext_total FROM invoices i JOIN customers c ON i.customer_id = c.id WHERE i.tenant_id = $tenant_id AND (i.created_via = 'external' OR c.type IN ('note','temp')) $c_scope")->fetch();

    return array_merge($cust_stats, $unpaid_stats, $cash_stats, $external_stats ?? []);
}

function rp($n): string { return 'Rp ' . number_format((float) ($n ?: 0), 0, ',', '.'); }

// --- AJAX REFRESH ENDPOINT ---
if (isset($_GET['ajax']) && $_GET['ajax'] === 'stats') {
    header('Content-Type: application/json');
    $s = get_dashboard_stats($db, $scope_where, $c_scope);
    $cash_m_total = ($s['cash_r'] ?: 0) + ($s['cash_m'] ?: 0);
    $est_m_total = ($s['retail_est'] ?: 0) + ($s['mitra_est'] ?: 0);
    $cash_pct = $est_m_total > 0 ? min(100, (int)round(($cash_m_total / $est_m_total) * 100)) : 0;
    echo json_encode([
        'retail_count' => number_format($s['retail_count'] ?: 0, 0),
        'retail_est'   => rp($s['retail_est']),
        'mitra_count'  => number_format($s['mitra_count'] ?: 0, 0),
        'mitra_est'    => rp($s['mitra_est']),
        'baru_count'   => number_format($s['baru_count'] ?: 0, 0),
        'piutang_all'  => rp(($s['piutang_r'] ?: 0) + ($s['piutang_m'] ?: 0)),
        'piutang_c'    => number_format(($s['piutang_r_c'] ?: 0) + ($s['piutang_m_c'] ?: 0)),
        'koleksi_all'  => rp(($s['koleksi_r'] ?: 0) + ($s['koleksi_m'] ?: 0)),
        'cash_all'     => rp($cash_m_total),
        'cash_pct'     => $cash_pct,
        'est_total'    => rp($est_m_total),
        'ext_count'    => intval($s['ext_count'] ?? 0),
        'ext_total'    => rp($s['ext_total'] ?? 0),
        // Kept for older callers
        'piutang_r'    => rp($s['piutang_r']), 'piutang_r_c' => number_format($s['piutang_r_c'] ?: 0),
        'piutang_m'    => rp($s['piutang_m']), 'piutang_m_c' => number_format($s['piutang_m_c'] ?: 0),
        'koleksi_r'    => rp($s['koleksi_r']), 'koleksi_m'  => rp($s['koleksi_m']),
        'cash_r'       => rp($s['cash_r']),    'cash_m'     => rp($s['cash_m']),
    ]);
    exit;
}

// Monthly invoices are generated a few days before each billing date (Auto Tagihan),
// at most once per hour per session, before the numbers below are computed.
$auto_created = ($u_role === 'admin' && function_exists('auto_invoice_autorun')) ? auto_invoice_autorun($db, (int)$tenant_id) : 0;

// Initial Page Load Stats
$s = get_dashboard_stats($db, $scope_where, $c_scope);

$total_customers     = $s['retail_count'];
$est_revenue_cust    = $s['retail_est'] ?: 0;
$total_partners      = $s['mitra_count'];
$est_revenue_part    = $s['mitra_est'] ?: 0;
$new_customers_month = $s['baru_count'];
$count_unpaid_all    = ($s['piutang_r_c'] ?: 0) + ($s['piutang_m_c'] ?: 0);
$total_unpaid_all    = ($s['piutang_r'] ?: 0) + ($s['piutang_m'] ?: 0);
$total_received_all  = ($s['koleksi_r'] ?: 0) + ($s['koleksi_m'] ?: 0);
$cash_monthly_all    = ($s['cash_r'] ?: 0) + ($s['cash_m'] ?: 0);

$tenant_id = $_SESSION['tenant_id'] ?? 1;
$settings = $db->query("SELECT company_name, wa_template_paid, site_url FROM settings WHERE tenant_id = $tenant_id")->fetch();
if (!$settings) $settings = ['company_name' => 'ISP', 'wa_template_paid' => '', 'site_url' => ''];
$base_url = !empty($settings['site_url']) ? $settings['site_url'] : get_app_url();

// Success panel after a quick payment
$success_data = null;
if (isset($_GET['msg']) && $_GET['msg'] === 'bulk_paid' && isset($_GET['cust_id'])) {
    $sid = intval($_GET['cust_id']);
    $tenant_id = $_SESSION['tenant_id'] ?? 1;
    $success_data = $db->query("SELECT id, name, contact, customer_code, package_name, monthly_fee FROM customers WHERE id = $sid AND tenant_id = $tenant_id")->fetch();
    if ($success_data) {
        $wa_num_paid = preg_replace('/^0/', '62', preg_replace('/[^0-9]/', '', $success_data['contact'] ?? ''));
        $months_paid = intval($_GET['months'] ?? 1);
        $total_paid = floatval($_GET['total'] ?? 0);
        $total_display = 'Rp ' . number_format($total_paid, 0, ',', '.');
        $tunggakan_val = $db->query("SELECT COALESCE(SUM(MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0))), 0) FROM invoices i WHERE i.customer_id = $sid AND i.status = 'Belum Lunas' AND i.tenant_id = $tenant_id")->fetchColumn() ?: 0;
        $tunggakan_display = 'Rp ' . number_format($tunggakan_val, 0, ',', '.');
        $portal_link = $base_url . "/index.php?page=customer_portal&code=" . ($success_data['customer_code'] ?: $success_data['id']);
        $receipt_msg = str_replace(
            ['{nama}', '{id_cust}', '{tagihan}', '{paket}', '{bulan}', '{tunggakan}', '{sisa_tunggakan}', '{total_bayar}', '{waktu_bayar}', '{admin}', '{perusahaan}', '{link_tagihan}'],
            [$success_data['name'], ($success_data['customer_code'] ?: $success_data['id']), 'Rp ' . number_format($success_data['monthly_fee'], 0, ',', '.'), ($success_data['package_name'] ?: '-'), $months_paid, $tunggakan_display, $tunggakan_display, $total_display, date('d/m/Y H:i') . ' WIB', $_SESSION['user_name'], $settings['company_name'], $portal_link],
            $settings['wa_template_paid'] ?: "Halo {nama}, pembayaran {total_bayar} diterima. Sisa tunggakan: {sisa_tunggakan}. Cek nota: {link_tagihan}"
        );
        $success_data['wa_link'] = "https://api.whatsapp.com/send?phone=$wa_num_paid&text=" . urlencode($receipt_msg);
    }
}

$late_summary = $db->query("
    SELECT c.id as cust_id, c.name, c.contact, COUNT(i.id) as months_owed,
           SUM(MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0))) as total_debt
    FROM invoices i JOIN customers c ON i.customer_id = c.id
    WHERE i.status = 'Belum Lunas' $c_scope
    GROUP BY c.id ORDER BY months_owed DESC, total_debt DESC LIMIT 5
")->fetchAll();

$latest = $db->query("
    SELECT p.*, c.name as customer_name, u.name as receiver_name
    FROM payments p JOIN invoices i ON p.invoice_id = i.id JOIN customers c ON i.customer_id = c.id
    LEFT JOIN users u ON p.received_by = u.id
    WHERE 1=1 $c_scope ORDER BY p.payment_date DESC LIMIT 10
")->fetchAll();

$cash_tile = null;
if ($u_role === 'admin' && function_exists('cash_accounts_with_balances')) {
    try {
        if (function_exists('recurring_expenses_run')) recurring_expenses_run($db, (int)$tenant_id, (int)$u_id);
        cash_accounts_ensure($db, (int)$tenant_id);
        $cash_rows = array_filter(cash_accounts_with_balances($db, (int)$tenant_id), fn($a) => $a['is_active']);
        $cash_total = array_sum(array_map(fn($a) => $a['balance'], $cash_rows));
        $cash_held = array_sum(array_map(fn($a) => $a['balance'], array_filter($cash_rows, fn($a) => !empty($a['owner_user_id']) && ($a['owner_role'] ?? '') !== 'admin')));
        $cash_tile = ['id' => 'stat-cash-balance', 'label' => 'Saldo kas & bank', 'value' => rp($cash_total), 'sub_id' => '', 'sub' => $cash_held > 0 ? rp($cash_held) . ' masih di petugas' : 'Semua akun aktif', 'href' => 'index.php?page=admin_cash', 'icon' => 'fa-vault'];
    } catch (Exception $e) { $cash_tile = null; }
}

$mon_id_dash = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$period_label = ($mon_id_dash[(int)date('n')] ?? date('F')) . ' ' . date('Y');
$est_total_monthly = ($est_revenue_cust ?: 0) + ($est_revenue_part ?: 0);
$cash_progress_pct = $est_total_monthly > 0 ? min(100, (int)round(($cash_monthly_all / $est_total_monthly) * 100)) : 0;

$hrd_staff_total = 0;
$hrd_present_today = 0;
$hrd_pending_reimb = 0;
$hrd_pending_leave = 0;
try {
    $st_hrd_tot = $db->prepare("SELECT COUNT(*) FROM users WHERE tenant_id = ? AND role IN ('collector', 'teknisi')");
    $st_hrd_tot->execute([(int)$tenant_id]);
    $hrd_staff_total = (int)$st_hrd_tot->fetchColumn();

    $st_hrd_att = $db->prepare("SELECT COUNT(DISTINCT a.user_id) FROM hrd_attendances a JOIN users u ON u.id = a.user_id WHERE a.tenant_id = ? AND a.work_date = ? AND a.status IN ('Hadir', 'Terlambat') AND u.role IN ('collector', 'teknisi')");
    $st_hrd_att->execute([(int)$tenant_id, date('Y-m-d')]);
    $hrd_present_today = (int)$st_hrd_att->fetchColumn();

    if (function_exists('hrd_pending_reimbursement_count')) {
        $hrd_pending_reimb = hrd_pending_reimbursement_count($db, (int)$tenant_id);
    }
    if (function_exists('hrd_pending_leave_count')) {
        $hrd_pending_leave = hrd_pending_leave_count($db, (int)$tenant_id);
    }
} catch (Exception $e) {}
?>

<?php if (!empty($auto_created)): ?>
<div class="bento-card mb-3.5 p-4 text-sm"><span class="font-semibold text-signal">Auto Tagihan.</span> <?= (int)$auto_created ?> tagihan bulan ini dibuat otomatis karena tanggal tagihannya sudah dekat. Pengingat H-3 ada di bagian Broadcast di bawah.</div>
<?php endif; ?>

<?php if ($success_data): ?>
<div class="bento-card mb-3.5 p-4 sm:p-5">
    <div class="flex items-start justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-[15px] font-bold text-signal"><i class="fas fa-check-circle"></i> Pembayaran berhasil</div>
            <p class="mt-1 text-sm text-muted-foreground">Tagihan <strong class="text-foreground"><?= htmlspecialchars($success_data['name']) ?></strong> diperbarui.</p>
        </div>
        <button type="button" class="grid h-8 w-8 place-items-center rounded-md text-muted-foreground hover:bg-muted bg-transparent border-0 cursor-pointer" onclick="this.closest('.bento-card').remove()" aria-label="Tutup"><i class="fas fa-times"></i></button>
    </div>
    <div class="mt-4">
        <button type="button" onclick="sendWAGateway('<?= $wa_num_paid ?>', <?= htmlspecialchars(json_encode($receipt_msg)) ?>, '<?= $success_data['wa_link'] ?>', this)" class="ui-btn ui-btn-wa"><i class="fab fa-whatsapp"></i> Kirim notifikasi WhatsApp</button>
    </div>
</div>
<?php endif; ?>

<?php if (LICENSE_ST === 'TRIAL'): ?>
<div class="bento-card mb-3.5 flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between">
    <div class="flex items-center gap-3 text-sm font-semibold text-accent-ink"><i class="fas fa-clock text-accent"></i> <?= LICENSE_MSG ?></div>
    <a href="index.php?page=admin_license" class="ui-btn ui-btn-sm ui-btn-primary">Aktivasi sekarang</a>
</div>
<?php endif; ?>

<!-- Page header -->
<div class="mb-4 flex flex-wrap items-end justify-between gap-3">
    <div class="min-w-0">
        <h2 class="m-0 text-xl font-bold sm:text-2xl">Ringkasan perusahaan</h2>
        <p class="m-0 mt-1 text-sm text-muted-foreground">Operasional, piutang, dan arus kas <?= htmlspecialchars($settings['company_name']) ?> hari ini.</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        <?php if (LICENSE_ST === 'UNLIMITED'): ?>
            <span class="ui-badge ui-badge-accent"><i class="fas fa-crown"></i> Lisensi unlimited</span>
        <?php endif; ?>
        <span class="wa-status-indicator cursor-pointer sm:hidden" onclick="location.href='index.php?page=admin_wa_gateway'"></span>
        <span id="statsUpdated" class="ui-badge ui-badge-muted inline-flex items-center gap-1.5" title="Angka diperbarui otomatis tiap 45 detik">
            <span class="bento-pulse-dot" aria-hidden="true"></span>
            <span id="statsUpdatedText">Live</span>
        </span>
    </div>
</div>

<!-- Bento Section 1: Primary Asymmetric KPI Grid -->
<div class="grid grid-cols-2 md:grid-cols-6 xl:grid-cols-12 gap-3.5">

    <!-- Hero Tile: Arus Kas & Saldo -->
    <article class="bento-card bento-hero col-span-2 md:col-span-6 xl:col-span-5 xl:row-span-2 p-4 sm:p-5 flex flex-col justify-between gap-4">
        <div class="flex items-center justify-between gap-2">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-2.5 py-1 text-[11px] font-semibold tracking-wide text-white/95">
                <i class="fas fa-arrow-trend-up text-[10px]"></i> Arus Kas &middot; <?= htmlspecialchars($period_label) ?>
            </span>
            <a href="index.php?page=admin_reports" class="inline-flex items-center gap-1 rounded-full bg-white/15 px-2.5 py-1 text-[11px] font-semibold text-white no-underline transition-colors hover:bg-white/25">
                Laporan <i class="fas fa-arrow-right text-[10px]"></i>
            </a>
        </div>

        <div class="min-w-0">
            <div class="text-xs font-medium text-white/80">Kas masuk bulan ini</div>
            <div id="stat-cash-all" class="bento-value-xl mt-1 text-white"><?= rp($cash_monthly_all) ?></div>
            <div class="mt-3">
                <div class="mb-1.5 flex items-center justify-between gap-2 text-[11px] text-white/80">
                    <span id="stat-cash-pct-label"><?= $cash_progress_pct ?>% dari estimasi <?= rp($est_total_monthly) ?> / bln</span>
                    <span class="font-semibold text-white"><?= $cash_progress_pct ?>%</span>
                </div>
                <div class="h-2 w-full overflow-hidden rounded-full bg-white/20">
                    <div id="stat-cash-bar" class="h-full rounded-full bg-white transition-[width] duration-500" style="width: <?= $cash_progress_pct ?>%;"></div>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <?php if ($cash_tile): ?>
            <a href="<?= htmlspecialchars($cash_tile['href']) ?>" class="bento-hero-glass min-w-0">
                <div class="flex items-center justify-between gap-2 text-[11px] font-medium text-white/75">
                    <span class="truncate"><?= $cash_tile['label'] ?></span>
                    <i class="fas <?= $cash_tile['icon'] ?> text-[11px] text-white/80 shrink-0"></i>
                </div>
                <div id="<?= $cash_tile['id'] ?>" class="bento-value-md mt-0.5 text-white"><?= $cash_tile['value'] ?></div>
                <div class="truncate text-[11px] text-white/70"><?= $cash_tile['sub'] ?></div>
            </a>
            <?php endif; ?>
            <a href="index.php?page=admin_reports" class="bento-hero-glass min-w-0 <?= $cash_tile ? '' : 'sm:col-span-2' ?>">
                <div class="flex items-center justify-between gap-2 text-[11px] font-medium text-white/75">
                    <span class="truncate">Total penerimaan</span>
                    <i class="fas fa-coins text-[11px] text-white/80 shrink-0"></i>
                </div>
                <div id="stat-koleksi-all" class="bento-value-md mt-0.5 text-white"><?= rp($total_received_all) ?></div>
                <div class="truncate text-[11px] text-white/70">Akumulasi pembayaran masuk</div>
            </a>
        </div>
    </article>

    <!-- Total Piutang Alert Tile -->
    <a href="index.php?page=admin_receivables" class="bento-card bento-card-link bento-tone-danger col-span-2 md:col-span-3 xl:col-span-4 p-4 justify-between gap-3">
        <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
                <div class="text-xs font-semibold text-muted-foreground">Total piutang</div>
                <div class="mt-0.5 text-[11px] text-danger/80">Perlu penagihan</div>
            </div>
            <span class="bento-icon bg-danger-soft text-danger"><i class="fas fa-user-clock"></i></span>
        </div>
        <div id="stat-piutang-all" class="bento-value-lg text-danger"><?= rp($total_unpaid_all) ?></div>
        <div class="flex items-center justify-between gap-2 text-xs text-muted-foreground">
            <span id="stat-piutang-c" class="truncate"><?= number_format($count_unpaid_all, 0) ?> pelanggan menunggak</span>
            <span class="shrink-0 font-semibold text-danger">Kelola &rarr;</span>
        </div>
    </a>

    <!-- Pelanggan Baru Tile -->
    <a href="index.php?page=admin_new_customers" class="bento-card bento-card-link bento-tone-signal col-span-1 md:col-span-3 xl:col-span-3 p-4 justify-between gap-3">
        <div class="flex items-start justify-between gap-2">
            <span class="min-w-0 text-xs font-semibold text-muted-foreground">Pelanggan baru</span>
            <span class="bento-icon bg-signal-soft text-signal"><i class="fas fa-user-plus"></i></span>
        </div>
        <div id="stat-baru-count" class="bento-value-lg text-signal"><?= number_format($new_customers_month, 0) ?></div>
        <div class="text-xs text-muted-foreground">Registrasi bulan berjalan</div>
    </a>

    <!-- Total Pelanggan Retail Tile -->
    <a href="index.php?page=admin_customers&filter_type=customer" class="bento-card bento-card-link col-span-1 md:col-span-2 xl:col-span-2 p-4 justify-between gap-2.5">
        <div class="flex items-center justify-between gap-2">
            <span class="min-w-0 text-xs font-semibold text-muted-foreground">Pelanggan</span>
            <span class="bento-icon bg-primary-soft text-primary"><i class="fas fa-users"></i></span>
        </div>
        <div id="stat-retail-count" class="bento-value-md text-foreground"><?= number_format($total_customers, 0) ?></div>
        <div id="stat-retail-est" class="text-[11px] leading-snug text-muted-foreground">Estimasi <?= rp($est_revenue_cust) ?> / bulan</div>
    </a>

    <!-- Total Mitra Tile -->
    <a href="index.php?page=admin_customers&filter_type=partner" class="bento-card bento-card-link col-span-1 md:col-span-2 xl:col-span-2 p-4 justify-between gap-2.5">
        <div class="flex items-center justify-between gap-2">
            <span class="min-w-0 text-xs font-semibold text-muted-foreground">Mitra</span>
            <span class="bento-icon bg-accent-soft text-accent-ink"><i class="fas fa-handshake"></i></span>
        </div>
        <div id="stat-mitra-count" class="bento-value-md text-foreground"><?= number_format($total_partners, 0) ?></div>
        <div id="stat-mitra-est" class="text-[11px] leading-snug text-muted-foreground">Estimasi <?= rp($est_revenue_part) ?> / bulan</div>
    </a>

    <!-- Invoice Eksternal Tile -->
    <a href="index.php?page=admin_invoices" class="bento-card bento-card-link col-span-1 md:col-span-2 xl:col-span-3 p-4 justify-between gap-2.5">
        <div class="flex items-center justify-between gap-2">
            <span class="min-w-0 text-xs font-semibold text-muted-foreground">Invoice eksternal</span>
            <span class="bento-icon bg-muted text-muted-foreground"><i class="fas fa-file-export"></i></span>
        </div>
        <div id="stat-inv-external" class="bento-value-md text-foreground"><?= rp($s['ext_total'] ?? 0) ?></div>
        <div id="stat-ext-count" class="text-[11px] leading-snug text-muted-foreground"><?= number_format($s['ext_count'] ?? 0) ?> invoice</div>
    </a>

</div>

<!-- Bento Section 2: Command & HRD Strip -->
<div class="mt-3.5 grid grid-cols-1 lg:grid-cols-12 gap-3.5">

    <!-- Aksi Cepat -->
    <section class="bento-card lg:col-span-7 p-4">
        <div class="mb-3 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <span class="bento-icon bg-primary-soft text-primary" style="width:1.75rem;height:1.75rem;border-radius:0.5rem;font-size:0.875rem;"><i class="fas fa-sliders-h"></i></span>
                <h3 class="m-0 text-sm font-bold">Aksi cepat</h3>
            </div>
            <span class="text-[11px] text-muted-foreground">Pintasan operasional harian</span>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2">
            <a href="index.php?page=admin_customers" class="bento-action">
                <i class="fas fa-users text-sm text-primary"></i>
                <span class="text-xs font-semibold leading-tight">Pelanggan</span>
            </a>
            <a href="index.php?page=admin_invoices" class="bento-action">
                <i class="fas fa-file-invoice text-sm text-primary"></i>
                <span class="text-xs font-semibold leading-tight">Tagihan</span>
            </a>
            <a href="index.php?page=admin_reports" class="bento-action">
                <i class="fas fa-chart-line text-sm text-primary"></i>
                <span class="text-xs font-semibold leading-tight">Laporan</span>
            </a>
            <a href="index.php?page=admin_expenses" class="bento-action">
                <i class="fas fa-receipt text-sm text-primary"></i>
                <span class="text-xs font-semibold leading-tight">Pengeluaran</span>
            </a>
            <a href="index.php?page=admin_create_invoice" class="bento-action bento-action-primary col-span-2 sm:col-span-1">
                <i class="fas fa-plus-circle text-sm"></i>
                <span class="text-xs font-semibold leading-tight">Invoice Ekst.</span>
            </a>
        </div>
    </section>

    <!-- HRD & Tim Lapangan -->
    <section class="bento-card lg:col-span-5 p-4">
        <div class="mb-3 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 min-w-0">
                <span class="bento-icon bg-signal-soft text-signal" style="width:1.75rem;height:1.75rem;border-radius:0.5rem;font-size:0.75rem;"><i class="fas fa-id-badge"></i></span>
                <h3 class="m-0 truncate text-sm font-bold">HRD &amp; Tim Lapangan</h3>
            </div>
            <a href="index.php?page=admin_hrd" class="shrink-0 text-xs font-semibold text-primary no-underline hover:underline">Kelola HRD &rarr;</a>
        </div>
        <div class="grid grid-cols-3 gap-2">
            <a href="index.php?page=admin_hrd&tab=attendance" class="bento-subtile block p-2.5 no-underline text-foreground">
                <div class="truncate text-[11px] font-medium text-muted-foreground">Hadir hari ini</div>
                <div class="mt-1 text-base font-extrabold tabular-nums text-signal"><?= $hrd_present_today ?><span class="text-xs font-semibold text-muted-foreground">/<?= $hrd_staff_total ?></span></div>
                <div class="truncate text-[10px] text-muted-foreground">Kolektor &amp; teknisi</div>
            </a>
            <a href="index.php?page=admin_hrd&tab=reimbursements" class="bento-subtile block p-2.5 no-underline text-foreground">
                <div class="truncate text-[11px] font-medium text-muted-foreground">Reimburse</div>
                <div class="mt-1 text-base font-extrabold tabular-nums <?= $hrd_pending_reimb > 0 ? 'text-danger' : 'text-foreground' ?>"><?= $hrd_pending_reimb ?></div>
                <div class="truncate text-[10px] text-muted-foreground">menunggu</div>
            </a>
            <a href="index.php?page=admin_hrd&tab=leaves" class="bento-subtile block p-2.5 no-underline text-foreground">
                <div class="truncate text-[11px] font-medium text-muted-foreground">Libur/Cuti</div>
                <div class="mt-1 text-base font-extrabold tabular-nums <?= $hrd_pending_leave > 0 ? 'text-accent-ink' : 'text-foreground' ?>"><?= $hrd_pending_leave ?></div>
                <div class="truncate text-[10px] text-muted-foreground">menunggu</div>
            </a>
        </div>
    </section>

</div>

<?php require __DIR__ . '/../components/finance_trend.php'; ?>

<!-- Reminder / broadcast widget (existing component) -->
<?php require __DIR__ . '/../components/wa_broadcast.php'; ?>

<!-- Bento Section 4: Operational Row -->
<div class="mt-3.5 grid grid-cols-1 xl:grid-cols-12 gap-3.5">

    <!-- Arrears per customer -->
    <section class="bento-card xl:col-span-7">
        <div class="flex items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
            <div class="flex items-center gap-2.5 min-w-0">
                <span class="bento-icon bg-danger-soft text-danger"><i class="fas fa-exclamation-triangle"></i></span>
                <div class="min-w-0">
                    <h3 class="m-0 text-[15px] font-bold">Tunggakan pelanggan</h3>
                    <p class="m-0 truncate text-xs text-muted-foreground">Lima pelanggan dengan tunggakan terbanyak</p>
                </div>
            </div>
            <a href="index.php?page=admin_invoices&filter_status=belum" class="ui-btn ui-btn-sm ui-btn-outline shrink-0">Lihat semua</a>
        </div>
        <?php if (empty($late_summary)): ?>
            <div class="px-5 py-10 text-center text-sm text-muted-foreground">Tidak ada tunggakan saat ini.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm">
                <thead>
                    <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                        <th class="px-4 py-2.5 font-semibold sm:px-5">Pelanggan</th>
                        <th class="px-3 py-2.5 font-semibold">Bulan</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Total</th>
                        <th class="px-4 py-2.5 text-right font-semibold sm:px-5">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($late_summary as $ls):
                    $phone = preg_replace('/[^0-9]/', '', $ls['contact'] ?? '');
                    $remind = 'Halo ' . $ls['name'] . ', mohon segera melunasi tunggakan sebesar Rp ' . number_format($ls['total_debt'], 0, ',', '.') . '. Terima kasih.';
                ?>
                    <tr class="border-t border-solid border-border">
                        <td class="px-4 py-3 sm:px-5">
                            <div class="font-semibold"><?= htmlspecialchars($ls['name']) ?></div>
                            <div class="text-xs text-muted-foreground"><?= htmlspecialchars($ls['contact']) ?></div>
                        </td>
                        <td class="px-3 py-3"><span class="ui-badge ui-badge-danger"><?= (int) $ls['months_owed'] ?> bln</span></td>
                        <td class="px-3 py-3 text-right font-bold tabular-nums text-danger whitespace-nowrap"><?= rp($ls['total_debt']) ?></td>
                        <td class="px-4 py-3 sm:px-5">
                            <div class="flex justify-end gap-1.5">
                                <button type="button" onclick="quickPay(<?= (int) $ls['cust_id'] ?>, <?= htmlspecialchars(json_encode($ls['name']), ENT_QUOTES) ?>, <?= (int) $ls['months_owed'] ?>, <?= (float) $ls['total_debt'] ?>)" class="ui-btn ui-btn-sm ui-btn-primary" title="Tandai lunas"><i class="fas fa-money-bill-wave"></i><span class="hidden sm:inline">Bayar</span></button>
                                <button type="button" onclick="sendWAGateway('<?= $phone ?>', <?= htmlspecialchars(json_encode($remind), ENT_QUOTES) ?>, 'https://wa.me/<?= $phone ?>', this)" class="ui-btn ui-btn-sm ui-btn-wa" title="Kirim pengingat WhatsApp"><i class="fab fa-whatsapp"></i><span class="hidden sm:inline">Tagih</span></button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Latest payments -->
    <section class="bento-card xl:col-span-5">
        <div class="flex items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
            <div class="flex items-center gap-2.5 min-w-0">
                <span class="bento-icon bg-signal-soft text-signal"><i class="fas fa-receipt"></i></span>
                <div class="min-w-0">
                    <h3 class="m-0 text-[15px] font-bold">Pembayaran terbaru</h3>
                    <p class="m-0 truncate text-xs text-muted-foreground">Sepuluh transaksi terakhir yang tercatat</p>
                </div>
            </div>
            <a href="index.php?page=admin_reports" class="ui-btn ui-btn-sm ui-btn-outline shrink-0">Laporan</a>
        </div>
        <?php if (empty($latest)): ?>
            <div class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada pembayaran yang tercatat.</div>
        <?php else: ?>
        <ul class="bento-scroll m-0 list-none p-0 max-h-[440px]">
            <?php foreach ($latest as $l): ?>
            <li class="flex items-center gap-3 border-t border-solid border-border px-4 py-3 first:border-t-0 sm:px-5">
                <span class="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-signal-soft text-signal"><i class="fas fa-check text-xs"></i></span>
                <div class="min-w-0 flex-1">
                    <div class="truncate text-sm font-semibold"><?= htmlspecialchars($l['customer_name']) ?></div>
                    <div class="truncate text-xs text-muted-foreground">Diterima <?= htmlspecialchars($l['receiver_name'] ?? 'Sistem') ?> &middot; <?= date('d M, H:i', strtotime($l['payment_date'])) ?></div>
                </div>
                <div class="shrink-0 text-right text-sm font-bold tabular-nums text-signal">+<?= rp($l['amount']) ?></div>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
</div>

<!-- Modal Pembayaran / Cicilan Cepat Dashboard -->
<div id="dashPayModal" class="fixed inset-0 z-[1000] items-center justify-center bg-black/50 p-4" style="display:none;">
    <div class="ui-card w-full max-w-md p-5 sm:p-6">
        <div class="mb-4 flex items-start justify-between gap-4">
            <div>
                <h3 class="m-0 text-lg font-bold">Pembayaran &amp; cicilan tunggakan</h3>
                <p class="m-0 mt-1 text-sm text-muted-foreground">Bayar lunas atau cicil sebagian untuk <strong id="dpCustName"></strong>.</p>
            </div>
            <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('dashPayModal').style.display='none'" aria-label="Tutup">&times;</button>
        </div>
        <form action="index.php?page=admin_invoices&action=mark_paid_bulk" method="POST">
<?= csrf_field() ?>
            <input type="hidden" name="customer_id" id="qp_cust_id">
            <input type="hidden" name="num_months" id="qp_num_months">

            <div class="mb-4 flex items-center justify-between rounded-md border border-solid border-border bg-muted/50 px-3.5 py-2.5 text-sm">
                <span class="text-muted-foreground">Sisa tunggakan (<span id="dpMonths">1</span> tagihan)</span>
                <strong class="tabular-nums text-danger" id="dpTotalDebtDisplay">Rp 0</strong>
            </div>

            <?php if (($_SESSION['user_role'] ?? '') === 'admin'): $pay_accounts = cash_company_accounts($db, (int)($_SESSION['tenant_id'] ?? 1)); $pay_last = intval($_SESSION['cash_last_account'] ?? 0); ?>
            <label class="mb-4 block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Uang masuk ke</span>
                <select name="account_id" class="form-control">
                    <?php foreach ($pay_accounts as $pa): ?><option value="<?= intval($pa['id']) ?>" <?= ($pay_last ? $pay_last === intval($pa['id']) : $pa['is_default']) ? 'selected' : '' ?>><?= htmlspecialchars($pa['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>

            <label class="mb-3 block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Nominal yang dibayar sekarang (Rp)</span>
                <input type="number" name="pay_amount" id="dpPayAmountInput" class="form-control text-lg font-extrabold tabular-nums" min="1" step="any" required oninput="updateDashPayCalc()">
                <div class="mt-1.5 flex flex-wrap gap-1.5">
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-xs" onclick="setDashPayQuick('full')">Bayar lunas</button>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-xs" onclick="setDashPayQuick('one')">1 bulan</button>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-xs" onclick="setDashPayQuick('half')">Cicil 50%</button>
                </div>
            </label>

            <div class="mb-5 rounded-md bg-muted p-4">
                <div class="flex items-center justify-between gap-2">
                    <div class="text-xs font-medium text-muted-foreground">Diterima sekarang</div>
                    <span id="dpStatusBadge" class="ui-badge ui-badge-signal">Lunas sepenuhnya</span>
                </div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal" id="dpPaidDisplay">Rp 0</div>
                <div class="mt-2 flex items-center justify-between border-t border-solid border-border pt-2 text-xs">
                    <span class="text-muted-foreground">Sisa tunggakan setelah bayar:</span>
                    <strong class="tabular-nums text-danger" id="dpSisaDisplay">Rp 0</strong>
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('dashPayModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary">Proses pembayaran</button>
            </div>
        </form>
    </div>
</div>

<script>
let dpState = { total: 0, months: 1 };
function fmtDashRp(v) { return 'Rp ' + new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(Math.max(0, Math.round(v || 0))); }
function quickPay(custId, name, months, total) {
    dpState = { total: Math.round(total || 0), months: Math.max(1, parseInt(months) || 1) };
    document.getElementById('qp_cust_id').value = custId;
    document.getElementById('qp_num_months').value = dpState.months;
    document.getElementById('dpCustName').textContent = name;
    document.getElementById('dpMonths').textContent = dpState.months;
    document.getElementById('dpTotalDebtDisplay').textContent = fmtDashRp(dpState.total);
    const inp = document.getElementById('dpPayAmountInput');
    inp.max = dpState.total;
    inp.value = dpState.total;
    updateDashPayCalc();
    document.getElementById('dashPayModal').style.display = 'flex';
}
function setDashPayQuick(mode) {
    let val = dpState.total;
    if (mode === 'half') val = Math.round(dpState.total / 2);
    else if (mode === 'one') val = Math.round(dpState.total / dpState.months);
    document.getElementById('dpPayAmountInput').value = Math.max(1, val);
    updateDashPayCalc();
}
function updateDashPayCalc() {
    const inp = document.getElementById('dpPayAmountInput');
    let paid = parseInt(inp.value) || 0;
    if (paid > dpState.total) { paid = dpState.total; inp.value = paid; }
    const sisa = Math.max(0, dpState.total - paid);
    document.getElementById('dpPaidDisplay').textContent = fmtDashRp(paid);
    document.getElementById('dpSisaDisplay').textContent = fmtDashRp(sisa);
    const b = document.getElementById('dpStatusBadge');
    if (b) {
        b.className = (sisa <= 0 && paid > 0) ? 'ui-badge ui-badge-signal' : 'ui-badge ui-badge-accent';
        b.textContent = (sisa <= 0 && paid > 0) ? 'Lunas sepenuhnya' : 'Cicilan (masih ada sisa)';
    }
}

// Refresh the summary numbers without reloading the page
async function updateDashboardStats() {
    try {
        const response = await fetch('index.php?page=admin_dashboard&ajax=stats');
        if (!response.ok) return;
        const data = await response.json();
        const updateEl = (id, val) => {
            const el = document.getElementById(id);
            if (!el || el.innerText === val) return;
            el.innerText = val;
            el.style.transition = 'background-color .6s ease';
            el.style.borderRadius = '6px';
            el.style.backgroundColor = 'rgba(227, 155, 10, 0.28)';
            setTimeout(() => { el.style.backgroundColor = ''; }, 900);
        };
        updateEl('stat-retail-count', data.retail_count);
        updateEl('stat-retail-est', 'Estimasi ' + data.retail_est + ' / bulan');
        updateEl('stat-mitra-count', data.mitra_count);
        updateEl('stat-mitra-est', 'Estimasi ' + data.mitra_est + ' / bulan');
        updateEl('stat-baru-count', data.baru_count);
        updateEl('stat-piutang-all', data.piutang_all);
        updateEl('stat-piutang-c', data.piutang_c + ' pelanggan menunggak');
        updateEl('stat-koleksi-all', data.koleksi_all);
        updateEl('stat-cash-all', data.cash_all);
        updateEl('stat-inv-external', data.ext_total);
        updateEl('stat-ext-count', data.ext_count + ' invoice');
        if (typeof data.cash_pct !== 'undefined') {
            const bar = document.getElementById('stat-cash-bar');
            if (bar) bar.style.width = data.cash_pct + '%';
            const lbl = document.getElementById('stat-cash-pct-label');
            if (lbl && data.est_total) lbl.innerText = data.cash_pct + '% dari estimasi ' + data.est_total + ' / bln';
        }
        const badgeText = document.getElementById('statsUpdatedText');
        if (badgeText) badgeText.innerText = 'Diperbarui ' + new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
    } catch (error) {
        console.error('Failed to update stats:', error);
    }
}
setInterval(updateDashboardStats, 45000);
</script>
