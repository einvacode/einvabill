<?php
require_once __DIR__ . '/app/init.php';



$page = $_GET['page'] ?? 'home';

// CSRF: every POST must carry a valid token, either the _token form
// field (added to all forms by csrf_field()) or the X-CSRF-Token header
// (added to fetch() calls by views/layout.php).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
}

// Web app manifest: public, and answered before anything else so an installed
// app can still fetch it while the session is gone.
if ($page === 'manifest') {
    header_remove('Set-Cookie'); // public file, no need to hand out a session
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('Cache-Control: private, max-age=3600');
    echo json_encode(pwa_manifest($db), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
// Customer portal (cek tagihan) manifest: public, a separate installable app.
if ($page === 'manifest_portal') {
    header_remove('Set-Cookie');
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('Cache-Control: private, max-age=3600');
    echo json_encode(pwa_portal_manifest($db, (string) ($_GET['code'] ?? '')), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Handle Logout
if ($page === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cp = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $cp['path'], $cp['domain'], $cp['secure'], $cp['httponly']);
    }
    session_destroy();
    session_write_close();
    header("Location: index.php?page=login");
    exit;
}

// Handle Login POST
if ($page === 'login_post' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';
    $user = false;
    if (login_is_throttled($db, $username)) {
        $error = "Terlalu banyak percobaan login. Coba lagi dalam 15 menit.";
        $page = 'login';
    } else {
        $stmt = $db->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();
    }

    if ($user && password_verify($password, $user['password'])) {
        // One login for everyone: the account's own role decides where it lands
        // (see "Default page based on role" below), so no portal to pick.
        if (!in_array($user['role'], ['admin', 'bendahara', 'collector', 'partner', 'teknisi'])) {
            $error = 'Akun ini tidak punya akses ke aplikasi. Hubungi admin.';
            $page = 'login';
        } else {
            // Fresh session id on privilege change (prevents session fixation).
            session_regenerate_id(true);
            login_clear_failures($db, $username);

            // Automatically set session and redirect to the CORRECT page based on real role
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_role'] = $user['role'];
            $_SESSION['user_name'] = $user['name'];

            // Multi-Tenancy: Define tenant_id
            if ($user['role'] === 'admin') {
                $_SESSION['tenant_id'] = $user['id'];
            } else {
                $_SESSION['tenant_id'] = $user['tenant_id'] ?: 1; // Fallback to 1 for safety
            }

            // Seeded accounts and accounts still on the default password
            // must choose a real password before doing anything else.
            if (!empty($user['must_change_password']) || password_is_default($user['password'])) {
                $_SESSION['must_change_password'] = 1;
            }

            session_write_close();
            header("Location: index.php");
            exit;
        }
    } elseif (!isset($error)) {
        login_record_failure($db, $username);
        $error = "Username atau password salah!";
        $page = 'login';
    }

    // Debug: write login attempt details to log for troubleshooting (no plaintext password)
    if (defined('APP_DEBUG') && APP_DEBUG) {
        try {
            $dbg = [];
            $dbg['time'] = date('c');
            $dbg['page'] = $page;
            $dbg['username'] = $username;
            $dbg['user_found'] = $user ? true : false;
            $dbg['user_id'] = $user['id'] ?? null;
            $dbg['password_verify'] = ($user ? (int)password_verify($password, $user['password']) : 0);
            $dbg['session_id'] = session_id();
            $dbg['session_save_path'] = ini_get('session.save_path');
            $dbg['cookie_params'] = session_get_cookie_params();
            $dbg['headers_sent'] = headers_sent() ? true : false;
            file_put_contents(app_data_dir() . '/login_debug.log', json_encode($dbg) . PHP_EOL, FILE_APPEND | LOCK_EX);
        } catch (Exception $e) {
            // ignore logging errors
        }
    }
}

// Authentication Check
$public_pages = ['login', 'landing', 'customer_portal'];
if (!isset($_SESSION['user_id']) && !in_array($page, $public_pages)) {
    session_write_close();
    header("Location: index.php?page=landing");
    exit;
}

// Forced password change (default or seeded password)
if (!empty($_SESSION['must_change_password']) && !in_array($page, ['change_password', 'change_password_post', 'logout'])) {
    session_write_close();
    header("Location: index.php?page=change_password");
    exit;
}

// License Enforcement Check
$license_exempt_pages = ['login', 'logout', 'admin_license', 'admin_license_post', 'admin_license_generate', 'landing', 'customer_portal', 'change_password', 'change_password_post'];
if (LICENSE_ST === 'EXPIRED' && !in_array($page, $license_exempt_pages)) {
    session_write_close();
    header("Location: index.php?page=admin_license");
    exit;
}

// Default page based on role
if ($page === 'home') {
    if (isset($_SESSION['user_role'])) {
        if (in_array($_SESSION['user_role'], ['admin', 'bendahara'])) $page = 'admin_dashboard';
        elseif ($_SESSION['user_role'] === 'collector') $page = 'collector';
        elseif ($_SESSION['user_role'] === 'partner') $page = 'partner';
        elseif ($_SESSION['user_role'] === 'teknisi') $page = 'staff_portal';
    } else {
        $page = 'landing';
    }
}

// Access Control (RBAC)
$permissions = [
    'admin' => '*', // Full access
    // Bendahara: seluruh sisi keuangan, tanpa pengaturan sistem, pengguna, dan backup.
    'bendahara' => ['admin_dashboard', 'admin_cash', 'admin_expenses', 'admin_receivables', 'admin_reports', 'admin_report_assets',
        'admin_invoices', 'admin_create_invoice', 'admin_edit_quick_invoice', 'admin_customers', 'admin_new_customers',
        'admin_partner_dashboard', 'admin_pks', 'pks_print', 'admin_executive_kpi', 'api_executive_kpi', 'executive_kpi_print', 'admin_lko_report', 'admin_packages', 'admin_areas', 'admin_assets', 'admin_audit', 'admin_hrd',
        'hrd_contract_print',
        'invoice_print', 'admin_wa_gateway', 'change_password', 'change_password_post'],
    'collector' => ['collector', 'admin_customers', 'admin_invoices', 'invoice_print', 'router_data', 'admin_areas', 'admin_wa_gateway', 'collector_settings', 'staff_portal', 'hrd_contract_print', 'change_password', 'change_password_post'],
    'partner' => ['partner', 'partner_collection', 'partner_settings', 'partner_isp_invoices', 'partner_reports', 'partner_backup', 'pks_print', 'admin_expenses', 'admin_packages', 'invoice_print', 'admin_invoices', 'partner_wa_device', 'change_password', 'change_password_post'],
    'teknisi' => ['staff_portal', 'hrd_contract_print', 'change_password', 'change_password_post']
];

$user_role = $_SESSION['user_role'] ?? 'guest';
$is_allowed = false;

if ($user_role === 'admin') {
    $is_allowed = true;
} elseif (isset($permissions[$user_role])) {
    if (in_array($page, $public_pages) || in_array($page, $permissions[$user_role])) {
        $is_allowed = true;
    }
} elseif (in_array($page, $public_pages)) {
    $is_allowed = true;
}

if (!$is_allowed) {
    $page = '403'; // Set to a forbidden page
}

// Bendahara mengelola uang, bukan data induk: penghapusan yang menghilangkan
// jejak keuangan ditolak di gerbang, bukan hanya disembunyikan di tampilan.
$role_blocked_actions = [
    'bendahara' => [
        'admin_customers' => ['delete', 'bulk_delete', 'assign_partner'],
        'admin_invoices'  => ['delete'],
        'admin_reports'   => ['delete_tx'],
        'admin_assets'    => ['delete', 'invoice_delete_quick'],
        'admin_packages'  => ['delete', 'bulk_delete'],
        'admin_areas'     => ['delete'],
        'admin_hrd'       => ['delete_contract', 'delete_attendance', 'delete_reimbursement', 'delete_leave_request', 'delete_jobdesk', 'delete_employee', 'delete_kasbon', 'delete_overtime', 'save_settings'],
        'admin_partner_dashboard' => ['delete_partner_customer', 'bulk_delete_partner_customers', 'delete_all_partner_customers'],
        'admin_pks'               => ['delete_pks'],
        'admin_executive_kpi'     => ['save_params', 'delete_capex', 'delete_opex', 'delete_cpe'],
    ],
];
if (isset($role_blocked_actions[$user_role][$page])) {
    $requested_action = $_GET['action'] ?? $_POST['action'] ?? '';
    if (in_array($requested_action, $role_blocked_actions[$user_role][$page], true)) {
        session_write_close();
        header('Location: index.php?page=' . urlencode($page) . '&msg=forbidden_role');
        exit;
    }
}

// Actions that change data must arrive as POST (with a CSRF token).
// The links in the views carry data-method="post"; layout.php turns a
// click into a POST form submission. A plain GET is refused so that a
// crafted link or prefetch can never mark, delete or restore anything.
$post_only_actions = [
    'admin_areas'     => ['delete'],
    'admin_assets'    => ['delete'],
    'admin_backup'    => ['download', 'save_local', 'restore_local', 'delete_backup', 'reset_data'],
    'admin_banners'   => ['delete', 'toggle'],
    'admin_customers' => ['delete', 'bulk_delete', 'generate_partner_levy'],
    'admin_partner_dashboard' => ['save_levy_settings', 'generate_levy_invoice', 'delete_partner_customer', 'bulk_delete_partner_customers', 'delete_all_partner_customers'],
    'admin_pks'       => ['save_pks', 'delete_pks', 'update_status'],
    'admin_executive_kpi' => ['save_params', 'save_capex', 'delete_capex', 'save_opex', 'delete_opex', 'auto_post_bhp_uso', 'save_cpe', 'delete_cpe', 'save_churn_psb'],
    'admin_expenses'  => ['delete'],
    'admin_invoices'  => ['mark_paid', 'unpay', 'delete', 'mark_paid_bulk', 'update_payment_date'],
    'admin_landing'   => ['delete_package', 'delete_logo'],
    'admin_packages'  => ['delete', 'bulk_delete'],
    'admin_reports'   => ['delete_tx'],
    'admin_router'    => ['delete_router'],
    'admin_users'     => ['delete'],
    'admin_temp_customers' => ['delete'],
    'admin_hrd'       => ['save_settings', 'save_contract', 'delete_contract', 'update_contract_status', 'save_jobdesk', 'delete_jobdesk', 'save_employee', 'delete_employee', 'create_kasbon', 'approve_kasbon', 'reject_kasbon', 'disburse_kasbon', 'repay_kasbon', 'delete_kasbon', 'create_overtime', 'approve_overtime', 'reject_overtime', 'delete_overtime', 'delete_attendance', 'manual_attendance', 'verify_field_attendance', 'approve_reimbursement', 'reject_reimbursement', 'pay_reimbursement', 'delete_reimbursement', 'approve_leave_request', 'reject_leave_request', 'delete_leave_request'],
    'staff_portal'    => ['clock_in', 'clock_out', 'submit_reimbursement', 'cancel_reimbursement', 'submit_leave_request', 'cancel_leave_request', 'submit_kasbon', 'cancel_kasbon', 'submit_overtime', 'cancel_overtime'],
    'cleanup_orphans' => ['delete_invoices'],
    'partner'         => ['delete_customer', 'bulk_delete_customers', 'delete_all_customers'],
    'partner_backup'  => ['download', 'save_local', 'restore_preview', 'restore_confirm', 'restore_cancel', 'restore_local', 'download_local', 'delete_local'],
];
$__action = (string) ($_GET['action'] ?? '');
if ($__action !== '' && isset($post_only_actions[$page]) && in_array($__action, $post_only_actions[$page], true)
    && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo "<div class='glass-panel' style='padding:40px; text-align:center;'><h1>Metode tidak diizinkan</h1>"
       . "<p>Aksi ini hanya bisa dijalankan dari tombol di aplikasi, bukan lewat tautan langsung.</p>"
       . "<a href='index.php?page=" . htmlspecialchars($page) . "' class='btn btn-primary' style='margin-top:20px;'>Kembali</a></div>";
    exit;
}

// Minimalistic Templating Route
ob_start();

switch ($page) {
    case '403':
        echo "<div class='glass-panel' style='padding:40px; text-align:center; min-height:300px; display:flex; flex-direction:column; justify-content:center; align-items:center;'>
                <i class='fas fa-shield-alt' style='font-size:64px; color:#ef4444; margin-bottom:20px; opacity:0.5;'></i>
                <h1 style='font-size:24px; margin-bottom:10px;'>Akses Ditolak</h1>
                <p style='color:var(--text-secondary); max-width:400px;'>Maaf, akun Anda tidak memiliki izin untuk mengakses halaman ini. Silakan hubungi Administrator jika ini adalah kesalahan.</p>
                <a href='index.php' class='btn btn-primary' style='margin-top:20px;'><i class='fas fa-home'></i> Beranda</a>
              </div>";
        break;
    case 'landing':
        require __DIR__ . '/views/landing.php';
        break;
    case 'customer_portal':
        require __DIR__ . '/views/customer_portal.php';
        break;
    case 'login':
        require __DIR__ . '/views/login.php';
        break;
    case 'change_password':
    case 'change_password_post':
        require __DIR__ . '/views/change_password.php';
        break;
    case 'admin_dashboard':
        require __DIR__ . '/views/admin/dashboard.php';
        break;
    case 'admin_customers':
        require __DIR__ . '/views/admin/customers.php';
        break;
    case 'admin_new_customers':
        require __DIR__ . '/views/admin/new_customers.php';
        break;
    case 'admin_invoices':
        require __DIR__ . '/views/admin/invoices.php';
        break;
    case 'admin_partner_dashboard':
        require __DIR__ . '/views/admin/partner_dashboard.php';
        break;
    case 'partner_backup':
        require __DIR__ . '/views/partner/backup.php';
        break;
    case 'admin_pks':
        require __DIR__ . '/views/admin/pks.php';
        break;
    case 'admin_executive_kpi':
        require __DIR__ . '/views/admin/executive_kpi.php';
        break;
    case 'api_executive_kpi':
        require __DIR__ . '/app/api_executive_kpi.php';
        exit;
    case 'executive_kpi_print':
        require __DIR__ . '/views/executive_kpi_print.php';
        exit;
    case 'pks_print':
        require __DIR__ . '/views/pks_print.php';
        exit;
    case 'admin_lko_report':
        require __DIR__ . '/views/admin/lko_report.php';
        break;
    case 'admin_create_invoice':
        require __DIR__ . '/views/admin/create_invoice.php';
        break;
    case 'admin_edit_quick_invoice':
        require __DIR__ . '/views/admin/edit_quick_invoice.php';
        break;
    case 'admin_audit':
        require __DIR__ . '/views/admin/audit_log.php';
        break;
    case 'admin_receivables':
        require __DIR__ . '/views/admin/receivables.php';
        break;
    case 'admin_cash':
        require __DIR__ . '/views/admin/cash.php';
        break;
    case 'admin_expenses':
        require __DIR__ . '/views/admin/expenses.php';
        break;
    case 'admin_report_assets':
        require __DIR__ . '/views/admin/report_assets.php';
        break;
    case 'admin_data_validation':
        require __DIR__ . '/views/admin/data_validation.php';
        break;
    case 'admin_reports':
        require __DIR__ . '/views/admin/reports.php';
        break;
    case 'database_audit':
        require __DIR__ . '/views/admin/database_audit.php';
        break;
    case 'cleanup_orphans':
        require __DIR__ . '/views/admin/cleanup_orphans.php';
        break;
    // 'admin_kpis' removed per user request
    case 'admin_banners':
        require __DIR__ . '/views/admin/banners.php';
        break;
    case 'admin_landing':
        require __DIR__ . '/views/admin/landing_settings.php';
        break;
    case 'admin_users':
        require __DIR__ . '/views/admin/users.php';
        break;
    case 'admin_hrd':
        require __DIR__ . '/views/admin/hrd.php';
        break;
    case 'staff_portal':
        require __DIR__ . '/views/staff/portal.php';
        break;
    case 'hrd_contract_print':
        require __DIR__ . '/views/hrd_contract_print.php';
        exit;
    case 'admin_wa_gateway':
        require __DIR__ . '/views/admin/wa_gateway.php';
        break;
    case 'admin_settings':
        require __DIR__ . '/views/admin/settings.php';
        break;
    case 'admin_router':
        require __DIR__ . '/views/admin/router.php';
        break;
    case 'admin_packages':
        require __DIR__ . '/views/admin/packages.php';
        break;
    case 'admin_areas':
        require __DIR__ . '/views/admin/areas.php';
        break;
    case 'admin_auto_invoice':
        require __DIR__ . '/views/admin/auto_invoice_manager.php';
        break;
    case 'admin_assets':
        require __DIR__ . '/views/admin/assets.php';
        break;
    case 'admin_temp_customers':
        require __DIR__ . '/views/admin/temp_customers.php';
        break;
    case 'admin_backup':
        require __DIR__ . '/views/admin/backup.php';
        break;
    case 'admin_license':
    case 'admin_license_post':
    case 'admin_license_generate':
        require __DIR__ . '/views/admin/license.php';
        break;
    case 'admin_license_keygen':
        require __DIR__ . '/app/keygen.php';
        break;
    case 'admin_updater':
    case 'admin_updater_run':
        require __DIR__ . '/views/admin/updater.php';
        break;
    case 'router_data':
        require __DIR__ . '/app/router_data.php';
        exit;
    case 'collector':
        require __DIR__ . '/views/collector/dashboard.php';
        break;
    case 'collector_settings':
        require __DIR__ . '/views/collector/settings.php';
        break;
    case 'partner_settings':
        require __DIR__ . '/views/partner/settings.php';
        break;
    case 'partner_wa_device':
        require __DIR__ . '/views/partner/wa_device.php';
        break;
    case 'partner':
        require __DIR__ . '/views/partner/dashboard.php';
        break;
    case 'partner_collection':
        require __DIR__ . '/views/partner/collection.php';
        break;
    case 'partner_isp_invoices':
        require __DIR__ . '/views/partner/isp_invoices.php';
        break;
    case 'partner_reports':
        require __DIR__ . '/views/partner/reports.php';
        break;
    case 'invoice_print':
        // Prepare invoice data for print view
        $inv_id = intval($_GET['id'] ?? 0);
        $tenant_id = $_SESSION['tenant_id'] ?? 1;
        $invoice = $db->query("SELECT i.*, c.name, c.address, c.contact, c.package_name, c.customer_code, c.type as customer_type, c.created_by as customer_owner, c.collector_id FROM invoices i JOIN customers c ON i.customer_id = c.id WHERE i.id = $inv_id AND i.tenant_id = $tenant_id")->fetch();
        if (!$invoice) {
            $__back = htmlspecialchars(app_print_back_url());
            $__home = htmlspecialchars(app_home_url());
            echo "<div class='glass-panel p-5 text-center' style='max-width:480px;margin:40px auto;padding:32px;font-family:sans-serif;'>
                    <h1>Invoice Tidak Ditemukan</h1>
                    <div style='margin-top:20px;display:flex;gap:8px;justify-content:center;flex-wrap:wrap;'>
                        <a href='$__back' style='padding:8px 16px;border:1px solid #cbd5e1;border-radius:8px;text-decoration:none;color:#0f172a;font-weight:600;'>&larr; Kembali</a>
                        <a href='$__home' style='padding:8px 16px;background:#2563eb;border-radius:8px;text-decoration:none;color:#fff;font-weight:600;'>Halaman Utama</a>
                    </div>
                  </div>";
        } else {
            // Role-based Access Control for Print
            $u_id = $_SESSION['user_id'] ?? 0;
            $u_role = $_SESSION['user_role'] ?? 'guest';
            
            if ($u_role === 'partner' || $u_role === 'collector') {
                $is_allowed = false;
                if ($u_role === 'partner') {
                    $partner_cid = $db->query("SELECT customer_id FROM users WHERE id = $u_id")->fetchColumn() ?: 0;
                    if ($invoice['customer_owner'] == $u_id || $invoice['customer_id'] == $partner_cid) $is_allowed = true;
                } elseif ($u_role === 'collector') {
                    if ($invoice['collector_id'] == $u_id) $is_allowed = true;
                }
                
                if (!$is_allowed) {
                    $__back = htmlspecialchars(app_print_back_url());
                    $__home = htmlspecialchars(app_home_url());
                    echo "<div class='glass-panel' style='max-width:480px;margin:40px auto;padding:40px; text-align:center;font-family:sans-serif;'>
                            <h1 style='color:#ef4444;'>Akses Ditolak</h1>
                            <p>Anda hanya diperbolehkan mencetak nota untuk pelanggan Anda sendiri.</p>
                            <div style='margin-top:20px;display:flex;gap:8px;justify-content:center;flex-wrap:wrap;'>
                                <a href='$__back' style='padding:8px 16px;border:1px solid #cbd5e1;border-radius:8px;text-decoration:none;color:#0f172a;font-weight:600;'>&larr; Kembali</a>
                                <a href='$__home' style='padding:8px 16px;background:#2563eb;border-radius:8px;text-decoration:none;color:#fff;font-weight:600;'>Halaman Utama</a>
                            </div>
                          </div>";
                    exit;
                }
            }
            // Fetch invoice line-items (for external/quick invoices with uraian)
            $invoice_items = [];
            try {
                $stmt_items = $db->prepare("SELECT * FROM invoice_items WHERE invoice_id = ?");
                $stmt_items->execute([$inv_id]);
                $invoice_items = $stmt_items->fetchAll();
            } catch (Exception $e) { $invoice_items = []; }

            // Calculate tunggakan (outstanding arrears from OTHER unpaid invoices)
            $tunggakan = 0;
            $tunggakan_bulan = 0;
            $is_external_inv = in_array($invoice['created_via'] ?? '', ['external', 'quick'], true)
                || in_array($invoice['customer_type'] ?? '', ['note', 'temp'], true);
            if (!$is_external_inv) {
            try {
                $cid = intval($invoice['customer_id'] ?? 0);
                if ($cid > 0) {
                    $arrears = $db->prepare("SELECT COUNT(*) as cnt, COALESCE(SUM(MAX(0, (i.amount - COALESCE(i.discount,0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0))), 0) as total FROM invoices i WHERE i.customer_id = ? AND i.id != ? AND i.status = 'Belum Lunas' AND i.tenant_id = ? AND (i.created_via IS NULL OR i.created_via NOT IN ('external', 'quick'))");
                    $arrears->execute([$cid, $inv_id, $tenant_id]);
                    $ar = $arrears->fetch();
                    $tunggakan = floatval($ar['total'] ?? 0);
                    $tunggakan_bulan = intval($ar['cnt'] ?? 0);
                }
            } catch (Exception $e) {}
            }

            // Fetch payment info if invoice is paid
            $payment_info = null;
            $bulan_bayar = '';
            if (($invoice['status'] ?? '') === 'Lunas') {
                try {
                    $pstmt = $db->prepare("SELECT amount, payment_date FROM payments WHERE invoice_id = ? ORDER BY payment_date DESC, id DESC LIMIT 1");
                    $pstmt->execute([$inv_id]);
                    $payment_info = $pstmt->fetch();
                } catch (Exception $e) {}
                // Build bulan_bayar label from invoice period
                $bulan_bayar = 'Pembayaran ' . (!empty($invoice['created_at']) ? date('F Y', strtotime($invoice['created_at'])) : '-');
            }

            require __DIR__ . '/views/print.php';
        }
        exit;
    default:
        if ($page !== 'login') {
            echo "<div class='glass-panel p-5 text-center'><h1>404 Not Found</h1></div>";
        }
        break;
}

$content = ob_get_clean();

// Print / Modal actions don't need layout if we want, but let's just wrap everything in layout except login
if ($page === 'login' || $page === 'landing' || $page === 'customer_portal' || $page === 'invoice_print' || $page === 'hrd_contract_print') {
    echo $content;
} else {
    require __DIR__ . '/views/layout.php';
}
?>
