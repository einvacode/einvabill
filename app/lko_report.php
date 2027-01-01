<?php
/**
 * Laporan Kegiatan Operasional (LKO) Komdigi & Konsolidasi BHP/USO
 *
 * Consolidates gross revenue across ISP retail customers, partner end-customers,
 * external invoices, and unlinked offline POP partners — while eliminating
 * collective partner invoices for partners that already have linked login accounts
 * so revenue is never double-counted.
 */

function lko_month_name(int $m): string {
    $names = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return $names[$m] ?? (string)$m;
}

/** Return the 3 ISP KBLI entries (61101, 61102, 61104) with their configured license numbers. */
function isp_kbli_licenses(array $settings): array {
    return [
        ['code' => '61101', 'field' => 'kbli_61101_license', 'number' => trim((string)($settings['kbli_61101_license'] ?? ''))],
        ['code' => '61102', 'field' => 'kbli_61102_license', 'number' => trim((string)($settings['kbli_61102_license'] ?? ''))],
        ['code' => '61104', 'field' => 'kbli_61104_license', 'number' => trim((string)($settings['kbli_61104_license'] ?? ''))],
    ];
}

/** Return only KBLI entries that have a non-empty license number. */
function isp_kbli_licenses_filled(array $settings): array {
    return array_values(array_filter(isp_kbli_licenses($settings), fn($k) => $k['number'] !== ''));
}

/** Format filled KBLI license numbers as a compact single-line summary. */
function isp_kbli_licenses_summary(array $settings): string {
    $parts = array_map(fn($k) => 'KBLI ' . $k['code'] . ': ' . $k['number'], isp_kbli_licenses_filled($settings));
    return implode(' · ', $parts);
}

/**
 * Build consolidated LKO Komdigi report for a tenant, year, month ('all' or '01'..'12'),
 * and revenue basis ('billed' = all issued invoices paid+unpaid, default; 'paid' = cash collected).
 */
function lko_build_report(PDO $db, int $tenant_id, int $year, string $month = 'all', float $bhp_rate = 0.5, float $uso_rate = 1.25, string $basis = 'billed'): array {
    $year = max(2020, min(2100, $year));
    $bhp_rate = max(0.0, min(100.0, $bhp_rate));
    $uso_rate = max(0.0, min(100.0, $uso_rate));
    $basis = ($basis === 'paid') ? 'paid' : 'billed';
    $month_clean = ($month !== 'all' && preg_match('/^(0?[1-9]|1[0-2])$/', $month))
        ? str_pad((string)(int)$month, 2, '0', STR_PAD_LEFT)
        : 'all';

    $period_label = $month_clean === 'all'
        ? "Tahun $year"
        : lko_month_name((int)$month_clean) . " $year";

    $company = $db->prepare("SELECT * FROM settings WHERE tenant_id = ? LIMIT 1");
    $company->execute([$tenant_id]);
    $company_row = $company->fetch(PDO::FETCH_ASSOC) ?: [];

    // Partner user accounts & linked POP customer IDs
    $st_pu = $db->prepare("SELECT id, name, area, customer_id FROM users WHERE role = 'partner' AND tenant_id = ?");
    $st_pu->execute([$tenant_id]);
    $partner_users = $st_pu->fetchAll(PDO::FETCH_ASSOC);

    $partner_user_ids = [];
    $partner_user_map = [];
    $linked_pop_map = []; // pop customer_id => user row
    foreach ($partner_users as $pu) {
        $uid = (int)$pu['id'];
        $partner_user_ids[$uid] = true;
        $partner_user_map[$uid] = $pu;
        $cid = (int)($pu['customer_id'] ?? 0);
        if ($cid > 0 && !isset($linked_pop_map[$cid])) {
            $linked_pop_map[$cid] = $pu;
        }
    }

    // Initialize monthly buckets
    $months_range = ($month_clean === 'all')
        ? array_map(fn($m) => str_pad((string)$m, 2, '0', STR_PAD_LEFT), range(1, 12))
        : [$month_clean];

    $monthly = [];
    foreach ($months_range as $mm) {
        $ym = $year . '-' . $mm;
        $monthly[$ym] = [
            'ym' => $ym,
            'label' => lko_month_name((int)$mm) . ' ' . $year,
            'retail_rev' => 0.0,
            'partner_cust_rev' => 0.0,
            'external_rev' => 0.0,
            'unlinked_pop_rev' => 0.0,
            'eliminated_pop_rev' => 0.0,
            'gross_consolidated' => 0.0,
            'bhp_due' => 0.0,
            'uso_due' => 0.0,
            'pnbp_total' => 0.0,
        ];
    }

    // Fetch revenue rows in the selected year according to basis ('billed' = lunas + belum lunas; 'paid' = cash collected)
    // Invoice eksternal & pelanggan note/temp selalu dikecualikan dari LKO Komdigi & BHP/USO.
    $ext_excl = exclude_external_invoices_sql('i', 'c');
    $year_prefix = sprintf('%04d-%%', $year);
    if ($basis === 'billed') {
        $st_rev = $db->prepare("
            SELECT MAX(0, i.amount - COALESCE(i.discount, 0)) AS amount, i.due_date AS txn_date,
                   i.created_via, i.tenant_id AS inv_tenant,
                   c.id AS cust_id, c.type AS cust_type, c.created_by AS cust_owner
            FROM invoices i
            JOIN customers c ON c.id = i.customer_id
            WHERE i.tenant_id = ? AND i.due_date LIKE ? {$ext_excl}
        ");
    } else {
        $st_rev = $db->prepare("
            SELECT p.amount, p.payment_date AS txn_date, i.created_via, i.tenant_id AS inv_tenant,
                   c.id AS cust_id, c.type AS cust_type, c.created_by AS cust_owner
            FROM payments p
            JOIN invoices i ON i.id = p.invoice_id
            JOIN customers c ON c.id = i.customer_id
            WHERE i.tenant_id = ? AND p.payment_date LIKE ? {$ext_excl}
        ");
    }
    $st_rev->execute([$tenant_id, $year_prefix]);
    $rev_rows = $st_rev->fetchAll(PDO::FETCH_ASSOC);

    $partner_rev_by_owner = []; // partner users.id => revenue in period
    $pop_rev_by_cid = [];       // partner customers.id => revenue in period

    foreach ($rev_rows as $row) {
        $ym = substr((string)$row['txn_date'], 0, 7);
        if (!isset($monthly[$ym])) continue;

        $amt = (float)$row['amount'];
        $cust_id = (int)$row['cust_id'];
        $cust_type = (string)$row['cust_type'];
        $cust_owner = (int)($row['cust_owner'] ?? 0);
        $created_via = (string)($row['created_via'] ?? '');

        if ($cust_type === 'note' || $cust_type === 'temp' || in_array($created_via, ['external', 'quick'], true)) {
            continue;
        }
        if ($cust_type === 'partner') {
            $pop_rev_by_cid[$cust_id] = ($pop_rev_by_cid[$cust_id] ?? 0.0) + $amt;
            if (isset($linked_pop_map[$cust_id])) {
                // Partner has a login account: its end-customer revenue is already counted below.
                $monthly[$ym]['eliminated_pop_rev'] += $amt;
            } else {
                // Offline/unlinked POP: keep revenue in consolidated gross so nothing is lost.
                $monthly[$ym]['unlinked_pop_rev'] += $amt;
            }
        } elseif ($cust_owner > 0 && isset($partner_user_ids[$cust_owner])) {
            $monthly[$ym]['partner_cust_rev'] += $amt;
            $partner_rev_by_owner[$cust_owner] = ($partner_rev_by_owner[$cust_owner] ?? 0.0) + $amt;
        } else {
            $monthly[$ym]['retail_rev'] += $amt;
        }
    }

    $totals = [
        'retail_rev' => 0.0,
        'partner_cust_rev' => 0.0,
        'external_rev' => 0.0,
        'unlinked_pop_rev' => 0.0,
        'eliminated_pop_rev' => 0.0,
        'gross_consolidated' => 0.0,
        'bhp_due' => 0.0,
        'uso_due' => 0.0,
        'pnbp_total' => 0.0,
    ];

    foreach ($monthly as &$m) {
        $m['gross_consolidated'] = round($m['retail_rev'] + $m['partner_cust_rev'] + $m['unlinked_pop_rev'], 2);
        $m['bhp_due'] = round($m['gross_consolidated'] * ($bhp_rate / 100.0));
        $m['uso_due'] = round($m['gross_consolidated'] * ($uso_rate / 100.0));
        $m['pnbp_total'] = $m['bhp_due'] + $m['uso_due'];

        foreach ($totals as $k => $_) {
            $totals[$k] += $m[$k];
        }
    }
    unset($m);

    // Fetch POP records early so partner end-customers inherit POP area / name when empty
    $st_pops = $db->prepare("SELECT id, customer_code, name, area, monthly_fee, bhp_active, uso_active, bhp_rate, uso_rate, omset_basis, pks_number, pks_start_date, pks_end_date FROM customers WHERE tenant_id = ? AND type = 'partner' ORDER BY name ASC");
    $st_pops->execute([$tenant_id]);
    $pops = $st_pops->fetchAll(PDO::FETCH_ASSOC);

    $partner_area_fallback = [];
    foreach ($partner_users as $pu) {
        $uid = (int)$pu['id'];
        $u_area = trim((string)($pu['area'] ?? ''));
        $u_name = trim((string)($pu['name'] ?? ''));
        $partner_area_fallback[$uid] = $u_area !== '' ? $u_area : ($u_name !== '' ? $u_name : 'Tanpa Area');
    }
    foreach ($pops as $pop) {
        $cid = (int)$pop['id'];
        $linked_u = $linked_pop_map[$cid] ?? null;
        if (!$linked_u) continue;
        $uid = (int)$linked_u['id'];
        $p_area = trim((string)($pop['area'] ?? ''));
        $p_name = trim((string)($pop['name'] ?? ''));
        $u_area = trim((string)($linked_u['area'] ?? ''));
        $u_name = trim((string)($linked_u['name'] ?? ''));
        if ($p_area !== '') {
            $partner_area_fallback[$uid] = $p_area;
        } elseif ($u_area !== '') {
            $partner_area_fallback[$uid] = $u_area;
        } elseif ($p_name !== '') {
            $partner_area_fallback[$uid] = $p_name;
        } elseif ($u_name !== '') {
            $partner_area_fallback[$uid] = $u_name;
        }
    }

    // Load packages for fallback matching when customers.package_name is empty or '-'
    $pkg_by_owner_fee = [];
    $pkg_global_fee = [];
    try {
        $st_pkg = $db->prepare("SELECT name, fee, created_by FROM packages WHERE tenant_id = ? ORDER BY id ASC");
        $st_pkg->execute([$tenant_id]);
        foreach ($st_pkg->fetchAll(PDO::FETCH_ASSOC) as $pk) {
            $pname = trim((string)($pk['name'] ?? ''));
            $pfee = (int)round((float)($pk['fee'] ?? 0));
            $powner = (int)($pk['created_by'] ?? 0);
            if ($pname === '' || $pfee <= 0) continue;
            if ($powner === 0) {
                if (!isset($pkg_global_fee[$pfee])) $pkg_global_fee[$pfee] = $pname;
            } else {
                if (!isset($pkg_by_owner_fee[$powner][$pfee])) $pkg_by_owner_fee[$powner][$pfee] = $pname;
            }
        }
    } catch (Exception $e) {}

    // Subscriber distribution (retail + partner end-customers)
    $st_cust = $db->prepare("SELECT id, area, package_name, monthly_fee, created_by FROM customers WHERE tenant_id = ? AND type = 'customer'");
    $st_cust->execute([$tenant_id]);
    $all_cust = $st_cust->fetchAll(PDO::FETCH_ASSOC);

    $retail_count = 0;
    $partner_cust_count = 0;
    $cust_count_by_owner = [];
    $area_dist = [];
    $pkg_dist = [];

    foreach ($all_cust as $c) {
        $owner = (int)($c['created_by'] ?? 0);
        $is_partner_cust = ($owner > 0 && isset($partner_user_ids[$owner]));
        if ($is_partner_cust) {
            $partner_cust_count++;
            $cust_count_by_owner[$owner] = ($cust_count_by_owner[$owner] ?? 0) + 1;
        } else {
            $retail_count++;
        }
        $raw_area = trim((string)($c['area'] ?? ''));
        if ($raw_area !== '') {
            $area = $raw_area;
        } elseif ($is_partner_cust) {
            $area = $partner_area_fallback[$owner] ?? 'Tanpa Area';
        } else {
            $area = 'Tanpa Area';
        }
        $raw_pkg = trim((string)($c['package_name'] ?? ''));
        if ($raw_pkg !== '' && $raw_pkg !== '-') {
            $pkg = $raw_pkg;
        } else {
            $fee_key = (int)round((float)($c['monthly_fee'] ?? 0));
            if ($fee_key > 0 && $is_partner_cust && isset($pkg_by_owner_fee[$owner][$fee_key])) {
                $pkg = $pkg_by_owner_fee[$owner][$fee_key];
            } elseif ($fee_key > 0 && isset($pkg_global_fee[$fee_key])) {
                $pkg = $pkg_global_fee[$fee_key];
            } elseif ($fee_key > 0) {
                $pkg = 'Custom (Rp ' . number_format($fee_key, 0, ',', '.') . '/bln)';
            } else {
                $pkg = 'Tanpa Paket';
            }
        }
        $area_dist[$area] = ($area_dist[$area] ?? 0) + 1;
        $pkg_dist[$pkg] = ($pkg_dist[$pkg] ?? 0) + 1;
    }
    arsort($area_dist);
    arsort($pkg_dist);

    // Partner compliance rows (PKS status, omset, levy, elimination status)
    $partners_compliance = [];
    $seen_user_ids = [];
    $pks_counts = ['active' => 0, 'expiring' => 0, 'expired' => 0, 'none' => 0];

    foreach ($pops as $pop) {
        $cid = (int)$pop['id'];
        $linked_u = $linked_pop_map[$cid] ?? null;
        $uid = $linked_u ? (int)$linked_u['id'] : 0;
        if ($uid > 0) $seen_user_ids[$uid] = true;

        $pks = function_exists('partner_pks_status')
            ? partner_pks_status($pop['pks_number'] ?? '', $pop['pks_start_date'] ?? '', $pop['pks_end_date'] ?? '')
            : ['code' => 'none', 'label' => 'Belum ada PKS', 'badge' => 'ui-badge-muted', 'days_left' => null, 'period_text' => '-'];
        $pks_counts[$pks['code']] = ($pks_counts[$pks['code']] ?? 0) + 1;

        $cfg = function_exists('partner_levy_get_config') ? partner_levy_get_config($pop) : ['bhp_active' => 0, 'uso_active' => 0, 'bhp_rate' => 0.5, 'uso_rate' => 1.25];
        $pop_paid = (float)($pop_rev_by_cid[$cid] ?? 0.0);
        $end_cust_paid = $uid > 0 ? (float)($partner_rev_by_owner[$uid] ?? 0.0) : 0.0;
        $basis_omset = $uid > 0 ? $end_cust_paid : $pop_paid;

        $partners_compliance[] = [
            'customer_id' => $cid,
            'user_id' => $uid,
            'pop_name' => $pop['name'],
            'pop_code' => $pop['customer_code'] ?? '',
            'account_name' => $linked_u['name'] ?? '',
            'has_account' => $uid > 0,
            'pks_number' => trim((string)($pop['pks_number'] ?? '')),
            'pks_status' => $pks,
            'cust_count' => $uid > 0 ? (int)($cust_count_by_owner[$uid] ?? 0) : 0,
            'bandwidth_fee' => (float)($pop['monthly_fee'] ?? 0),
            'pop_paid' => $pop_paid,
            'end_cust_paid' => $end_cust_paid,
            'omset_counted' => $basis_omset,
            'elimination_note' => $uid > 0 ? 'Dieliminasi (dihitung dari omset pelanggan mitra)' : 'Dihitung dari pembayaran POP (tanpa akun)',
            'bhp_due' => $cfg['bhp_active'] ? round($basis_omset * ($cfg['bhp_rate'] / 100.0)) : 0.0,
            'uso_due' => $cfg['uso_active'] ? round($basis_omset * ($cfg['uso_rate'] / 100.0)) : 0.0,
            'bhp_active' => $cfg['bhp_active'],
            'uso_active' => $cfg['uso_active'],
            'bhp_rate' => $cfg['bhp_rate'],
            'uso_rate' => $cfg['uso_rate'],
        ];
    }

    // Include orphan partner user accounts not linked to any POP record
    foreach ($partner_users as $pu) {
        $uid = (int)$pu['id'];
        if (isset($seen_user_ids[$uid])) continue;
        $end_cust_paid = (float)($partner_rev_by_owner[$uid] ?? 0.0);
        $pks_counts['none']++;
        $partners_compliance[] = [
            'customer_id' => 0,
            'user_id' => $uid,
            'pop_name' => $pu['name'],
            'pop_code' => '',
            'account_name' => $pu['name'],
            'has_account' => true,
            'pks_number' => '',
            'pks_status' => ['code' => 'none', 'label' => 'Belum terhubung POP', 'badge' => 'ui-badge-muted', 'days_left' => null, 'period_text' => '-'],
            'cust_count' => (int)($cust_count_by_owner[$uid] ?? 0),
            'bandwidth_fee' => 0.0,
            'pop_paid' => 0.0,
            'end_cust_paid' => $end_cust_paid,
            'omset_counted' => $end_cust_paid,
            'elimination_note' => 'Dihitung dari omset pelanggan mitra (akun tanpa POP)',
            'bhp_due' => round($end_cust_paid * ($bhp_rate / 100.0)),
            'uso_due' => round($end_cust_paid * ($uso_rate / 100.0)),
            'bhp_active' => 1,
            'uso_active' => 1,
            'bhp_rate' => $bhp_rate,
            'uso_rate' => $uso_rate,
        ];
    }

    return [
        'company' => $company_row,
        'year' => $year,
        'month' => $month_clean,
        'period_label' => $period_label,
        'bhp_rate' => $bhp_rate,
        'uso_rate' => $uso_rate,
        'basis' => $basis,
        'basis_label' => $basis === 'billed' ? 'Tagihan terbit (lunas + belum lunas)' : 'Realisasi bayar (kas masuk)',
        'totals' => $totals,
        'monthly' => array_values($monthly),
        'partners' => $partners_compliance,
        'pks_counts' => $pks_counts,
        'subscribers' => [
            'retail' => $retail_count,
            'partner_cust' => $partner_cust_count,
            'total' => $retail_count + $partner_cust_count,
            'by_area' => $area_dist,
            'by_package' => $pkg_dist,
        ],
    ];
}
