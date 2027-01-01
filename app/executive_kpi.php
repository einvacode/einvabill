<?php
/**
 * Executive Financial & KPI Dashboard Engine (v44).
 *
 * Integrates:
 * - Existing `invoices`, `payments`, `customers`, `expenses`, `recurring_expenses`,
 *   `infrastructure_assets`, `cash_accounts`, and `settings`
 * - New `fin_capex_items` (CAPEX modal awal infrastruktur & perizinan)
 * - New `fin_opex_entries` (HPP bandwidth/BHP/USO & OPEX tetap/variabel bulanan)
 * - New `fin_cpe_inventory` (ONT/CPE per pelanggan untuk CAC & depresiasi)
 * - Optional Area / POP & Month / Year filtering
 *
 * All figures follow company scope (`cash_company_scope`), excluding partner internal books.
 */

const EXEC_CAPEX_CATEGORIES = [
    'OLT / Perangkat Core',
    'Kabel Distribusi & FO',
    'Tiang & Material Tiang',
    'ODP / ODC / Spliter',
    'Server / Billing / Router',
    'Perizinan & Legalitas',
    'Instalasi Backbone',
    'Lainnya',
];

const EXEC_OPEX_CATEGORIES = [
    'HPP' => [
        'Bandwidth Upstream / NAP',
        'BHP Telekomunikasi (0.5%)',
        'Kontribusi USO (1.25%)',
        'Interkoneksi / Metro / Transit',
    ],
    'FIXED_OPEX' => [
        'Gaji & SDM',
        'Listrik & PLN',
        'Colocation / Sewa POP',
        'Sewa Kantor / Gudang',
        'Internet Kantor / Operasional',
        'Langganan Software / Cloud',
    ],
    'VARIABLE_OPEX' => [
        'Maintenance & Perbaikan',
        'Pemasaran & Komisi Sales',
        'Material Dropcore & Consumable',
        'Transportasi / BBM Teknisi',
        'Lainnya',
    ],
];

/** Rupiah formatter with optional leading +/- sign. */
function executive_kpi_rp(float $amount, bool $signed = false): string {
    $rounded = round($amount);
    if ($signed) {
        if ($rounded > 0) return '+Rp ' . number_format($rounded, 0, ',', '.');
        if ($rounded < 0) return '-Rp ' . number_format(abs($rounded), 0, ',', '.');
        return 'Rp 0';
    }
    return ($rounded < 0 ? '-Rp ' : 'Rp ') . number_format(abs($rounded), 0, ',', '.');
}

/** Compact Rupiah label for SVG chart axes. */
function executive_kpi_short_rp(float $v): string {
    $neg = $v < 0 ? '-' : '';
    $a = abs($v);
    if ($a >= 1e9) return $neg . str_replace('.', ',', (string)round($a / 1e9, 1)) . ' M';
    if ($a >= 1e6) return $neg . str_replace('.', ',', (string)round($a / 1e6, 1)) . ' jt';
    if ($a >= 1e3) return $neg . round($a / 1e3) . ' rb';
    return $neg . (string)round($a);
}

/** Indonesian month label from YYYY-MM. */
function executive_kpi_month_label(string $ym, bool $short = false): string {
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) return $ym;
    $bulan_short = [1=>'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $bulan_long  = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    $m = (int)substr($ym, 5, 2);
    return $short
        ? ($bulan_short[$m] ?? $m) . ' ' . substr($ym, 2, 2)
        : ($bulan_long[$m] ?? $m) . ' ' . substr($ym, 0, 4);
}

/** Inclusive month span between two Y-m-d dates (at least 1). */
function executive_kpi_months_span(string $from, string $to): int {
    $f = strtotime(substr($from, 0, 7) . '-01');
    $t = strtotime(substr($to, 0, 7) . '-01');
    if (!$f || !$t || $t < $f) return 1;
    $diff = ((int)date('Y', $t) - (int)date('Y', $f)) * 12 + ((int)date('n', $t) - (int)date('n', $f)) + 1;
    return max(1, $diff);
}

/** Percentage delta between current and previous value (null when undefined). */
function executive_kpi_delta(float $cur, float $prev): ?float {
    if (abs($prev) < 0.0001) return null;
    return round(($cur - $prev) / abs($prev) * 100, 1);
}

/** Resolve period preset or custom date range into bounded windows + comparison window. */
function executive_kpi_period_bounds(string $preset, ?string $custom_from = null, ?string $custom_to = null): array {
    $allowed = ['this_month', 'last_month', '3m', '6m', '12m', 'ytd', 'custom'];
    $preset = in_array($preset, $allowed, true) ? $preset : 'this_month';
    $today = date('Y-m-d');
    $trend_months = 6;

    switch ($preset) {
        case 'last_month':
            $from = date('Y-m-01', strtotime('first day of last month'));
            $to   = date('Y-m-t', strtotime('first day of last month'));
            $label = executive_kpi_month_label(substr($from, 0, 7));
            $prev_from = date('Y-m-01', strtotime($from . ' -1 month'));
            $prev_to   = date('Y-m-t', strtotime($from . ' -1 month'));
            break;

        case '3m':
            $from = date('Y-m-01', strtotime('first day of -2 month'));
            $to   = date('Y-m-t');
            $label = '3 Bulan Terakhir (' . executive_kpi_month_label(substr($from, 0, 7), true) . ' – ' . executive_kpi_month_label(substr($to, 0, 7), true) . ')';
            $prev_from = date('Y-m-01', strtotime($from . ' -3 month'));
            $prev_to   = date('Y-m-t', strtotime($from . ' -1 month'));
            break;

        case '6m':
            $from = date('Y-m-01', strtotime('first day of -5 month'));
            $to   = date('Y-m-t');
            $label = '6 Bulan Terakhir';
            $prev_from = date('Y-m-01', strtotime($from . ' -6 month'));
            $prev_to   = date('Y-m-t', strtotime($from . ' -1 month'));
            $trend_months = 6;
            break;

        case '12m':
            $from = date('Y-m-01', strtotime('first day of -11 month'));
            $to   = date('Y-m-t');
            $label = '12 Bulan Terakhir';
            $prev_from = date('Y-m-01', strtotime($from . ' -12 month'));
            $prev_to   = date('Y-m-t', strtotime($from . ' -1 month'));
            $trend_months = 12;
            break;

        case 'ytd':
            $from = date('Y-01-01');
            $to   = $today;
            $label = 'Year-to-Date ' . date('Y');
            $prev_from = date('Y-01-01', strtotime('-1 year'));
            $prev_to   = date('Y-m-d', strtotime($today . ' -1 year'));
            $trend_months = max(6, (int)date('n'));
            break;

        case 'custom':
            $cf = ($custom_from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $custom_from)) ? $custom_from : date('Y-m-01');
            $ct = ($custom_to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $custom_to)) ? $custom_to : date('Y-m-t');
            if ($ct < $cf) { $tmp = $cf; $cf = $ct; $ct = $tmp; }
            $from = $cf;
            $to   = $ct;
            $days = max(1, (int)floor((strtotime($to) - strtotime($from)) / 86400) + 1);
            $prev_to   = date('Y-m-d', strtotime($from . ' -1 day'));
            $prev_from = date('Y-m-d', strtotime($prev_to . ' -' . ($days - 1) . ' days'));
            $label = date('d/m/Y', strtotime($from)) . ' – ' . date('d/m/Y', strtotime($to));
            $trend_months = executive_kpi_months_span($from, $to) > 6 ? 12 : 6;
            break;

        case 'this_month':
        default:
            $preset = 'this_month';
            $from = date('Y-m-01');
            $to   = date('Y-m-t');
            $label = executive_kpi_month_label(substr($from, 0, 7));
            $prev_from = date('Y-m-01', strtotime('first day of last month'));
            $prev_to   = date('Y-m-t', strtotime('first day of last month'));
            break;
    }

    return [
        'preset'       => $preset,
        'label'        => $label,
        'from'         => $from,
        'to'           => $to,
        'months'       => executive_kpi_months_span($from, $to),
        'trend_months' => $trend_months,
        'prev_from'    => $prev_from,
        'prev_to'      => $prev_to,
        'end_ym'       => substr($to, 0, 7),
    ];
}

/** Resolve Month/Year/Period/Area filter from query parameters. */
function executive_kpi_resolve_filter(array $query): array {
    $area = is_scalar($query['area'] ?? null) ? trim((string)$query['area']) : '';
    $has_ym = (isset($query['year']) && is_scalar($query['year']) && $query['year'] !== '') || (isset($query['month']) && is_scalar($query['month']) && $query['month'] !== '');
    $preset_param = is_scalar($query['period'] ?? null) ? trim((string)$query['period']) : '';

    if ($has_ym && !in_array($preset_param, ['3m', '6m', '12m', 'ytd', 'custom', 'last_month'], true)) {
        $year = is_scalar($query['year'] ?? null) ? (int)$query['year'] : (int)date('Y');
        if ($year < 2000 || $year > 2100) $year = (int)date('Y');
        $month_raw = is_scalar($query['month'] ?? null) ? strtolower(trim((string)$query['month'])) : date('m');

        if ($month_raw === 'all') {
            $from = sprintf('%04d-01-01', $year);
            $to   = sprintf('%04d-12-31', $year);
            $period = [
                'preset'       => 'year',
                'label'        => 'Tahun ' . $year,
                'from'         => $from,
                'to'           => $to,
                'months'       => 12,
                'trend_months' => 12,
                'prev_from'    => sprintf('%04d-01-01', $year - 1),
                'prev_to'      => sprintf('%04d-12-31', $year - 1),
                'end_ym'       => sprintf('%04d-12', $year),
            ];
            return ['year' => (string)$year, 'month' => 'all', 'area' => $area, 'period' => $period];
        }

        $m = max(1, min(12, (int)$month_raw));
        $m_str = str_pad((string)$m, 2, '0', STR_PAD_LEFT);
        $from = sprintf('%04d-%02d-01', $year, $m);
        $to   = date('Y-m-t', strtotime($from));
        $prev_from = date('Y-m-01', strtotime($from . ' -1 month'));
        $prev_to   = date('Y-m-t', strtotime($from . ' -1 month'));
        $period = [
            'preset'       => 'month',
            'label'        => executive_kpi_month_label(sprintf('%04d-%02d', $year, $m)),
            'from'         => $from,
            'to'           => $to,
            'months'       => 1,
            'trend_months' => 6,
            'prev_from'    => $prev_from,
            'prev_to'      => $prev_to,
            'end_ym'       => sprintf('%04d-%02d', $year, $m),
        ];
        return ['year' => (string)$year, 'month' => $m_str, 'area' => $area, 'period' => $period];
    }

    $preset = $preset_param !== '' ? $preset_param : 'this_month';
    $period = executive_kpi_period_bounds($preset, $query['from'] ?? null, $query['to'] ?? null);
    return [
        'year'   => substr($period['to'], 0, 4),
        'month'  => in_array($preset, ['ytd', '12m'], true) ? 'all' : substr($period['to'], 5, 2),
        'area'   => $area,
        'period' => $period,
    ];
}

/** Distinct sorted list of Areas / POPs across master areas, customers, CAPEX, OPEX, and CPE. */
function executive_kpi_list_areas(PDO $db, int $tenant_id): array {
    $seen = [];
    $queries = [
        "SELECT name FROM areas WHERE tenant_id = ?",
        "SELECT DISTINCT area FROM customers WHERE tenant_id = ? AND area IS NOT NULL AND TRIM(area) <> ''",
        "SELECT DISTINCT area FROM fin_capex_items WHERE tenant_id = ? AND area IS NOT NULL AND TRIM(area) <> ''",
        "SELECT DISTINCT area FROM fin_opex_entries WHERE tenant_id = ? AND area IS NOT NULL AND TRIM(area) <> ''",
        "SELECT DISTINCT area FROM fin_cpe_inventory WHERE tenant_id = ? AND area IS NOT NULL AND TRIM(area) <> ''",
    ];
    foreach ($queries as $sql) {
        try {
            $st = $db->prepare($sql);
            $st->execute([$tenant_id]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $a) {
                $t = trim((string)$a);
                if ($t !== '') $seen[strtolower($t)] = $t;
            }
        } catch (Exception $e) {}
    }
    natcasesort($seen);
    return array_values($seen);
}

/** Helper to sum a single value safely from SQL. */
function executive_kpi_scalar(PDO $db, string $sql, array $params = []): float {
    try {
        $st = $db->prepare($sql);
        $st->execute($params);
        return (float)($st->fetchColumn() ?: 0);
    } catch (Exception $e) {
        return 0.0;
    }
}

/** Compute monthly straight-line depreciation for a list of dated asset rows as of $as_of_ym. */
function executive_kpi_monthly_dep(array $rows, string $as_of_ym): float {
    $total = 0.0;
    foreach ($rows as $r) {
        $cost = max(0.0, (float)($r['cost'] ?? 0) - (float)($r['salvage'] ?? 0));
        if ($cost <= 0) continue;
        $life = max(1, (int)($r['life_months'] ?? 48));
        $acq = substr(trim((string)($r['acquired'] ?? '')), 0, 7);
        if ($acq !== '' && preg_match('/^\d{4}-\d{2}$/', $acq)) {
            if ($acq > $as_of_ym) continue;
            [$ay, $am] = array_map('intval', explode('-', $acq));
            [$by, $bm] = array_map('intval', explode('-', $as_of_ym));
            $elapsed = ($by - $ay) * 12 + ($bm - $am) + 1;
            if ($elapsed > $life) continue;
        }
        $total += $cost / $life;
    }
    return round($total);
}

/** Main calculation engine for the Executive Financial & KPI Dashboard (v44). */
function executive_kpi_compute(PDO $db, int $tenant_id, array $period, string $area = ''): array {
    $area = trim($area);
    $has_area = ($area !== '');
    $from = $period['from'];
    $to   = $period['to'];
    $from_dt = $from . ' 00:00:00';
    $to_dt   = $to . ' 23:59:59';
    $prev_from = $period['prev_from'];
    $prev_to   = $period['prev_to'];
    $prev_from_dt = $prev_from . ' 00:00:00';
    $prev_to_dt   = $prev_to . ' 23:59:59';
    $months = max(1, (int)$period['months']);
    $trend_months = max(6, min(12, (int)($period['trend_months'] ?? 6)));
    $end_ym = substr($to, 0, 7);

    $sc = cash_company_scope($db, $tenant_id);
    $st_set = $db->prepare("SELECT * FROM settings WHERE tenant_id = ? LIMIT 1");
    $st_set->execute([$tenant_id]);
    $cfg = $st_set->fetch(PDO::FETCH_ASSOC) ?: [];

    $life_years = max(1, (int)($cfg['fin_asset_life_years'] ?? 4));
    $life_months_default = $life_years * 12;
    $tax_rate = max(0.0, (float)($cfg['fin_tax_rate'] ?? 0.5));
    $paid_capital = max(0.0, (float)($cfg['fin_paid_capital'] ?? 0));
    $opening_date = !empty($cfg['fin_opening_date']) ? (string)$cfg['fin_opening_date'] : '1970-01-01';
    $exec_extra_capex = max(0.0, (float)($cfg['exec_extra_capex'] ?? 0));
    $exec_fixed_override = max(0.0, (float)($cfg['exec_fixed_cost_override'] ?? 0));
    $exec_var_pct = max(0.0, min(85.0, (float)($cfg['exec_variable_cost_pct'] ?? 0)));
    $exec_profit_target = max(0.0, (float)($cfg['exec_profit_target'] ?? 0));

    $c_area_sql = $has_area ? " AND c.area = ?" : "";
    $c_area_prm = $has_area ? [$area] : [];
    $t_area_sql = $has_area ? " AND area = ?" : "";
    $t_area_prm = $has_area ? [$area] : [];
    $ext_excl = exclude_external_invoices_sql('i', 'c');

    // --- 1. Cash In (Invoice Payments + New Installation / PSB Fees) ---
    $invoice_cash_in = executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(p.amount), 0) FROM payments p
         JOIN invoices i ON i.id = p.invoice_id
         JOIN customers c ON c.id = i.customer_id
         WHERE p.tenant_id = ? AND p.payment_date BETWEEN ? AND ? {$sc['c']} {$ext_excl} {$c_area_sql}",
        array_merge([$tenant_id, $from_dt, $to_dt], $c_area_prm)
    );
    $prev_invoice_cash_in = executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(p.amount), 0) FROM payments p
         JOIN invoices i ON i.id = p.invoice_id
         JOIN customers c ON c.id = i.customer_id
         WHERE p.tenant_id = ? AND p.payment_date BETWEEN ? AND ? {$sc['c']} {$ext_excl} {$c_area_sql}",
        array_merge([$tenant_id, $prev_from_dt, $prev_to_dt], $c_area_prm)
    );

    $psb_fees_in = executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(COALESCE(c.installation_fee, 0)), 0) FROM customers c
         WHERE c.tenant_id = ? AND c.type = 'customer' AND c.registration_date BETWEEN ? AND ? {$sc['c']} {$c_area_sql}",
        array_merge([$tenant_id, $from, $to], $c_area_prm)
    );
    $prev_psb_fees_in = executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(COALESCE(c.installation_fee, 0)), 0) FROM customers c
         WHERE c.tenant_id = ? AND c.type = 'customer' AND c.registration_date BETWEEN ? AND ? {$sc['c']} {$c_area_sql}",
        array_merge([$tenant_id, $prev_from, $prev_to], $c_area_prm)
    );

    $revenue = $invoice_cash_in + $psb_fees_in;
    $prev_revenue = $prev_invoice_cash_in + $prev_psb_fees_in;

    // Revenue breakdown lines (invoice eksternal selalu dikecualikan)
    $st_rev = $db->prepare(
        "SELECT CASE
            WHEN c.type = 'partner' THEN 'Tagihan kolektif mitra (POP)'
            ELSE 'Langganan pelanggan'
         END AS jenis, COALESCE(SUM(p.amount), 0) AS total
         FROM payments p JOIN invoices i ON p.invoice_id = i.id JOIN customers c ON i.customer_id = c.id
         WHERE p.tenant_id = ? AND p.payment_date BETWEEN ? AND ? {$sc['c']} {$ext_excl} {$c_area_sql}
         GROUP BY jenis ORDER BY total DESC"
    );
    $st_rev->execute(array_merge([$tenant_id, $from_dt, $to_dt], $c_area_prm));
    $revenue_lines = $st_rev->fetchAll(PDO::FETCH_ASSOC);
    if ($psb_fees_in > 0) {
        $revenue_lines[] = ['jenis' => 'Biaya pasang baru (PSB)', 'total' => $psb_fees_in];
    }

    // --- 2. Cash Out (fin_opex_entries + legacy expenses table) ---
    $opex_entries_hpp = 0.0;
    $opex_entries_fixed = 0.0;
    $opex_entries_var = 0.0;
    $manual_bhp = 0.0;
    $manual_uso = 0.0;
    $bandwidth_cost = 0.0;
    $opex_cat_map = [];

    try {
        $st_oe = $db->prepare(
            "SELECT cost_group, COALESCE(NULLIF(TRIM(category),''),'Lainnya') AS cat, SUM(amount) AS total
             FROM fin_opex_entries
             WHERE tenant_id = ? AND entry_date BETWEEN ? AND ? {$t_area_sql}
             GROUP BY cost_group, cat"
        );
        $st_oe->execute(array_merge([$tenant_id, $from, $to], $t_area_prm));
        foreach ($st_oe->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $amt = (float)$r['total'];
            $grp = strtoupper((string)$r['cost_group']);
            $cat = (string)$r['cat'];
            if ($grp === 'HPP') $opex_entries_hpp += $amt;
            elseif ($grp === 'VARIABLE_OPEX') $opex_entries_var += $amt;
            else $opex_entries_fixed += $amt;

            if (stripos($cat, 'BHP') !== false) $manual_bhp += $amt;
            if (stripos($cat, 'USO') !== false) $manual_uso += $amt;
            if (stripos($cat, 'Bandwidth') !== false || stripos($cat, 'Upstream') !== false || stripos($cat, 'NAP') !== false) {
                $bandwidth_cost += $amt;
            }
            $opex_cat_map[$cat] = ($opex_cat_map[$cat] ?? 0.0) + $amt;
        }
    } catch (Exception $e) {}

    $opex_entries_total = $opex_entries_hpp + $opex_entries_fixed + $opex_entries_var;

    $prev_opex_entries_total = executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(amount), 0) FROM fin_opex_entries WHERE tenant_id = ? AND entry_date BETWEEN ? AND ? {$t_area_sql}",
        array_merge([$tenant_id, $prev_from, $prev_to], $t_area_prm)
    );

    // Existing `expenses` table (company-wide; included when no area filter is active)
    $legacy_expenses = 0.0;
    $prev_legacy_expenses = 0.0;
    if (!$has_area) {
        $st_ex = $db->prepare(
            "SELECT COALESCE(NULLIF(TRIM(e.category),''),'Lain-lain') AS cat, COALESCE(SUM(e.amount), 0) AS total
             FROM expenses e WHERE e.tenant_id = ? AND e.date BETWEEN ? AND ? {$sc['e']}
             GROUP BY cat"
        );
        $st_ex->execute([$tenant_id, $from, $to]);
        foreach ($st_ex->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $amt = (float)$r['total'];
            $cat = (string)$r['cat'];
            $legacy_expenses += $amt;
            $opex_cat_map[$cat] = ($opex_cat_map[$cat] ?? 0.0) + $amt;
        }
        $prev_legacy_expenses = executive_kpi_scalar(
            $db,
            "SELECT COALESCE(SUM(e.amount), 0) FROM expenses e WHERE e.tenant_id = ? AND e.date BETWEEN ? AND ? {$sc['e']}",
            [$tenant_id, $prev_from, $prev_to]
        );
    }

    arsort($opex_cat_map);
    $expense_lines = [];
    foreach ($opex_cat_map as $cat => $tot) {
        $expense_lines[] = ['kategori' => $cat, 'total' => $tot];
    }

    $cash_out = $opex_entries_total + $legacy_expenses;
    $prev_cash_out = $prev_opex_entries_total + $prev_legacy_expenses;
    $net_operating_cash_flow = $revenue - $cash_out;
    $cashflow_status = $net_operating_cash_flow > 0 ? 'surplus' : ($net_operating_cash_flow < 0 ? 'deficit' : 'flat');

    // --- 3. BHP 0.5%, USO 1.25%, Gross Margin & Depreciation ---
    $has_manual_bhp = ($manual_bhp > 0);
    $has_manual_uso = ($manual_uso > 0);
    $bhp_amount = $has_manual_bhp ? $manual_bhp : round($revenue * 0.005);
    $uso_amount = $has_manual_uso ? $manual_uso : round($revenue * 0.0125);
    $auto_bhp_uso = ($has_manual_bhp ? 0.0 : $bhp_amount) + ($has_manual_uso ? 0.0 : $uso_amount);

    $hpp_total = $opex_entries_hpp + $auto_bhp_uso;
    $non_hpp_opex = $opex_entries_fixed + $opex_entries_var + $legacy_expenses;
    $gross_profit = $revenue - $hpp_total;
    $gross_margin_pct = $revenue > 0 ? round($gross_profit / $revenue * 100, 1) : 0.0;

    // CAPEX & Depreciation: fin_capex_items + infrastructure_assets + fin_cpe_inventory
    $capex_items_rows = [];
    $capex_items_total = 0.0;
    try {
        $st_cx = $db->prepare("SELECT amount AS cost, salvage_value AS salvage, useful_life_months AS life_months, purchase_date AS acquired FROM fin_capex_items WHERE tenant_id = ? {$t_area_sql}");
        $st_cx->execute(array_merge([$tenant_id], $t_area_prm));
        $capex_items_rows = $st_cx->fetchAll(PDO::FETCH_ASSOC);
        foreach ($capex_items_rows as $r) $capex_items_total += (float)$r['cost'];
    } catch (Exception $e) {}

    $infra_rows = [];
    $infra_assets_total = 0.0;
    if (!$has_area) {
        $st_inf = $db->prepare("SELECT price AS cost, 0 AS salvage, ? AS life_months, COALESCE(NULLIF(installation_date,''), substr(created_at,1,10)) AS acquired FROM infrastructure_assets WHERE tenant_id = ? AND price > 0 AND status <> 'Sold'");
        $st_inf->execute([$life_months_default, $tenant_id]);
        $infra_rows = $st_inf->fetchAll(PDO::FETCH_ASSOC);
        foreach ($infra_rows as $r) $infra_assets_total += (float)$r['cost'];
    }

    $cpe_rows = [];
    $cpe_assets_total = 0.0;
    $cpe_stock = 0; $cpe_installed = 0; $cpe_broken = 0; $cpe_pulled = 0;
    $cac_sum = 0.0; $cac_cnt = 0;
    try {
        $st_cpe = $db->prepare("SELECT status, unit_cost, install_material_cost, useful_life_months, COALESCE(NULLIF(installed_date,''), purchase_date) AS acquired FROM fin_cpe_inventory WHERE tenant_id = ? {$t_area_sql}");
        $st_cpe->execute(array_merge([$tenant_id], $t_area_prm));
        foreach ($st_cpe->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $unit_total = max(0.0, (float)$r['unit_cost']) + max(0.0, (float)$r['install_material_cost']);
            $stt = (string)$r['status'];
            if ($stt === 'Terpasang') {
                $cpe_installed++;
                $cac_sum += $unit_total;
                $cac_cnt++;
            } elseif ($stt === 'Stok') $cpe_stock++;
            elseif ($stt === 'Rusak') $cpe_broken++;
            else $cpe_pulled++;

            if ($stt !== 'Rusak') {
                $cpe_assets_total += $unit_total;
                $cpe_rows[] = [
                    'cost' => $unit_total,
                    'salvage' => 0,
                    'life_months' => max(1, (int)($r['useful_life_months'] ?: 36)),
                    'acquired' => $r['acquired'],
                ];
            }
        }
    } catch (Exception $e) {}

    $cac_avg = $cac_cnt > 0 ? round($cac_sum / $cac_cnt) : 0.0;
    $dep_capex_monthly = executive_kpi_monthly_dep(array_merge($capex_items_rows, $infra_rows), $end_ym);
    $dep_cpe_monthly   = executive_kpi_monthly_dep($cpe_rows, $end_ym);
    $monthly_depreciation = $dep_capex_monthly + $dep_cpe_monthly;
    $depreciation_period = round($monthly_depreciation * $months);

    $ebitda = $revenue - ($cash_out + $auto_bhp_uso);
    $ebitda_margin_pct = $revenue > 0 ? round($ebitda / $revenue * 100, 1) : 0.0;
    $operating_profit = $ebitda - $depreciation_period;
    $tax = round($revenue * ($tax_rate / 100.0));
    $net_profit = $operating_profit - $tax;
    $net_margin_pct = $revenue > 0 ? round($net_profit / $revenue * 100, 1) : 0.0;
    $expense_ratio_pct = $revenue > 0 ? round($cash_out / $revenue * 100, 1) : ($cash_out > 0 ? 100.0 : 0.0);

    $prev_net_profit = ($prev_revenue - $prev_cash_out) - $depreciation_period - round($prev_revenue * ($tax_rate / 100.0));
    $profit_status = $net_profit > 0 ? 'profit' : ($net_profit < 0 ? 'loss' : 'breakeven');
    $profit_label  = $profit_status === 'profit' ? 'UNTUNG' : ($profit_status === 'loss' ? 'RUGI' : 'IMPAS');

    // --- 4. Unit Economics ISP: Active Subs, ARPU, PSB, Churn, Net Growth ---
    $st_cust = $db->prepare(
        "SELECT COUNT(*) AS n, COALESCE(SUM(monthly_fee), 0) AS mrr
         FROM customers c
         WHERE c.tenant_id = ? AND c.type = 'customer'
           AND COALESCE(c.service_status, 'Aktif') <> 'Putus' {$sc['c']} {$c_area_sql}"
    );
    $st_cust->execute(array_merge([$tenant_id], $c_area_prm));
    $cust_row = $st_cust->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'mrr' => 0];
    $active_customers = (int)$cust_row['n'];
    $mrr_retail = (float)$cust_row['mrr'];

    $st_pop = $db->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(monthly_fee), 0) AS mrr FROM customers c WHERE c.tenant_id = ? AND c.type = 'partner' {$c_area_sql}");
    $st_pop->execute(array_merge([$tenant_id], $c_area_prm));
    $pop_row = $st_pop->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'mrr' => 0];
    $active_partners = (int)$pop_row['n'];
    $mrr_partner = (float)$pop_row['mrr'];

    $total_mrr = $mrr_retail + $mrr_partner;
    $arpu = $active_customers > 0 ? round($mrr_retail / $active_customers) : 0.0;

    $psb_count = (int)executive_kpi_scalar(
        $db,
        "SELECT COUNT(*) FROM customers c WHERE c.tenant_id = ? AND c.type = 'customer' AND c.registration_date BETWEEN ? AND ? {$sc['c']} {$c_area_sql}",
        array_merge([$tenant_id, $from, $to], $c_area_prm)
    );
    $churn_count = (int)executive_kpi_scalar(
        $db,
        "SELECT COUNT(*) FROM customers c WHERE c.tenant_id = ? AND c.type = 'customer' AND c.service_status = 'Putus' AND c.churn_date BETWEEN ? AND ? {$sc['c']} {$c_area_sql}",
        array_merge([$tenant_id, $from, $to], $c_area_prm)
    );
    $net_sub_growth = $psb_count - $churn_count;
    $starting_subs = max(0, $active_customers - $psb_count + $churn_count);
    $churn_rate_pct = $starting_subs > 0 ? round($churn_count / $starting_subs * 100, 2) : 0.0;
    $ltv_estimate = $churn_rate_pct > 0 ? round($arpu / ($churn_rate_pct / 100.0)) : round($arpu * 24);
    $ltv_cac_ratio = $cac_avg > 0 ? round($ltv_estimate / $cac_avg, 1) : null;

    // --- 5. BEP Pelanggan Bulanan: Total Fixed OPEX / (ARPU - Biaya Variabel per Pelanggan) ---
    $recurring_monthly = 0.0;
    if (!$has_area) {
        $recurring_monthly = executive_kpi_scalar($db, "SELECT COALESCE(SUM(amount), 0) FROM recurring_expenses WHERE tenant_id = ? AND is_active = 1", [$tenant_id]);
    }

    if ($exec_fixed_override > 0) {
        $fixed_opex_monthly = $exec_fixed_override;
        $fixed_cost_source = 'Override manual parameter BEP';
    } elseif ($opex_entries_fixed > 0) {
        $fixed_opex_monthly = ($opex_entries_fixed / $months) + $monthly_depreciation;
        $fixed_cost_source = 'OPEX Tetap tercatat + depresiasi aset & CPE/bln';
    } elseif ($recurring_monthly > 0) {
        $fixed_opex_monthly = $recurring_monthly + $monthly_depreciation;
        $fixed_cost_source = 'Biaya berulang aktif + depresiasi aset & CPE/bln';
    } else {
        $fixed_opex_monthly = ($legacy_expenses / $months) + $monthly_depreciation;
        $fixed_cost_source = 'Rata-rata pengeluaran periode + depresiasi/bln';
    }

    $variable_pct = min(90.0, max(0.0, $tax_rate + $exec_var_pct));
    $recorded_var_monthly = ($hpp_total + $opex_entries_var) / $months;
    $extra_var_monthly = ($revenue / $months) * ($exec_var_pct / 100.0);
    $total_var_monthly = $recorded_var_monthly + $extra_var_monthly;

    if ($active_customers > 0 && $total_var_monthly > 0) {
        $var_cost_per_customer = round($total_var_monthly / $active_customers);
    } elseif ($arpu > 0) {
        $var_cost_per_customer = round($arpu * ($variable_pct / 100.0));
    } else {
        $var_cost_per_customer = 0.0;
    }

    $cm_per_customer = $arpu - $var_cost_per_customer;
    $negative_cm_warning = ($arpu > 0 && $cm_per_customer <= 0);
    $bep_customers = ($fixed_opex_monthly > 0 && $cm_per_customer > 0)
        ? (int)ceil($fixed_opex_monthly / $cm_per_customer)
        : 0;

    $cm_ratio = ($arpu > 0 && $cm_per_customer > 0)
        ? max(0.05, $cm_per_customer / $arpu)
        : max(0.10, 1.0 - ($variable_pct / 100.0));
    $bep_monthly_rp = $bep_customers > 0
        ? ($bep_customers * $arpu)
        : ($fixed_opex_monthly > 0 ? round($fixed_opex_monthly / $cm_ratio) : 0.0);

    $avg_monthly_revenue = $revenue / $months;
    $bep_progress_pct = $bep_monthly_rp > 0
        ? round($avg_monthly_revenue / $bep_monthly_rp * 100, 1)
        : ($avg_monthly_revenue > 0 ? 100.0 : 0.0);
    $bep_gap_rp = max(0.0, $bep_monthly_rp - $avg_monthly_revenue);
    $bep_surplus_rp = max(0.0, $avg_monthly_revenue - $bep_monthly_rp);
    $customers_needed = $bep_customers > 0 ? max(0, $bep_customers - $active_customers) : 0;
    $margin_of_safety_pct = ($avg_monthly_revenue > 0 && $bep_monthly_rp > 0)
        ? round(($avg_monthly_revenue - $bep_monthly_rp) / $avg_monthly_revenue * 100, 1)
        : 0.0;
    $is_operating_bep = $bep_monthly_rp > 0 ? ($avg_monthly_revenue >= $bep_monthly_rp) : ($avg_monthly_revenue > 0);

    // --- 6. CAPEX Recovery Progress (%) = (Akumulasi Net Cash Flow ÷ Total CAPEX) × 100% ---
    $base_capex_items = $capex_items_total + $infra_assets_total + $cpe_assets_total;
    $total_capex = max($base_capex_items, ($has_area ? 0.0 : $paid_capital)) + ($has_area ? 0.0 : $exec_extra_capex);

    $open_dt = $opening_date . ' 00:00:00';
    $cum_inv_in = executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN invoices i ON i.id = p.invoice_id JOIN customers c ON c.id = i.customer_id
         WHERE p.tenant_id = ? AND p.payment_date >= ? AND p.payment_date <= ? {$sc['c']} {$ext_excl} {$c_area_sql}",
        array_merge([$tenant_id, $open_dt, $to_dt], $c_area_prm)
    );
    $cum_psb_in = executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(COALESCE(c.installation_fee, 0)), 0) FROM customers c
         WHERE c.tenant_id = ? AND c.type = 'customer' AND c.registration_date >= ? AND c.registration_date <= ? {$sc['c']} {$c_area_sql}",
        array_merge([$tenant_id, $opening_date, $to], $c_area_prm)
    );
    $cum_opex_entries_out = executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(amount), 0) FROM fin_opex_entries WHERE tenant_id = ? AND entry_date >= ? AND entry_date <= ? {$t_area_sql}",
        array_merge([$tenant_id, $opening_date, $to], $t_area_prm)
    );
    $cum_legacy_out = $has_area ? 0.0 : executive_kpi_scalar(
        $db,
        "SELECT COALESCE(SUM(e.amount), 0) FROM expenses e WHERE e.tenant_id = ? AND e.date >= ? AND e.date <= ? {$sc['e']}",
        [$tenant_id, $opening_date, $to]
    );

    $cum_cash_in = $cum_inv_in + $cum_psb_in;
    $cum_cash_out = $cum_opex_entries_out + $cum_legacy_out;
    $cum_net_cash_flow = $cum_cash_in - $cum_cash_out;
    $capex_recovered = $total_capex > 0 ? max(0.0, min($total_capex, $cum_net_cash_flow)) : 0.0;
    $capex_remaining = $total_capex > 0 ? max(0.0, $total_capex - $cum_net_cash_flow) : 0.0;
    $capex_progress_pct = $total_capex > 0 ? round(($cum_net_cash_flow / $total_capex) * 100, 1) : 0.0;
    $is_capex_bep = ($total_capex > 0 && $cum_net_cash_flow >= $total_capex);
    $roi_pct = $total_capex > 0 ? round($cum_net_cash_flow / $total_capex * 100, 1) : null;

    $avg_monthly_net_cash = $net_operating_cash_flow / $months;
    $payback_months_left = null;
    $payback_eta_label = null;
    if ($total_capex > 0) {
        if ($is_capex_bep) {
            $payback_months_left = 0;
            $payback_eta_label = 'Sudah Tercapai';
        } elseif ($avg_monthly_net_cash > 0) {
            $payback_months_left = (int)ceil($capex_remaining / $avg_monthly_net_cash);
            $payback_eta_label = executive_kpi_month_label(date('Y-m', strtotime("+{$payback_months_left} months")), true);
        }
    }

    // --- 7. MRR vs Realized Cash, Collection Rate & Aging Receivables (1-7, 8-30, >30 hari) ---
    $st_bill = $db->prepare(
        "SELECT
            COALESCE(SUM(i.amount - COALESCE(i.discount, 0)), 0) AS billed,
            COALESCE(SUM(CASE
                WHEN i.status = 'Lunas' THEN i.amount - COALESCE(i.discount, 0)
                ELSE COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)
            END), 0) AS paid,
            COUNT(i.id) AS billed_n,
            COALESCE(SUM(CASE WHEN i.status = 'Lunas' THEN 1 ELSE 0 END), 0) AS paid_n
         FROM invoices i JOIN customers c ON c.id = i.customer_id
         WHERE i.tenant_id = ? AND i.due_date BETWEEN ? AND ? {$sc['c']} {$ext_excl} {$c_area_sql}"
    );
    $st_bill->execute(array_merge([$tenant_id, $from, $to], $c_area_prm));
    $bill_row = $st_bill->fetch(PDO::FETCH_ASSOC) ?: ['billed' => 0, 'paid' => 0, 'billed_n' => 0, 'paid_n' => 0];
    $billed_total = (float)$bill_row['billed'];
    $realized_cash = (float)$bill_row['paid'];
    $collection_rate_pct = $billed_total > 0 ? round($realized_cash / $billed_total * 100, 1) : null;

    // Aging Receivables per customer (unpaid invoices)
    $st_debt = $db->prepare(
        "SELECT
            c.id AS customer_id,
            c.customer_code,
            c.name,
            c.area,
            c.package_name,
            c.contact,
            i.id AS invoice_id,
            i.due_date,
            CAST(julianday('now') - julianday(i.due_date) AS INTEGER) AS days_overdue,
            MAX(0, (i.amount - COALESCE(i.discount, 0)) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id), 0)) AS remaining
         FROM invoices i
         JOIN customers c ON c.id = i.customer_id
         WHERE i.tenant_id = ? AND i.status <> 'Lunas' {$sc['c']} {$ext_excl} {$c_area_sql}
         ORDER BY i.due_date ASC"
    );
    $st_debt->execute(array_merge([$tenant_id], $c_area_prm));
    $ar_rows = $st_debt->fetchAll(PDO::FETCH_ASSOC);

    $bucket_1_7 = 0.0; $cnt_1_7 = 0;
    $bucket_8_30 = 0.0; $cnt_8_30 = 0;
    $bucket_over_30 = 0.0; $cnt_over_30 = 0;
    $not_due_yet = 0.0; $cnt_not_due = 0;
    $ar_total = 0.0; $ar_count = 0;
    $debtors = [];

    foreach ($ar_rows as $r) {
        $rem = (float)$r['remaining'];
        if ($rem <= 0) continue;
        $days = (int)$r['days_overdue'];
        $ar_total += $rem;
        $ar_count++;
        if ($days <= 0) {
            $not_due_yet += $rem;
            $cnt_not_due++;
            $bucket_key = 'not_due';
            $bucket_label = 'Belum Jatuh Tempo';
        } elseif ($days <= 7) {
            $bucket_1_7 += $rem;
            $cnt_1_7++;
            $bucket_key = '1_7';
            $bucket_label = '1–7 Hari';
        } elseif ($days <= 30) {
            $bucket_8_30 += $rem;
            $cnt_8_30++;
            $bucket_key = '8_30';
            $bucket_label = '8–30 Hari';
        } else {
            $bucket_over_30 += $rem;
            $cnt_over_30++;
            $bucket_key = 'over_30';
            $bucket_label = '> 30 Hari';
        }
        $debtors[] = [
            'customer_id'   => (int)$r['customer_id'],
            'customer_code' => (string)($r['customer_code'] ?: ('#' . $r['customer_id'])),
            'name'          => (string)$r['name'],
            'area'          => (string)($r['area'] ?: '-'),
            'package_name'  => (string)($r['package_name'] ?: '-'),
            'contact'       => (string)($r['contact'] ?: '-'),
            'invoice_id'    => (int)$r['invoice_id'],
            'due_date'      => (string)$r['due_date'],
            'days_overdue'  => max(0, $days),
            'bucket'        => $bucket_key,
            'bucket_label'  => $bucket_label,
            'remaining'     => $rem,
        ];
    }
    usort($debtors, fn($a, $b) => $b['days_overdue'] <=> $a['days_overdue']);
    $debtors = array_slice($debtors, 0, 60);

    // Live cash accounts balance
    $accounts = function_exists('cash_accounts_with_balances') ? cash_accounts_with_balances($db, $tenant_id) : [];
    $active_accounts = array_values(array_filter($accounts, fn($a) => !empty($a['is_active'])));
    $total_cash = array_sum(array_column($active_accounts, 'balance'));
    $avg_monthly_burn = $cash_out / $months;
    $runway_months = $avg_monthly_burn > 0 ? round(max(0.0, $total_cash) / $avg_monthly_burn, 1) : null;

    // --- 8. Area-Aware Monthly Trend Series ---
    $yms = [];
    for ($k = $trend_months - 1; $k >= 0; $k--) {
        $yms[] = date('Y-m', strtotime($end_ym . '-01 -' . $k . ' month'));
    }
    $s_from = $yms[0] . '-01';
    $s_to   = date('Y-m-t', strtotime($end_ym . '-01'));
    $s_from_dt = $s_from . ' 00:00:00';
    $s_to_dt   = $s_to . ' 23:59:59';

    $fetch_ym_map = function (string $sql, array $params) use ($db): array {
        try {
            $st = $db->prepare($sql);
            $st->execute($params);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string)$r['ym']] = $r;
            }
            return $out;
        } catch (Exception $e) { return []; }
    };

    $m_pay = $fetch_ym_map(
        "SELECT substr(p.payment_date,1,7) AS ym, COALESCE(SUM(p.amount),0) AS v
         FROM payments p JOIN invoices i ON i.id = p.invoice_id JOIN customers c ON c.id = i.customer_id
         WHERE p.tenant_id = ? AND p.payment_date BETWEEN ? AND ? {$sc['c']} {$ext_excl} {$c_area_sql} GROUP BY ym",
        array_merge([$tenant_id, $s_from_dt, $s_to_dt], $c_area_prm)
    );
    $m_psb = $fetch_ym_map(
        "SELECT substr(c.registration_date,1,7) AS ym, COALESCE(SUM(COALESCE(c.installation_fee,0)),0) AS v
         FROM customers c WHERE c.tenant_id = ? AND c.type = 'customer' AND c.registration_date BETWEEN ? AND ? {$sc['c']} {$c_area_sql} GROUP BY ym",
        array_merge([$tenant_id, $s_from, $s_to], $c_area_prm)
    );
    $m_opex = $fetch_ym_map(
        "SELECT substr(entry_date,1,7) AS ym, COALESCE(SUM(amount),0) AS v
         FROM fin_opex_entries WHERE tenant_id = ? AND entry_date BETWEEN ? AND ? {$t_area_sql} GROUP BY ym",
        array_merge([$tenant_id, $s_from, $s_to], $t_area_prm)
    );
    $m_leg = $has_area ? [] : $fetch_ym_map(
        "SELECT substr(e.date,1,7) AS ym, COALESCE(SUM(e.amount),0) AS v
         FROM expenses e WHERE e.tenant_id = ? AND e.date BETWEEN ? AND ? {$sc['e']} GROUP BY ym",
        [$tenant_id, $s_from, $s_to]
    );
    $m_bill = $fetch_ym_map(
        "SELECT substr(i.due_date,1,7) AS ym,
                COALESCE(SUM(i.amount - COALESCE(i.discount,0)),0) AS billed,
                COALESCE(SUM(CASE WHEN i.status='Lunas' THEN i.amount - COALESCE(i.discount,0) ELSE COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id=i.id),0) END),0) AS paid
         FROM invoices i JOIN customers c ON c.id = i.customer_id
         WHERE i.tenant_id = ? AND i.due_date BETWEEN ? AND ? {$sc['c']} {$ext_excl} {$c_area_sql} GROUP BY ym",
        array_merge([$tenant_id, $s_from, $s_to], $c_area_prm)
    );

    $series = [];
    foreach ($yms as $ym) {
        $cin = (float)($m_pay[$ym]['v'] ?? 0) + (float)($m_psb[$ym]['v'] ?? 0);
        $cout = (float)($m_opex[$ym]['v'] ?? 0) + (float)($m_leg[$ym]['v'] ?? 0);
        $net_cf = $cin - $cout;
        $est_tax = round($cin * ($tax_rate / 100.0));
        $est_net = $net_cf - $monthly_depreciation - $est_tax;
        $b_row = $m_bill[$ym] ?? ['billed' => 0, 'paid' => 0];
        $rate = (float)$b_row['billed'] > 0 ? round((float)$b_row['paid'] / (float)$b_row['billed'] * 100, 1) : null;
        $series[] = [
            'ym'            => $ym,
            'label'         => executive_kpi_month_label($ym, true),
            'label_long'    => executive_kpi_month_label($ym, false),
            'revenue'       => $cin,
            'expenses'      => $cout,
            'net_cash_flow' => $net_cf,
            'depreciation'  => $monthly_depreciation,
            'est_tax'       => $est_tax,
            'net_profit'    => $est_net,
            'rate'          => $rate,
            'bep_reached'   => $bep_monthly_rp > 0 ? ($cin >= $bep_monthly_rp) : ($cin > 0),
            'running_cash'  => 0.0,
        ];
    }
    $cursor_cash = $total_cash;
    for ($i = count($series) - 1; $i >= 0; $i--) {
        $series[$i]['running_cash'] = $cursor_cash;
        $cursor_cash -= $series[$i]['net_cash_flow'];
    }

    $target_period = $exec_profit_target * $months;
    $target_progress_pct = $target_period > 0 ? round($net_profit / $target_period * 100, 1) : null;

    return [
        'area'   => $area,
        'period' => $period,
        'params' => [
            'exec_extra_capex'         => $exec_extra_capex,
            'exec_fixed_cost_override' => $exec_fixed_override,
            'exec_variable_cost_pct'   => $exec_var_pct,
            'exec_profit_target'       => $exec_profit_target,
            'fin_tax_rate'             => $tax_rate,
            'fin_asset_life_years'     => $life_years,
            'fin_paid_capital'         => $paid_capital,
            'fin_opening_date'         => !empty($cfg['fin_opening_date']) ? (string)$cfg['fin_opening_date'] : null,
        ],
        'profit' => [
            'status'             => $profit_status,
            'label'              => $profit_label,
            'revenue'            => $revenue,
            'invoice_cash_in'    => $invoice_cash_in,
            'psb_fees_in'        => $psb_fees_in,
            'revenue_lines'      => $revenue_lines,
            'expenses'           => $cash_out,
            'opex_entries_total' => $opex_entries_total,
            'opex_entries_hpp'   => $opex_entries_hpp,
            'opex_entries_fixed' => $opex_entries_fixed,
            'opex_entries_var'   => $opex_entries_var,
            'legacy_expenses'    => $legacy_expenses,
            'expense_lines'      => $expense_lines,
            'bandwidth_cost'     => $bandwidth_cost,
            'bhp_amount'         => $bhp_amount,
            'uso_amount'         => $uso_amount,
            'bhp_uso_is_auto'    => (!$has_manual_bhp || !$has_manual_uso),
            'hpp_total'          => $hpp_total,
            'gross_profit'       => $gross_profit,
            'gross_margin_pct'   => $gross_margin_pct,
            'ebitda'             => $ebitda,
            'ebitda_margin_pct'  => $ebitda_margin_pct,
            'dep_capex_monthly'  => $dep_capex_monthly,
            'dep_cpe_monthly'    => $dep_cpe_monthly,
            'depreciation'       => $depreciation_period,
            'operating_profit'   => $operating_profit,
            'tax'                => $tax,
            'net_profit'         => $net_profit,
            'net_margin_pct'     => $net_margin_pct,
            'expense_ratio_pct'  => $expense_ratio_pct,
            'prev_revenue'       => $prev_revenue,
            'prev_expenses'      => $prev_cash_out,
            'prev_net_profit'    => $prev_net_profit,
            'delta_revenue'      => executive_kpi_delta($revenue, $prev_revenue),
            'delta_expenses'     => executive_kpi_delta($cash_out, $prev_cash_out),
            'delta_net_profit'   => executive_kpi_delta($net_profit, $prev_net_profit),
            'target_period'      => $target_period,
            'target_progress'    => $target_progress_pct,
        ],
        'bep' => [
            'is_operating_bep'        => $is_operating_bep,
            'monthly_fixed_cost'      => $fixed_opex_monthly,
            'fixed_cost_source'       => $fixed_cost_source,
            'recurring_monthly'       => $recurring_monthly,
            'monthly_depreciation'    => $monthly_depreciation,
            'variable_pct'            => $variable_pct,
            'var_cost_per_customer'   => $var_cost_per_customer,
            'cm_per_customer'         => $cm_per_customer,
            'negative_cm_warning'     => $negative_cm_warning,
            'cm_ratio_pct'            => round($cm_ratio * 100, 1),
            'bep_monthly_rp'          => $bep_monthly_rp,
            'bep_customers'           => $bep_customers,
            'avg_monthly_revenue'     => $avg_monthly_revenue,
            'progress_pct'            => $bep_progress_pct,
            'gap_rp'                  => $bep_gap_rp,
            'surplus_rp'              => $bep_surplus_rp,
            'customers_needed'        => $customers_needed,
            'margin_of_safety_pct'    => $margin_of_safety_pct,
            // CAPEX Recovery
            'capex_items_total'       => $capex_items_total,
            'infra_assets_total'      => $infra_assets_total,
            'cpe_assets_total'        => $cpe_assets_total,
            'total_capex'             => $total_capex,
            'cum_cash_in'             => $cum_cash_in,
            'cum_cash_out'            => $cum_cash_out,
            'cum_net_profit'          => $cum_net_cash_flow,
            'capex_recovered'         => $capex_recovered,
            'capex_remaining'         => $capex_remaining,
            'capex_progress_pct'      => $capex_progress_pct,
            'is_capex_bep'            => $is_capex_bep,
            'roi_pct'                 => $roi_pct,
            'payback_months_left'     => $payback_months_left,
            'payback_eta_label'       => $payback_eta_label,
        ],
        'unit' => [
            'active_customers'      => $active_customers,
            'active_partners'       => $active_partners,
            'mrr_retail'            => $mrr_retail,
            'mrr_partner'           => $mrr_partner,
            'total_mrr'             => $total_mrr,
            'arpu'                  => $arpu,
            'psb_count'             => $psb_count,
            'churn_count'           => $churn_count,
            'net_subscriber_growth' => $net_sub_growth,
            'churn_rate_pct'        => $churn_rate_pct,
            'cac_avg'               => $cac_avg,
            'ltv_estimate'          => $ltv_estimate,
            'ltv_cac_ratio'         => $ltv_cac_ratio,
            'cpe_installed'         => $cpe_installed,
            'cpe_stock'             => $cpe_stock,
            'cpe_broken'            => $cpe_broken,
            'cpe_pulled'            => $cpe_pulled,
        ],
        'cashflow' => [
            'status'              => $cashflow_status,
            'cash_in'             => $revenue,
            'invoice_cash_in'     => $invoice_cash_in,
            'psb_fees_in'         => $psb_fees_in,
            'cash_out'            => $cash_out,
            'net_cash_flow'       => $net_operating_cash_flow,
            'total_cash'          => $total_cash,
            'active_accounts'     => $active_accounts,
            'avg_monthly_burn'    => $avg_monthly_burn,
            'runway_months'       => $runway_months,
            'billed_total'        => $billed_total,
            'realized_cash'       => $realized_cash,
            'collection_rate_pct' => $collection_rate_pct,
            'ar_total'            => $ar_total,
            'ar_count'            => $ar_count,
            'ar_not_due'          => $not_due_yet,
            'ar_not_due_n'        => $cnt_not_due,
            'bucket_1_7'          => $bucket_1_7,
            'cnt_1_7'             => $cnt_1_7,
            'bucket_8_30'         => $bucket_8_30,
            'cnt_8_30'            => $cnt_8_30,
            'bucket_over_30'      => $bucket_over_30,
            'cnt_over_30'         => $cnt_over_30,
            'debtors'             => $debtors,
        ],
        'series' => $series,
    ];
}

/** Inline SVG Chart 1: Cash In vs Cash Out grouped bars with horizontal BEP threshold line. */
function executive_kpi_bep_svg(array $series, float $bep_line): string {
    $w = 680; $h = 250; $pad_l = 52; $pad_r = 16; $pad_t = 24; $pad_b = 32;
    $n = max(1, count($series));
    $max = max($bep_line, 1.0);
    foreach ($series as $m) $max = max($max, (float)$m['revenue'], (float)$m['expenses']);
    $nice = pow(10, floor(log10($max)));
    $max = ceil(($max * 1.12) / $nice) * $nice;

    $plot_w = $w - $pad_l - $pad_r;
    $plot_h = $h - $pad_t - $pad_b;
    $base_y = $pad_t + $plot_h;
    $y = fn(float $v) => $pad_t + $plot_h - ($v / $max) * $plot_h;
    $group_w = $plot_w / $n;
    $bar_w = max(8, min(30, ($group_w - 14) / 2));

    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="h-auto w-full" role="img" aria-label="Grafik Cash In vs Cash Out dan Garis BEP" font-family="inherit">';
    for ($g = 0; $g <= 4; $g++) {
        $gy = $pad_t + $plot_h - ($plot_h * $g / 4);
        $val = $max * $g / 4;
        $svg .= '<line x1="' . $pad_l . '" x2="' . ($w - $pad_r) . '" y1="' . $gy . '" y2="' . $gy . '" stroke="var(--chart-grid, #e2e8f0)" stroke-width="1"/>';
        $svg .= '<text x="' . ($pad_l - 8) . '" y="' . ($gy + 3.5) . '" font-size="10" text-anchor="end" fill="var(--chart-label, #64748b)">' . htmlspecialchars(executive_kpi_short_rp($val)) . '</text>';
    }

    foreach ($series as $i => $m) {
        $cx = $pad_l + $group_w * $i + $group_w / 2;
        foreach ([['revenue', '#2563eb', 'Cash In', -1], ['expenses', '#94a3b8', 'Cash Out', 1]] as [$k, $col, $lbl, $side]) {
            $v = max(0.0, (float)$m[$k]);
            $bx = $cx + ($side < 0 ? -$bar_w - 1.5 : 1.5);
            $bh = max(0.0, $base_y - $y($v));
            $r = min(3.5, $bh / 2);
            if ($bh > 0) {
                $path = sprintf('M%.1f %.1f h%.1f v%.1f q0 %.1f -%.1f -%.1f h-%.1f q-%.1f 0 -%.1f %.1f z', $bx, $base_y, $bar_w, -($bh - $r), -$r, $r, $r, $bar_w - 2 * $r, $r, $r, $r);
                $svg .= '<path d="' . $path . '" fill="' . $col . '"><title>' . htmlspecialchars($m['label_long'] . ' · ' . $lbl . ': ' . executive_kpi_rp($v)) . '</title></path>';
            }
        }
        $svg .= '<text x="' . $cx . '" y="' . ($h - 10) . '" font-size="10.5" text-anchor="middle" fill="var(--chart-label, #64748b)">' . htmlspecialchars($m['label']) . '</text>';
    }

    $svg .= '<line x1="' . $pad_l . '" x2="' . ($w - $pad_r) . '" y1="' . $base_y . '" y2="' . $base_y . '" stroke="var(--chart-axis, #cbd5e1)" stroke-width="1"/>';

    if ($bep_line > 0) {
        $by = $y($bep_line);
        $svg .= '<line x1="' . $pad_l . '" x2="' . ($w - $pad_r) . '" y1="' . $by . '" y2="' . $by . '" stroke="#dc2626" stroke-width="1.8" stroke-dasharray="6 4"/>';
        $tag_y = max($pad_t + 10, $by - 5);
        $svg .= '<text x="' . ($w - $pad_r - 2) . '" y="' . $tag_y . '" font-size="10" font-weight="700" text-anchor="end" fill="#dc2626">BEP ' . htmlspecialchars(executive_kpi_short_rp($bep_line)) . '</text>';
    }

    return $svg . '</svg>';
}

/** Inline SVG Chart 2: Diverging Net Cash Flow bars + cumulative running cash balance line. */
function executive_kpi_cashflow_svg(array $series): string {
    $w = 680; $h = 250; $pad_l = 52; $pad_r = 52; $pad_t = 24; $pad_b = 32;
    $n = max(1, count($series));
    $plot_w = $w - $pad_l - $pad_r;
    $plot_h = $h - $pad_t - $pad_b;

    $cf_max = 1.0; $cf_min = 0.0;
    $bal_min = 0.0; $bal_max = 1.0;
    foreach ($series as $idx => $m) {
        $cf = (float)$m['net_cash_flow'];
        $bal = (float)$m['running_cash'];
        $cf_max = max($cf_max, $cf);
        $cf_min = min($cf_min, $cf);
        if ($idx === 0) { $bal_min = $bal; $bal_max = $bal; }
        else { $bal_min = min($bal_min, $bal); $bal_max = max($bal_max, $bal); }
    }
    $cf_abs = max(abs($cf_max), abs($cf_min), 1.0);
    $cf_nice = pow(10, floor(log10($cf_abs)));
    $cf_top = ceil(($cf_max * 1.15) / $cf_nice) * $cf_nice;
    $cf_bot = $cf_min < 0 ? -ceil((abs($cf_min) * 1.15) / $cf_nice) * $cf_nice : 0.0;
    if ($cf_top <= $cf_bot) $cf_top = $cf_bot + 1000000;

    $bal_pad = max(100000.0, ($bal_max - $bal_min) * 0.2);
    $b_lo = $bal_min - ($bal_min > 0 ? $bal_pad * 0.4 : $bal_pad);
    $b_hi = $bal_max + $bal_pad;
    if ($b_hi <= $b_lo) $b_hi = $b_lo + 1000000;

    $y_cf = fn(float $v) => $pad_t + $plot_h - (($v - $cf_bot) / ($cf_top - $cf_bot)) * $plot_h;
    $y_bal = fn(float $v) => $pad_t + $plot_h - (($v - $b_lo) / ($b_hi - $b_lo)) * $plot_h;
    $zero_y = $y_cf(0.0);
    $group_w = $plot_w / $n;
    $bar_w = max(10, min(36, $group_w * 0.48));

    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="h-auto w-full" role="img" aria-label="Grafik Arus Kas Bersih dan Saldo Kas" font-family="inherit">';
    for ($g = 0; $g <= 4; $g++) {
        $gy = $pad_t + $plot_h - ($plot_h * $g / 4);
        $v_cf = $cf_bot + ($cf_top - $cf_bot) * ($g / 4);
        $v_b  = $b_lo + ($b_hi - $b_lo) * ($g / 4);
        $svg .= '<line x1="' . $pad_l . '" x2="' . ($w - $pad_r) . '" y1="' . $gy . '" y2="' . $gy . '" stroke="var(--chart-grid, #e2e8f0)" stroke-width="1"/>';
        $svg .= '<text x="' . ($pad_l - 8) . '" y="' . ($gy + 3.5) . '" font-size="9.5" text-anchor="end" fill="var(--chart-label, #64748b)">' . htmlspecialchars(executive_kpi_short_rp($v_cf)) . '</text>';
        $svg .= '<text x="' . ($w - $pad_r + 8) . '" y="' . ($gy + 3.5) . '" font-size="9.5" text-anchor="start" fill="#1e3a8a">' . htmlspecialchars(executive_kpi_short_rp($v_b)) . '</text>';
    }

    $pts = [];
    foreach ($series as $i => $m) {
        $cx = $pad_l + $group_w * $i + $group_w / 2;
        $cf = (float)$m['net_cash_flow'];
        $bx = $cx - $bar_w / 2;
        $vy = $y_cf($cf);
        $bh = max(1.5, abs($zero_y - $vy));
        $by = $cf >= 0 ? $vy : $zero_y;
        $col = $cf >= 0 ? '#10b981' : '#ef4444';
        $svg .= '<rect x="' . sprintf('%.1f', $bx) . '" y="' . sprintf('%.1f', $by) . '" width="' . sprintf('%.1f', $bar_w) . '" height="' . sprintf('%.1f', $bh) . '" rx="3" fill="' . $col . '" opacity="0.85"><title>' . htmlspecialchars($m['label_long'] . ' · Net Cash Flow: ' . executive_kpi_rp($cf, true)) . '</title></rect>';
        $svg .= '<text x="' . $cx . '" y="' . ($h - 10) . '" font-size="10.5" text-anchor="middle" fill="var(--chart-label, #64748b)">' . htmlspecialchars($m['label']) . '</text>';
        $pts[] = [$cx, $y_bal((float)$m['running_cash']), $m];
    }

    $svg .= '<line x1="' . $pad_l . '" x2="' . ($w - $pad_r) . '" y1="' . $zero_y . '" y2="' . $zero_y . '" stroke="var(--chart-axis, #94a3b8)" stroke-width="1"/>';

    if (count($pts) > 1) {
        $d = '';
        foreach ($pts as $idx => $p) $d .= ($idx ? ' L' : 'M') . sprintf('%.1f %.1f', $p[0], $p[1]);
        $svg .= '<path d="' . $d . '" fill="none" stroke="#1e3a8a" stroke-width="2.2" stroke-linejoin="round" stroke-linecap="round"/>';
    }
    foreach ($pts as $p) {
        $svg .= '<circle cx="' . sprintf('%.1f', $p[0]) . '" cy="' . sprintf('%.1f', $p[1]) . '" r="4" fill="#1e3a8a" stroke="#ffffff" stroke-width="1.5"><title>' . htmlspecialchars($p[2]['label_long'] . ' · Saldo Kas: ' . executive_kpi_rp((float)$p[2]['running_cash'])) . '</title></circle>';
    }

    return $svg . '</svg>';
}
