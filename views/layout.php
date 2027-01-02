<?php
// Fetch minimal settings early so we can set favicon in <head>
$tenant_id_layout_head = $_SESSION['tenant_id'] ?? 1;
$__layout_settings = $db->query("SELECT company_name, company_logo, site_url FROM settings WHERE tenant_id = $tenant_id_layout_head")->fetch();
if (!$__layout_settings) {
    $__layout_settings = $db->query("SELECT company_name, company_logo, site_url FROM settings WHERE id=1")->fetch();
}
$__favicon_src = '';
if (!empty($__layout_settings['company_logo'])) {
    if (preg_match('/^https?:\/\//', $__layout_settings['company_logo'])) {
        $__favicon_src = $__layout_settings['company_logo'];
    } else {
        $__favicon_src = '/' . str_replace(' ', '%20', ltrim($__layout_settings['company_logo'], '/'));
    }
}

$site_settings = $__layout_settings;
$app_base_url = rtrim($site_settings['site_url'] ?? '', '/');
$logo_src = $__favicon_src;
$company_name = $site_settings['company_name'] ?? 'BILLING';
$role = $_SESSION['user_role'] ?? 'guest';
$date_from = $date_from ?? '';
$date_to = $date_to ?? '';

// Page titles for the top bar
$page_titles = [
    'admin_dashboard' => 'Dashboard Admin',
    'admin_customers' => 'Manajemen Pelanggan',
    'admin_new_customers' => 'Pelanggan Baru',
    'admin_assets' => 'Manajemen Aset (OLT/ODP)',

    'admin_invoices' => 'Manajemen Tagihan',
    'admin_partner_dashboard' => 'Dashboard Mitra',
    'admin_pks' => 'PKS Kemitraan (T3 Komdigi)',
    'admin_create_invoice' => 'Invoice Eksternal',
    'admin_edit_quick_invoice' => 'Edit Invoice',
    'admin_audit' => 'Jejak Audit',
    'admin_receivables' => 'Umur Piutang',
    'admin_cash' => 'Kas & Bank',
    'admin_expenses' => 'Manajemen Pengeluaran',
    'admin_reports' => 'Laporan Keuangan',
    'admin_report_assets' => 'Laporan Inventaris Aset',
    'admin_lko_report' => 'Laporan LKO Komdigi',
    'admin_executive_kpi' => 'Executive Financial & KPI',
    'admin_updater' => 'Update System',
    'admin_updater_run' => 'Update System',
    'admin_banners' => 'Manajemen Banner Informasi',
    'admin_landing' => 'Pengaturan Web Profil',
    'admin_users' => 'Akses Pengguna',
    'admin_hrd' => 'HRD & Karyawan',
    'staff_portal' => 'Portal Karyawan',
    'admin_wa_gateway' => 'Manajemen Perangkat WhatsApp',
    'admin_settings' => 'Pengaturan Perusahaan',
    'admin_backup' => 'Backup & Restore Database',
    'admin_router' => 'Router',
    'admin_packages' => 'Manajemen Paket',
    'admin_areas' => 'Manajemen Area',
    'admin_auto_invoice' => 'Auto Tagihan',
    'admin_license' => 'Lisensi',
    'admin_temp_customers' => 'Pelanggan Sementara',
    'admin_data_validation' => 'Validasi Data',
    'database_audit' => 'Audit Database',
    'cleanup_orphans' => 'Pembersihan Data',
    'change_password' => 'Ganti Password',
    'change_password_post' => 'Ganti Password',
    'collector' => 'Dashboard Penagih',
    'collector_settings' => 'Profil & WhatsApp',
    'partner' => 'Dashboard Mitra',
    'partner_collection' => 'Penagihan Lapangan',
    'partner_settings' => 'Pengaturan Profil Mitra',
    'partner_isp_invoices' => 'Tagihan ke ISP',
    'partner_reports' => 'Laporan Keuangan',
    'partner_backup' => 'Backup & Restore Mitra',
    'partner_wa_device' => 'Perangkat WhatsApp',
];
$topbar_title = $page_titles[$page] ?? '';
if ($page === 'admin_settings') {
    $__st = $_GET['tab'] ?? 'profil';
    if ($__st === 'whatsapp') $topbar_title = 'Template WhatsApp';
    elseif ($__st === 'system') $topbar_title = 'Sistem & Update';
    else $topbar_title = 'Profil Perusahaan';
}

/** Sidebar link helper: $active is a boolean computed by the caller. */
function nav_item(string $href, string $icon, string $label, bool $active, string $extra = ''): string {
    $cls = $active ? 'nav-item-active' : '';
    return '<a href="' . htmlspecialchars($href) . '" class="nav-item ' . $cls . '"' . ($active ? ' aria-current="page"' : '') . '>'
        . '<i class="' . $icon . ' w-5 text-center text-[15px] opacity-85"></i><span class="truncate">' . $label . '</span>' . $extra . '</a>';
}
function nav_heading(string $text): string {
    return '<div class="nav-heading mt-4 mb-1 px-2.5 text-[11px] font-medium">' . $text . '</div>';
}
?>
<!DOCTYPE html>
<html lang="id"<?= theme_attr() ?>>
<head>
<?= theme_boot_script() ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= htmlspecialchars($topbar_title ?: 'Billing') ?> · <?= htmlspecialchars($company_name) ?></title>
    <?php if (!empty($__favicon_src)): ?>
        <link rel="icon" href="<?= htmlspecialchars($__favicon_src) ?>" sizes="any">
    <?php else: ?>
        <link rel="icon" href="public/icons/icon-192.png" type="image/png">
    <?php endif; ?>
<?= pwa_head_tags() ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="preload" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" as="style" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"></noscript>
    <link rel="stylesheet" href="<?= asset_url('public/style.css') ?>">
    <link rel="stylesheet" href="<?= asset_url('public/ui.css') ?>">
    <link rel="stylesheet" href="<?= asset_url('public/eb-icons.css') ?>">
    <link rel="stylesheet" href="<?= asset_url('public/tw-app.css') ?>">
    <script>
        // Global WhatsApp API Constants (Available to all sub-views)
        window.WAGatewayCID = '<?= ($_SESSION["user_role"] === "admin") ? "admin_" . ($_SESSION["tenant_id"] ?? 1) : "u_" . ($_SESSION["user_id"] ?? "guest") ?>';
        window.WAApiProxy = 'wa_proxy.php?path=';
        window.APP_PAGE = <?= json_encode($page ?? '') ?>;
        window.APP_ROLE = <?= json_encode($role ?? 'guest') ?>;

        /** CSRF: every state-changing request carries the session token. */
        window.CSRF_TOKEN = '<?= htmlspecialchars(csrf_token(), ENT_QUOTES) ?>';
        (function () {
            const TOKEN = window.CSRF_TOKEN;

            // 1. fetch(): add X-CSRF-Token to every non-GET request.
            const nativeFetch = window.fetch;
            window.fetch = function (input, init) {
                init = init || {};
                const method = String(init.method || 'GET').toUpperCase();
                if (method !== 'GET' && method !== 'HEAD') {
                    const h = new Headers(init.headers || {});
                    if (!h.has('X-CSRF-Token')) h.set('X-CSRF-Token', TOKEN);
                    init.headers = h;
                }
                return nativeFetch.call(this, input, init);
            };

            // 2. Forms: guarantee a _token field on every POST form, including
            //    forms built or emptied by JavaScript before form.submit().
            function ensureToken(form) {
                if (!(form instanceof HTMLFormElement)) return;
                if (String(form.method || 'get').toLowerCase() !== 'post') return;
                if (form.querySelector('input[name="_token"]')) return;
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = '_token'; i.value = TOKEN;
                form.appendChild(i);
            }
            const nativeSubmit = HTMLFormElement.prototype.submit;
            HTMLFormElement.prototype.submit = function () { ensureToken(this); return nativeSubmit.apply(this, arguments); };
            document.addEventListener('submit', function (e) { ensureToken(e.target); }, true);

            // 3. Links with data-method="post": submit as a POST form instead of
            //    navigating. Runs after any inline onclick confirm(); if that
            //    returned false the click is already cancelled and we do nothing.
            document.addEventListener('click', function (e) {
                const a = e.target.closest && e.target.closest('a[data-method="post"]');
                if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey) return;
                e.preventDefault();
                const f = document.createElement('form');
                f.method = 'post'; f.action = a.getAttribute('href'); f.style.display = 'none';
                if (a.target) f.target = a.target;
                ensureToken(f);
                document.body.appendChild(f);
                f.submit();
            });
        })();

        /** UI TOGGLES (defined early so inline onclick handlers always work) */
        window.toggleSidebar = function () {
            const s = document.getElementById('appSidebar'), o = document.getElementById('sidebarOverlay');
            if (!s || !o) return;
            const open = s.classList.contains('-translate-x-full');
            s.classList.toggle('-translate-x-full', !open);
            o.classList.toggle('hidden', !open);
            document.body.style.overflow = open ? 'hidden' : '';
        };
        window.closeSidebar = function () {
            const s = document.getElementById('appSidebar'), o = document.getElementById('sidebarOverlay');
            if (s) s.classList.add('-translate-x-full');
            if (o) o.classList.add('hidden');
            document.body.style.overflow = '';
        };
        window.safeToggleSidebar = window.toggleSidebar;
        window.toggleDropdown = function (el) {
            try { if (el && el.parentElement) el.parentElement.classList.toggle('open'); } catch (e) {}
        };

        // Universal invoice edit modal opener — ensures the edit modal can be
        // triggered even if page-specific JS fails to load. Buttons should
        // include the class `btn-edit-invoice` and data attributes.
        window.openInvoiceEditModal = function (id, amount, discount, date) {
            try {
                const modal = document.getElementById('editInvoiceModal');
                if (!modal) return false;
                const setVal = (sel, v) => { const el = document.getElementById(sel); if (el) el.value = v ?? ''; };
                setVal('editInvId', id);
                setVal('editInvAmount', amount);
                setVal('editInvDiscount', discount || 0);
                setVal('editInvDate', date || '');
                const title = document.getElementById('editTitle'); if (title) title.innerText = 'Edit INV-' + String(id).padStart(5, '0');
                modal.style.display = 'flex';
                return true;
            } catch (e) { console.warn('openInvoiceEditModal error', e); return false; }
        };
        document.addEventListener('click', function (ev) {
            try {
                const btn = ev.target.closest && ev.target.closest('.btn-edit-invoice');
                if (!btn) return;
                ev.preventDefault();
                window.openInvoiceEditModal(
                    btn.dataset.invId || btn.getAttribute('data-inv-id'),
                    btn.dataset.invAmount || btn.getAttribute('data-inv-amount'),
                    btn.dataset.invDiscount || btn.getAttribute('data-inv-discount'),
                    btn.dataset.invDate || btn.getAttribute('data-inv-date')
                );
            } catch (e) { /* swallow */ }
        }, true);
    </script>
</head>
<body class="ui-shell min-h-screen">

<div class="lg:grid lg:grid-cols-[232px_minmax(0,1fr)] min-h-screen">

    <!-- Sidebar: fixed drawer on small screens, static column from lg -->
    <div id="sidebarOverlay" class="fixed inset-0 z-40 bg-black/50 hidden lg:hidden" onclick="closeSidebar()"></div>
    <aside id="appSidebar" class="app-sidebar fixed inset-y-0 left-0 z-50 flex w-[232px] -translate-x-full flex-col transition-transform duration-200 lg:sticky lg:top-0 lg:h-screen lg:translate-x-0">
        <div class="relative flex shrink-0 flex-col items-center gap-2 border-b border-solid border-border px-4 py-3">
            <?php if ($logo_src): ?>
                <?php // Company logos are wide banners (this one is 4,9:1), so the plate follows the
                      // logo instead of boxing it into a square. Stacked and centred, with the legal
                      // name underneath. ?>
                <span class="inline-flex max-w-full items-center justify-center rounded-lg border border-solid border-border bg-white p-1.5">
                    <img src="<?= htmlspecialchars($logo_src) ?>" alt="<?= htmlspecialchars($company_name) ?>" decoding="async" class="h-7 w-auto max-w-[172px] object-contain">
                </span>
            <?php else: ?>
                <span class="grid h-9 w-9 shrink-0 place-items-center rounded-lg border border-solid border-border bg-muted text-foreground"><i class="fas fa-wifi text-[15px]"></i></span>
            <?php endif; ?>
            <div class="max-w-full truncate text-center text-[12.5px] font-semibold leading-tight text-sidebar-foreground"><?= htmlspecialchars($company_name) ?></div>
            <button type="button" class="absolute right-2 top-2 grid h-8 w-8 place-items-center rounded-md border-0 bg-transparent text-muted-foreground hover:bg-muted lg:hidden cursor-pointer" onclick="closeSidebar()" aria-label="Tutup menu"><i class="fas fa-times"></i></button>
        </div>

        <nav class="app-sidebar-nav flex-1 overflow-y-auto px-3 pb-4">
            <?php
                $hrd_pending_reimb = in_array($role, ['admin', 'bendahara'], true) && function_exists('hrd_pending_reimbursement_count')
                    ? hrd_pending_reimbursement_count($db, (int)($_SESSION['tenant_id'] ?? 1))
                    : 0;
                $hrd_pending_leave = in_array($role, ['admin', 'bendahara'], true) && function_exists('hrd_pending_leave_count')
                    ? hrd_pending_leave_count($db, (int)($_SESSION['tenant_id'] ?? 1))
                    : 0;
                $hrd_pending_kasbon = in_array($role, ['admin', 'bendahara'], true) && function_exists('hrd_pending_kasbon_count')
                    ? hrd_pending_kasbon_count($db, (int)($_SESSION['tenant_id'] ?? 1))
                    : 0;
                $hrd_pending_ot = in_array($role, ['admin', 'bendahara'], true) && function_exists('hrd_pending_overtime_count')
                    ? hrd_pending_overtime_count($db, (int)($_SESSION['tenant_id'] ?? 1))
                    : 0;
                $hrd_pending_field_att = in_array($role, ['admin', 'bendahara'], true) && function_exists('hrd_pending_field_attendance_count')
                    ? hrd_pending_field_attendance_count($db, (int)($_SESSION['tenant_id'] ?? 1))
                    : 0;
                $hrd_att_badge = $hrd_pending_field_att > 0
                    ? '<span class="ml-auto rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white">' . $hrd_pending_field_att . '</span>'
                    : '';
                $hrd_reimb_badge = $hrd_pending_reimb > 0
                    ? '<span class="ml-auto rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white">' . $hrd_pending_reimb . '</span>'
                    : '';
                $hrd_leave_badge = $hrd_pending_leave > 0
                    ? '<span class="ml-auto rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white">' . $hrd_pending_leave . '</span>'
                    : '';
                $hrd_kasbon_badge = $hrd_pending_kasbon > 0
                    ? '<span class="ml-auto rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white">' . $hrd_pending_kasbon . '</span>'
                    : '';
                $hrd_ot_badge = $hrd_pending_ot > 0
                    ? '<span class="ml-auto rounded-full bg-danger px-1.5 py-0.5 text-[10px] font-bold leading-none text-white">' . $hrd_pending_ot . '</span>'
                    : '';
                $hrd_tab_nav = $_GET['tab'] ?? 'attendance';
                $staff_tab_nav = $_GET['tab'] ?? 'attendance';
            ?>
            <?php if ($role === 'admin'): ?>
                <?= nav_heading('Operasional') ?>
                <?= nav_item('index.php?page=admin_dashboard', 'fas fa-home', 'Dashboard', $page == 'admin_dashboard') ?>
                <?= nav_item('index.php?page=admin_customers&filter_type=customer', 'fas fa-users', 'Pelanggan Rumahan', $page == 'admin_customers' && ($_GET['filter_type'] ?? '') == 'customer') ?>
                <?= nav_item('index.php?page=admin_new_customers', 'fas fa-star', 'Pelanggan Baru', $page == 'admin_new_customers') ?>
                <?= nav_item('index.php?page=admin_customers&filter_type=partner', 'fas fa-handshake', 'Kemitraan (B2B)', $page == 'admin_customers' && ($_GET['filter_type'] ?? '') == 'partner') ?>
                <?= nav_item('index.php?page=admin_partner_dashboard', 'fas fa-chart-pie', 'Dashboard Mitra', $page == 'admin_partner_dashboard') ?>
                <?= nav_item('index.php?page=admin_pks', 'fas fa-file-signature', 'PKS Mitra (T3)', $page == 'admin_pks') ?>

                <?= nav_heading('Keuangan') ?>
                <?= nav_item('index.php?page=admin_invoices&filter_type=customer', 'fas fa-file-invoice-dollar', 'Tagihan Pelanggan', $page == 'admin_invoices' && ($_GET['filter_type'] ?? '') == 'customer' && ($filter_status ?? '') != 'belum') ?>
                <?= nav_item('index.php?page=admin_invoices&filter_type=partner', 'fas fa-handshake', 'Tagihan Kemitraan', $page == 'admin_invoices' && ($_GET['filter_type'] ?? '') == 'partner') ?>
                <?= nav_item('index.php?page=admin_create_invoice', 'fas fa-file-invoice', 'Invoice Eksternal', $page == 'admin_create_invoice') ?>
                <?= nav_item('index.php?page=admin_expenses', 'fas fa-wallet', 'Pengeluaran / Biaya', $page == 'admin_expenses') ?>
                <?= nav_item('index.php?page=admin_cash', 'fas fa-vault', 'Kas & Bank', $page == 'admin_cash') ?>
                <?= nav_item('index.php?page=admin_receivables', 'fas fa-hourglass-half', 'Umur Piutang', $page == 'admin_receivables') ?>

                <?= nav_heading('Laporan') ?>
                <?= nav_item('index.php?page=admin_executive_kpi', 'fas fa-chart-area', 'Executive KPI & BEP', $page == 'admin_executive_kpi') ?>
                <?= nav_item('index.php?page=admin_reports', 'fas fa-chart-line', 'Laporan Keuangan', $page == 'admin_reports') ?>
                <?= nav_item('index.php?page=admin_lko_report', 'fas fa-landmark', 'Laporan LKO Komdigi', $page == 'admin_lko_report') ?>
                <?= nav_item('index.php?page=admin_report_assets', 'fas fa-file-contract', 'Laporan Aset', $page == 'admin_report_assets') ?>

                <?= nav_heading('Infrastruktur') ?>
                <?= nav_item('index.php?page=admin_router', 'fas fa-network-wired', 'Router', $page == 'admin_router') ?>
                <?= nav_item('index.php?page=admin_assets', 'fas fa-boxes', 'Aset Perusahaan', $page == 'admin_assets') ?>


                <?= nav_heading('Data master') ?>
                <?= nav_item('index.php?page=admin_packages', 'fas fa-box', 'Manajemen Paket', $page == 'admin_packages') ?>
                <?= nav_item('index.php?page=admin_areas', 'fas fa-map-marker-alt', 'Manajemen Area', $page == 'admin_areas') ?>
                <?= nav_item('index.php?page=admin_users', 'fas fa-user-shield', 'Akses Pengguna', $page == 'admin_users') ?>

                <?= nav_heading('HRD & Karyawan') ?>
                <?= nav_item('index.php?page=admin_hrd&tab=employees', 'fas fa-id-card', 'Data Karyawan &amp; Gaji', $page == 'admin_hrd' && $hrd_tab_nav == 'employees') ?>
                <?= nav_item('index.php?page=admin_hrd&tab=kasbon', 'fas fa-hand-holding-usd', 'Kasbon Karyawan', $page == 'admin_hrd' && $hrd_tab_nav == 'kasbon', $hrd_kasbon_badge) ?>
                <?= nav_item('index.php?page=admin_hrd&tab=overtime', 'fas fa-clock', 'Lembur (PP 35/2021)', $page == 'admin_hrd' && $hrd_tab_nav == 'overtime', $hrd_ot_badge) ?>
                <?= nav_item('index.php?page=admin_hrd&tab=attendance', 'fas fa-user-check', 'Absensi Karyawan', $page == 'admin_hrd' && $hrd_tab_nav == 'attendance', $hrd_att_badge) ?>
                <?= nav_item('index.php?page=admin_hrd&tab=leaves', 'fas fa-calendar-check', 'Libur &amp; Cuti', $page == 'admin_hrd' && $hrd_tab_nav == 'leaves', $hrd_leave_badge) ?>
                <?= nav_item('index.php?page=admin_hrd&tab=contracts', 'fas fa-file-signature', 'Kontrak PKWT / PKWTT', $page == 'admin_hrd' && $hrd_tab_nav == 'contracts') ?>
                <?= nav_item('index.php?page=admin_hrd&tab=jobdesks', 'fas fa-briefcase', 'Jobdesk Kontrak', $page == 'admin_hrd' && $hrd_tab_nav == 'jobdesks') ?>
                <?= nav_item('index.php?page=admin_hrd&tab=reimbursements', 'fas fa-receipt', 'Reimbursement', $page == 'admin_hrd' && $hrd_tab_nav == 'reimbursements', $hrd_reimb_badge) ?>

                <?= nav_heading('Pengaturan') ?>
                <?= nav_item('index.php?page=admin_settings&tab=profil', 'fas fa-building', 'Profil Perusahaan', $page == 'admin_settings' && ($_GET['tab'] ?? 'profil') == 'profil') ?>
                <?= nav_item('index.php?page=admin_settings&tab=whatsapp', 'fas fa-comment-dots', 'Template WhatsApp', $page == 'admin_settings' && ($_GET['tab'] ?? '') == 'whatsapp') ?>
                <?= nav_item('index.php?page=admin_wa_gateway', 'fab fa-whatsapp', 'WA Perangkat', $page == 'admin_wa_gateway', '<span class="wa-status-sidebar-badge ml-auto"></span>') ?>
                <?= nav_item('index.php?page=admin_landing', 'fas fa-globe', 'Web Profil', $page == 'admin_landing') ?>
                <?= nav_item('index.php?page=admin_banners', 'fas fa-scroll', 'Banner Informasi', $page == 'admin_banners') ?>
                <?= nav_item('index.php?page=admin_backup', 'fas fa-shield-alt', 'Backup & Restore', $page == 'admin_backup') ?>
                <?= nav_item('index.php?page=admin_audit', 'fas fa-clipboard-list', 'Jejak Audit', $page == 'admin_audit') ?>
                <?= nav_item('index.php?page=admin_settings&tab=system', 'fas fa-sliders-h', 'Sistem & Update', ($page == 'admin_settings' && ($_GET['tab'] ?? '') == 'system') || $page == 'admin_updater' || $page == 'admin_updater_run' || $page == 'admin_auto_invoice') ?>

            <?php elseif ($role === 'bendahara'): ?>
                <?= nav_heading('Keuangan') ?>
                <?= nav_item('index.php?page=admin_dashboard', 'fas fa-home', 'Dashboard', $page == 'admin_dashboard') ?>
                <?= nav_item('index.php?page=admin_cash', 'fas fa-vault', 'Kas & Bank', $page == 'admin_cash') ?>
                <?= nav_item('index.php?page=admin_expenses', 'fas fa-wallet', 'Pengeluaran / Biaya', $page == 'admin_expenses') ?>
                <?= nav_item('index.php?page=admin_receivables', 'fas fa-hourglass-half', 'Umur Piutang', $page == 'admin_receivables') ?>

                <?= nav_heading('Tagihan') ?>
                <?= nav_item('index.php?page=admin_invoices&filter_type=customer', 'fas fa-file-invoice-dollar', 'Tagihan Pelanggan', $page == 'admin_invoices' && ($_GET['filter_type'] ?? '') == 'customer') ?>
                <?= nav_item('index.php?page=admin_invoices&filter_type=partner', 'fas fa-handshake', 'Tagihan Kemitraan', $page == 'admin_invoices' && ($_GET['filter_type'] ?? '') == 'partner') ?>
                <?= nav_item('index.php?page=admin_create_invoice', 'fas fa-file-invoice', 'Invoice Eksternal', $page == 'admin_create_invoice') ?>
                <?= nav_item('index.php?page=admin_partner_dashboard', 'fas fa-chart-pie', 'Dashboard Mitra', $page == 'admin_partner_dashboard') ?>
                <?= nav_item('index.php?page=admin_pks', 'fas fa-file-signature', 'PKS Mitra (T3)', $page == 'admin_pks') ?>

                <?= nav_heading('Laporan') ?>
                <?= nav_item('index.php?page=admin_executive_kpi', 'fas fa-chart-area', 'Executive KPI & BEP', $page == 'admin_executive_kpi') ?>
                <?= nav_item('index.php?page=admin_reports', 'fas fa-chart-line', 'Laporan Keuangan', $page == 'admin_reports') ?>
                <?= nav_item('index.php?page=admin_lko_report', 'fas fa-landmark', 'Laporan LKO Komdigi', $page == 'admin_lko_report') ?>
                <?= nav_item('index.php?page=admin_report_assets', 'fas fa-file-contract', 'Laporan Aset', $page == 'admin_report_assets') ?>
                <?= nav_item('index.php?page=admin_audit', 'fas fa-clipboard-list', 'Jejak Audit', $page == 'admin_audit') ?>

                <?= nav_heading('Data') ?>
                <?= nav_item('index.php?page=admin_customers&filter_type=customer', 'fas fa-users', 'Pelanggan Rumahan', $page == 'admin_customers' && ($_GET['filter_type'] ?? '') == 'customer') ?>
                <?= nav_item('index.php?page=admin_packages', 'fas fa-box', 'Manajemen Paket', $page == 'admin_packages') ?>

                <?= nav_heading('HRD & Karyawan') ?>
                <?= nav_item('index.php?page=admin_hrd&tab=employees', 'fas fa-id-card', 'Data Karyawan &amp; Gaji', $page == 'admin_hrd' && $hrd_tab_nav == 'employees') ?>
                <?= nav_item('index.php?page=admin_hrd&tab=kasbon', 'fas fa-hand-holding-usd', 'Kasbon Karyawan', $page == 'admin_hrd' && $hrd_tab_nav == 'kasbon', $hrd_kasbon_badge) ?>
                <?= nav_item('index.php?page=admin_hrd&tab=overtime', 'fas fa-clock', 'Lembur (PP 35/2021)', $page == 'admin_hrd' && $hrd_tab_nav == 'overtime', $hrd_ot_badge) ?>
                <?= nav_item('index.php?page=admin_hrd&tab=reimbursements', 'fas fa-receipt', 'Reimbursement', $page == 'admin_hrd' && $hrd_tab_nav == 'reimbursements', $hrd_reimb_badge) ?>
                <?= nav_item('index.php?page=admin_hrd&tab=leaves', 'fas fa-calendar-check', 'Libur &amp; Cuti', $page == 'admin_hrd' && $hrd_tab_nav == 'leaves', $hrd_leave_badge) ?>

            <?php elseif ($role === 'collector'): ?>
                <?php $cq = "&date_from=" . urlencode($date_from) . "&date_to=" . urlencode($date_to); $ct = $coll_tab ?? 'summary'; ?>
                <?= nav_heading('Penagihan lapangan') ?>
                <?= nav_item("index.php?page=collector&tab=summary$cq", 'fas fa-home', 'Dashboard', $page == 'collector' && $ct == 'summary') ?>
                <?= nav_item("index.php?page=collector&tab=tugas$cq", 'fas fa-clock', 'Belum Lunas', $page == 'collector' && $ct == 'tugas') ?>
                <?= nav_item("index.php?page=collector&tab=lunas$cq", 'fas fa-check-circle', 'Lunas Bayar', $page == 'collector' && $ct == 'lunas') ?>
                <?= nav_item("index.php?page=collector&tab=pelanggan$cq", 'fas fa-users', 'Daftar Pelanggan', $page == 'collector' && $ct == 'pelanggan') ?>

                <?= nav_heading('Utility') ?>
                <?= nav_item('index.php?page=staff_portal', 'fas fa-user-check', 'Absensi &amp; Klaim', $page == 'staff_portal') ?>
                <?= nav_item('index.php?page=admin_wa_gateway', 'fab fa-whatsapp', 'WhatsApp Perangkat', $page == 'admin_wa_gateway', '<span class="wa-status-sidebar-badge ml-auto"></span>') ?>
                <?= nav_item('index.php?page=collector_settings', 'fas fa-user-cog', 'Profil & WhatsApp', $page == 'collector_settings') ?>


            <?php elseif ($role === 'partner'): ?>
                <?= nav_heading('Dashboard mitra') ?>
                <?= nav_item('index.php?page=partner', 'fas fa-home', 'Ringkasan Utama', $page == 'partner') ?>
                <?= nav_item('index.php?page=partner_collection', 'fas fa-motorcycle', 'Penagihan Lapangan', $page == 'partner_collection' && ($_GET['tab'] ?? '') != 'pelanggan') ?>
                <?= nav_item('index.php?page=partner_collection&tab=pelanggan', 'fas fa-users', 'Pelanggan Saya', $page == 'partner_collection' && ($_GET['tab'] ?? '') == 'pelanggan') ?>
                <?= nav_item('index.php?page=admin_packages', 'fas fa-box', 'Paket Layanan', $page == 'admin_packages') ?>

                <?= nav_heading('Keuangan & tools') ?>
                <div class="nav-group <?= in_array($page, ['partner_isp_invoices', 'partner_reports', 'admin_expenses']) ? 'open' : '' ?>">
                    <button type="button" class="nav-item w-full text-left bg-transparent border-0 cursor-pointer" onclick="toggleDropdown(this)">
                        <i class="fas fa-wallet w-5 text-center text-[15px] opacity-85"></i><span class="flex-1">Administrasi Keuangan</span><i class="fas fa-chevron-down nav-chevron text-[11px] transition-transform"></i>
                    </button>
                    <div class="nav-group-body ml-4 border-l border-solid border-border pl-2">
                        <?= nav_item('index.php?page=partner_reports', 'fas fa-chart-line', 'Laporan Keuangan', $page == 'partner_reports') ?>
                        <?= nav_item('index.php?page=partner_isp_invoices', 'fas fa-receipt', 'Tagihan Ke ISP', $page == 'partner_isp_invoices') ?>
                        <?= nav_item('index.php?page=admin_expenses', 'fas fa-wallet', 'Catat Pengeluaran', $page == 'admin_expenses') ?>
                    </div>
                </div>
                <?= nav_item('index.php?page=partner_backup', 'fas fa-shield-alt', 'Backup & Restore', $page == 'partner_backup') ?>
                <?= nav_item('index.php?page=partner_settings', 'fas fa-cog', 'Profil & Branding', $page == 'partner_settings') ?>
                <?= nav_item('index.php?page=partner_wa_device', 'fab fa-whatsapp', 'Perangkat WhatsApp', $page == 'partner_wa_device', '<span class="wa-status-sidebar-badge ml-auto"></span>') ?>
            <?php elseif ($role === 'teknisi'): ?>
                <?= nav_heading('Portal Karyawan') ?>
                <?= nav_item('index.php?page=staff_portal&tab=attendance', 'fas fa-camera', 'Absensi Wajah', $page == 'staff_portal' && $staff_tab_nav == 'attendance') ?>
                <?= nav_item('index.php?page=staff_portal&tab=leave', 'fas fa-calendar-check', 'Libur &amp; Cuti', $page == 'staff_portal' && $staff_tab_nav == 'leave') ?>
                <?= nav_item('index.php?page=staff_portal&tab=wage', 'fas fa-money-bill-wave', 'Upah &amp; Rincian', $page == 'staff_portal' && $staff_tab_nav == 'wage') ?>
                <?= nav_item('index.php?page=staff_portal&tab=kasbon', 'fas fa-hand-holding-usd', 'Kasbon', $page == 'staff_portal' && $staff_tab_nav == 'kasbon') ?>
                <?= nav_item('index.php?page=staff_portal&tab=overtime', 'fas fa-clock', 'Lembur', $page == 'staff_portal' && $staff_tab_nav == 'overtime') ?>
                <?= nav_item('index.php?page=staff_portal&tab=reimbursement', 'fas fa-receipt', 'Reimbursement', $page == 'staff_portal' && $staff_tab_nav == 'reimbursement') ?>
                <?= nav_item('index.php?page=staff_portal&tab=contract', 'fas fa-file-contract', 'Kontrak Kerja', $page == 'staff_portal' && $staff_tab_nav == 'contract') ?>
            <?php endif; ?>
        </nav>

        <div class="shrink-0 border-t border-solid border-border p-3">
            <div class="flex items-center gap-2.5 px-2 pb-2">
                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full border border-solid border-border bg-muted text-xs font-bold text-foreground"><?= htmlspecialchars(mb_strtoupper(mb_substr($_SESSION['user_name'] ?? 'U', 0, 1))) ?></span>
                <div class="min-w-0">
                    <div class="truncate text-[13px] font-semibold text-sidebar-foreground"><?= htmlspecialchars($_SESSION['user_name'] ?? '') ?></div>
                    <div class="truncate text-[11px] capitalize text-muted-foreground"><?= htmlspecialchars($role) ?></div>
                </div>
            </div>
            <?= nav_item('index.php?page=change_password', 'fas fa-key', 'Ganti Password', $page == 'change_password' || $page == 'change_password_post') ?>
            <button type="button" data-pwa-install hidden onclick="pwaInstall()" class="nav-item w-full cursor-pointer border-0 bg-transparent text-left"><i class="fas fa-download w-5 text-center text-[15px] opacity-85"></i><span class="truncate">Pasang aplikasi</span></button>
            <button type="button" data-theme-btn="nav" onclick="cycleTheme()" class="nav-item w-full cursor-pointer border-0 bg-transparent text-left"><i class="fas fa-adjust w-5 text-center text-[15px] opacity-85"></i><span class="truncate">Tema: <span data-theme-label>Ikut sistem</span></span></button>
            <?= nav_item('index.php?page=logout', 'fas fa-sign-out-alt', 'Logout', false) ?>
        </div>
    </aside>

    <!-- Main column -->
    <div class="flex min-h-screen min-w-0 flex-col">
        <?php if ($page !== 'collector'): ?>
        <header class="sticky top-0 z-30 flex h-12 items-center gap-2.5 border-b border-solid border-border bg-card/90 px-3 backdrop-blur-sm lg:px-5">
            <button type="button" class="grid h-9 w-9 place-items-center rounded-md border border-solid border-border bg-card text-foreground lg:hidden cursor-pointer" onclick="toggleSidebar()" aria-label="Buka menu"><i class="fas fa-bars"></i></button>
            <div class="min-w-0 flex-1">
                <div class="truncate text-[15px] font-bold leading-tight lg:text-base"><?= htmlspecialchars($topbar_title ?: $company_name) ?></div>
                <div class="hidden truncate text-[11px] text-muted-foreground sm:block"><?= htmlspecialchars($company_name) ?></div>
            </div>
            <button type="button" data-theme-btn="bar" onclick="cycleTheme()" class="grid h-9 w-9 shrink-0 place-items-center rounded-md border border-solid border-border bg-card text-muted-foreground transition-colors hover:bg-muted hover:text-foreground cursor-pointer" aria-label="Ganti tema" title="Ganti tema"><i class="fas fa-adjust"></i></button>
            <?php if ($role !== 'teknisi'): ?>
            <div class="wa-status-indicator hidden sm:block cursor-pointer" onclick="location.href='<?= $role === 'partner' ? 'index.php?page=partner_wa_device' : 'index.php?page=admin_wa_gateway' ?>'" title="Status perangkat WhatsApp"></div>
            <?php endif; ?>
            <div class="hidden items-center gap-2.5 lg:flex">
                <div class="text-right leading-tight">
                    <div class="text-[13px] font-semibold"><?= htmlspecialchars($_SESSION['user_name'] ?? '') ?></div>
                    <div class="text-[11px] capitalize text-muted-foreground"><?= htmlspecialchars($role) ?></div>
                </div>
                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full border border-solid border-border bg-muted text-xs font-bold text-foreground"><?= htmlspecialchars(mb_strtoupper(mb_substr($_SESSION['user_name'] ?? 'U', 0, 1))) ?></span>
            </div>
        </header>
        <?php else: ?>
        <header class="flex h-12 items-center gap-3 px-4 lg:hidden">
            <button type="button" class="grid h-9 w-9 place-items-center rounded-md border border-solid border-border bg-card text-foreground" onclick="toggleSidebar()" aria-label="Buka menu"><i class="fas fa-bars"></i></button>
            <div class="truncate text-[15px] font-bold"><?= htmlspecialchars($company_name) ?></div>
        </header>
        <?php endif; ?>

        <main class="app-main flex-1 px-3 pb-20 pt-3.5 lg:px-5 lg:pb-8 lg:pt-4">
            <?= $content ?? '' ?>
        </main>
    </div>
</div>

<!-- Mobile Bottom Navigation -->
<nav class="fixed inset-x-0 bottom-0 z-30 border-t border-solid border-border bg-card lg:hidden" style="padding-bottom: env(safe-area-inset-bottom);">
    <?php if ($role === 'admin'): ?>
    <div class="grid grid-cols-6">
        <a href="index.php?page=admin_dashboard" class="bottom-nav-item <?= $page == 'admin_dashboard' ? 'active' : '' ?>"><i class="fas fa-home"></i><span>Home</span></a>
        <a href="index.php?page=admin_customers" class="bottom-nav-item <?= $page == 'admin_customers' ? 'active' : '' ?>"><i class="fas fa-users"></i><span>Pelanggan</span></a>

        <a href="index.php?page=admin_invoices" class="bottom-nav-item <?= $page == 'admin_invoices' ? 'active' : '' ?>"><i class="fas fa-file-invoice-dollar"></i><span>Tagihan</span></a>
        <a href="index.php?page=admin_reports" class="bottom-nav-item <?= $page == 'admin_reports' ? 'active' : '' ?>"><i class="fas fa-chart-line"></i><span>Keuangan</span></a>
        <a href="index.php?page=admin_report_assets" class="bottom-nav-item <?= $page == 'admin_report_assets' ? 'active' : '' ?>"><i class="fas fa-file-contract"></i><span>Aset</span></a>
        <a href="#" class="bottom-nav-item" onclick="toggleMobileMenu(event)" id="mobileMenuToggle"><i class="fas fa-ellipsis-h"></i><span>Lainnya</span></a>
    </div>
    <?php elseif ($role === 'bendahara'): ?>
    <div class="grid grid-cols-5">
        <a href="index.php?page=admin_dashboard" class="bottom-nav-item <?= $page == 'admin_dashboard' ? 'active' : '' ?>"><i class="fas fa-home"></i><span>Home</span></a>
        <a href="index.php?page=admin_cash" class="bottom-nav-item <?= $page == 'admin_cash' ? 'active' : '' ?>"><i class="fas fa-vault"></i><span>Kas</span></a>
        <a href="index.php?page=admin_expenses" class="bottom-nav-item <?= $page == 'admin_expenses' ? 'active' : '' ?>"><i class="fas fa-wallet"></i><span>Biaya</span></a>
        <a href="index.php?page=admin_receivables" class="bottom-nav-item <?= $page == 'admin_receivables' ? 'active' : '' ?>"><i class="fas fa-hourglass-half"></i><span>Piutang</span></a>
        <a href="index.php?page=admin_reports" class="bottom-nav-item <?= $page == 'admin_reports' ? 'active' : '' ?>"><i class="fas fa-chart-line"></i><span>Laporan</span></a>
    </div>
    <?php elseif ($role === 'collector'): ?>
    <?php $cq = "&date_from=" . urlencode($date_from) . "&date_to=" . urlencode($date_to); $ct = $coll_tab ?? 'summary'; ?>
    <div class="grid grid-cols-6">
        <a href="index.php?page=collector&tab=tugas<?= $cq ?>" class="bottom-nav-item <?= $page == 'collector' && $ct == 'tugas' ? 'active' : '' ?>"><i class="fas fa-clock"></i><span>Tugas</span></a>
        <a href="index.php?page=collector&tab=lunas<?= $cq ?>" class="bottom-nav-item <?= $page == 'collector' && $ct == 'lunas' ? 'active' : '' ?>"><i class="fas fa-check-circle"></i><span>Selesai</span></a>
        <a href="index.php?page=collector&tab=pengeluaran<?= $cq ?>" class="bottom-nav-item <?= $page == 'collector' && $ct == 'pengeluaran' ? 'active' : '' ?>"><i class="fas fa-wallet"></i><span>Biaya</span></a>
        <a href="index.php?page=collector&tab=summary<?= $cq ?>" class="bottom-nav-item <?= $page == 'collector' && $ct == 'summary' ? 'active' : '' ?>"><i class="fas fa-home"></i><span>Home</span></a>
        <a href="#" class="bottom-nav-item" onclick="toggleSidebar(); return false;"><i class="fas fa-bars"></i><span>Menu</span></a>
        <a href="index.php?page=logout" class="bottom-nav-item text-danger"><i class="fas fa-sign-out-alt"></i><span>Keluar</span></a>
    </div>
    <?php elseif ($role === 'partner'): ?>
    <div class="grid grid-cols-6">
        <a href="index.php?page=partner" class="bottom-nav-item <?= $page == 'partner' ? 'active' : '' ?>"><i class="fas fa-home"></i><span>Home</span></a>
        <a href="index.php?page=partner_collection" class="bottom-nav-item <?= $page == 'partner_collection' && ($_GET['tab'] ?? '') != 'pelanggan' ? 'active' : '' ?>"><i class="fas fa-motorcycle"></i><span>Penagihan</span></a>
        <a href="index.php?page=partner_collection&tab=pelanggan" class="bottom-nav-item <?= ($page == 'partner_collection' && ($_GET['tab'] ?? '') == 'pelanggan') ? 'active' : '' ?>"><i class="fas fa-users"></i><span>Pelanggan</span></a>
        <a href="index.php?page=partner_isp_invoices" class="bottom-nav-item <?= $page == 'partner_isp_invoices' ? 'active' : '' ?>"><i class="fas fa-receipt"></i><span>Tagihan ISP</span></a>
        <a href="#" class="bottom-nav-item" onclick="toggleSidebar(); return false;"><i class="fas fa-bars"></i><span>Menu</span></a>
        <a href="index.php?page=logout" class="bottom-nav-item text-danger"><i class="fas fa-sign-out-alt"></i><span>Keluar</span></a>
    </div>
    <?php elseif ($role === 'teknisi'): ?>
    <?php $st_tab_mob = $_GET['tab'] ?? 'attendance'; ?>
    <div class="grid grid-cols-6">
        <a href="index.php?page=staff_portal&tab=attendance" class="bottom-nav-item <?= $page == 'staff_portal' && $st_tab_mob == 'attendance' ? 'active' : '' ?>"><i class="fas fa-camera"></i><span>Absensi</span></a>
        <a href="index.php?page=staff_portal&tab=leave" class="bottom-nav-item <?= $page == 'staff_portal' && $st_tab_mob == 'leave' ? 'active' : '' ?>"><i class="fas fa-calendar-check"></i><span>Libur</span></a>
        <a href="index.php?page=staff_portal&tab=wage" class="bottom-nav-item <?= $page == 'staff_portal' && $st_tab_mob == 'wage' ? 'active' : '' ?>"><i class="fas fa-money-bill-wave"></i><span>Upah</span></a>
        <a href="index.php?page=staff_portal&tab=reimbursement" class="bottom-nav-item <?= $page == 'staff_portal' && $st_tab_mob == 'reimbursement' ? 'active' : '' ?>"><i class="fas fa-receipt"></i><span>Klaim</span></a>
        <a href="#" class="bottom-nav-item" onclick="toggleSidebar(); return false;"><i class="fas fa-bars"></i><span>Menu</span></a>
        <a href="index.php?page=logout" class="bottom-nav-item text-danger"><i class="fas fa-sign-out-alt"></i><span>Keluar</span></a>
    </div>
    <?php endif; ?>
</nav>

<!-- Mobile "More" sheet (Admin only) -->
<?php if ($role === 'admin'): ?>
<div id="mobileMenuOverlay" class="fixed inset-0 z-[1001] hidden items-end justify-center bg-black/50 lg:hidden" onclick="closeMobileMenu()">
    <div class="w-full max-w-lg p-3 pb-20" onclick="event.stopPropagation()">
        <div class="ui-card max-h-[80vh] overflow-y-auto p-4">
            <div class="mb-3 flex items-center justify-between px-1">
                <div class="text-sm font-semibold">Menu lainnya</div>
                <button type="button" class="grid h-8 w-8 place-items-center rounded-md text-muted-foreground hover:bg-muted bg-transparent border-0" onclick="closeMobileMenu()" aria-label="Tutup"><i class="fas fa-times"></i></button>
            </div>
            <div class="grid grid-cols-3 gap-2">
                <a href="index.php?page=admin_partner_dashboard" class="sheet-item <?= $page == 'admin_partner_dashboard' ? 'active' : '' ?>"><i class="fas fa-chart-pie"></i>Mitra</a>
                <a href="index.php?page=admin_pks" class="sheet-item <?= $page == 'admin_pks' ? 'active' : '' ?>"><i class="fas fa-file-signature"></i>PKS Mitra</a>
                <a href="index.php?page=admin_users" class="sheet-item <?= $page == 'admin_users' ? 'active' : '' ?>"><i class="fas fa-user-shield"></i>Pengguna</a>
                <a href="index.php?page=admin_hrd" class="sheet-item <?= $page == 'admin_hrd' ? 'active' : '' ?>"><i class="fas fa-user-check"></i>HRD</a>
                <a href="index.php?page=admin_invoices&filter_status=belum" class="sheet-item <?= $page == 'admin_invoices' && ($filter_status ?? '') == 'belum' ? 'active' : '' ?>"><i class="fas fa-user-clock text-danger"></i>Tunggakan</a>
                <a href="index.php?page=admin_packages" class="sheet-item <?= $page == 'admin_packages' ? 'active' : '' ?>"><i class="fas fa-box"></i>Paket</a>
                <a href="index.php?page=admin_areas" class="sheet-item <?= $page == 'admin_areas' ? 'active' : '' ?>"><i class="fas fa-map-marker-alt"></i>Area</a>
                <a href="index.php?page=admin_expenses" class="sheet-item <?= $page == 'admin_expenses' ? 'active' : '' ?>"><i class="fas fa-wallet"></i>Pengeluaran</a>
                <a href="index.php?page=admin_cash" class="sheet-item <?= $page == 'admin_cash' ? 'active' : '' ?>"><i class="fas fa-vault"></i>Kas &amp; Bank</a>
                <a href="index.php?page=admin_receivables" class="sheet-item <?= $page == 'admin_receivables' ? 'active' : '' ?>"><i class="fas fa-hourglass-half"></i>Piutang</a>
                <a href="index.php?page=admin_router" class="sheet-item <?= $page == 'admin_router' ? 'active' : '' ?>"><i class="fas fa-network-wired"></i>Router</a>
                <a href="index.php?page=admin_new_customers" class="sheet-item <?= $page == 'admin_new_customers' ? 'active' : '' ?>"><i class="fas fa-star"></i>Pelanggan Baru</a>
                <a href="index.php?page=admin_create_invoice" class="sheet-item <?= $page == 'admin_create_invoice' ? 'active' : '' ?>"><i class="fas fa-file-invoice"></i>Invoice Eksternal</a>
                <a href="index.php?page=admin_assets" class="sheet-item <?= $page == 'admin_assets' ? 'active' : '' ?>"><i class="fas fa-boxes"></i>Aset</a>
                <a href="index.php?page=admin_executive_kpi" class="sheet-item <?= $page == 'admin_executive_kpi' ? 'active' : '' ?>"><i class="fas fa-chart-area"></i>Executive KPI</a>
                <a href="index.php?page=admin_reports" class="sheet-item <?= $page == 'admin_reports' ? 'active' : '' ?>"><i class="fas fa-chart-line"></i>Laporan Keuangan</a>
                <a href="index.php?page=admin_lko_report" class="sheet-item <?= $page == 'admin_lko_report' ? 'active' : '' ?>"><i class="fas fa-landmark"></i>LKO Komdigi</a>
                <a href="index.php?page=admin_report_assets" class="sheet-item <?= $page == 'admin_report_assets' ? 'active' : '' ?>"><i class="fas fa-file-contract"></i>Laporan Aset</a>
                <a href="index.php?page=admin_wa_gateway" class="sheet-item <?= $page == 'admin_wa_gateway' ? 'active' : '' ?>"><i class="fab fa-whatsapp"></i>WA Perangkat</a>
                <a href="index.php?page=admin_landing" class="sheet-item <?= $page == 'admin_landing' ? 'active' : '' ?>"><i class="fas fa-globe"></i>Web Profil</a>
                <a href="index.php?page=admin_settings&tab=profil" class="sheet-item <?= $page == 'admin_settings' && ($_GET['tab'] ?? 'profil') == 'profil' ? 'active' : '' ?>"><i class="fas fa-building"></i>Profil</a>
                <a href="index.php?page=admin_settings&tab=whatsapp" class="sheet-item <?= $page == 'admin_settings' && ($_GET['tab'] ?? '') == 'whatsapp' ? 'active' : '' ?>"><i class="fas fa-comment-dots"></i>Template WA</a>
                <a href="index.php?page=admin_settings&tab=system" class="sheet-item <?= ($page == 'admin_settings' && ($_GET['tab'] ?? '') == 'system') || $page == 'admin_updater' ? 'active' : '' ?>"><i class="fas fa-sliders-h"></i>Sistem</a>
                <a href="index.php?page=admin_banners" class="sheet-item <?= $page == 'admin_banners' ? 'active' : '' ?>"><i class="fas fa-scroll"></i>Banner</a>
                <a href="index.php?page=admin_backup" class="sheet-item <?= $page == 'admin_backup' ? 'active' : '' ?>"><i class="fas fa-shield-alt"></i>Backup</a>

                <a href="index.php?page=admin_license" class="sheet-item <?= $page == 'admin_license' ? 'active' : '' ?>"><i class="fas fa-key"></i>Lisensi</a>
                <a href="index.php?page=change_password" class="sheet-item"><i class="fas fa-user-lock"></i>Ganti Password</a>
                <a href="index.php?page=logout" class="sheet-item text-danger"><i class="fas fa-sign-out-alt text-danger"></i>Keluar</a>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Global Image Modal -->
<div id="globalImageModal" class="image-modal" onclick="closeImagePreview()" style="display:none; flex-direction:column; gap:15px;">
    <span class="image-modal-close" onclick="closeImagePreview()">&times;</span>
    <div style="max-width:90%; max-height:80%; display:flex; justify-content:center; align-items:center;">
        <img id="modalImg" src="" alt="Preview">
    </div>
    <div style="color:white; font-size:14px; background:rgba(255,255,255,0.1); padding:8px 16px; border-radius:50px; pointer-events:none;">
        <i class="fas fa-mouse-pointer"></i> Klik di mana saja untuk menutup
    </div>
</div>

<script>
/** WA GATEWAY STATUS POLLING */
const WA_STATUS_CACHE_KEY = 'eb_wa_status_' + WAGatewayCID;
const WA_STATUS_TTL_MS = 30000;
async function checkWAStatus(force = false) {
    if (!['admin', 'bendahara', 'partner', 'collector'].includes(window.APP_ROLE || '')) return;
    if (window.APP_PAGE === 'partner_wa_device' || window.APP_PAGE === 'admin_wa_gateway') return;
    if (!force) {
        try {
            const cached = JSON.parse(sessionStorage.getItem(WA_STATUS_CACHE_KEY) || 'null');
            if (cached && (Date.now() - cached.ts) < WA_STATUS_TTL_MS) {
                updateWAIndicators(!!cached.connected, false);
                return;
            }
        } catch (e) {}
    }
    try {
        const r = await fetch(WAApiProxy + 'status&cid=' + WAGatewayCID);
        const data = await r.json();
        if (data.error) console.warn('WA Gateway Error:', data.debug || data.message);
        updateWAIndicators(data.connected);
    } catch (e) { console.warn('WA Status check skipped'); }
}

function updateWAIndicators(c, saveCache = true) {
    if (saveCache) {
        try { sessionStorage.setItem(WA_STATUS_CACHE_KEY, JSON.stringify({ connected: !!c, ts: Date.now() })); } catch (e) {}
    }
    const statusHtml = c
        ? '<span class="ui-badge ui-badge-signal"><span class="inline-block h-1.5 w-1.5 rounded-full bg-signal"></span> WA terhubung</span>'
        : '<span class="ui-badge ui-badge-danger"><span class="inline-block h-1.5 w-1.5 rounded-full bg-danger"></span> WA offline</span>';
    document.querySelectorAll('.wa-status-indicator').forEach(el => el.innerHTML = statusHtml);
    document.querySelectorAll('.wa-status-sidebar-badge').forEach(el => {
        Object.assign(el.style, {
            width: '8px', height: '8px', borderRadius: '50%', display: 'inline-block',
            background: c ? '#34D399' : '#F87171', boxShadow: c ? '0 0 8px rgba(52,211,153,.6)' : 'none'
        });
    });
}

window.sendWAGateway = async function (phone, message, fallback, btn) {
    // A missing fallback used to open about:blank when the gateway failed.
    fallback = fallback || ('https://api.whatsapp.com/send?phone=' + encodeURIComponent(phone) + '&text=' + encodeURIComponent(message));
    if (!btn) return;
    const old = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
    try {
        const r = await fetch(WAApiProxy + 'send', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ cid: WAGatewayCID, phone, message })
        });
        if ((await r.json()).error) throw new Error();
        btn.style.color = '#1F8A5B'; btn.innerHTML = '<i class="fas fa-check"></i>';
        setTimeout(() => { Object.assign(btn, { innerHTML: old, style: { color: '' }, disabled: false }); }, 2000);
    } catch (e) {
        window.open(fallback, '_blank'); Object.assign(btn, { innerHTML: old, disabled: false });
    }
};

/** THEME: terang / gelap / ikut sistem. The cookie is read back by PHP on the
    next request so the page never loads in the wrong colours first. */
const THEME_LABEL = { system: 'Ikut sistem', light: 'Terang', dark: 'Gelap' };
const THEME_ICON = { system: 'fas fa-adjust', light: 'fas fa-sun', dark: 'fas fa-moon' };

function applyTheme(mode) {
    const root = document.documentElement;
    const dark = mode === 'dark' || (mode === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    root.setAttribute('data-theme', dark ? 'dark' : 'light');
    root.setAttribute('data-theme-mode', mode);
    document.querySelectorAll('[data-theme-btn]').forEach(btn => {
        const i = btn.querySelector('i');
        if (i) i.className = THEME_ICON[mode] + (btn.dataset.themeBtn === 'nav' ? ' w-5 text-center text-[15px]' : '');
        const label = btn.querySelector('[data-theme-label]');
        if (label) label.textContent = THEME_LABEL[mode];
        btn.title = 'Tema: ' + THEME_LABEL[mode] + ' · klik untuk ganti';
        btn.setAttribute('aria-label', 'Tema: ' + THEME_LABEL[mode] + '. Klik untuk mengganti.');
    });
}

window.cycleTheme = function () {
    const order = ['system', 'light', 'dark'];
    const now = document.documentElement.getAttribute('data-theme-mode') || 'system';
    const next = order[(order.indexOf(now) + 1) % order.length];
    document.cookie = 'eb_theme=' + next + ';path=/;max-age=31536000;samesite=lax';
    applyTheme(next);
};

window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
    if ((document.documentElement.getAttribute('data-theme-mode') || 'system') === 'system') applyTheme('system');
});

document.addEventListener('DOMContentLoaded', function () {
    applyTheme(document.documentElement.getAttribute('data-theme-mode') || 'system');
});

/** INIT & PERSISTENCE */
window.addEventListener('DOMContentLoaded', () => {
    const s = document.querySelector('.app-sidebar-nav');
    if (s && sessionStorage.getItem('sidebarScroll')) s.scrollTop = sessionStorage.getItem('sidebarScroll');
    const last = sessionStorage.getItem('lastUrl');
    if (last && new URL(last).searchParams.get('page') === new URL(window.location.href).searchParams.get('page')) {
        if (sessionStorage.getItem('windowScroll')) window.scrollTo(0, sessionStorage.getItem('windowScroll'));
    }
    const p = new URLSearchParams(window.location.search);
    const msgParam = p.get('msg');
    const hrdToasts = {
        clock_in_ok: 'Absen masuk berhasil dicatat',
        clock_in_field_ok: 'Absen tugas lapangan tercatat (menunggu verifikasi HRD)',
        clock_out_ok: 'Absen pulang berhasil dicatat',
        field_att_approved: 'Absen tugas lapangan disetujui',
        field_att_rejected: 'Absen tugas lapangan ditolak',
        reimb_submitted: 'Pengajuan reimbursement terkirim',
        reimb_cancelled: 'Pengajuan reimbursement dibatalkan',
        reimb_approved: 'Reimbursement disetujui',
        reimb_rejected: 'Reimbursement ditolak',
        reimb_paid: 'Reimbursement dibayar & dicatat',
        contract_saved: 'Kontrak kerja tersimpan',
        contract_deleted: 'Kontrak kerja dihapus',
        hrd_settings_saved: 'Pengaturan HRD tersimpan',
        attendance_saved: 'Data absensi diperbarui',
        leave_submitted: 'Pengajuan libur / cuti terkirim',
        leave_cancelled: 'Pengajuan libur / cuti dibatalkan',
        leave_approved: 'Pengajuan libur / cuti disetujui',
        leave_rejected: 'Pengajuan libur / cuti ditolak',
    };
    if (['bulk_paid', 'paid'].includes(msgParam)) {
        showToast('Pembayaran berhasil');
        window.history.replaceState({}, '', window.location.href.replace(/[&?]msg=(bulk_paid|paid)/, ''));
    } else if (msgParam === 'payment_date_updated' || msgParam === 'invalid_payment_date') {
        showToast(msgParam === 'payment_date_updated' ? 'Tanggal pembayaran diperbarui' : 'Tanggal pembayaran tidak valid', msgParam === 'invalid_payment_date');
        const u = new URL(window.location.href);
        u.searchParams.delete('msg');
        window.history.replaceState({}, '', u.toString());
    } else if (msgParam && hrdToasts[msgParam]) {
        showToast(hrdToasts[msgParam]);
        const u = new URL(window.location.href);
        u.searchParams.delete('msg');
        window.history.replaceState({}, '', u.toString());
    }
    let waInterval = null;
    const startPoll = () => { if (!waInterval) { checkWAStatus(false); waInterval = setInterval(() => checkWAStatus(true), 60000); } };
    const stopPoll = () => { if (waInterval) { clearInterval(waInterval); waInterval = null; } };
    document.addEventListener('visibilitychange', () => document.hidden ? stopPoll() : startPoll());
    startPoll();
});

// Close the drawer when a nav link is clicked on small screens
document.addEventListener('click', function (ev) {
    try {
        const link = ev.target.closest && ev.target.closest('#appSidebar a.nav-item');
        if (!link) return;
        if (window.innerWidth < 1024) closeSidebar();
    } catch (e) { /* ignore */ }
}, true);

window.addEventListener('beforeunload', () => {
    const s = document.querySelector('.app-sidebar-nav');
    if (s) sessionStorage.setItem('sidebarScroll', s.scrollTop);
    sessionStorage.setItem('windowScroll', window.scrollY);
    sessionStorage.setItem('lastUrl', window.location.href);
});

function showToast(t, isError = false) {
    const el = document.createElement('div');
    el.style.cssText = 'position:fixed; bottom:84px; left:50%; transform:translate(-50%, 8px); background:#172026; color:#fff; padding:10px 18px; border-radius:8px; font-weight:600; font-size:14px; box-shadow:0 12px 32px -12px rgba(15,58,71,.4); z-index:10000; transition:all .25s ease; opacity:0; display:flex; align-items:center; gap:8px;';
    const icon = isError
        ? '<i class="fas fa-exclamation-circle" style="color:#F87171"></i> '
        : '<i class="fas fa-check-circle" style="color:#34D399"></i> ';
    el.innerHTML = icon + t;
    document.body.appendChild(el);
    setTimeout(() => { el.style.opacity = '1'; el.style.transform = 'translate(-50%, 0)'; }, 10);
    setTimeout(() => { el.style.opacity = '0'; setTimeout(() => el.remove(), 300); }, 3000);
}

/** MODALS & HELPERS */
window.toggleMobileMenu = (e) => { if (e) e.preventDefault(); const o = document.getElementById('mobileMenuOverlay'); if (o) { const open = o.classList.contains('hidden'); o.classList.toggle('hidden', !open); o.classList.toggle('flex', open); } };
window.closeMobileMenu = () => { const o = document.getElementById('mobileMenuOverlay'); if (o) { o.classList.add('hidden'); o.classList.remove('flex'); } };
window.openImagePreview = (src) => { const m = document.getElementById('globalImageModal'), i = document.getElementById('modalImg'); if (m && i) { m.style.display = 'flex'; i.src = src; document.body.style.overflow = 'hidden'; } };
window.closeImagePreview = () => { const m = document.getElementById('globalImageModal'); if (m) { m.style.display = 'none'; document.body.style.overflow = ''; } };
</script>
<?php if ($role === 'admin' && function_exists('cash_company_accounts')): $__cash_accounts = cash_company_accounts($db, (int)($_SESSION['tenant_id'] ?? 1)); $__cash_last = intval($_SESSION['cash_last_account'] ?? 0); ?>
    <!-- Kas & Bank: admin picks where a recorded payment goes -->
    <div id="cashAccountModal" class="fixed inset-0 z-[1100] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)closeCashAccountModal()">
        <div class="ui-card w-full max-w-sm p-5">
            <div class="mb-1 text-base font-bold">Catat pembayaran</div>
            <div class="mb-4 text-sm text-muted-foreground" id="cashAccountModalText"></div>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Uang masuk ke</span>
                <select id="cashAccountModalSelect" class="form-control">
                    <?php foreach ($__cash_accounts as $pa): ?><option value="<?= intval($pa['id']) ?>" <?= ($__cash_last ? $__cash_last === intval($pa['id']) : $pa['is_default']) ? 'selected' : '' ?>><?= htmlspecialchars($pa['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-outline" onclick="closeCashAccountModal()">Batal</button>
                <button type="button" class="ui-btn ui-btn-primary" id="cashAccountModalOk">Tandai lunas</button>
            </div>
        </div>
    </div>
    <script>
    (function () {
        let pending = null;
        window.chooseCashAccount = function (text, cb) {
            pending = cb;
            document.getElementById('cashAccountModalText').textContent = text || '';
            document.getElementById('cashAccountModal').style.display = 'flex';
            document.getElementById('cashAccountModalSelect').focus();
        };
        window.closeCashAccountModal = function () { pending = null; document.getElementById('cashAccountModal').style.display = 'none'; };
        document.getElementById('cashAccountModalOk').addEventListener('click', function () {
            const v = document.getElementById('cashAccountModalSelect').value; const cb = pending;
            closeCashAccountModal(); if (cb) cb(v);
        });
        // Single "Tandai lunas" links: ask for the account, then POST with account_id
        // (replaces the inline confirm on those links; runs in capture phase so the
        // inline onclick never fires).
        document.addEventListener('click', function (e) {
            const a = e.target.closest && e.target.closest('a[data-method="post"]');
            if (!a) return;
            const href = a.getAttribute('href') || '';
            if (!/action=(mark_paid|invoice_mark_paid)(&|$)/.test(href)) return;
            e.preventDefault(); e.stopPropagation();
            const label = (a.closest('tr') || a.closest('.ui-card') || a.parentElement);
            const name = label ? (label.querySelector('.font-semibold, .font-bold, strong') || {}).textContent : '';
            window.chooseCashAccount((name || '').trim().slice(0, 60), function (accountId) {
                const f = document.createElement('form');
                f.method = 'post'; f.action = href; f.style.display = 'none';
                const i = document.createElement('input'); i.type = 'hidden'; i.name = 'account_id'; i.value = accountId; f.appendChild(i);
                const t = document.createElement('input'); t.type = 'hidden'; t.name = '_token'; t.value = window.CSRF_TOKEN; f.appendChild(t);
                document.body.appendChild(f); f.submit();
            });
        }, true);
    })();
    </script>
<?php endif; ?>
<?php if (in_array($role, ['admin', 'bendahara', 'collector', 'partner'], true)): ?>
    <!-- Global modal: edit payment date on paid/installment invoices -->
    <div id="editPaymentDateModal" class="fixed inset-0 z-[1100] items-center justify-center bg-black/50 p-4" style="display:none;" onclick="if(event.target===this)closeEditPaymentDateModal()">
        <div class="ui-card w-full max-w-sm p-5">
            <div class="mb-3 flex items-start justify-between gap-3">
                <div>
                    <h3 class="m-0 text-base font-bold">Edit tanggal bayar</h3>
                    <div class="mt-0.5 text-xs text-muted-foreground" id="editPayDateLabel"></div>
                </div>
                <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="closeEditPaymentDateModal()" aria-label="Tutup">&times;</button>
            </div>
            <form action="index.php?page=admin_invoices&action=update_payment_date" method="POST">
<?= csrf_field() ?>
                <input type="hidden" name="payment_id" id="editPayDatePaymentId" value="0">
                <input type="hidden" name="invoice_id" id="editPayDateInvoiceId" value="0">
                <input type="hidden" name="return_url" id="editPayDateReturnUrl" value="">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal bayar</span>
                        <input type="date" name="payment_date" id="editPayDateInput" class="form-control" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Jam bayar</span>
                        <input type="time" name="payment_time" id="editPayTimeInput" class="form-control">
                    </label>
                </div>
                <p id="editPayDateNote" class="m-0 mt-3 rounded-md bg-muted px-3 py-2 text-xs text-muted-foreground" style="display:none;"></p>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" class="ui-btn ui-btn-outline" onclick="closeEditPaymentDateModal()">Batal</button>
                    <button type="submit" class="ui-btn ui-btn-primary">Simpan tanggal</button>
                </div>
            </form>
        </div>
    </div>
    <script>
    (function () {
        window.openEditPaymentDateModal = function (opts) {
            opts = opts || {};
            const modal = document.getElementById('editPaymentDateModal');
            if (!modal) return;
            document.getElementById('editPayDatePaymentId').value = opts.paymentId ? parseInt(opts.paymentId, 10) : 0;
            document.getElementById('editPayDateInvoiceId').value = opts.invoiceId ? parseInt(opts.invoiceId, 10) : 0;
            document.getElementById('editPayDateReturnUrl').value = 'index.php' + window.location.search;
            document.getElementById('editPayDateLabel').textContent = opts.label || '';

            const raw = String(opts.currentDate || '').trim();
            const m = raw.match(/^(\d{4}-\d{2}-\d{2})(?:[T\s](\d{2}:\d{2}))?/);
            const dateInput = document.getElementById('editPayDateInput');
            const timeInput = document.getElementById('editPayTimeInput');
            dateInput.value = m ? m[1] : '';
            timeInput.value = (m && m[2]) ? m[2] : '';

            const noteEl = document.getElementById('editPayDateNote');
            if (opts.note) {
                noteEl.textContent = opts.note;
                noteEl.style.display = 'block';
            } else {
                noteEl.textContent = '';
                noteEl.style.display = 'none';
            }

            modal.style.display = 'flex';
            dateInput.focus();
        };
        window.closeEditPaymentDateModal = function () {
            const modal = document.getElementById('editPaymentDateModal');
            if (modal) modal.style.display = 'none';
        };
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                const modal = document.getElementById('editPaymentDateModal');
                if (modal && modal.style.display === 'flex') closeEditPaymentDateModal();
            }
        });
    })();
    </script>
<?php endif; ?>
<script src="<?= asset_url('public/eb-icons.js') ?>"></script>
<?= pwa_script() ?>
</body>
</html>
