<?php
// Partner view
$user_id = intval($_SESSION['user_id']);
$tenant_id = $_SESSION['tenant_id'] ?? 1;
$action = $_GET['action'] ?? 'list';
$stmt_u = $db->prepare("SELECT customer_id FROM users WHERE id = ? AND tenant_id = ?");
$stmt_u->execute([$user_id, $tenant_id]);
$u = $stmt_u->fetch();
$partner_cid = $u['customer_id'] ?? 0;

$company_wa = $db->query("SELECT company_contact FROM settings WHERE tenant_id = $tenant_id")->fetchColumn();
if (!$company_wa) {
    $company_wa = $db->query("SELECT company_contact FROM settings WHERE id=1")->fetchColumn();
}

// Date filter
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$filter_status = $_GET['filter_status'] ?? 'belum';
$sort_date = $_GET['sort_date'] ?? 'desc';

// Fetch current user brand/settings
$me = $db->query("SELECT * FROM users WHERE id = $user_id AND tenant_id = $tenant_id")->fetch();
$partner_default_area = trim((string)($me['area'] ?? ''));
if ($partner_cid > 0) {
    $st_parea = $db->prepare("SELECT area, name FROM customers WHERE id = ? AND tenant_id = ? LIMIT 1");
    $st_parea->execute([$partner_cid, $tenant_id]);
    $parea_row = $st_parea->fetch(PDO::FETCH_ASSOC);
    if ($parea_row) {
        $partner_default_area = trim((string)($parea_row['area'] ?? '')) ?: ($partner_default_area ?: trim((string)($parea_row['name'] ?? '')));
    }
}
$settings = $db->query("SELECT company_name, wa_template, wa_template_paid, site_url, bank_account FROM settings WHERE tenant_id = $tenant_id")->fetch();
if (!$settings) {
    $settings = $db->query("SELECT company_name, wa_template, wa_template_paid, site_url, bank_account FROM settings WHERE id = 1")->fetch();
}

$base_url = !empty($settings['site_url']) ? $settings['site_url'] : get_app_url();

// Template Resolution: Individual -> Core fallback -> Hardcoded
$wa_tpl = !empty($me['wa_template']) ? $me['wa_template'] : ($settings['wa_template'] ?? "Halo {nama}, tagihan internet Anda sebesar {tagihan} jatuh tempo pada {jatuh_tempo}. Transfer ke {rekening}");
$wa_tpl_paid = !empty($me['wa_template_paid']) ? $me['wa_template_paid'] : ($settings['wa_template_paid'] ?: "Halo {nama}, terima kasih. Pembayaran {tagihan} sudah lunas.");
$my_bank_info = !empty($me['brand_bank']) ? ($me['brand_bank'] . " " . $me['brand_rekening']) : ($settings['bank_account'] ?? 'Hubungi CS');

// Handle Add Customer by partner (MOVE TO TOP for fresh stats)
if (isset($_GET['action']) && $_GET['action'] === 'add_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim((string)($_POST['name'] ?? ''));
    $address = trim((string)($_POST['address'] ?? ''));
    $contact = trim((string)($_POST['contact'] ?? ''));
    $package_name = trim((string)($_POST['package_name'] ?? ''));
    $monthly_fee = floatval(preg_replace('/[^0-9.]/', '', str_replace(',', '.', (string)($_POST['monthly_fee'] ?? 0))));
    $type = 'customer';
    $registration_date = !empty($_POST['registration_date']) ? $_POST['registration_date'] : date('Y-m-d');
    $billing_date = max(1, min(28, intval($_POST['billing_date'] ?? 1)));
    $area = trim((string)($_POST['area'] ?? ''));
    if ($area === '' && $partner_default_area !== '') {
        $area = $partner_default_area;
    }
    $ppn_active = isset($_POST['ppn_active']) ? 1 : 0;
    $bhp_active = isset($_POST['bhp_active']) ? 1 : 0;
    $uso_active = isset($_POST['uso_active']) ? 1 : 0;

    if ($name === '') {
        header("Location: index.php?page=partner&msg=error&err=" . urlencode('Nama pelanggan wajib diisi.'));
        exit;
    }
    
    // Auto-generate unique random customer code
    $stmt_check = $db->prepare("SELECT COUNT(*) FROM customers WHERE customer_code = ? AND tenant_id = ?");
    do {
        $customer_code = 'CUST-' . str_pad(mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
        $stmt_check->execute([$customer_code, $tenant_id]);
    } while ($stmt_check->fetchColumn() > 0);
    
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("INSERT INTO customers (customer_code, name, address, contact, package_name, monthly_fee, type, registration_date, billing_date, area, created_by, tenant_id, ppn_active, bhp_active, uso_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$customer_code, $name, $address, $contact, $package_name, $monthly_fee, $type, $registration_date, $billing_date, $area, $user_id, $tenant_id, $ppn_active, $bhp_active, $uso_active]);
        $new_id = $db->lastInsertId();
        $invoice_total = compute_customer_invoice_total_from_amount($monthly_fee, $ppn_active, $bhp_active, $uso_active)['total'];

        // Initial Invoice for current month
        if ($monthly_fee > 0) {
            $stmt_inv = $db->prepare("INSERT INTO invoices (customer_id, amount, due_date, status, created_at, tenant_id) VALUES (?, ?, ?, 'Belum Lunas', ?, ?)");
            $stmt_inv->execute([$new_id, $invoice_total, $registration_date, date('Y-m-d H:i:s'), $tenant_id]);
        }
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        header("Location: index.php?page=partner&msg=error&err=" . urlencode($e->getMessage()));
        exit;
    }
    
    header("Location: index.php?page=partner&msg=added&t=" . time());
    exit;
}

// Handle Edit Customer by partner
if (isset($_GET['action']) && $_GET['action'] === 'edit_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = intval($_POST['id']);
    $name = $_POST['name'];
    $address = $_POST['address'];
    $contact = $_POST['contact'];
    $package_name = $_POST['package_name'];
    $monthly_fee = floatval($_POST['monthly_fee']);
    $billing_date = intval($_POST['billing_date'] ?: 1);
    $area = $_POST['area'] ?? '';
    $ppn_active = isset($_POST['ppn_active']) ? 1 : 0;
    $bhp_active = isset($_POST['bhp_active']) ? 1 : 0;
    $uso_active = isset($_POST['uso_active']) ? 1 : 0;
    
    // Ownership Check: Only allow editing own customers
    $check = $db->query("SELECT id FROM customers WHERE id = $id AND created_by = $user_id AND tenant_id = $tenant_id")->fetchColumn();
    if (!$check) {
        header("Location: index.php?page=partner&msg=forbidden");
        exit;
    }
    
    try {
        $stmt = $db->prepare("UPDATE customers SET name=?, address=?, contact=?, package_name=?, monthly_fee=?, billing_date=?, area=?, ppn_active=?, bhp_active=?, uso_active=? WHERE id=? AND created_by=? AND tenant_id=?");
        $stmt->execute([$name, $address, $contact, $package_name, $monthly_fee, $billing_date, $area, $ppn_active, $bhp_active, $uso_active, $id, $user_id, $tenant_id]);
        $invoice_total = compute_customer_invoice_total_from_amount($monthly_fee, $ppn_active, $bhp_active, $uso_active)['total'];

        // Sync existing unpaid invoices with the new total amount, where the entered monthly fee already includes active taxes
        $db->prepare("UPDATE invoices SET amount = ? WHERE customer_id = ? AND status = 'Belum Lunas' AND tenant_id = ?")->execute([$invoice_total, $id, $tenant_id]);
    } catch (Exception $e) {
        header("Location: index.php?page=partner&msg=error&err=" . urlencode($e->getMessage()));
        exit;
    }
    
    header("Location: index.php?page=partner&msg=updated&t=" . time());
    exit;
}

// Handle Delete Customer by partner
if (isset($_GET['action']) && $_GET['action'] === 'delete_customer' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    
    // Ownership Check: Only allow deleting own customers
    $check = $db->query("SELECT id FROM customers WHERE id = $id AND created_by = $user_id AND tenant_id = $tenant_id")->fetchColumn();
    if (!$check) {
        header("Location: index.php?page=partner&msg=forbidden");
        exit;
    }
    
    // Cascade Delete: Payments -> Invoice Items -> Invoices -> Customer
    $db->prepare("DELETE FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id = ? AND tenant_id = ?) AND tenant_id = ?")->execute([$id, $tenant_id, $tenant_id]);
    $db->prepare("DELETE FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id = ? AND tenant_id = ?)")->execute([$id, $tenant_id]);
    $db->prepare("DELETE FROM invoices WHERE customer_id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
    $db->prepare("DELETE FROM customers WHERE id = ? AND created_by = ? AND tenant_id = ?")->execute([$id, $user_id, $tenant_id]);
    
    header("Location: index.php?page=partner&msg=deleted&t=" . time());
    exit;
}

// Handle Bulk Delete Selected Customers by partner
if ($action === 'bulk_delete_customers' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw_ids = array_values(array_unique(array_filter(array_map('intval', $_POST['ids'] ?? []), fn($v) => $v > 0)));
    if (empty($raw_ids)) {
        header("Location: index.php?page=partner");
        exit;
    }

    $ph = implode(',', array_fill(0, count($raw_ids), '?'));
    $stmt_own = $db->prepare("SELECT id FROM customers WHERE id IN ($ph) AND created_by = ? AND tenant_id = ? AND type = 'customer'");
    $stmt_own->execute(array_merge($raw_ids, [$user_id, $tenant_id]));
    $owned_ids = array_map('intval', $stmt_own->fetchAll(PDO::FETCH_COLUMN));

    if (empty($owned_ids)) {
        header("Location: index.php?page=partner&msg=forbidden");
        exit;
    }

    $db->beginTransaction();
    try {
        foreach (array_chunk($owned_ids, 200) as $chunk) {
            $cph = implode(',', array_fill(0, count($chunk), '?'));
            $db->prepare("DELETE FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?) AND tenant_id = ?")
               ->execute(array_merge($chunk, [$tenant_id, $tenant_id]));
            $db->prepare("DELETE FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?)")
               ->execute(array_merge($chunk, [$tenant_id]));
            $db->prepare("DELETE FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?")
               ->execute(array_merge($chunk, [$tenant_id]));
            $db->prepare("DELETE FROM customers WHERE id IN ($cph) AND created_by = ? AND tenant_id = ? AND type = 'customer'")
               ->execute(array_merge($chunk, [$user_id, $tenant_id]));
        }
        $db->commit();
        if (function_exists('audit_log')) {
            audit_log($db, 'customer_delete', 'customers', null, 'Mitra menghapus ' . count($owned_ids) . ' pelanggan terpilih beserta seluruh tagihannya', ['count' => count($owned_ids)]);
        }
    } catch (Exception $e) {
        $db->rollBack();
        header("Location: index.php?page=partner&msg=error&err=" . urlencode($e->getMessage()));
        exit;
    }

    header("Location: index.php?page=partner&msg=bulk_deleted&count=" . count($owned_ids) . "&t=" . time());
    exit;
}

// Handle Delete ALL Own Customers by partner (requires typing HAPUS)
if ($action === 'delete_all_customers' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $confirm_text = strtoupper(trim((string)($_POST['confirm_text'] ?? '')));
    if ($confirm_text !== 'HAPUS') {
        header("Location: index.php?page=partner&msg=confirm_failed");
        exit;
    }

    $stmt_all = $db->prepare("SELECT id FROM customers WHERE created_by = ? AND tenant_id = ? AND type = 'customer'");
    $stmt_all->execute([$user_id, $tenant_id]);
    $owned_ids = array_map('intval', $stmt_all->fetchAll(PDO::FETCH_COLUMN));

    if (empty($owned_ids)) {
        header("Location: index.php?page=partner");
        exit;
    }

    $db->beginTransaction();
    try {
        foreach (array_chunk($owned_ids, 200) as $chunk) {
            $cph = implode(',', array_fill(0, count($chunk), '?'));
            $db->prepare("DELETE FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?) AND tenant_id = ?")
               ->execute(array_merge($chunk, [$tenant_id, $tenant_id]));
            $db->prepare("DELETE FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?)")
               ->execute(array_merge($chunk, [$tenant_id]));
            $db->prepare("DELETE FROM invoices WHERE customer_id IN ($cph) AND tenant_id = ?")
               ->execute(array_merge($chunk, [$tenant_id]));
            $db->prepare("DELETE FROM customers WHERE id IN ($cph) AND created_by = ? AND tenant_id = ? AND type = 'customer'")
               ->execute(array_merge($chunk, [$user_id, $tenant_id]));
        }
        $db->commit();
        if (function_exists('audit_log')) {
            audit_log($db, 'customer_delete', 'customers', null, 'Mitra menghapus seluruh pelanggannya (' . count($owned_ids) . ' pelanggan) beserta tagihan & pembayaran', ['count' => count($owned_ids)]);
        }
    } catch (Exception $e) {
        $db->rollBack();
        header("Location: index.php?page=partner&msg=error&err=" . urlencode($e->getMessage()));
        exit;
    }

    header("Location: index.php?page=partner&msg=all_deleted&count=" . count($owned_ids) . "&t=" . time());
    exit;
}

// ACTION: Import Actions (Adapted from Admin)
if ($action === 'import_file' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file'])) {
    $file = $_FILES['csv_file']['tmp_name'];
    if (!empty($file) && is_uploaded_file($file)) {
        $handle = fopen($file, "r");
        $firstLine = fgets($handle);
        $delimiters = [',', ';', "\t"];
        $delimiter = ','; $maxCount = 0;
        foreach ($delimiters as $d) {
            $count = substr_count($firstLine, $d);
            if ($count > $maxCount) { $maxCount = $count; $delimiter = $d; }
        }
        rewind($handle);
        $pending = [];
        $mapping = null;
        $isFirst = true;
        while (($row = fgetcsv($handle, 1000, $delimiter)) !== FALSE) {
            if (empty($row) || count($row) < 3) continue;
            $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
            if ($isFirst) {
                $mapping = detectImportMapping($row);
                $isFirst = false;
                if ($mapping) continue; 
            }
            if (trim($row[$mapping['name'] ?? 1] ?? '') == '') continue;
            $pending[] = $row;
        }
        fclose($handle);
        $_SESSION['pending_import_partner'] = $pending;
        $_SESSION['pending_mapping_partner'] = $mapping;
        header("Location: index.php?page=partner&action=import_preview");
        exit;
    }
}

if ($action === 'import_paste' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = $_POST['paste_data'];
    $lines = explode("\n", trim($data));
    $pending = [];
    $mapping = null;
    $isFirst = true;
    foreach ($lines as $line) {
        if (trim($line) === '') continue;
        $row = explode("\t", trim($line)); 
        if (count($row) < 5) $row = explode(";", trim($line));
        if (count($row) < 5) $row = str_getcsv(trim($line));
        if (count($row) >= 3) {
            if ($isFirst) {
                $mapping = detectImportMapping($row);
                $isFirst = false;
                if ($mapping) continue;
            }
            if (trim($row[$mapping['name'] ?? 1] ?? '') == '') continue;
            $pending[] = $row;
        }
    }
    $_SESSION['pending_import_partner'] = $pending;
    $_SESSION['pending_mapping_partner'] = $mapping;
    header("Location: index.php?page=partner&action=import_preview");
    exit;
}

if ($action === 'import_confirm' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pending = $_SESSION['pending_import_partner'] ?? [];
    $map = $_SESSION['pending_mapping_partner'] ?? ['type' => 0, 'name' => 1, 'address' => 2, 'contact' => 3, 'package' => 4, 'fee' => 5, 'ip' => 6, 'reg_date' => 7, 'bill_date' => 8, 'area' => 9];
    if (empty($pending)) { header("Location: index.php?page=partner"); exit; }

    $stmt = $db->prepare("INSERT INTO customers (name, address, contact, package_name, monthly_fee, ip_address, type, registration_date, billing_date, area, created_by, tenant_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt_chk = $db->prepare("SELECT COUNT(*) FROM customers WHERE customer_code = ? AND tenant_id = ?");
    $stmt_pkg_chk = $db->prepare("SELECT id FROM packages WHERE name = ? AND created_by = ? AND tenant_id = ?");
    $stmt_pkg_ins = $db->prepare("INSERT INTO packages (name, fee, created_by, tenant_id) VALUES (?, ?, ?, ?)");
    $count = 0;
    $db->beginTransaction();
    try {
        foreach ($pending as $row) {
            $name = trim($row[$map['name']] ?? '');
            if (empty($name)) continue;
            $pkg_name = trim($row[$map['package']] ?? 'Standar');
            $pkg_fee = (float)preg_replace('/[^0-9]/', '', $row[$map['fee']] ?? 0);

            if ($pkg_name !== '') {
                $stmt_pkg_chk->execute([$pkg_name, $user_id, $tenant_id]);
                if (!$stmt_pkg_chk->fetch()) {
                    $stmt_pkg_ins->execute([$pkg_name, $pkg_fee, $user_id, $tenant_id]);
                }
            }
            
            $stmt->execute([
                $name, trim($row[$map['address']] ?? ''), trim($row[$map['contact']] ?? ''), $pkg_name, $pkg_fee,
                trim($row[$map['ip']] ?? ''), 'customer', 
                trim($row[$map['reg_date']] ?? date('Y-m-d')), (int)trim($row[$map['bill_date']] ?? 1), trim($row[$map['area']] ?? ''), $user_id, $tenant_id
            ]);
            $count++;
            $imp_id = $db->lastInsertId();
            do {
                $imp_code = 'CUST-' . str_pad(mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
                $stmt_chk->execute([$imp_code, $tenant_id]);
            } while ($stmt_chk->fetchColumn() > 0);
            $db->prepare("UPDATE customers SET customer_code = ? WHERE id = ?")->execute([$imp_code, $imp_id]);
            
            // Initial Invoice
            if ($pkg_fee > 0) {
                $db->prepare("INSERT INTO invoices (customer_id, amount, due_date, status, created_at, tenant_id) VALUES (?, ?, ?, 'Belum Lunas', ?, ?)")
                   ->execute([$imp_id, $pkg_fee, trim($row[$map['reg_date']] ?? date('Y-m-d')), date('Y-m-d H:i:s'), $tenant_id]);
            }
        }
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        header("Location: index.php?page=partner&msg=error&err=" . urlencode($e->getMessage()));
        exit;
    }
    unset($_SESSION['pending_import_partner']);
    unset($_SESSION['pending_mapping_partner']);
    header("Location: index.php?page=partner&msg=import_success&count=" . $count);
    exit;
}

if ($action === 'import_cancel') {
    unset($_SESSION['pending_import_partner']);
    header("Location: index.php?page=partner");
    exit;
}

if ($action === 'download_template') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="template_import_mitra.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Nama Pelanggan', 'Alamat', 'WhatsApp', 'Nama Paket', 'Biaya', 'IP Address', 'Tgl Daftar (YYYY-MM-DD)', 'Tgl Tagihan (1-28)', 'Area']);
    fputcsv($output, ['Contoh Pelanggan', 'Jl. Contoh 123', '08123456789', '10Mbps', '150000', '192.168.1.50', date('Y-m-d'), '10', 'Area A']);
    fclose($output);
    exit;
}

if ($action === 'export_csv') {
    $customers_export = $db->query("SELECT * FROM customers WHERE created_by = $user_id ORDER BY name ASC")->fetchAll();
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Data_Pelanggan_Mitra_' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'w');
    fputs($output, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM for Excel
    
    fputcsv($output, ['Kode', 'Nama', 'Alamat', 'Kontak', 'Paket', 'Biaya Bulanan', 'IP Address', 'Tgl Daftar', 'Tgl Tagihan', 'Area', 'PPN', 'BHP', 'USO']);
    
    foreach ($customers_export as $row) {
        fputcsv($output, [
            $row['customer_code'],
            $row['name'],
            $row['address'],
            $row['contact'],
            $row['package_name'],
            $row['monthly_fee'],
            $row['ip_address'],
            $row['registration_date'],
            $row['billing_date'],
            $row['area'],
            !empty($row['ppn_active']) ? 'Aktif' : 'Nonaktif',
            !empty($row['bhp_active']) ? 'Aktif' : 'Nonaktif',
            !empty($row['uso_active']) ? 'Aktif' : 'Nonaktif'
        ]);
    }
    fclose($output);
    exit;
}

function detectImportMapping($row) {
    $map = ['type' => 0, 'name' => 0, 'address' => 1, 'contact' => 2, 'package' => 3, 'fee' => 4, 'ip' => 5, 'reg_date' => 6, 'bill_date' => 7, 'area' => 8];
    $found = false;
    foreach ($row as $idx => $val) {
        $val = strtolower(trim($val));
        if (empty($val)) continue;
        if (strpos($val, 'paket') !== false || strpos($val, 'package') !== false) { $map['package'] = $idx; $found = true; }
        elseif (strpos($val, 'biaya') !== false || strpos($val, 'fee') !== false || strpos($val, 'harga') !== false) { $map['fee'] = $idx; $found = true; }
        elseif (strpos($val, 'registrasi') !== false || strpos($val, 'daftar') !== false) { $map['reg_date'] = $idx; $found = true; }
        elseif (strpos($val, 'tagihan') !== false || strpos($val, 'billing') !== false || strpos($val, 'tempo') !== false) { $map['bill_date'] = $idx; $found = true; }
        elseif (strpos($val, 'area') !== false || strpos($val, 'wilayah') !== false) { $map['area'] = $idx; $found = true; }
        elseif (strpos($val, 'nama') !== false || strpos($val, 'name') !== false) { $map['name'] = $idx; $found = true; }
        elseif (strpos($val, 'alamat') !== false || strpos($val, 'address') !== false) { $map['address'] = $idx; $found = true; }
        elseif (strpos($val, 'kontak') !== false || strpos($val, 'wa') !== false || strpos($val, 'phone') !== false) { $map['contact'] = $idx; $found = true; }
        elseif (strpos($val, 'ip') !== false) { $map['ip'] = $idx; $found = true; }
    }
    return $found ? $map : null;
}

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

// Fetch stats if partner is linked
$partner_stats = null;
$partner_invoices = [];
if ($partner_cid) {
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

    // Fetch items for these invoices
    $partner_invoice_items = [];
    if (!empty($partner_invoices)) {
        $p_inv_ids = array_column($partner_invoices, 'id');
        $p_ids_str = implode(',', $p_inv_ids);
        $items_raw = $db->query("SELECT * FROM invoice_items WHERE invoice_id IN ($p_ids_str)")->fetchAll();
        foreach ($items_raw as $item) {
            $partner_invoice_items[$item['invoice_id']][] = $item;
        }
    }
}

// Fetch Active Banners
$active_banners = $db->query("SELECT * FROM banners WHERE is_active = 1 AND target_role IN ('all', 'partner') ORDER BY created_at DESC")->fetchAll();

// NEW: My Own Business Stats (Scoping) - Only count PAST DUE as Tunggakan
$today = date('Y-m-d');
$p_inv_excl = exclude_external_invoices_sql('i', 'c');
$p_cust_excl = exclude_external_customers_sql('');
$my_cust_count = $db->query("SELECT COUNT(*) FROM customers WHERE created_by = $user_id $p_cust_excl")->fetchColumn();
$my_inv_unpaid = $db->query("SELECT COALESCE(SUM(MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0))), 0) FROM invoices i JOIN customers c ON i.customer_id = c.id WHERE c.created_by = $user_id AND i.status = 'Belum Lunas' AND i.due_date < '$today' $p_inv_excl")->fetchColumn();
$count_unpaid = $db->query("SELECT COUNT(DISTINCT i.customer_id) FROM invoices i JOIN customers c ON i.customer_id = c.id WHERE c.created_by = $user_id AND i.status = 'Belum Lunas' AND i.due_date < '$today' $p_inv_excl")->fetchColumn();
$my_income_month = $db->query("SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN invoices i ON p.invoice_id = i.id JOIN customers c ON i.customer_id = c.id WHERE c.created_by = $user_id AND p.payment_date LIKE '" . date('Y-m') . "%' $p_inv_excl")->fetchColumn();

// Extra Metrics for Partner
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$three_days_later = date('Y-m-d', strtotime('+3 days'));
$due_today = $db->query("SELECT COUNT(*) FROM invoices i JOIN customers c ON i.customer_id = c.id WHERE c.created_by = $user_id AND i.due_date = '$today' AND i.status = 'Belum Lunas' $p_inv_excl")->fetchColumn();
$due_soon = $db->query("SELECT COUNT(*) FROM invoices i JOIN customers c ON i.customer_id = c.id WHERE c.created_by = $user_id AND i.status = 'Belum Lunas' AND i.due_date >= '$tomorrow' AND i.due_date <= '$three_days_later' $p_inv_excl")->fetchColumn();
$new_this_month = $db->query("SELECT COUNT(*) FROM customers WHERE created_by = $user_id AND strftime('%Y-%m', registration_date) = '" . date('Y-m') . "' $p_cust_excl")->fetchColumn();

// NEW: Dashboard Summary (Recent Revenue & High-level tasks)
$recent_revenue = $db->query("
    SELECT i.*, c.name as customer_name, p.amount as paid_amount, p.payment_date 
    FROM payments p 
    JOIN invoices i ON p.invoice_id = i.id 
    JOIN customers c ON i.customer_id = c.id 
    WHERE c.created_by = $user_id $p_inv_excl
    ORDER BY p.payment_date DESC 
    LIMIT 3
")->fetchAll();

// --- LOGIC CALCULATIONS FOR SUMMARY BAR ---
$current_month_str = date('Y-m');
$total_unpaid_val = $db->query("SELECT COALESCE(SUM(MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0))), 0) FROM invoices i JOIN customers c ON i.customer_id = c.id WHERE c.created_by = $user_id AND i.status = 'Belum Lunas' $p_inv_excl")->fetchColumn();
$total_paid_val = $db->query("SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN invoices i ON p.invoice_id = i.id JOIN customers c ON i.customer_id = c.id WHERE c.created_by = $user_id AND p.payment_date LIKE '$current_month_str%' $p_inv_excl")->fetchColumn();

// NEW: Fetch all customers managed by this partner
$my_customers = $db->query("
    SELECT c.*, 
    (SELECT COUNT(*) FROM invoices WHERE customer_id = c.id AND status = 'Belum Lunas'" . exclude_external_invoices_sql('', '') . ") as unpaid_count,
    (SELECT COALESCE(SUM(MAX(0, (amount - COALESCE(discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = invoices.id), 0))), 0) FROM invoices WHERE customer_id = c.id AND status = 'Belum Lunas'" . exclude_external_invoices_sql('', '') . ") as total_unpaid
    FROM customers c 
    WHERE c.created_by = $user_id " . exclude_external_customers_sql('c') . "
    ORDER BY c.name ASC
")->fetchAll();

// Calculate Net Profit (Collection - Bills to ISP)
$my_bills_to_isp_paid = $db->query("SELECT COALESCE(SUM(amount - discount), 0) FROM invoices WHERE customer_id = $partner_cid AND status = 'Lunas' AND strftime('%Y-%m', due_date) = '$current_month_str'" . exclude_external_invoices_sql('', ''))->fetchColumn();
$my_net_profit = $total_paid_val - $my_bills_to_isp_paid;
$total_potential = $total_unpaid_val + $total_paid_val;
// --- END LOGIC ---

// Tenant Settings (with fallback to global)
$settings = $db->query("SELECT * FROM settings WHERE tenant_id = $tenant_id")->fetch() ?: $db->query("SELECT * FROM settings WHERE id = 1")->fetch();
$base_url = !empty($settings['site_url']) ? $settings['site_url'] : get_app_url();

// Partner Branding & Custom Templates
$u_id = $_SESSION['user_id'];
$p_stg = $db->query("SELECT wa_template, wa_template_paid, brand_bank, brand_rekening FROM users WHERE id = $u_id AND tenant_id = $tenant_id")->fetch();

$wa_tpl_unpaid = (!empty($p_stg['wa_template'])) ? $p_stg['wa_template'] : ($settings['wa_template'] ?? "Halo {nama}, tagihan {tagihan} jatuh tempo pada {jatuh_tempo}.");
$wa_tpl_paid = (!empty($p_stg['wa_template_paid'])) ? $p_stg['wa_template_paid'] : ($settings['wa_template_paid'] ?: "Halo {nama}, terima kasih. Pembayaran {tagihan} sudah LUNAS.");
$rekening_receipt = (!empty($p_stg['brand_bank'])) ? $p_stg['brand_bank'] . " " . $p_stg['brand_rekening'] : ($settings['bank_account'] ?? '');

// Success Modal Data for Partner Dashboard
$success_data = null;
if (isset($_GET['msg']) && $_GET['msg'] === 'bulk_paid' && isset($_GET['cust_id'])) {
    $sid = intval($_GET['cust_id']);
    $stmt_sd = $db->prepare("SELECT id, name, contact, customer_code, package_name, monthly_fee FROM customers WHERE id = ? AND created_by = ? AND tenant_id = ?");
    $stmt_sd->execute([$sid, $user_id, $tenant_id]);
    $success_data = $stmt_sd->fetch();
    if ($success_data) {
        $wa_num_paid = preg_replace('/^0/', '62', preg_replace('/[^0-9]/', '', $success_data['contact']));
        $months_paid = intval($_GET['months'] ?? 1);
        $total_paid = floatval($_GET['total'] ?? 0);
        $total_display = 'Rp ' . number_format($total_paid, 0, ',', '.');
        
        $tunggakan_val = $db->query("SELECT COALESCE(SUM(MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0))), 0) FROM invoices i WHERE i.customer_id = $sid AND i.status = 'Belum Lunas' AND i.tenant_id = $tenant_id" . exclude_external_invoices_sql('i', ''))->fetchColumn() ?: 0;
        $tunggakan_display = 'Rp ' . number_format($tunggakan_val, 0, ',', '.');
        $status_wa = ($tunggakan_val > 0) ? "CICILAN / LUNAS SEBAGIAN (Sisa tunggakan: $tunggakan_display)" : "LUNAS SEPENUHNYA";

        $portal_link = $base_url . "/index.php?page=customer_portal&code=" . urlencode($success_data['customer_code'] ?: $success_data['id']);
        $nota_link = $portal_link . "&action=print&id=" . intval($_GET['last_id'] ?? 0);
        
        $receipt_msg = parse_wa_template($wa_tpl_paid, [
            'name' => $success_data['name'],
            'id_cust' => ($success_data['customer_code'] ?: $success_data['id']),
            'package' => ($success_data['package_name'] ?: '-'),
            'period' => $months_paid . ' Bulan',
            'tagihan' => $success_data['monthly_fee'],
            'total_paid' => $total_paid,
            'tunggakan' => $tunggakan_val,
            'sisa_tunggakan' => $tunggakan_val,
            'payment_time' => date('d/m/Y H:i') . ' WIB',
            'admin_name' => $_SESSION['user_name'],
            'portal_link' => $portal_link,
            'nota_link' => $nota_link,
            'rekening' => $rekening_receipt,
            'payment_status' => $status_wa
        ]);
        $success_data['wa_num'] = $wa_num_paid;
        $success_data['wa_msg'] = $receipt_msg;
        $success_data['wa_link'] = "https://api.whatsapp.com/send?phone=$wa_num_paid&text=" . urlencode($receipt_msg);
    }
}


// Fetch Packages (Scoped for Partner: paket sendiri + paket standar ISP pusat)
$partner_ids_all = array_map('intval', $db->query("SELECT id FROM users WHERE role = 'partner' AND tenant_id = $tenant_id")->fetchAll(PDO::FETCH_COLUMN));
$partner_list_sql = !empty($partner_ids_all) ? implode(',', $partner_ids_all) : '0';
$my_packages = $db->query("SELECT * FROM packages WHERE tenant_id = $tenant_id AND created_by = $user_id ORDER BY fee ASC, name ASC")->fetchAll();
$isp_packages = $db->query("SELECT * FROM packages WHERE tenant_id = $tenant_id AND (created_by NOT IN ($partner_list_sql) OR created_by = 0 OR created_by IS NULL) ORDER BY fee ASC, name ASC")->fetchAll();
$packages_all = array_merge($my_packages, $isp_packages);
?>

<?php if($success_data): ?>
<div class="ui-card mb-5 p-4 sm:p-5">
    <div class="flex items-start justify-between gap-4">
        <div>
            <h3 class="m-0 text-[15px] font-bold text-signal">Pembayaran berhasil</h3>
            <p class="m-0 mt-1 text-sm text-muted-foreground">Tagihan untuk <strong class="text-foreground"><?= htmlspecialchars($success_data['name']) ?></strong> telah diperbarui.</p>
        </div>
        <button type="button" onclick="this.parentElement.parentElement.style.display='none'" class="grid h-8 w-8 shrink-0 place-items-center rounded-md border-0 bg-transparent text-muted-foreground hover:bg-muted cursor-pointer" aria-label="Tutup"><i class="fas fa-times"></i></button>
    </div>
    <div class="mt-4 flex flex-col gap-2 sm:flex-row">
        <button type="button" onclick="sendWAGateway('<?= htmlspecialchars($success_data['wa_num'], ENT_QUOTES) ?>', <?= htmlspecialchars(json_encode($success_data['wa_msg']), ENT_QUOTES) ?>, '<?= htmlspecialchars($success_data['wa_link'], ENT_QUOTES) ?>', this)" class="ui-btn ui-btn-wa w-full sm:w-auto"><i class="fab fa-whatsapp"></i> Kirim notifikasi WA</button>
        <a href="index.php?page=invoice_print&id=<?= intval($_GET['last_id'] ?? 0) ?>&format=thermal" class="ui-btn ui-btn-outline w-full sm:w-auto"><i class="fas fa-print"></i> Cetak kuitansi</a>
    </div>
</div>
<?php endif; ?>

<?php if (isset($_GET['msg'])): ?>
    <div class="ui-card mb-5 p-4 text-sm <?= in_array($_GET['msg'], ['forbidden', 'confirm_failed', 'error']) ? 'border-danger/40' : '' ?>">
        <?php
            if($_GET['msg'] == 'added') echo '<span class="font-semibold text-signal">Berhasil.</span> Pelanggan baru berhasil didaftarkan.';
            if($_GET['msg'] == 'updated') echo '<span class="font-semibold text-signal">Tersimpan.</span> Data pelanggan berhasil diperbarui.';
            if($_GET['msg'] == 'deleted') echo '<span class="font-semibold text-signal">Terhapus.</span> Pelanggan berhasil dihapus beserta seluruh tagihan dan pembayarannya.';
            if($_GET['msg'] == 'bulk_deleted') echo '<span class="font-semibold text-signal">Terhapus.</span> ' . intval($_GET['count'] ?? 0) . ' pelanggan terpilih berhasil dihapus beserta seluruh tagihan dan pembayarannya.';
            if($_GET['msg'] == 'all_deleted') echo '<span class="font-semibold text-signal">Terhapus.</span> Seluruh pelanggan Anda (' . intval($_GET['count'] ?? 0) . ' pelanggan) berhasil dihapus.';
            if($_GET['msg'] == 'import_success') echo '<span class="font-semibold text-signal">Berhasil.</span> Berhasil mengimpor ' . intval($_GET['count'] ?? 0) . ' data pelanggan ke akun Anda.';
            if($_GET['msg'] == 'forbidden') echo '<span class="font-semibold text-danger">Akses ditolak.</span> Anda hanya bisa mengelola pelanggan milik Anda sendiri.';
            if($_GET['msg'] == 'confirm_failed') echo '<span class="font-semibold text-danger">Dibatalkan.</span> Konfirmasi tidak sesuai. Ketik <strong>HAPUS</strong> untuk menghapus semua pelanggan.';
            if($_GET['msg'] == 'error') echo '<span class="font-semibold text-danger">Gagal.</span> ' . htmlspecialchars($_GET['err'] ?? 'Terjadi kesalahan.');
        ?>
    </div>
<?php endif; ?>

<!-- Page header -->
<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div class="flex items-center gap-3">
        <button type="button" class="grid h-9 w-9 place-items-center rounded-md border border-solid border-border bg-card text-foreground cursor-pointer lg:hidden" onclick="toggleSidebar()" aria-label="Buka menu"><i class="fas fa-bars"></i></button>
        <div>
            <h2 class="m-0 text-xl font-bold sm:text-2xl">Dashboard mitra</h2>
            <p class="m-0 mt-1 text-sm text-muted-foreground"><?= $_SESSION['user_name'] ?> · ID <?= $partner_cid ?: 'N/A' ?></p>
        </div>
    </div>
    <div class="flex flex-wrap gap-2">
        <a href="index.php?page=partner&action=import_view" class="ui-btn ui-btn-outline"><i class="fas fa-file-import"></i> <span class="hidden sm:inline">Impor</span></a>
        <a href="index.php?page=partner&action=export_csv" class="ui-btn ui-btn-outline"><i class="fas fa-file-export"></i> <span class="hidden sm:inline">Ekspor</span></a>
        <button type="button" onclick="PartnerPage.showAddCustomerModal()" class="ui-btn ui-btn-primary"><i class="fas fa-user-plus"></i> <span class="hidden sm:inline">Tambah pelanggan</span></button>
    </div>
</div>

<?php if ($action === 'import_view'): ?>
<div class="ui-card mx-auto mb-6 max-w-3xl p-4 sm:p-6">
    <h3 class="m-0 mb-4 text-lg font-bold">Impor data pelanggan</h3>
    <div class="mb-5 rounded-md bg-muted p-4 text-sm leading-relaxed">
        <strong>Petunjuk impor:</strong><br>
        1. Gunakan file format <strong>.csv</strong> atau tempel dari Excel.<br>
        2. Pastikan kolom Nama, Alamat, dan WhatsApp terisi.<br>
        3. <a href="index.php?page=partner&action=download_template" class="font-semibold text-primary no-underline"><i class="fas fa-download"></i> Unduh template CSV</a>
    </div>

    <div class="import-tabs mb-5 flex gap-2">
        <button type="button" class="tab-btn active flex-1 rounded-md px-4 py-2.5 text-sm font-semibold cursor-pointer" id="btn-file" onclick="switchImportTab('file')" style="background:var(--nav-active-bg); border:none; color:var(--primary);"><i class="fas fa-file-csv"></i> File CSV</button>
        <button type="button" class="tab-btn flex-1 rounded-md px-4 py-2.5 text-sm font-semibold cursor-pointer" id="btn-paste" onclick="switchImportTab('paste')" style="background:transparent; border:1px solid var(--glass-border); color:var(--text-secondary);"><i class="fas fa-paste"></i> Tempel dari Excel</button>
    </div>

    <div id="import-file" class="import-section">
        <form action="index.php?page=partner&action=import_file" method="POST" enctype="multipart/form-data">
<?= csrf_field() ?>
            <div class="rounded-md border border-dashed border-border p-8 text-center">
                <input type="file" name="csv_file" id="csv_input" accept=".csv" required style="display: none;" onchange="this.nextElementSibling.innerText = this.files[0].name">
                <button type="button" class="ui-btn ui-btn-primary" onclick="document.getElementById('csv_input').click()">Pilih file CSV</button>
                <div class="mt-3 text-xs text-muted-foreground">Belum ada file terpilih</div>
            </div>
            <div class="mt-5 flex justify-end gap-2">
                <a href="index.php?page=partner" class="ui-btn ui-btn-outline">Batal</a>
                <button type="submit" class="ui-btn ui-btn-primary">Unggah & pratinjau</button>
            </div>
        </form>
    </div>

    <div id="import-paste" class="import-section" style="display:none;">
        <form action="index.php?page=partner&action=import_paste" method="POST">
<?= csrf_field() ?>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Data dari Excel</span>
                <textarea name="paste_data" class="form-control w-full font-mono text-xs" rows="8" placeholder="Nama [Tab] Alamat [Tab] WhatsApp..." required></textarea>
            </label>
            <div class="mt-5 flex justify-end gap-2">
                <a href="index.php?page=partner" class="ui-btn ui-btn-outline">Batal</a>
                <button type="submit" class="ui-btn ui-btn-primary">Proses data</button>
            </div>
        </form>
    </div>
</div>
<script>
function switchImportTab(t){
    document.querySelectorAll('.import-section').forEach(s => s.style.display='none');
    document.getElementById('import-'+t).style.display='block';
    document.querySelectorAll('.tab-btn').forEach(b => {
        b.style.background='transparent'; b.style.color='var(--text-secondary)'; b.style.border='1px solid var(--glass-border)';
    });
    const active = document.getElementById('btn-'+t);
    active.style.background='var(--nav-active-bg)'; active.style.color='var(--primary)'; active.style.border='none';
}
</script>

<?php elseif ($action === 'import_preview'):
    $pending = $_SESSION['pending_import_partner'] ?? [];
    $map = $_SESSION['pending_mapping_partner'] ?? ['type' => 0, 'name' => 0, 'address' => 1, 'contact' => 2, 'package' => 3, 'fee' => 4, 'ip' => 5, 'reg_date' => 6, 'bill_date' => 7, 'area' => 8];
?>
<div class="ui-card mx-auto mb-6 max-w-5xl overflow-hidden">
    <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
        <h3 class="m-0 text-[15px] font-bold">Pratinjau data</h3>
        <p class="m-0 text-xs text-muted-foreground"><?= count($pending) ?> pelanggan siap diimpor</p>
    </div>
    <div class="max-h-[400px] overflow-auto">
        <table class="w-full border-collapse text-sm">
            <thead>
                <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                    <th class="px-4 py-2.5 font-semibold">Nama</th><th class="px-4 py-2.5 font-semibold">Alamat</th><th class="px-4 py-2.5 font-semibold">WhatsApp</th><th class="px-4 py-2.5 font-semibold">Paket</th><th class="px-4 py-2.5 font-semibold">Biaya</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($pending as $row): ?>
                <tr class="border-t border-solid border-border">
                    <td class="px-4 py-2.5"><?= htmlspecialchars($row[$map['name']] ?? '-') ?></td>
                    <td class="px-4 py-2.5"><?= htmlspecialchars($row[$map['address']] ?? '-') ?></td>
                    <td class="px-4 py-2.5"><?= htmlspecialchars($row[$map['contact']] ?? '-') ?></td>
                    <td class="px-4 py-2.5"><?= htmlspecialchars($row[$map['package']] ?? '-') ?></td>
                    <td class="px-4 py-2.5 tabular-nums whitespace-nowrap">Rp <?= number_format(floatval(preg_replace('/[^0-9]/', '', $row[$map['fee']] ?? 0)), 0, ',', '.') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="flex justify-end gap-2 border-t border-solid border-border px-4 py-3 sm:px-5">
        <a href="index.php?page=partner&action=import_cancel" class="ui-btn ui-btn-outline">Batalkan</a>
        <form action="index.php?page=partner&action=import_confirm" method="POST">
<?= csrf_field() ?>
            <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-check"></i> Konfirmasi & impor</button>
        </form>
    </div>
</div>

<?php else: // ACTION: list (Default) ?>

    <!-- Source navigation -->
    <div class="mb-5 flex flex-wrap gap-1 rounded-md bg-muted p-1 w-fit">
        <a href="index.php?page=partner" class="rounded-sm bg-card px-3 py-1.5 text-sm font-semibold text-foreground no-underline shadow-card" aria-current="page">Data pelanggan</a>
        <a href="index.php?page=partner_isp_invoices" class="rounded-sm px-3 py-1.5 text-sm font-medium text-muted-foreground no-underline hover:text-foreground">Data tagihan</a>
        <a href="index.php?page=partner_reports" class="rounded-sm px-3 py-1.5 text-sm font-medium text-muted-foreground no-underline hover:text-foreground">Data laporan</a>
    </div>

    <!-- Summary tiles -->
    <div class="mb-6 grid grid-cols-2 gap-3 xl:grid-cols-4">
        <a href="index.php?page=partner" class="ui-card flex flex-col gap-1 p-4 no-underline text-foreground transition-colors hover:border-primary/40">
            <div class="text-xs font-medium text-muted-foreground">Total pelanggan</div>
            <div class="mt-1 text-xl font-extrabold leading-tight tabular-nums sm:text-2xl"><?= number_format($my_cust_count) ?></div>
            <div class="text-xs text-muted-foreground">Pelanggan aktif yang dikelola</div>
            <div class="mt-auto text-xs font-semibold text-primary">Buka sumber data</div>
        </a>
        <a href="index.php?page=partner_reports" class="ui-card flex flex-col gap-1 p-4 no-underline text-foreground transition-colors hover:border-primary/40">
            <div class="text-xs font-medium text-muted-foreground">Pendapatan bulan ini</div>
            <div class="mt-1 text-xl font-extrabold leading-tight tabular-nums text-signal sm:text-2xl">Rp <?= number_format($total_paid_val, 0, ',', '.') ?></div>
            <div class="text-xs text-muted-foreground"><?= date('F Y') ?></div>
            <div class="mt-auto text-xs font-semibold text-primary">Buka sumber data</div>
        </a>
        <a href="index.php?page=partner_isp_invoices&filter_status=belum" class="ui-card flex flex-col gap-1 p-4 no-underline text-foreground transition-colors hover:border-primary/40">
            <div class="text-xs font-medium text-muted-foreground">Total piutang</div>
            <div class="mt-1 text-xl font-extrabold leading-tight tabular-nums text-danger sm:text-2xl">Rp <?= number_format($total_unpaid_val, 0, ',', '.') ?></div>
            <div class="text-xs text-muted-foreground">Jatuh tempo hari ini: <?= number_format($due_today) ?></div>
            <div class="mt-auto text-xs font-semibold text-primary">Buka sumber data</div>
        </a>
        <a href="index.php?page=partner_reports" class="ui-card flex flex-col gap-1 p-4 no-underline text-foreground transition-colors hover:border-primary/40">
            <div class="text-xs font-medium text-muted-foreground">Laba bersih</div>
            <div class="mt-1 text-xl font-extrabold leading-tight tabular-nums sm:text-2xl">Rp <?= number_format($my_net_profit, 0, ',', '.') ?></div>
            <div class="text-xs text-muted-foreground">Koleksi dikurangi tagihan ISP</div>
            <div class="mt-auto text-xs font-semibold text-primary">Buka sumber data</div>
        </a>
    </div>

    <!-- Data sources -->
    <div class="mb-5 flex flex-wrap gap-2">
        <a href="index.php?page=partner" class="ui-btn ui-btn-sm ui-btn-outline"><i class="fas fa-users"></i> Sumber pelanggan</a>
        <a href="index.php?page=partner_isp_invoices" class="ui-btn ui-btn-sm ui-btn-outline"><i class="fas fa-file-invoice"></i> Sumber tagihan</a>
        <a href="index.php?page=partner_reports" class="ui-btn ui-btn-sm ui-btn-outline"><i class="fas fa-chart-line"></i> Sumber laporan</a>
    </div>

    <div class="grid gap-5">
        <!-- 0. TRANSAKSI TERBARU -->
        <?php if(!empty($recent_revenue)): ?>
        <section class="ui-card overflow-hidden">
            <div class="flex items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Transaksi pelanggan terbaru</h3>
                    <p class="m-0 text-xs text-muted-foreground">Tiga pembayaran terakhir yang tercatat</p>
                </div>
                <a href="index.php?page=partner_reports" class="ui-btn ui-btn-sm ui-btn-outline">Lihat laporan</a>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                            <th class="px-4 py-2.5 font-semibold sm:px-5">Pelanggan</th>
                            <th class="px-3 py-2.5 font-semibold">Tanggal</th>
                            <th class="px-3 py-2.5 text-right font-semibold">Total</th>
                            <th class="px-4 py-2.5 text-right font-semibold sm:px-5">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($recent_revenue as $tr): ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 font-semibold sm:px-5"><?= htmlspecialchars($tr['customer_name']) ?></td>
                                <td class="px-3 py-3 tabular-nums text-muted-foreground whitespace-nowrap"><?= date('d/m/y H:i', strtotime($tr['payment_date'])) ?></td>
                                <td class="px-3 py-3 text-right font-bold tabular-nums text-signal whitespace-nowrap">Rp <?= number_format($tr['paid_amount'], 0, ',', '.') ?></td>
                                <td class="px-4 py-3 text-right sm:px-5">
                                    <a href="index.php?page=invoice_print&id=<?= $tr['id'] ?>&format=thermal" class="ui-btn ui-btn-sm ui-btn-outline" title="Cetak kuitansi"><i class="fas fa-print"></i></a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <!-- 1. MY CUSTOMERS LIST -->
        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Daftar pelanggan saya</h3>
                    <p class="m-0 text-xs text-muted-foreground">Pelanggan yang Anda kelola beserta tunggakannya</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="ui-badge ui-badge-muted"><?= count($my_customers) ?> pelanggan</span>
                    <?php if(!empty($my_customers)): ?>
                        <button type="button" id="btnPartnerBulkDelete" onclick="PartnerPage.submitBulkDelete()" class="ui-btn ui-btn-sm ui-btn-outline text-danger" style="display:none;"><i class="fas fa-trash"></i> Hapus terpilih (<span id="partnerSelectedCount">0</span>)</button>
                        <button type="button" onclick="PartnerPage.showDeleteAllModal()" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus semua pelanggan milik Anda"><i class="fas fa-trash-alt"></i> Hapus semua</button>
                    <?php endif; ?>
                </div>
            </div>

            <form id="partnerBulkDeleteForm" action="index.php?page=partner&action=bulk_delete_customers" method="POST">
            <?= csrf_field() ?>
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                            <th class="w-10 px-3 py-2.5 text-center font-semibold"><input type="checkbox" id="partnerCheckAll" class="h-4 w-4 cursor-pointer align-middle" title="Pilih semua"></th>
                            <th class="px-3 py-2.5 font-semibold">Pelanggan</th>
                            <th class="px-3 py-2.5 font-semibold">Layanan</th>
                            <th class="hidden px-3 py-2.5 font-semibold md:table-cell">Kontak</th>
                            <th class="px-3 py-2.5 font-semibold">Tunggakan</th>
                            <th class="px-4 py-2.5 text-right font-semibold sm:px-5">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(empty($my_customers)): ?>
                            <tr><td colspan="6" class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada pelanggan. Klik "Tambah pelanggan" untuk memulai.</td></tr>
                        <?php endif; ?>
                        <?php foreach($my_customers as $cust): ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-3 py-3 text-center">
                                    <input type="checkbox" name="ids[]" value="<?= intval($cust['id']) ?>" class="partner-cust-cb h-4 w-4 cursor-pointer align-middle">
                                </td>
                                <td class="px-3 py-3">
                                    <div class="font-semibold"><?= htmlspecialchars($cust['name']) ?></div>
                                    <div class="text-xs text-muted-foreground"><?= $cust['customer_code'] ?></div>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="font-medium"><?= htmlspecialchars($cust['package_name']) ?></div>
                                    <div class="text-xs text-muted-foreground tabular-nums">Rp <?= number_format($cust['monthly_fee'],0,',','.') ?></div>
                                </td>
                                <td class="hidden px-3 py-3 md:table-cell">
                                    <div class="text-xs"><?= $cust['contact'] ?></div>
                                    <div class="text-xs text-muted-foreground"><?= htmlspecialchars($cust['area']) ?></div>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <?php if($cust['unpaid_count'] > 0): ?>
                                        <div class="font-bold tabular-nums text-danger">Rp <?= number_format($cust['total_unpaid'], 0, ',', '.') ?></div>
                                        <div class="text-xs text-danger"><?= $cust['unpaid_count'] ?> bulan</div>
                                    <?php else: ?>
                                        <span class="ui-badge ui-badge-signal">Lunas</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3 sm:px-5">
                                    <div class="flex flex-wrap justify-end gap-1.5">
                                        <?php if($cust['unpaid_count'] > 0): ?>
                                            <button type="button" onclick="PartnerPage.quickPay(<?= $cust['id'] ?>, '<?= addslashes($cust['name']) ?>', <?= $cust['unpaid_count'] ?>, <?= $cust['total_unpaid'] ?>)" class="ui-btn ui-btn-sm ui-btn-primary" title="Bayar kilat"><i class="fas fa-check"></i></button>
                                        <?php endif; ?>
                                        <button type="button" onclick='PartnerPage.editCustomer(<?= json_encode([
                                            "id" => $cust["id"],
                                            "name" => $cust["name"],
                                            "address" => $cust["address"],
                                            "contact" => $cust["contact"],
                                            "package_name" => $cust["package_name"],
                                            "monthly_fee" => $cust["monthly_fee"],
                                            "billing_date" => $cust["billing_date"],
                                            "area" => $cust["area"],
                                            "ppn_active" => $cust["ppn_active"] ?? 0,
                                            "bhp_active" => $cust["bhp_active"] ?? 0,
                                            "uso_active" => $cust["uso_active"] ?? 0
                                        ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="ui-btn ui-btn-sm ui-btn-outline" title="Edit pelanggan"><i class="fas fa-pen"></i></button>
                                        <button type="button" onclick="PartnerPage.deleteCustomer(<?= $cust['id'] ?>, '<?= addslashes($cust['name']) ?>')" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus pelanggan"><i class="fas fa-trash"></i></button>
                                        <?php
                                            $dash_wa_num = preg_replace('/^0/', '62', preg_replace('/[^0-9]/', '', $cust['contact']));
                                            $dash_portal_link = $base_url . "/index.php?page=customer_portal&code=" . ($cust['customer_code'] ?: $cust['id']);
                                            // If has arrears, send reminder. Otherwise send generic hello.
                                            if ($cust['unpaid_count'] > 0) {
                                                $dash_wa_msg = parse_wa_template($wa_tpl_unpaid, [
                                                    'name' => $cust['name'],
                                                    'id_cust' => ($cust['customer_code'] ?: $cust['id']),
                                                    'package' => $cust['package_name'],
                                                    'tagihan' => $cust['monthly_fee'],
                                                    'total_payment' => $cust['total_unpaid'],
                                                    'due_date' => 'Tgl ' . ($cust['billing_date'] ?: '1'),
                                                    'rekening' => $rekening_receipt,
                                                    'portal_link' => $dash_portal_link
                                                ]);
                                            } else {
                                                $dash_wa_msg = "Halo " . $cust['name'] . ", ada yang bisa kami bantu?";
                                            }
                                            $dash_wa_link = "https://api.whatsapp.com/send?phone=$dash_wa_num&text=" . urlencode($dash_wa_msg);
                                        ?>
                                        <button type="button" onclick="sendWAGateway('<?= htmlspecialchars($dash_wa_num, ENT_QUOTES) ?>', <?= htmlspecialchars(json_encode($dash_wa_msg), ENT_QUOTES) ?>, '<?= htmlspecialchars($dash_wa_link, ENT_QUOTES) ?>', this)" class="ui-btn ui-btn-sm ui-btn-wa" title="Kirim WhatsApp"><i class="fab fa-whatsapp"></i></button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            </form>
        </section>

        <!-- 2. MY BILLS TO ISP -->
        <?php if(!empty($partner_invoices)): ?>
        <section class="ui-card overflow-hidden">
            <div class="flex items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Tagihan saya ke ISP</h3>
                    <p class="m-0 text-xs text-muted-foreground">Tagihan akun reseller Anda dari ISP pusat</p>
                </div>
                <span class="ui-badge ui-badge-muted">Pribadi</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                            <th class="px-4 py-2.5 font-semibold sm:px-5">Nominal</th><th class="px-3 py-2.5 font-semibold">Jatuh tempo</th><th class="px-3 py-2.5 font-semibold">Status</th><th class="px-4 py-2.5 text-right font-semibold sm:px-5">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($partner_invoices as $inv):
                            $net_p_inv = max(0, floatval($inv['amount']) - floatval($inv['discount'] ?? 0));
                            $paid_p_inv = floatval($inv['paid_amount'] ?? 0);
                            $sisa_p_inv = ($inv['status'] === 'Lunas') ? 0 : max(0, $net_p_inv - $paid_p_inv);
                            $is_cicil_p = ($inv['status'] !== 'Lunas' && $paid_p_inv > 0);
                        ?>
                            <tr class="border-t border-solid border-border">
                                <td class="px-4 py-3 tabular-nums whitespace-nowrap sm:px-5">
                                    <div class="font-bold">Rp <?= number_format($is_cicil_p ? $sisa_p_inv : $net_p_inv, 0, ',', '.') ?></div>
                                    <?php if ($is_cicil_p): ?>
                                        <div class="text-xs text-signal font-semibold">Dicicil: Rp <?= number_format($paid_p_inv, 0, ',', '.') ?> (dari Rp <?= number_format($net_p_inv, 0, ',', '.') ?>)</div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-3 py-3 tabular-nums whitespace-nowrap"><?= date('d/m/Y', strtotime($inv['due_date'])) ?></td>
                                <td class="px-3 py-3">
                                    <span class="ui-badge <?= ($inv['status'] === 'Lunas' ? 'ui-badge-signal' : ($is_cicil_p ? 'ui-badge-accent' : 'ui-badge-danger')) ?>"><?= $inv['status'] === 'Lunas' ? 'Lunas' : ($is_cicil_p ? 'Cicilan' : htmlspecialchars($inv['status'])) ?></span>
                                </td>
                                <td class="px-4 py-3 text-right sm:px-5">
                                    <a href="index.php?page=invoice_print&id=<?= $inv['id'] ?>" class="ui-btn ui-btn-sm ui-btn-outline" title="Cetak"><i class="fas fa-print"></i></a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <!-- SUMMARY -->
        <div class="ui-card flex flex-wrap items-center justify-between gap-4 p-4 sm:p-5">
            <div>
                <div class="text-xs font-medium text-muted-foreground">Laba bersih saya</div>
                <div class="text-lg font-extrabold leading-tight tabular-nums">Rp <?= number_format($my_net_profit, 0, ',', '.') ?></div>
            </div>
            <div class="text-right">
                <div class="text-xs font-medium text-muted-foreground">Piutang aktif</div>
                <div class="text-lg font-extrabold leading-tight tabular-nums text-danger">Rp <?= number_format($total_unpaid_val, 0, ',', '.') ?></div>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Modal Pembayaran & Cicilan Cepat Mitra Dashboard -->
<div id="partnerDashPayModal" class="fixed inset-0 z-[1000] items-center justify-center bg-black/50 p-4" style="display:none;">
    <div class="ui-card w-full max-w-md p-5 sm:p-6">
        <div class="mb-4 flex items-start justify-between gap-4">
            <div>
                <h3 class="m-0 text-lg font-bold">Pembayaran &amp; cicilan tagihan</h3>
                <p class="m-0 mt-1 text-sm text-muted-foreground">Bayar lunas atau cicil sebagian untuk <strong id="pdpCustName"></strong>.</p>
            </div>
            <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('partnerDashPayModal').style.display='none'" aria-label="Tutup">&times;</button>
        </div>
        <form id="quickPayForm" action="index.php?page=admin_invoices&action=mark_paid_bulk" method="POST">
<?= csrf_field() ?>
            <input type="hidden" name="customer_id" id="qp_cust_id">
            <input type="hidden" name="num_months" id="qp_num_months">

            <div class="mb-4 flex items-center justify-between rounded-md border border-solid border-border bg-muted/50 px-3.5 py-2.5 text-sm">
                <span class="text-muted-foreground">Sisa tunggakan (<span id="pdpMonths">1</span> tagihan)</span>
                <strong class="tabular-nums text-danger" id="pdpTotalDebtDisplay">Rp 0</strong>
            </div>

            <label class="mb-3 block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Nominal yang dibayar sekarang (Rp)</span>
                <input type="number" name="pay_amount" id="pdpPayAmountInput" class="form-control text-lg font-extrabold tabular-nums" min="1" step="any" required oninput="PartnerPage.updateQuickPayCalc()">
                <div class="mt-1.5 flex flex-wrap gap-1.5">
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-xs" onclick="PartnerPage.setQuickPayMode('full')">Bayar lunas</button>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-xs" onclick="PartnerPage.setQuickPayMode('one')">1 bulan</button>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-outline text-xs" onclick="PartnerPage.setQuickPayMode('half')">Cicil 50%</button>
                </div>
            </label>

            <div class="mb-5 rounded-md bg-muted p-4">
                <div class="flex items-center justify-between gap-2">
                    <div class="text-xs font-medium text-muted-foreground">Diterima sekarang</div>
                    <span id="pdpStatusBadge" class="ui-badge ui-badge-signal">Lunas sepenuhnya</span>
                </div>
                <div class="mt-1 text-2xl font-extrabold tabular-nums text-signal" id="pdpPaidDisplay">Rp 0</div>
                <div class="mt-2 flex items-center justify-between border-t border-solid border-border pt-2 text-xs">
                    <span class="text-muted-foreground">Sisa tunggakan setelah bayar:</span>
                    <strong class="tabular-nums text-danger" id="pdpSisaDisplay">Rp 0</strong>
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('partnerDashPayModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary">Proses pembayaran</button>
            </div>
        </form>
    </div>
</div>

<script>
window.PartnerPage = (function(){
    let pdpState = { total: 0, months: 1 };
    function fmtRp(v) { return 'Rp ' + new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(Math.max(0, Math.round(v || 0))); }
    function quickPay(custId, name, months, total){
        pdpState = { total: Math.round(total || 0), months: Math.max(1, parseInt(months) || 1) };
        const elId = document.getElementById('qp_cust_id'); if(elId) elId.value = custId;
        const elNum = document.getElementById('qp_num_months'); if(elNum) elNum.value = pdpState.months;
        document.getElementById('pdpCustName').textContent = name;
        document.getElementById('pdpMonths').textContent = pdpState.months;
        document.getElementById('pdpTotalDebtDisplay').textContent = fmtRp(pdpState.total);
        const inp = document.getElementById('pdpPayAmountInput');
        if (inp) { inp.max = pdpState.total; inp.value = pdpState.total; }
        updateQuickPayCalc();
        document.getElementById('partnerDashPayModal').style.display = 'flex';
    }
    function setQuickPayMode(mode) {
        let val = pdpState.total;
        if (mode === 'half') val = Math.round(pdpState.total / 2);
        else if (mode === 'one') val = Math.round(pdpState.total / pdpState.months);
        document.getElementById('pdpPayAmountInput').value = Math.max(1, val);
        updateQuickPayCalc();
    }
    function updateQuickPayCalc() {
        const inp = document.getElementById('pdpPayAmountInput');
        let paid = parseInt(inp.value) || 0;
        if (paid > pdpState.total) { paid = pdpState.total; inp.value = paid; }
        const sisa = Math.max(0, pdpState.total - paid);
        document.getElementById('pdpPaidDisplay').textContent = fmtRp(paid);
        document.getElementById('pdpSisaDisplay').textContent = fmtRp(sisa);
        const b = document.getElementById('pdpStatusBadge');
        if (b) {
            b.className = (sisa <= 0 && paid > 0) ? 'ui-badge ui-badge-signal' : 'ui-badge ui-badge-accent';
            b.textContent = (sisa <= 0 && paid > 0) ? 'Lunas sepenuhnya' : 'Cicilan (masih ada sisa)';
        }
    }
    function showAddCustomerModal(){ const m = document.getElementById('addCustomerModal'); if(m) m.style.display = 'flex'; }
    function syncAddPrice(select){ const fee = select.options[select.selectedIndex].getAttribute('data-fee'); if(fee){ const el = document.getElementById('add_monthly_fee'); if(el) el.value = fee; } }

    function editCustomer(data) {
        document.getElementById('edit_cust_id').value = data.id;
        document.getElementById('edit_name').value = data.name || '';
        document.getElementById('edit_address').value = data.address || '';
        document.getElementById('edit_contact').value = data.contact || '';
        const pkgSel = document.getElementById('edit_package_name');
        const pkgVal = data.package_name || '';
        pkgSel.querySelectorAll('option[data-custom-temp="1"]').forEach(o => o.remove());
        if (pkgVal && !Array.from(pkgSel.options).some(o => o.value === pkgVal)) {
            const opt = document.createElement('option');
            opt.value = pkgVal;
            opt.textContent = pkgVal;
            opt.setAttribute('data-custom-temp', '1');
            pkgSel.appendChild(opt);
        }
        pkgSel.value = pkgVal;
        document.getElementById('edit_monthly_fee').value = data.monthly_fee || 0;
        document.getElementById('edit_billing_date').value = data.billing_date || 1;
        document.getElementById('edit_area').value = data.area || '';
        document.getElementById('edit_ppn_active').checked = !!parseInt(data.ppn_active || 0, 10);
        document.getElementById('edit_bhp_active').checked = !!parseInt(data.bhp_active || 0, 10);
        document.getElementById('edit_uso_active').checked = !!parseInt(data.uso_active || 0, 10);
        document.getElementById('editCustomerModal').style.display = 'flex';
    }
    function syncEditPrice(select){ const fee = select.options[select.selectedIndex].getAttribute('data-fee'); if(fee){ document.getElementById('edit_monthly_fee').value = fee; } }

    function deleteCustomer(id, name) {
        if (confirm(`HAPUS PELANGGAN: ${name}?\n\nSeluruh data tagihan dan pembayaran pelanggan ini akan dihapus permanen.\n\nTindakan ini TIDAK BISA dibatalkan!`)) {
            const f = document.createElement('form');
            f.method = 'POST';
            f.action = `index.php?page=partner&action=delete_customer&id=${encodeURIComponent(id)}`;
            if (window.CSRF_TOKEN) {
                const t = document.createElement('input');
                t.type = 'hidden';
                t.name = '_token';
                t.value = window.CSRF_TOKEN;
                f.appendChild(t);
            }
            document.body.appendChild(f);
            f.submit();
        }
    }

    function updateBulkDeleteUI() {
        const checked = document.querySelectorAll('.partner-cust-cb:checked').length;
        const countEl = document.getElementById('partnerSelectedCount');
        const btn = document.getElementById('btnPartnerBulkDelete');
        if (countEl) countEl.textContent = checked;
        if (btn) btn.style.display = checked > 0 ? 'inline-flex' : 'none';
    }

    const checkAllEl = document.getElementById('partnerCheckAll');
    if (checkAllEl) {
        checkAllEl.addEventListener('change', function() {
            document.querySelectorAll('.partner-cust-cb').forEach(cb => { cb.checked = this.checked; });
            updateBulkDeleteUI();
        });
    }
    document.querySelectorAll('.partner-cust-cb').forEach(cb => {
        cb.addEventListener('change', function() {
            if (checkAllEl && !this.checked) checkAllEl.checked = false;
            updateBulkDeleteUI();
        });
    });

    function submitBulkDelete() {
        const checked = document.querySelectorAll('.partner-cust-cb:checked').length;
        if (checked === 0) return;
        if (confirm(`HAPUS ${checked} PELANGGAN TERPILIH?\n\nSeluruh data tagihan dan pembayaran pelanggan yang dipilih akan dihapus permanen.\n\nTindakan ini TIDAK BISA dibatalkan!`)) {
            document.getElementById('partnerBulkDeleteForm').submit();
        }
    }

    function showDeleteAllModal() {
        const inp = document.getElementById('deleteAllConfirmInput');
        if (inp) inp.value = '';
        const m = document.getElementById('deleteAllPartnerCustModal');
        if (m) m.style.display = 'flex';
        if (inp) inp.focus();
    }

    return { quickPay, setQuickPayMode, updateQuickPayCalc, showAddCustomerModal, syncAddPrice, editCustomer, syncEditPrice, deleteCustomer, submitBulkDelete, showDeleteAllModal };
})();
</script>

<!-- Modal Konfirmasi Hapus Semua Pelanggan Mitra -->
<div id="deleteAllPartnerCustModal" class="fixed inset-0 z-[1000] items-center justify-center bg-black/50 p-4" style="display:none;">
    <div class="ui-card w-full max-w-md p-5 sm:p-6">
        <div class="mb-4 flex items-start justify-between gap-4">
            <div>
                <h3 class="m-0 text-lg font-bold text-danger">Hapus semua pelanggan saya</h3>
                <p class="m-0 mt-1 text-xs text-muted-foreground">Total <?= count($my_customers) ?> pelanggan milik akun Anda akan dihapus permanen.</p>
            </div>
            <button type="button" onclick="document.getElementById('deleteAllPartnerCustModal').style.display='none'" class="ui-btn ui-btn-sm ui-btn-ghost" aria-label="Tutup">&times;</button>
        </div>
        <div class="mb-4 rounded-md border border-solid border-danger/40 bg-danger-soft p-3 text-xs leading-relaxed text-danger">
            <strong>Peringatan:</strong> Seluruh data pelanggan milik Anda beserta riwayat tagihan dan pembayarannya akan dihapus permanen dan tidak bisa dikembalikan. Pelanggan milik ISP pusat atau mitra lain tidak akan terpengaruh.
        </div>
        <form action="index.php?page=partner&action=delete_all_customers" method="POST">
<?= csrf_field() ?>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Ketik <strong>HAPUS</strong> untuk konfirmasi</span>
                <input type="text" name="confirm_text" id="deleteAllConfirmInput" class="form-control w-full" placeholder="Ketik HAPUS" autocomplete="off" required>
            </label>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('deleteAllPartnerCustModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary" style="background:#dc2626; border-color:#dc2626;"><i class="fas fa-trash-alt"></i> Hapus semua</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Tambah Pelanggan Baru -->
<div id="addCustomerModal" class="fixed inset-0 z-[1000] items-center justify-center bg-black/50 p-4" style="display:none;">
    <div class="ui-card flex max-h-[90vh] w-full max-w-lg flex-col overflow-hidden">
        <!-- Header -->
        <div class="flex items-start justify-between gap-4 border-b border-solid border-border px-5 py-4">
            <div>
                <h3 class="m-0 text-lg font-bold">Pelanggan baru</h3>
                <p class="m-0 mt-0.5 text-xs text-muted-foreground">Pendaftaran mitra di lapangan</p>
            </div>
            <button type="button" onclick="document.getElementById('addCustomerModal').style.display='none'" class="ui-btn ui-btn-sm ui-btn-ghost" aria-label="Tutup">&times;</button>
        </div>

        <form action="index.php?page=partner&action=add_customer" method="POST" class="min-h-0 overflow-y-auto p-5">
<?= csrf_field() ?>
            <!-- Section 1: Data Diri -->
            <div class="mb-5">
                <div class="mb-3 text-sm font-bold">Identitas pelanggan</div>
                <div class="grid gap-4">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama lengkap / instansi</span>
                        <input type="text" name="name" class="form-control w-full" placeholder="Masukkan nama pelanggan" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">No. WhatsApp (aktif)</span>
                        <input type="text" name="contact" class="form-control w-full" placeholder="08xxxx" required>
                    </label>
                </div>
            </div>

            <!-- Section 2: Layanan -->
            <div class="mb-5">
                <div class="mb-3 text-sm font-bold">Paket & lokasi</div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="block">
                        <div class="mb-1 flex items-center justify-between text-xs font-medium text-muted-foreground">
                            <label for="add_package_name" class="m-0">Paket internet</label>
                            <a href="index.php?page=admin_packages" class="font-semibold text-primary no-underline hover:underline">Kelola paket</a>
                        </div>
                        <select id="add_package_name" name="package_name" class="form-control w-full" onchange="PartnerPage.syncAddPrice(this)" required>
                            <option value="">-- Pilih paket --</option>
                            <?php if (!empty($my_packages)): ?>
                                <optgroup label="Paket Saya">
                                    <?php foreach($my_packages as $pkg): ?>
                                        <option value="<?= htmlspecialchars($pkg['name']) ?>" data-fee="<?= $pkg['fee'] ?>"><?= htmlspecialchars($pkg['name']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <?php if (!empty($isp_packages)): ?>
                                <optgroup label="Paket ISP Pusat">
                                    <?php foreach($isp_packages as $pkg): ?>
                                        <option value="<?= htmlspecialchars($pkg['name']) ?>" data-fee="<?= $pkg['fee'] ?>"><?= htmlspecialchars($pkg['name']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                        </select>
                    </div>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Biaya bulanan (Rp)</span>
                        <input type="number" name="monthly_fee" id="add_monthly_fee" class="form-control w-full font-semibold tabular-nums" min="0" step="any" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal tagih</span>
                        <select name="billing_date" class="form-control w-full">
                            <?php for($d=1;$d<=28;$d++): ?>
                                <option value="<?= $d ?>">Tanggal <?= $d ?></option>
                            <?php endfor; ?>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal registrasi</span>
                        <input type="date" name="registration_date" value="<?= date('Y-m-d') ?>" class="form-control w-full" required>
                    </label>
                    <label class="block sm:col-span-2">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Area / wilayah</span>
                        <input type="text" name="area" class="form-control w-full" value="<?= htmlspecialchars($partner_default_area) ?>" placeholder="Contoh: POP Sumberjo / Kec. Sumberjo">
                    </label>
                    <label class="block sm:col-span-2">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Alamat lengkap</span>
                        <textarea name="address" class="form-control w-full" rows="3" placeholder="Jl. Contoh Nomor 1..."></textarea>
                    </label>
                    <div class="sm:col-span-2">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Aktivasi fitur tambahan</span>
                        <div class="flex flex-wrap gap-2">
                            <label class="inline-flex items-center gap-2 rounded-md border border-solid border-border px-3 py-2 text-sm">
                                <input type="checkbox" name="ppn_active" value="1">
                                <span>PPN</span>
                            </label>
                            <label class="inline-flex items-center gap-2 rounded-md border border-solid border-border px-3 py-2 text-sm">
                                <input type="checkbox" name="bhp_active" value="1">
                                <span>BHP</span>
                            </label>
                            <label class="inline-flex items-center gap-2 rounded-md border border-solid border-border px-3 py-2 text-sm">
                                <input type="checkbox" name="uso_active" value="1">
                                <span>USO</span>
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Footer: Actions -->
            <div class="mt-6 flex justify-end gap-2 border-t border-solid border-border pt-4">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('addCustomerModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Simpan pelanggan</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Edit Pelanggan -->
<div id="editCustomerModal" class="fixed inset-0 z-[1000] items-center justify-center bg-black/50 p-4" style="display:none;">
    <div class="ui-card flex max-h-[90vh] w-full max-w-lg flex-col overflow-hidden">
        <!-- Header -->
        <div class="flex items-start justify-between gap-4 border-b border-solid border-border px-5 py-4">
            <div>
                <h3 class="m-0 text-lg font-bold">Edit pelanggan</h3>
                <p class="m-0 mt-0.5 text-xs text-muted-foreground">Perbarui data pelanggan Anda</p>
            </div>
            <button type="button" onclick="document.getElementById('editCustomerModal').style.display='none'" class="ui-btn ui-btn-sm ui-btn-ghost" aria-label="Tutup">&times;</button>
        </div>

        <form action="index.php?page=partner&action=edit_customer" method="POST" class="min-h-0 overflow-y-auto p-5">
<?= csrf_field() ?>
            <input type="hidden" name="id" id="edit_cust_id">

            <!-- Section 1: Data Diri -->
            <div class="mb-5">
                <div class="mb-3 text-sm font-bold">Identitas pelanggan</div>
                <div class="grid gap-4">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama lengkap / instansi</span>
                        <input type="text" name="name" id="edit_name" class="form-control w-full" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">No. WhatsApp (aktif)</span>
                        <input type="text" name="contact" id="edit_contact" class="form-control w-full" required>
                    </label>
                </div>
            </div>

            <!-- Section 2: Layanan -->
            <div class="mb-5">
                <div class="mb-3 text-sm font-bold">Paket & lokasi</div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="block">
                        <div class="mb-1 flex items-center justify-between text-xs font-medium text-muted-foreground">
                            <label for="edit_package_name" class="m-0">Paket internet</label>
                            <a href="index.php?page=admin_packages" class="font-semibold text-primary no-underline hover:underline">Kelola paket</a>
                        </div>
                        <select name="package_name" id="edit_package_name" class="form-control w-full" onchange="PartnerPage.syncEditPrice(this)">
                            <option value="">-- Custom --</option>
                            <?php if (!empty($my_packages)): ?>
                                <optgroup label="Paket Saya">
                                    <?php foreach($my_packages as $pkg): ?>
                                        <option value="<?= htmlspecialchars($pkg['name']) ?>" data-fee="<?= $pkg['fee'] ?>"><?= htmlspecialchars($pkg['name']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <?php if (!empty($isp_packages)): ?>
                                <optgroup label="Paket ISP Pusat">
                                    <?php foreach($isp_packages as $pkg): ?>
                                        <option value="<?= htmlspecialchars($pkg['name']) ?>" data-fee="<?= $pkg['fee'] ?>"><?= htmlspecialchars($pkg['name']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                        </select>
                    </div>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Biaya bulanan (Rp)</span>
                        <input type="number" name="monthly_fee" id="edit_monthly_fee" class="form-control w-full font-semibold tabular-nums" min="0" step="any" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tanggal tagih</span>
                        <select name="billing_date" id="edit_billing_date" class="form-control w-full">
                            <?php for($d=1;$d<=28;$d++): ?>
                                <option value="<?= $d ?>">Tanggal <?= $d ?></option>
                            <?php endfor; ?>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Area</span>
                        <input type="text" name="area" id="edit_area" class="form-control w-full" placeholder="Area/wilayah">
                    </label>
                    <label class="block sm:col-span-2">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Alamat lengkap</span>
                        <textarea name="address" id="edit_address" class="form-control w-full" rows="3"></textarea>
                    </label>
                    <div class="sm:col-span-2">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Aktivasi fitur tambahan</span>
                        <div class="flex flex-wrap gap-2">
                            <label class="inline-flex items-center gap-2 rounded-md border border-solid border-border px-3 py-2 text-sm">
                                <input type="checkbox" name="ppn_active" id="edit_ppn_active" value="1">
                                <span>PPN</span>
                            </label>
                            <label class="inline-flex items-center gap-2 rounded-md border border-solid border-border px-3 py-2 text-sm">
                                <input type="checkbox" name="bhp_active" id="edit_bhp_active" value="1">
                                <span>BHP</span>
                            </label>
                            <label class="inline-flex items-center gap-2 rounded-md border border-solid border-border px-3 py-2 text-sm">
                                <input type="checkbox" name="uso_active" id="edit_uso_active" value="1">
                                <span>USO</span>
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Footer: Actions -->
            <div class="mt-6 flex justify-end gap-2 border-t border-solid border-border pt-4">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('editCustomerModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-save"></i> Simpan perubahan</button>
            </div>
        </form>
    </div>
</div>
