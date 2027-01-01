<?php
/**
 * WhatsApp Template Parser Helper
 * Centralizes the logic for dynamic variable replacement in WhatsApp messages.
 */

if (!function_exists('parse_wa_template')) {
    function parse_wa_template($template, $data = []) {
        if (empty($template)) return "";

        // Ensure numeric values are formatted for display
        $format_rp = function($val) {
            return 'Rp ' . number_format(floatval($val), 0, ',', '.');
        };

        // Prepare variables with defaults
        $vars = [
            '{nama}'              => $data['name'] ?? 'Pelanggan',
            '{id_cust}'           => $data['id_cust'] ?? '-',
            '{paket}'             => $data['package'] ?? '-',
            '{bulan}'             => $data['period'] ?? date('M Y'),
            '{tagihan}'           => is_numeric($data['tagihan'] ?? '') ? $format_rp($data['tagihan']) : ($data['tagihan'] ?? 'Rp 0'),
            '{jatuh_tempo}'       => $data['due_date'] ?? '-',
            '{rekening}'          => $data['rekening'] ?? 'Hubungi Admin',
            '{tunggakan}'         => is_numeric($data['tunggakan'] ?? '') ? $format_rp($data['tunggakan']) : ($data['tunggakan'] ?? 'Rp 0'),
            '{total_harus}'       => is_numeric($data['total_payment'] ?? '') ? $format_rp($data['total_payment']) : ($data['total_payment'] ?? 'Rp 0'),
            '{total_bayar}'       => is_numeric($data['total_paid'] ?? '') ? $format_rp($data['total_paid']) : ($data['total_paid'] ?? 'Rp 0'),
            '{sisa_tunggakan}'    => is_numeric($data['sisa_tunggakan'] ?? '') ? $format_rp($data['sisa_tunggakan']) : ($data['sisa_tunggakan'] ?? 'Rp 0'),
            '{link_tagihan}'      => $data['portal_link'] ?? '',
            '{link_nota}'         => $data['nota_link'] ?? '',
            '{admin}'             => $data['admin_name'] ?? 'Admin',
            '{perusahaan}'        => $data['company_name'] ?? 'BILLING',
            '{waktu_bayar}'       => $data['payment_time'] ?? date('d/m/Y H:i') . ' WIB',
            '{status_pembayaran}' => $data['payment_status'] ?? 'LUNAS',
        ];

        // Apply replacements
        $message = str_replace(array_keys($vars), array_values($vars), $template);

        // Fallback: If {total_harus} is in template but not provided, but we have tagihan+tunggakan
        if (strpos($template, '{total_harus}') !== false && !isset($data['total_payment'])) {
            $calc_total = floatval($data['tagihan'] ?? 0) + floatval($data['tunggakan'] ?? 0);
            $message = str_replace('{total_harus}', $format_rp($calc_total), $message);
        }

        // Clean up double asterisk/bolding artifacts if any
        $message = str_replace('**', '*', $message);

        return $message;
    }
}

if (!function_exists('get_wa_delivery_status')) {
    function get_wa_delivery_status($db, $invoice_id) {
        try {
            $stmt = $db->prepare("
                SELECT * FROM wa_message_logs 
                WHERE invoice_id = ? 
                ORDER BY sent_at DESC 
                LIMIT 1
            ");
            $stmt->execute([$invoice_id]);
            $log = $stmt->fetch();
            
            if ($log) {
                return [
                    'status' => $log['status'] ?? 'sent',
                    'sent_at' => $log['sent_at'] ?? '',
                    'customer_name' => $log['customer_name'] ?? '',
                    'phone' => $log['phone_number'] ?? ''
                ];
            }
            return null;
        } catch (Exception $e) {
            return null;
        }
    }
}

if (!function_exists('render_wa_status_badge')) {
    function render_wa_status_badge($db, $invoice_id) {
        $log = get_wa_delivery_status($db, $invoice_id);
        
        if (!$log) {
            return '<span style="font-size:11px; color:#999;">ℹ Belum terkirim</span>';
        }
        
        $sent_time = date('d M Y H:i', strtotime($log['sent_at']));
        $status = $log['status'] ?? 'sent';
        
        if ($status === 'sent') {
            return '<span style="font-size:11px; color:#10b981; font-weight:600;">✅ Terkirim ' . $sent_time . '</span>';
        } elseif ($status === 'delivered') {
            return '<span style="font-size:11px; color:#0ea5e9; font-weight:600;">✔✔ Diterima ' . $sent_time . '</span>';
        } elseif ($status === 'read') {
            return '<span style="font-size:11px; color:#8b5cf6; font-weight:600;">👁 Dibaca ' . $sent_time . '</span>';
        } else {
            return '<span style="font-size:11px; color:#ef4444;">❌ Gagal ' . $sent_time . '</span>';
        }
    }
}

/**
 * Static asset URL with a cache-busting stamp.
 *
 * The compiled stylesheets keep the same filename across deploys, so without
 * this every release needed a hard refresh before the new CSS showed up. With
 * the file time in the query the browser fetches the new file on its own, and
 * the server is free to cache the old one for a year.
 */
function asset_url(string $rel): string {
    $rel = ltrim($rel, '/');
    $fs = __DIR__ . '/../' . $rel;
    $v = @filemtime($fs);
    return $v ? $rel . '?v=' . $v : $rel;
}

/**
 * Resolve the application version automatically from Git commit history.
 *
 * Format: 2.<APP_DB_VERSION>.<commit_count> (e.g. 2.35.340), so every new
 * commit/pull advances the version automatically without manual edits.
 * Reads .git/HEAD directly on normal requests and caches Git metadata per
 * commit hash in data/app_version_cache.json to avoid spawning git on every
 * page load.
 */
if (!function_exists('app_version_info')) {
    function app_version_info(bool $force_refresh = false): array {
        static $mem_cache = null;
        $db_ver = defined('APP_DB_VERSION') ? (int) APP_DB_VERSION : 35;

        if (!$force_refresh && $mem_cache !== null && ($mem_cache['db_version'] ?? 0) === $db_ver) {
            return $mem_cache;
        }

        $root = dirname(__DIR__);
        $git_dir = $root . '/.git';
        if (is_file($git_dir)) {
            $pointer = trim((string) @file_get_contents($git_dir));
            if (stripos($pointer, 'gitdir:') === 0) {
                $target = trim(substr($pointer, 7));
                $git_dir = preg_match('/^([A-Za-z]:[\\\\\/]|\/)/', $target) ? $target : ($root . '/' . $target);
            }
        }

        $head_hash = '';
        if (is_dir($git_dir) && is_readable($git_dir . '/HEAD')) {
            $head = trim((string) @file_get_contents($git_dir . '/HEAD'));
            if (stripos($head, 'ref:') === 0) {
                $ref_name = trim(substr($head, 4));
                $ref_file = $git_dir . '/' . $ref_name;
                if (is_readable($ref_file)) {
                    $head_hash = trim((string) @file_get_contents($ref_file));
                } elseif (is_readable($git_dir . '/packed-refs')) {
                    $lines = @file($git_dir . '/packed-refs', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                    if (is_array($lines)) {
                        foreach ($lines as $line) {
                            if ($line === '' || $line[0] === '#' || $line[0] === '^') continue;
                            $parts = preg_split('/\s+/', trim($line), 2);
                            if (count($parts) === 2 && $parts[1] === $ref_name) {
                                $head_hash = $parts[0];
                                break;
                            }
                        }
                    }
                }
            } elseif (preg_match('/^[0-9a-f]{40}$/i', $head)) {
                $head_hash = $head;
            }
        }

        $cache_file = function_exists('app_data_dir') ? (app_data_dir() . '/app_version_cache.json') : null;
        if (!$force_refresh && $cache_file && is_readable($cache_file)) {
            $cached = json_decode((string) @file_get_contents($cache_file), true);
            if (is_array($cached)
                && ($cached['hash'] ?? '') === $head_hash
                && (int) ($cached['db_version'] ?? 0) === $db_ver
                && !empty($cached['version'])
            ) {
                $mem_cache = $cached;
                return $mem_cache;
            }
        }

        $short_hash = $head_hash !== '' ? substr($head_hash, 0, 7) : '';
        $commit_count = 0;
        $commit_date = '';

        if ($head_hash !== '' && function_exists('shell_exec')) {
            $safe_root = escapeshellarg($root);
            $cnt_out = @shell_exec("git -C $safe_root rev-list --count HEAD 2>&1");
            if (is_string($cnt_out) && preg_match('/^\d+$/', trim($cnt_out))) {
                $commit_count = (int) trim($cnt_out);
            }
            $date_out = @shell_exec("git -C $safe_root log -1 --format=%cd --date=short 2>&1");
            if (is_string($date_out) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($date_out))) {
                $commit_date = trim($date_out);
            }
        }

        $base = '2.' . $db_ver;
        if ($commit_count > 0) {
            $version = $base . '.' . $commit_count;
        } elseif ($short_hash !== '') {
            $version = $base . '.0-' . $short_hash;
        } else {
            $version = $base . '.0';
        }

        $info = [
            'version' => $version,
            'hash' => $head_hash,
            'short_hash' => $short_hash,
            'commit_count' => $commit_count,
            'commit_date' => $commit_date,
            'db_version' => $db_ver,
        ];

        if ($cache_file) {
            @file_put_contents($cache_file, json_encode($info, JSON_PRETTY_PRINT), LOCK_EX);
        }

        $mem_cache = $info;
        return $info;
    }
}

if (!function_exists('app_home_url')) {
    /**
     * Resolve the default main page URL for the current user or customer portal context.
     */
    function app_home_url(): string {
        if (($_GET['page'] ?? '') === 'customer_portal') {
            $code = trim((string) ($_GET['code'] ?? ''));
            return 'index.php?page=customer_portal' . ($code !== '' ? '&code=' . rawurlencode($code) : '');
        }
        $role = $_SESSION['user_role'] ?? '';
        switch ($role) {
            case 'admin':
            case 'bendahara':
                return 'index.php?page=admin_dashboard';
            case 'collector':
                return 'index.php?page=collector';
            case 'partner':
                return 'index.php?page=partner';
            case 'teknisi':
                return 'index.php?page=staff_portal';
            default:
                return 'index.php';
        }
    }
}

if (!function_exists('app_sanitize_back_url')) {
    /**
     * Validate and normalize a back URL so it stays within this app and never loops to a print screen.
     */
    function app_sanitize_back_url(?string $candidate): ?string {
        if ($candidate === null) {
            return null;
        }
        $candidate = trim($candidate);
        if ($candidate === '' || preg_match('/[\r\n\0\\\\]/', $candidate)) {
            return null;
        }

        $relative = null;
        if (strpos($candidate, '//') !== 0 && strpos($candidate, '://') === false) {
            if ($candidate === 'index.php' || strpos($candidate, 'index.php?') === 0) {
                $relative = $candidate;
            } else {
                return null;
            }
        } else {
            $parts = @parse_url($candidate);
            if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                return null;
            }
            $scheme = strtolower((string) $parts['scheme']);
            if (!in_array($scheme, ['http', 'https'], true)) {
                return null;
            }

            $http_host_raw = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
            if ($http_host_raw === '') {
                return null;
            }
            $host_parts = @parse_url('http://' . $http_host_raw);
            if (!is_array($host_parts) || empty($host_parts['host'])) {
                return null;
            }
            if (strtolower((string) $parts['host']) !== strtolower((string) $host_parts['host'])) {
                return null;
            }
            if (isset($parts['port'], $host_parts['port']) && intval($parts['port']) !== intval($host_parts['port'])) {
                return null;
            }

            $path = (string) ($parts['path'] ?? '/');
            $script_name = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
            $is_valid_path = ($path === '/' || $path === 'index.php' || substr($path, -10) === '/index.php' || ($script_name !== '' && $path === $script_name));
            if (!$is_valid_path) {
                return null;
            }

            $relative = 'index.php' . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
        }

        $query_str = (string) (@parse_url($relative, PHP_URL_QUERY) ?? '');
        $q = [];
        if ($query_str !== '') {
            parse_str($query_str, $q);
        }
        $q_page = (string) ($q['page'] ?? '');
        $q_action = (string) ($q['action'] ?? '');
        if ($q_page === 'invoice_print' || $q_page === 'hrd_contract_print' || in_array($q_action, ['print', 'print_profit_loss', 'print_position'], true)) {
            return null;
        }

        return $relative;
    }
}

if (!function_exists('app_print_back_url')) {
    /**
     * Pick the safest return URL for a print view from ?back=, HTTP_REFERER, or fallback/home.
     */
    function app_print_back_url(string $fallback = ''): string {
        $from_param = app_sanitize_back_url(isset($_GET['back']) ? (string) $_GET['back'] : null);
        if ($from_param !== null) {
            return $from_param;
        }
        $from_referer = app_sanitize_back_url(isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : null);
        if ($from_referer !== null) {
            return $from_referer;
        }
        return $fallback !== '' ? $fallback : app_home_url();
    }
}

if (!function_exists('normalize_payment_datetime')) {
    /**
     * Normalize a payment date (YYYY-MM-DD) and optional time (HH:MM or HH:MM:SS)
     * into "YYYY-MM-DD HH:MM:SS", returning null if the date is invalid.
     */
    function normalize_payment_datetime(string $date_str, string $time_str = '', string $fallback_existing = ''): ?string {
        $date_str = trim($date_str);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date_str, $m)) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        $time_str = trim($time_str);
        $fallback_existing = trim($fallback_existing);

        if ($time_str !== '' && preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $time_str, $tm)) {
            $hh = $tm[1];
            $mm = $tm[2];
            if (isset($tm[3]) && $tm[3] !== '') {
                $ss = $tm[3];
            } elseif (preg_match('/\s' . preg_quote($hh . ':' . $mm, '/') . ':([0-5]\d)$/', $fallback_existing, $fm)) {
                $ss = $fm[1];
            } else {
                $ss = '00';
            }
            return $date_str . ' ' . $hh . ':' . $mm . ':' . $ss;
        }

        if ($fallback_existing !== '' && preg_match('/\s((?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)$/', $fallback_existing, $fm)) {
            return $date_str . ' ' . $fm[1];
        }

        return $date_str . ' ' . date('H:i:s');
    }
}

if (!function_exists('exclude_external_customers_sql')) {
    /**
     * Canonical SQL predicate excluding standalone/external customer records
     * (type 'note' or 'temp') from accounting, dashboards, and reports.
     */
    function exclude_external_customers_sql(string $cust_alias = 'c'): string {
        $col = $cust_alias !== '' ? "{$cust_alias}.type" : 'type';
        return " AND ({$col} IS NULL OR {$col} NOT IN ('note', 'temp')) ";
    }
}

if (!function_exists('exclude_external_invoices_sql')) {
    /**
     * Canonical SQL predicate excluding external/quick invoices
     * (created_via IN ('external', 'quick') OR customers.type IN ('note', 'temp'))
     * from ALL accounting, cash, ledger, KPI, LKO, and reporting queries.
     */
    function exclude_external_invoices_sql(string $inv_alias = 'i', string $cust_alias = 'c'): string {
        $icol = $inv_alias !== '' ? "{$inv_alias}.created_via" : 'created_via';
        $sql = " AND ({$icol} IS NULL OR {$icol} NOT IN ('external', 'quick')) ";
        if ($cust_alias !== '') {
            $sql .= exclude_external_customers_sql($cust_alias);
        }
        return $sql;
    }
}
