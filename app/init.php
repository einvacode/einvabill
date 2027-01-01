<?php
// Prefer gzip output when client supports it to reduce response size
if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
    if (!empty($_SERVER['HTTP_ACCEPT_ENCODING']) && strpos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false) {
        ob_start('ob_gzhandler');
    } else {
        ob_start();
    }
} else {
    ob_start();
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/invoice_catalog.php';
require_once __DIR__ . '/expense_categories.php';
require_once __DIR__ . '/finance_report.php';
require_once __DIR__ . '/cash_accounts.php';
require_once __DIR__ . '/recurring_expenses.php';
require_once __DIR__ . '/finance_trend.php';
require_once __DIR__ . '/auto_invoice_generator.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/pwa.php';
require_once __DIR__ . '/hrd.php';
require_once __DIR__ . '/partner_levy.php';
require_once __DIR__ . '/partner_backup.php';
require_once __DIR__ . '/lko_report.php';
require_once __DIR__ . '/pks_helper.php';
require_once __DIR__ . '/executive_kpi.php';

/**
 * Peran untuk cakupan data. Bendahara melihat data satu tenant persis seperti
 * admin; yang dibatasi adalah apa yang boleh dilakukannya (lihat daftar izin
 * dan aksi terblokir di index.php). Peran asli tetap di $_SESSION['user_role']
 * sehingga sidebar dan jejak audit tahu siapa yang sebenarnya bekerja.
 */
function app_scope_role(): string {
    $role = $_SESSION['user_role'] ?? 'guest';
    return $role === 'bendahara' ? 'admin' : $role;
}
error_reporting(E_ALL & ~E_NOTICE);

ini_set('display_errors', 0);
send_security_headers();

// --- UNIVERSAL STABLE SESSION ---
// Use system default path to avoid permission errors on Proxmox
ini_set('session.gc_maxlifetime', 86400); 
ini_set('session.cookie_lifetime', 86400);
ini_set('session.cookie_httponly', 1);

// Disable garbage collection for testing
ini_set('session.gc_probability', 0);

// Session files live in the protected data directory (never inside a
// web-served folder: a directory listing would expose session ids).
$__session_dir = app_data_dir() . '/sessions';
if (!is_dir($__session_dir)) { @mkdir($__session_dir, 0700, true); }
ini_set('session.save_path', $__session_dir);
ini_set('session.use_strict_mode', 1);

// Auto-detect protocol for cookie security
$is_secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443);
ini_set('session.cookie_secure', $is_secure ? 1 : 0);

// Set cookie domain to match host (strip port if present)
$cookie_host = $_SERVER['HTTP_HOST'] ?? '';
// Remove port if present (e.g., example.com:8080) because cookie domains must not include port
$cookie_host = preg_replace('/:\d+$/', '', $cookie_host);
if (!empty($cookie_host)) {
    ini_set('session.cookie_domain', $cookie_host);
}

// Set same site for cookie
ini_set('session.cookie_samesite', 'Lax');

// Standard session name
session_name('EINVABILL_AUTH');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
date_default_timezone_set('Asia/Jakarta');

// Helper to get base URL dynamically
function get_app_url($custom = null) {
    if (!empty($custom)) {
        // Keep the custom URL as provided (http or https)
        return rtrim($custom, '/');
    }
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'] ?? 'fibernodeinternet.com';
    $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    $dir = str_replace('\\', '/', dirname($script));
    $base = rtrim($protocol . $host . $dir, '/');
    return $base;
}

function get_customer_tax_rates() {
    return [
        'ppn' => ['label' => 'PPN', 'rate' => 0.11],
        'bhp' => ['label' => 'BHP', 'rate' => 0.005],
        'uso' => ['label' => 'USO', 'rate' => 0.0125],
    ];
}

function compute_customer_invoice_total($base_amount, $ppn_active = 0, $bhp_active = 0, $uso_active = 0) {
    // This helper assumes $base_amount is the tax-exclusive service value.
    // For reseller/mitra flows where the customer invoice is already tax-inclusive,
    // use compute_customer_invoice_total_from_amount() instead so the total does not get inflated twice.
    $base_amount = max(0, (float) $base_amount);
    $taxes = [
        'ppn' => ['label' => 'PPN', 'active' => (int) $ppn_active, 'rate' => 0.11],
        'bhp' => ['label' => 'BHP', 'active' => (int) $bhp_active, 'rate' => 0.005],
        'uso' => ['label' => 'USO', 'active' => (int) $uso_active, 'rate' => 0.0125],
    ];

    $tax_total = 0.0;
    $items = [];
    foreach ($taxes as $key => $config) {
        if (!$config['active']) {
            continue;
        }

        $amount = round($base_amount * $config['rate'], 2);
        $tax_total += $amount;
        $items[] = [
            'code' => $key,
            'label' => $config['label'],
            'rate' => $config['rate'],
            'amount' => $amount,
        ];
    }

    return [
        'base_amount' => round($base_amount, 2),
        'tax_total' => round($tax_total, 2),
        'total' => round($base_amount + $tax_total, 2),
        'taxes' => $items,
    ];
}

function compute_customer_invoice_total_from_amount($invoice_amount, $ppn_active = 0, $bhp_active = 0, $uso_active = 0) {
    // For reseller / mitra workflows: the customer-facing invoice value is the final tax-inclusive amount.
    // This helper reverses the tax to derive the service base and tax breakdown without inflating the invoice total.
    $invoice_amount = max(0, (float) $invoice_amount);
    $tax_rates = [
        'ppn' => ['active' => (int) $ppn_active, 'rate' => 0.11],
        'bhp' => ['active' => (int) $bhp_active, 'rate' => 0.005],
        'uso' => ['active' => (int) $uso_active, 'rate' => 0.0125],
    ];

    $multiplier = 1.0;
    foreach ($tax_rates as $config) {
        if (!empty($config['active'])) {
            $multiplier += $config['rate'];
        }
    }

    $base_amount = $multiplier > 0 ? round($invoice_amount / $multiplier, 2) : round($invoice_amount, 2);
    $tax_total = round(max(0, $invoice_amount - $base_amount), 2);
    $breakdown = compute_customer_invoice_total($base_amount, $ppn_active, $bhp_active, $uso_active);
    $breakdown['base_amount'] = $base_amount;
    $breakdown['tax_total'] = $tax_total;
    $breakdown['total'] = round($invoice_amount, 2);
    return $breakdown;
}

// --- DATABASE INITIALIZATION ---
// Resolved by app_db_path(): env override, data/database.sqlite, or the
// legacy ./database.sqlite of existing installs (see app/security.php).
$db_file = app_db_path();
define('DB_PATH', $db_file);

// Proxmox/Linux Permission Helper
if (!file_exists($db_file)) {
    if (!is_dir(dirname($db_file))) { @mkdir(dirname($db_file), 0750, true); }
    if (!is_writable(dirname($db_file))) {
        die("<div style='padding:40px; text-align:center; font-family:sans-serif;'>
            <h2 style='color:#ef4444;'>⚠️ Izin Akses Direktori Ditolak (Permisson Denied)</h2>
            <p>Sistem tidak dapat membuat file database. Folder <b>" . htmlspecialchars(basename(dirname($db_file))) . "</b> tidak dapat ditulisi oleh web server.</p>
            <div style='background:#f3f4f6; padding:20px; border-radius:10px; display:inline-block; text-align:left; border:1px solid #d1d5db;'>
                <code>chown -R www-data:www-data " . htmlspecialchars(realpath(dirname(__DIR__))) . "</code><br>
                <code>chmod -R 775 " . htmlspecialchars(realpath(dirname(__DIR__))) . "</code>
            </div>
            <p style='color:#6b7280; font-size:14px; margin-top:20px;'>Jalankan perintah di atas pada terminal Proxmox Anda, lalu <b>Refresh</b>.</p>
        </div>");
    }
}

$db = new PDO('sqlite:' . $db_file);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// High-Performance Concurrency Settings (WAL Mode)
$db->exec("PRAGMA journal_mode=WAL;");
$db->exec("PRAGMA synchronous=NORMAL;");
$db->exec("PRAGMA foreign_keys=ON;");
$db->exec("PRAGMA busy_timeout=5000;");
$db->exec("PRAGMA cache_size = -20000;"); // 20MB Cache
$db->exec("PRAGMA temp_store = MEMORY;");
$db->exec("PRAGMA mmap_size = 30000000000;"); // Use memory mapping for faster reads
$db->exec("PRAGMA count_changes = OFF;");
$db->exec("PRAGMA wal_autocheckpoint=1000;");
$db->exec("PRAGMA threads = 4;");

// --- VERSIONED SCHEMA MANAGEMENT ---
define('APP_DB_VERSION', 45); // Sync with database_setup.php
$__app_ver = app_version_info();
define('APP_VERSION', $__app_ver['version']);

$current_db_ver = 0;
try {
    $current_db_ver = $db->query("SELECT db_version FROM settings WHERE id=1")->fetchColumn();
} catch (Exception $e) {
    // Table settings might not exist yet
}

if ($current_db_ver < APP_DB_VERSION) {
    require_once __DIR__ . '/database_setup.php';
    run_database_setup($db);
}

// --- MULTI-TENANCY CONFIGURATION ---
if (session_status() === PHP_SESSION_NONE) { session_start(); }
$tenant_id = $_SESSION['tenant_id'] ?? 1;

// Fetch Tenant Settings
$site_settings = null;
try {
    $stmt_settings = $db->prepare("SELECT company_name, company_tagline, company_address, company_logo, wa_template, wa_template_paid, bank_account, site_url, debug_mode, tenant_id FROM settings WHERE tenant_id = ?");
    $stmt_settings->execute([$tenant_id]);
    $site_settings = $stmt_settings->fetch();
} catch (Exception $e) {
    // Column might not exist yet during migration
}

// Auto-initialize settings for new tenants if they don't exist
if (!$site_settings) {
    try {
        $db->prepare("INSERT INTO settings (company_name, company_tagline, company_address, tenant_id) VALUES (?, ?, ?, ?)")
           ->execute(['Perusahaan Baru', 'Tagline Anda', 'Alamat Anda', $tenant_id]);
        $site_settings = $db->query("SELECT company_name, company_tagline, company_address, company_logo, wa_template, wa_template_paid, bank_account, site_url, debug_mode, tenant_id FROM settings WHERE tenant_id = $tenant_id")->fetch();
    } catch (Exception $e) {
        // Fallback to global if tenant insert fails or column missing
        try {
            $site_settings = $db->query("SELECT company_name, company_tagline, company_address, company_logo, wa_template, wa_template_paid, bank_account, site_url, debug_mode, tenant_id FROM settings WHERE id = 1")->fetch();
        } catch (Exception $e2) {
             $site_settings = ['company_name' => 'ISP']; // Absolute fallback
        }
    }
}

// Application debug flag (toggle from settings table if available)
define('APP_DEBUG', !empty($site_settings['debug_mode']));

// Centralized license verification
require_once __DIR__ . '/license.php';
$lic = verify_license($db);
define('LICENSE_ST', $lic['status'] ?? 'EXPIRED');
define('LICENSE_MSG', $lic['msg'] ?? '');
if (!empty($lic['expiry'])) define('LICENSE_EXPIRY', $lic['expiry']);

?>
