<?php
/**
 * Partner (Mitra) BHP & USO Levy Helpers
 *
 * Calculates BHP Telekomunikasi (default 0.5%) and USO/KPU (default 1.25%)
 * from a partner's customer revenue (omset) and accumulates them with the
 * partner's monthly bandwidth commitment (`customers.monthly_fee`) to the ISP.
 */

/** Normalize omset basis selector to a supported key. */
function partner_levy_normalize_basis(?string $basis): string {
    $b = strtolower(trim((string)$basis));
    return in_array($b, ['billed', 'mrr', 'paid'], true) ? $b : 'billed';
}

/** Human-readable label for an omset basis key. */
function partner_levy_basis_label(string $basis): string {
    return [
        'billed' => 'Tagihan terbit (lunas + belum lunas)',
        'mrr'    => 'Estimasi MRR pelanggan aktif',
        'paid'   => 'Hanya omset terbayar',
    ][partner_levy_normalize_basis($basis)];
}

/** Indonesian month label for YYYY-MM (or 'all'). */
function partner_levy_month_label(string $ym): string {
    if ($ym === 'all') return 'Semua periode';
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) return $ym;
    $bulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return ($bulan[(int)substr($ym, 5, 2)] ?? substr($ym, 5, 2)) . ' ' . substr($ym, 0, 4);
}

/** Format percentage rate using Indonesian comma decimal without trailing zeroes. */
function partner_levy_fmt_rate(float $rate): string {
    $s = rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');
    return str_replace('.', ',', $s === '' ? '0' : $s);
}

/** Format Rupiah integer/float consistently. */
function partner_levy_rp(float $amount): string {
    return 'Rp ' . number_format(round($amount), 0, ',', '.');
}

/** Extract normalized BHP/USO configuration from a partner customer row. */
function partner_levy_get_config(array $row): array {
    $bhp_rate = (isset($row['bhp_rate']) && $row['bhp_rate'] !== '' && $row['bhp_rate'] !== null)
        ? (float)$row['bhp_rate'] : 0.5;
    $uso_rate = (isset($row['uso_rate']) && $row['uso_rate'] !== '' && $row['uso_rate'] !== null)
        ? (float)$row['uso_rate'] : 1.25;

    return [
        'bhp_active'  => !empty($row['bhp_active']) ? 1 : 0,
        'uso_active'  => !empty($row['uso_active']) ? 1 : 0,
        'bhp_rate'    => max(0.0, min(100.0, $bhp_rate)),
        'uso_rate'    => max(0.0, min(100.0, $uso_rate)),
        'omset_basis' => partner_levy_normalize_basis($row['omset_basis'] ?? 'billed'),
    ];
}

/** Find the partner login user ID linked to a partner POP customer record. */
function partner_levy_find_user_id(PDO $db, int $tenant_id, int $partner_cid): int {
    if ($partner_cid <= 0) return 0;
    try {
        $st = $db->prepare("SELECT id FROM users WHERE customer_id = ? AND role = 'partner' AND tenant_id = ? ORDER BY id ASC LIMIT 1");
        $st->execute([$partner_cid, $tenant_id]);
        return (int)($st->fetchColumn() ?: 0);
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Aggregate a partner's customer omset metrics for a period (YYYY-MM or 'all').
 * Returns paid (realized collections), unpaid (remaining due), billed (paid+unpaid), and mrr.
 */
function partner_omset_metrics(PDO $db, int $tenant_id, int $partner_user_id, string $period): array {
    $empty = ['paid' => 0.0, 'unpaid' => 0.0, 'billed' => 0.0, 'mrr' => 0.0];
    if ($partner_user_id <= 0) return $empty;

    $is_all = ($period === 'all' || !preg_match('/^\d{4}-\d{2}$/', $period));
    try {
        $sql_inv = "
            SELECT
                COALESCE(SUM(CASE
                    WHEN i.status = 'Lunas' THEN i.amount - COALESCE(i.discount, 0)
                    ELSE COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)
                END), 0) AS paid_amt,
                COALESCE(SUM(CASE
                    WHEN i.status <> 'Lunas' THEN MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0))
                    ELSE 0
                END), 0) AS unpaid_amt
            FROM invoices i
            JOIN customers c ON c.id = i.customer_id
            WHERE c.created_by = ? AND c.tenant_id = ? AND i.tenant_id = ? AND c.type = 'customer'" . exclude_external_invoices_sql('i', 'c') . "
        ";
        $params = [$partner_user_id, $tenant_id, $tenant_id];
        if (!$is_all) {
            $sql_inv .= " AND strftime('%Y-%m', i.due_date) = ?";
            $params[] = $period;
        }
        $st = $db->prepare($sql_inv);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        $st_mrr = $db->prepare("SELECT COALESCE(SUM(monthly_fee), 0) FROM customers WHERE created_by = ? AND tenant_id = ? AND type = 'customer'");
        $st_mrr->execute([$partner_user_id, $tenant_id]);
        $mrr = (float)$st_mrr->fetchColumn();

        $paid = max(0.0, (float)($row['paid_amt'] ?? 0));
        $unpaid = max(0.0, (float)($row['unpaid_amt'] ?? 0));
        return [
            'paid'   => round($paid, 2),
            'unpaid' => round($unpaid, 2),
            'billed' => round($paid + $unpaid, 2),
            'mrr'    => round($mrr, 2),
        ];
    } catch (Exception $e) {
        return $empty;
    }
}

/**
 * Compute BHP, USO, and accumulated bandwidth commitment for a partner in a period.
 * Pass $precomputed_metrics to avoid extra queries when rendering dashboards.
 */
function partner_levy_calculate(
    PDO $db,
    int $tenant_id,
    array $partner_customer,
    ?int $partner_user_id,
    string $period,
    ?float $manual_omset = null,
    ?array $precomputed_metrics = null
): array {
    $cfg = partner_levy_get_config($partner_customer);
    $pid = ($partner_user_id !== null) ? (int)$partner_user_id : partner_levy_find_user_id($db, $tenant_id, (int)($partner_customer['id'] ?? $partner_customer['customer_id'] ?? 0));
    $bandwidth_fee = max(0.0, (float)($partner_customer['monthly_fee'] ?? $partner_customer['pop_fee'] ?? 0));
    $pkg_name = trim((string)($partner_customer['package_name'] ?? $partner_customer['pop_package'] ?? ''));

    $metrics = $precomputed_metrics ?? partner_omset_metrics($db, $tenant_id, $pid, $period);
    $is_manual = ($manual_omset !== null && $manual_omset >= 0);
    $used_mrr_fallback = false;
    if ($is_manual) {
        $omset = round((float)$manual_omset, 2);
    } elseif ($cfg['omset_basis'] === 'billed') {
        if ((float)($metrics['billed'] ?? 0) > 0) {
            $omset = (float)$metrics['billed'];
        } elseif ((float)($metrics['mrr'] ?? 0) > 0) {
            $omset = (float)$metrics['mrr'];
            $used_mrr_fallback = true;
        } else {
            $omset = 0.0;
        }
    } else {
        $omset = (float)($metrics[$cfg['omset_basis']] ?? 0.0);
    }

    $basis_label = partner_levy_basis_label($cfg['omset_basis']);
    if ($used_mrr_fallback) {
        $basis_label .= ' — fallback MRR (tagihan belum terbit)';
    }

    $bhp_amount = $cfg['bhp_active'] ? round($omset * ($cfg['bhp_rate'] / 100.0)) : 0.0;
    $uso_amount = $cfg['uso_active'] ? round($omset * ($cfg['uso_rate'] / 100.0)) : 0.0;
    $levy_total = $bhp_amount + $uso_amount;
    $grand_total = round($bandwidth_fee + $levy_total);

    $p_label = partner_levy_month_label($period);
    $items = [];
    if ($bandwidth_fee > 0) {
        $bw_desc = 'Komitmen Bandwidth' . ($pkg_name !== '' ? " ($pkg_name - $p_label)" : " ($p_label)");
        $items[] = ['description' => $bw_desc, 'amount' => round($bandwidth_fee)];
    }
    if ($cfg['bhp_active'] && $bhp_amount > 0) {
        $items[] = [
            'description' => 'BHP Telekomunikasi (' . partner_levy_fmt_rate($cfg['bhp_rate']) . '% x Omset ' . partner_levy_rp($omset) . ')',
            'amount' => $bhp_amount,
        ];
    }
    if ($cfg['uso_active'] && $uso_amount > 0) {
        $items[] = [
            'description' => 'USO / KPU (' . partner_levy_fmt_rate($cfg['uso_rate']) . '% x Omset ' . partner_levy_rp($omset) . ')',
            'amount' => $uso_amount,
        ];
    }

    return [
        'period'            => $period,
        'period_label'      => $p_label,
        'partner_user_id'   => $pid,
        'has_account'       => $pid > 0,
        'bandwidth_fee'     => round($bandwidth_fee),
        'bhp_active'        => $cfg['bhp_active'],
        'uso_active'        => $cfg['uso_active'],
        'bhp_rate'          => $cfg['bhp_rate'],
        'uso_rate'          => $cfg['uso_rate'],
        'omset_basis'       => $cfg['omset_basis'],
        'omset_basis_label' => $basis_label,
        'used_mrr_fallback' => $used_mrr_fallback,
        'metrics'           => $metrics,
        'omset'             => $omset,
        'is_manual_omset'   => $is_manual,
        'bhp_amount'        => $bhp_amount,
        'uso_amount'        => $uso_amount,
        'levy_total'        => $levy_total,
        'grand_total'       => $grand_total,
        'items'             => $items,
    ];
}

/**
 * Create or update a partner's accumulated ISP invoice (Bandwidth + BHP + USO)
 * for a given YYYY-MM period, storing itemized lines in `invoice_items`.
 */
function partner_create_or_sync_isp_invoice(
    PDO $db,
    int $tenant_id,
    int $partner_cid,
    string $period,
    ?string $due_date = null,
    ?float $manual_omset = null
): array {
    if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
        return ['ok' => false, 'error' => 'Format periode harus YYYY-MM.'];
    }

    $st_p = $db->prepare("SELECT * FROM customers WHERE id = ? AND tenant_id = ? AND type = 'partner' LIMIT 1");
    $st_p->execute([$partner_cid, $tenant_id]);
    $partner = $st_p->fetch(PDO::FETCH_ASSOC);
    if (!$partner) {
        return ['ok' => false, 'error' => 'Data mitra tidak ditemukan.'];
    }

    $calc = partner_levy_calculate($db, $tenant_id, $partner, null, $period, $manual_omset);
    if ($calc['grand_total'] <= 0) {
        return ['ok' => false, 'error' => 'Total tagihan (bandwidth + BHP/USO) masih Rp 0.'];
    }

    $last_day = (int)date('t', strtotime($period . '-01'));
    $bday = min(max(1, (int)($partner['billing_date'] ?: 10)), $last_day);
    $final_due = ($due_date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due_date))
        ? $due_date
        : ($period . '-' . str_pad((string)$bday, 2, '0', STR_PAD_LEFT));

    $st_ex = $db->prepare("SELECT id, status, due_date FROM invoices WHERE customer_id = ? AND tenant_id = ? AND strftime('%Y-%m', due_date) = ? ORDER BY id DESC LIMIT 1");
    $st_ex->execute([$partner_cid, $tenant_id, $period]);
    $existing = $st_ex->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $st_pay = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?");
        $st_pay->execute([(int)$existing['id']]);
        $paid_sum = (float)$st_pay->fetchColumn();
        if ($existing['status'] === 'Lunas' || $paid_sum > 0) {
            return ['ok' => false, 'error' => 'Tagihan periode ini sudah dibayar/dicicil sehingga tidak bisa ditimpa otomatis.'];
        }
    }

    $started_tx = !$db->inTransaction();
    try {
        if ($started_tx) $db->beginTransaction();

        if ($existing) {
            $invoice_id = (int)$existing['id'];
            $use_due = ($due_date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due_date)) ? $due_date : $existing['due_date'];
            $db->prepare("UPDATE invoices SET amount = ?, due_date = ? WHERE id = ? AND tenant_id = ?")
               ->execute([$calc['grand_total'], $use_due, $invoice_id, $tenant_id]);
            $db->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$invoice_id]);
            $mode = 'updated';
        } else {
            $db->prepare("INSERT INTO invoices (customer_id, amount, due_date, status, created_at, discount, tenant_id) VALUES (?, ?, ?, 'Belum Lunas', CURRENT_TIMESTAMP, 0, ?)")
               ->execute([$partner_cid, $calc['grand_total'], $final_due, $tenant_id]);
            $invoice_id = (int)$db->lastInsertId();
            $mode = 'created';
        }

        $st_item = $db->prepare("INSERT INTO invoice_items (invoice_id, description, amount) VALUES (?, ?, ?)");
        foreach ($calc['items'] as $it) {
            $st_item->execute([$invoice_id, $it['description'], $it['amount']]);
        }

        if ($started_tx) $db->commit();

        if (function_exists('audit_log')) {
            $action_desc = ($mode === 'created' ? 'Menerbitkan' : 'Memperbarui')
                . ' tagihan akumulasi mitra ' . ($partner['name'] ?? '') . ' (' . $period . '): '
                . partner_levy_rp($calc['grand_total']);
            audit_log($db, 'partner_levy_invoice', 'invoices', $invoice_id, $action_desc, [
                'partner_cid' => $partner_cid,
                'period' => $period,
                'bandwidth_fee' => $calc['bandwidth_fee'],
                'omset' => $calc['omset'],
                'bhp_amount' => $calc['bhp_amount'],
                'uso_amount' => $calc['uso_amount'],
                'grand_total' => $calc['grand_total'],
                'mode' => $mode,
            ]);
        }

        return [
            'ok' => true,
            'invoice_id' => $invoice_id,
            'mode' => $mode,
            'calc' => $calc,
        ];
    } catch (Exception $e) {
        if ($started_tx && $db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'Gagal menyimpan tagihan akumulasi: ' . $e->getMessage()];
    }
}

/** Batch-load `invoice_items` grouped by invoice_id. */
function partner_invoice_items_map(PDO $db, array $invoice_ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $invoice_ids), fn($v) => $v > 0)));
    if (empty($ids)) return [];

    $map = [];
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id, invoice_id, description, amount FROM invoice_items WHERE invoice_id IN ($ph) ORDER BY id ASC");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int)$row['invoice_id']][] = $row;
        }
    } catch (Exception $e) {}
    return $map;
}

/**
 * Evaluate PKS (Perjanjian Kerja Sama) compliance status & expiry badge for a partner.
 * Returns: ['code' => 'active'|'expiring'|'expired'|'none', 'label', 'badge', 'days_left', 'period_text']
 */
function partner_pks_status(?string $pks_number, ?string $start_date, ?string $end_date): array {
    $num = trim((string)$pks_number);
    $start = trim((string)$start_date);
    $end = trim((string)$end_date);

    if ($num === '' && $start === '' && $end === '') {
        return [
            'code' => 'none',
            'label' => 'Belum ada PKS',
            'badge' => 'ui-badge-muted',
            'days_left' => null,
            'period_text' => '-',
        ];
    }

    $fmt = fn(string $d) => ($d !== '' && strtotime($d)) ? date('d/m/Y', strtotime($d)) : '';
    $start_fmt = $fmt($start);
    $end_fmt = $fmt($end);
    if ($start_fmt !== '' && $end_fmt !== '') {
        $period_text = $start_fmt . ' – ' . $end_fmt;
    } elseif ($end_fmt !== '') {
        $period_text = 's/d ' . $end_fmt;
    } elseif ($start_fmt !== '') {
        $period_text = 'Mulai ' . $start_fmt;
    } else {
        $period_text = 'Masa berlaku belum diisi';
    }

    if ($end === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
        return [
            'code' => 'active',
            'label' => 'PKS Aktif',
            'badge' => 'ui-badge-signal',
            'days_left' => null,
            'period_text' => $period_text,
        ];
    }

    $today_ts = strtotime(date('Y-m-d'));
    $end_ts = strtotime($end);
    $days_left = (int)floor(($end_ts - $today_ts) / 86400);

    if ($days_left < 0) {
        return [
            'code' => 'expired',
            'label' => 'PKS Kedaluwarsa',
            'badge' => 'ui-badge-danger',
            'days_left' => $days_left,
            'period_text' => $period_text,
        ];
    }
    if ($days_left <= 30) {
        return [
            'code' => 'expiring',
            'label' => 'Segera Berakhir (' . $days_left . ' hr)',
            'badge' => 'ui-badge-accent',
            'days_left' => $days_left,
            'period_text' => $period_text,
        ];
    }
    return [
        'code' => 'active',
        'label' => 'PKS Aktif',
        'badge' => 'ui-badge-signal',
        'days_left' => $days_left,
        'period_text' => $period_text,
    ];
}
