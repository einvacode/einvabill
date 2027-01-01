<?php
/**
 * Isolated Per-Partner Backup & Restore Engine
 *
 * Exports and restores ALL subscriber data owned by a single partner
 * (packages, customers, invoices, invoice_items, payments with original
 * payment dates, expenses, and safe brand/WhatsApp profile fields) as a
 * SHA-256 verified JSON file.
 *
 * Designed so Admin Utama can safely reset the main application database
 * while every partner retains a complete portable backup and restores
 * cleanly with automatic ID remapping (zero collision with Admin or other partners).
 */

if (!defined('PARTNER_BACKUP_FORMAT')) {
    define('PARTNER_BACKUP_FORMAT', 'einvabill-partner-backup-v1');
}

/** Cached live column names for a SQLite table. */
function partner_backup_table_columns(PDO $db, string $table): array {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) return [];
    $cols = [];
    try {
        foreach ($db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (!empty($c['name'])) $cols[] = (string)$c['name'];
        }
    } catch (Exception $e) {}
    return $cache[$table] = $cols;
}

/** Isolated server backup directory for a single partner. */
function partner_backup_dir(int $tenant_id, int $partner_user_id, ?string $base_override = null): string {
    $base = $base_override !== null && $base_override !== '' ? rtrim($base_override, '/\\') : app_data_dir();
    $dir = $base . '/backups/partners/t' . max(0, $tenant_id) . '_u' . max(0, $partner_user_id) . '/';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return $dir;
}

/** Deterministic SHA-256 checksum over the backup data payload. */
function partner_backup_checksum(array $data): string {
    return hash('sha256', (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Safe filename slug from a partner username/name. */
function partner_backup_slug(string $raw): string {
    $slug = strtolower(preg_replace('/[^a-zA-Z0-9_-]+/', '_', trim($raw)));
    $slug = trim($slug, '_');
    return $slug !== '' ? substr($slug, 0, 32) : 'mitra';
}

/** Fetch summary counts & totals strictly scoped to a single partner. */
function partner_backup_stats(PDO $db, int $tenant_id, int $partner_user_id): array {
    $out = [
        'customers' => 0,
        'invoices' => 0,
        'invoices_paid' => 0,
        'invoices_unpaid' => 0,
        'invoice_items' => 0,
        'payments' => 0,
        'payments_total' => 0.0,
        'packages' => 0,
        'expenses' => 0,
        'expenses_total' => 0.0,
    ];
    if ($partner_user_id <= 0) return $out;
    $ext_excl = function_exists('exclude_external_invoices_sql') ? exclude_external_invoices_sql('i', 'c') : '';

    try {
        $st = $db->prepare("SELECT COUNT(*) FROM customers WHERE created_by = ? AND tenant_id = ? AND type = 'customer'");
        $st->execute([$partner_user_id, $tenant_id]);
        $out['customers'] = (int)$st->fetchColumn();

        $st = $db->prepare("SELECT COUNT(*),
                COALESCE(SUM(CASE WHEN i.status = 'Lunas' THEN 1 ELSE 0 END), 0),
                COALESCE(SUM(CASE WHEN i.status <> 'Lunas' THEN 1 ELSE 0 END), 0)
            FROM invoices i JOIN customers c ON c.id = i.customer_id
            WHERE c.created_by = ? AND c.tenant_id = ? AND c.type = 'customer' AND i.tenant_id = ? $ext_excl");
        $st->execute([$partner_user_id, $tenant_id, $tenant_id]);
        [$inv_n, $paid_n, $unpaid_n] = $st->fetch(PDO::FETCH_NUM);
        $out['invoices'] = (int)$inv_n;
        $out['invoices_paid'] = (int)$paid_n;
        $out['invoices_unpaid'] = (int)$unpaid_n;

        $st = $db->prepare("SELECT COUNT(*) FROM invoice_items ii
            JOIN invoices i ON i.id = ii.invoice_id
            JOIN customers c ON c.id = i.customer_id
            WHERE c.created_by = ? AND c.tenant_id = ? AND c.type = 'customer' AND i.tenant_id = ? $ext_excl");
        $st->execute([$partner_user_id, $tenant_id, $tenant_id]);
        $out['invoice_items'] = (int)$st->fetchColumn();

        $st = $db->prepare("SELECT COUNT(*), COALESCE(SUM(p.amount), 0) FROM payments p
            JOIN invoices i ON i.id = p.invoice_id
            JOIN customers c ON c.id = i.customer_id
            WHERE c.created_by = ? AND c.tenant_id = ? AND c.type = 'customer' AND i.tenant_id = ? $ext_excl");
        $st->execute([$partner_user_id, $tenant_id, $tenant_id]);
        [$pay_n, $pay_sum] = $st->fetch(PDO::FETCH_NUM);
        $out['payments'] = (int)$pay_n;
        $out['payments_total'] = (float)$pay_sum;

        $st = $db->prepare("SELECT COUNT(*) FROM packages WHERE created_by = ? AND tenant_id = ?");
        $st->execute([$partner_user_id, $tenant_id]);
        $out['packages'] = (int)$st->fetchColumn();

        $st = $db->prepare("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM expenses WHERE created_by = ? AND tenant_id = ?");
        $st->execute([$partner_user_id, $tenant_id]);
        [$exp_n, $exp_sum] = $st->fetch(PDO::FETCH_NUM);
        $out['expenses'] = (int)$exp_n;
        $out['expenses_total'] = (float)$exp_sum;
    } catch (Exception $e) {}

    return $out;
}

/** Build a complete portable backup payload for a single partner. */
function partner_backup_build_payload(PDO $db, int $tenant_id, int $partner_user_id): array {
    $st_u = $db->prepare("SELECT id, username, name, area, brand_name, brand_address, brand_contact, brand_bank, brand_rekening, wa_template, wa_template_paid
        FROM users WHERE id = ? AND tenant_id = ? AND role = 'partner' LIMIT 1");
    $st_u->execute([$partner_user_id, $tenant_id]);
    $partner = $st_u->fetch(PDO::FETCH_ASSOC);
    if (!$partner) {
        return ['ok' => false, 'error' => 'Akun mitra tidak ditemukan.'];
    }

    $ext_excl = function_exists('exclude_external_invoices_sql') ? exclude_external_invoices_sql('i', 'c') : '';

    $st_pkg = $db->prepare("SELECT * FROM packages WHERE created_by = ? AND tenant_id = ? ORDER BY id ASC");
    $st_pkg->execute([$partner_user_id, $tenant_id]);
    $packages = $st_pkg->fetchAll(PDO::FETCH_ASSOC);

    $st_cust = $db->prepare("SELECT * FROM customers WHERE created_by = ? AND tenant_id = ? AND type = 'customer' ORDER BY id ASC");
    $st_cust->execute([$partner_user_id, $tenant_id]);
    $customers = $st_cust->fetchAll(PDO::FETCH_ASSOC);

    $st_inv = $db->prepare("SELECT i.* FROM invoices i
        JOIN customers c ON c.id = i.customer_id
        WHERE c.created_by = ? AND c.tenant_id = ? AND c.type = 'customer' AND i.tenant_id = ? $ext_excl
        ORDER BY i.id ASC");
    $st_inv->execute([$partner_user_id, $tenant_id, $tenant_id]);
    $invoices = $st_inv->fetchAll(PDO::FETCH_ASSOC);

    $inv_ids = array_values(array_filter(array_map('intval', array_column($invoices, 'id'))));
    $invoice_items = [];
    $payments = [];
    if (!empty($inv_ids)) {
        foreach (array_chunk($inv_ids, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st_ii = $db->prepare("SELECT * FROM invoice_items WHERE invoice_id IN ($ph) ORDER BY id ASC");
            $st_ii->execute($chunk);
            foreach ($st_ii->fetchAll(PDO::FETCH_ASSOC) as $row) $invoice_items[] = $row;

            $st_pay = $db->prepare("SELECT * FROM payments WHERE invoice_id IN ($ph) AND tenant_id = ? ORDER BY id ASC");
            $st_pay->execute(array_merge($chunk, [$tenant_id]));
            foreach ($st_pay->fetchAll(PDO::FETCH_ASSOC) as $row) $payments[] = $row;
        }
    }

    $st_exp = $db->prepare("SELECT * FROM expenses WHERE created_by = ? AND tenant_id = ? ORDER BY id ASC");
    $st_exp->execute([$partner_user_id, $tenant_id]);
    $expenses = $st_exp->fetchAll(PDO::FETCH_ASSOC);

    $data = [
        'packages' => $packages,
        'customers' => $customers,
        'invoices' => $invoices,
        'invoice_items' => $invoice_items,
        'payments' => $payments,
        'expenses' => $expenses,
    ];

    $payments_total = 0.0;
    foreach ($payments as $p) $payments_total += (float)($p['amount'] ?? 0);
    $expenses_total = 0.0;
    foreach ($expenses as $e) $expenses_total += (float)($e['amount'] ?? 0);

    $payload = [
        'format' => PARTNER_BACKUP_FORMAT,
        'exported_at' => date('c'),
        'tenant_id' => $tenant_id,
        'partner' => $partner,
        'counts' => [
            'packages' => count($packages),
            'customers' => count($customers),
            'invoices' => count($invoices),
            'invoice_items' => count($invoice_items),
            'payments' => count($payments),
            'payments_total' => round($payments_total, 2),
            'expenses' => count($expenses),
            'expenses_total' => round($expenses_total, 2),
        ],
        'checksum' => partner_backup_checksum($data),
        'data' => $data,
    ];

    return ['ok' => true, 'payload' => $payload];
}

/** Validate raw JSON backup file contents and verify SHA-256 checksum. */
function partner_backup_validate_json(string $raw): array {
    $raw = ltrim($raw, "\xEF\xBB\xBF");
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'File tidak berisi JSON yang valid.'];
    }
    if (($decoded['format'] ?? '') !== PARTNER_BACKUP_FORMAT) {
        return ['ok' => false, 'error' => 'Format file backup tidak dikenali atau bukan backup mitra EinvaBill.'];
    }
    if (!isset($decoded['data']) || !is_array($decoded['data'])) {
        return ['ok' => false, 'error' => 'Struktur data di dalam file backup tidak lengkap.'];
    }
    $required_keys = ['packages', 'customers', 'invoices', 'invoice_items', 'payments', 'expenses'];
    foreach ($required_keys as $k) {
        if (!isset($decoded['data'][$k]) || !is_array($decoded['data'][$k])) {
            return ['ok' => false, 'error' => "Bagian data \"$k\" tidak ditemukan atau rusak."];
        }
    }
    $expected = partner_backup_checksum($decoded['data']);
    $actual = (string)($decoded['checksum'] ?? '');
    if ($actual === '' || !hash_equals($expected, $actual)) {
        return ['ok' => false, 'error' => 'Checksum SHA-256 tidak cocok. File backup mungkin rusak atau telah dimodifikasi.'];
    }
    return ['ok' => true, 'payload' => $decoded];
}

/** Save a snapshot of this partner's backup to the isolated server folder. */
function partner_backup_save_server(PDO $db, int $tenant_id, int $partner_user_id, string $prefix = 'backup', ?string $base_override = null): array {
    $built = partner_backup_build_payload($db, $tenant_id, $partner_user_id);
    if (empty($built['ok'])) return $built;

    $payload = $built['payload'];
    $slug = partner_backup_slug((string)($payload['partner']['username'] ?? $payload['partner']['name'] ?? 'mitra'));
    $prefix = partner_backup_slug($prefix);
    $dir = partner_backup_dir($tenant_id, $partner_user_id, $base_override);
    $filename = $prefix . '_mitra_' . $slug . '_' . date('Y-m-d_His') . '.json';
    $path = $dir . $filename;

    $json = (string)json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (@file_put_contents($path, $json, LOCK_EX) === false) {
        return ['ok' => false, 'error' => 'Gagal menulis file cadangan ke folder server.'];
    }
    return [
        'ok' => true,
        'filename' => $filename,
        'path' => $path,
        'bytes' => strlen($json),
        'counts' => $payload['counts'],
    ];
}

/** List server-side backup snapshots for one partner (newest first). */
function partner_backup_list_server(int $tenant_id, int $partner_user_id, ?string $base_override = null): array {
    $dir = partner_backup_dir($tenant_id, $partner_user_id, $base_override);
    $files = glob($dir . '*.json') ?: [];
    $rows = [];
    foreach ($files as $f) {
        $name = basename($f);
        if ($name === '_pending_restore.json' || strpos($name, '_') === 0) continue;
        $meta = ['counts' => null, 'exported_at' => null];
        $raw = @file_get_contents($f);
        if ($raw !== false) {
            $dec = json_decode(ltrim($raw, "\xEF\xBB\xBF"), true);
            if (is_array($dec) && ($dec['format'] ?? '') === PARTNER_BACKUP_FORMAT) {
                $meta['counts'] = $dec['counts'] ?? null;
                $meta['exported_at'] = $dec['exported_at'] ?? null;
            }
        }
        $rows[] = [
            'name' => $name,
            'size' => @filesize($f) ?: 0,
            'mtime' => @filemtime($f) ?: 0,
            'date' => date('d M Y H:i:s', @filemtime($f) ?: time()),
            'is_auto' => strpos($name, 'pre_restore_') === 0,
            'counts' => $meta['counts'],
            'exported_at' => $meta['exported_at'],
        ];
    }
    usort($rows, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $rows;
}

/** Helper: insert an associative row using only existing table columns. */
function partner_backup_insert_row(PDO $db, string $table, array $allowed_cols, array $row): int {
    $cols = [];
    $vals = [];
    foreach ($allowed_cols as $col) {
        if ($col === 'id') continue;
        if (array_key_exists($col, $row)) {
            $cols[] = $col;
            $vals[] = $row[$col];
        }
    }
    if (empty($cols)) return 0;
    $ph = implode(',', array_fill(0, count($cols), '?'));
    $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES ($ph)";
    $st = $db->prepare($sql);
    $st->execute($vals);
    return (int)$db->lastInsertId();
}

/**
 * Restore a validated partner backup payload cleanly into the target partner account.
 * Creates an automatic pre_restore snapshot first, wipes ONLY this partner's scoped data,
 * and re-inserts every record with fresh auto-increment IDs and remapped foreign keys.
 */
function partner_backup_restore(
    PDO $db,
    int $tenant_id,
    int $partner_user_id,
    array $payload,
    bool $restore_profile = true,
    ?string $base_override = null
): array {
    // Re-verify checksum before touching the database
    if (($payload['format'] ?? '') !== PARTNER_BACKUP_FORMAT || !isset($payload['data']) || !is_array($payload['data'])) {
        return ['ok' => false, 'error' => 'Payload backup tidak valid.'];
    }
    $expected = partner_backup_checksum($payload['data']);
    $actual = (string)($payload['checksum'] ?? '');
    if ($actual === '' || !hash_equals($expected, $actual)) {
        return ['ok' => false, 'error' => 'Checksum SHA-256 tidak cocok; proses restore dibatalkan.'];
    }

    $st_u = $db->prepare("SELECT id, username, name FROM users WHERE id = ? AND tenant_id = ? AND role = 'partner' LIMIT 1");
    $st_u->execute([$partner_user_id, $tenant_id]);
    $target_user = $st_u->fetch(PDO::FETCH_ASSOC);
    if (!$target_user) {
        return ['ok' => false, 'error' => 'Akun mitra tujuan tidak ditemukan.'];
    }

    // Automatic safety backup before overwriting this partner's data
    $pre_backup = null;
    $current_stats = partner_backup_stats($db, $tenant_id, $partner_user_id);
    if (
        $current_stats['customers'] > 0
        || $current_stats['invoices'] > 0
        || $current_stats['packages'] > 0
        || $current_stats['expenses'] > 0
    ) {
        $snap = partner_backup_save_server($db, $tenant_id, $partner_user_id, 'pre_restore', $base_override);
        if (!empty($snap['ok'])) $pre_backup = $snap['filename'];
    }

    $data = $payload['data'];
    $pkg_cols = partner_backup_table_columns($db, 'packages');
    $cust_cols = partner_backup_table_columns($db, 'customers');
    $inv_cols = partner_backup_table_columns($db, 'invoices');
    $ii_cols = partner_backup_table_columns($db, 'invoice_items');
    $pay_cols = partner_backup_table_columns($db, 'payments');
    $exp_cols = partner_backup_table_columns($db, 'expenses');
    $user_cols = partner_backup_table_columns($db, 'users');

    $has_cust_tenant = in_array('tenant_id', $cust_cols, true);
    $has_inv_tenant = in_array('tenant_id', $inv_cols, true);
    $has_pay_tenant = in_array('tenant_id', $pay_cols, true);
    $has_pay_acc = in_array('account_id', $pay_cols, true);
    $has_pay_recv = in_array('received_by', $pay_cols, true);
    $has_exp_tenant = in_array('tenant_id', $exp_cols, true);
    $has_exp_acc = in_array('account_id', $exp_cols, true);
    $has_pkg_tenant = in_array('tenant_id', $pkg_cols, true);

    $restored = [
        'packages' => 0,
        'customers' => 0,
        'invoices' => 0,
        'invoice_items' => 0,
        'payments' => 0,
        'expenses' => 0,
        'profile_updated' => false,
    ];

    $db->beginTransaction();
    try {
        // 1. Delete ONLY this partner's existing subscriber data (never touch Admin/POP/other partners)
        $st_old_c = $db->prepare("SELECT id FROM customers WHERE created_by = ? AND tenant_id = ? AND type = 'customer'");
        $st_old_c->execute([$partner_user_id, $tenant_id]);
        $old_cids = array_map('intval', $st_old_c->fetchAll(PDO::FETCH_COLUMN));

        foreach (array_chunk($old_cids, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            if ($has_pay_tenant) {
                $db->prepare("DELETE FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($ph) AND tenant_id = ?) AND tenant_id = ?")
                   ->execute(array_merge($chunk, [$tenant_id, $tenant_id]));
            } else {
                $db->prepare("DELETE FROM payments WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($ph))")
                   ->execute($chunk);
            }
            $db->prepare("DELETE FROM invoice_items WHERE invoice_id IN (SELECT id FROM invoices WHERE customer_id IN ($ph) AND tenant_id = ?)")
               ->execute(array_merge($chunk, [$tenant_id]));
            $db->prepare("DELETE FROM invoices WHERE customer_id IN ($ph) AND tenant_id = ?")
               ->execute(array_merge($chunk, [$tenant_id]));
            $db->prepare("DELETE FROM customers WHERE id IN ($ph) AND created_by = ? AND tenant_id = ? AND type = 'customer'")
               ->execute(array_merge($chunk, [$partner_user_id, $tenant_id]));
        }
        $db->prepare("DELETE FROM packages WHERE created_by = ? AND tenant_id = ?")->execute([$partner_user_id, $tenant_id]);
        $db->prepare("DELETE FROM expenses WHERE created_by = ? AND tenant_id = ?")->execute([$partner_user_id, $tenant_id]);

        // 2. Restore packages
        foreach (($data['packages'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $row['created_by'] = $partner_user_id;
            if ($has_pkg_tenant) $row['tenant_id'] = $tenant_id;
            if (partner_backup_insert_row($db, 'packages', $pkg_cols, $row) > 0) {
                $restored['packages']++;
            }
        }

        // 3. Restore customers with ID remapping & customer_code collision protection
        $cust_id_map = [];
        $st_chk_code = $db->prepare("SELECT COUNT(*) FROM customers WHERE customer_code = ? AND tenant_id = ?");
        foreach (($data['customers'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $old_id = (int)($row['id'] ?? 0);
            $row['type'] = 'customer';
            $row['created_by'] = $partner_user_id;
            if ($has_cust_tenant) $row['tenant_id'] = $tenant_id;
            if (in_array('collector_id', $cust_cols, true)) $row['collector_id'] = 0;
            if (in_array('router_id', $cust_cols, true)) $row['router_id'] = 0;
            if (in_array('odp_id', $cust_cols, true)) $row['odp_id'] = 0;

            $code = trim((string)($row['customer_code'] ?? ''));
            $need_new_code = ($code === '');
            if (!$need_new_code) {
                $st_chk_code->execute([$code, $tenant_id]);
                if ((int)$st_chk_code->fetchColumn() > 0) $need_new_code = true;
            }
            if ($need_new_code && in_array('customer_code', $cust_cols, true)) {
                do {
                    $code = 'CUST-' . str_pad((string)mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
                    $st_chk_code->execute([$code, $tenant_id]);
                } while ((int)$st_chk_code->fetchColumn() > 0);
                $row['customer_code'] = $code;
            }

            $new_id = partner_backup_insert_row($db, 'customers', $cust_cols, $row);
            if ($new_id > 0) {
                if ($old_id > 0) $cust_id_map[$old_id] = $new_id;
                $restored['customers']++;
            }
        }

        // 4. Restore invoices with customer_id remapping
        $inv_id_map = [];
        foreach (($data['invoices'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $old_id = (int)($row['id'] ?? 0);
            $old_cid = (int)($row['customer_id'] ?? 0);
            if (!isset($cust_id_map[$old_cid])) continue;
            $row['customer_id'] = $cust_id_map[$old_cid];
            if ($has_inv_tenant) $row['tenant_id'] = $tenant_id;

            $new_id = partner_backup_insert_row($db, 'invoices', $inv_cols, $row);
            if ($new_id > 0) {
                if ($old_id > 0) $inv_id_map[$old_id] = $new_id;
                $restored['invoices']++;
            }
        }

        // 5. Restore invoice_items with invoice_id remapping
        foreach (($data['invoice_items'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $old_iid = (int)($row['invoice_id'] ?? 0);
            if (!isset($inv_id_map[$old_iid])) continue;
            $row['invoice_id'] = $inv_id_map[$old_iid];
            if (partner_backup_insert_row($db, 'invoice_items', $ii_cols, $row) > 0) {
                $restored['invoice_items']++;
            }
        }

        // 6. Restore payments (preserving exact historical payment_date & amount)
        foreach (($data['payments'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $old_iid = (int)($row['invoice_id'] ?? 0);
            if (!isset($inv_id_map[$old_iid])) continue;
            $row['invoice_id'] = $inv_id_map[$old_iid];
            if ($has_pay_tenant) $row['tenant_id'] = $tenant_id;
            if ($has_pay_recv) $row['received_by'] = $partner_user_id;
            if ($has_pay_acc) $row['account_id'] = null;
            if (partner_backup_insert_row($db, 'payments', $pay_cols, $row) > 0) {
                $restored['payments']++;
            }
        }

        // 7. Restore partner expenses
        foreach (($data['expenses'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $row['created_by'] = $partner_user_id;
            if ($has_exp_tenant) $row['tenant_id'] = $tenant_id;
            if ($has_exp_acc) $row['account_id'] = null;
            if (partner_backup_insert_row($db, 'expenses', $exp_cols, $row) > 0) {
                $restored['expenses']++;
            }
        }

        // 8. Optionally restore safe brand / WhatsApp template profile fields
        if ($restore_profile && !empty($payload['partner']) && is_array($payload['partner'])) {
            $safe_fields = ['area', 'brand_name', 'brand_address', 'brand_contact', 'brand_bank', 'brand_rekening', 'wa_template', 'wa_template_paid'];
            $sets = [];
            $vals = [];
            foreach ($safe_fields as $f) {
                if (in_array($f, $user_cols, true) && array_key_exists($f, $payload['partner'])) {
                    $sets[] = "$f = ?";
                    $vals[] = $payload['partner'][$f];
                }
            }
            if (!empty($sets)) {
                $vals[] = $partner_user_id;
                $vals[] = $tenant_id;
                $db->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ? AND tenant_id = ? AND role = 'partner'")
                   ->execute($vals);
                $restored['profile_updated'] = true;
            }
        }

        $db->commit();
        if (function_exists('cash_balances_flush')) cash_balances_flush();
        if (function_exists('audit_log')) {
            audit_log(
                $db,
                'partner_data_restore',
                'users',
                $partner_user_id,
                'Memulihkan data mitra ' . ($target_user['username'] ?? ('#' . $partner_user_id))
                . " ({$restored['customers']} pelanggan, {$restored['invoices']} tagihan, {$restored['payments']} pembayaran)",
                array_merge($restored, ['pre_restore' => $pre_backup])
            );
        }

        return [
            'ok' => true,
            'restored' => $restored,
            'pre_backup' => $pre_backup,
        ];
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'Gagal memulihkan data mitra: ' . $e->getMessage()];
    }
}
