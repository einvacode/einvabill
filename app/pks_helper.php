<?php
/**
 * Partner PKS (Perjanjian Kerja Sama) Helpers — Komdigi Salam T3 Compliance.
 *
 * Manages sequential PKS numbering, Indonesian date & terbilang formatting,
 * KBLI license summary, effective status calculation, and synchronization
 * of active PKS terms back to partner customer records (`customers`).
 */

/** Roman numeral for month 1..12. */
function pks_roman_month(int $m): string {
    $map = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'];
    return $map[$m] ?? (string)$m;
}

/** Generate sequential PKS number: e.g. 001/PKS-T3/ISP/XII/2026 */
function pks_generate_number(PDO $db, int $tenant_id, ?string $date = null): string {
    $ts = ($date && strtotime($date)) ? strtotime($date) : time();
    $year = date('Y', $ts);
    $month_roman = pks_roman_month((int)date('n', $ts));
    $seq = 1;
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM partner_pks_contracts WHERE tenant_id = ? AND (strftime('%Y', start_date) = ? OR strftime('%Y', created_at) = ?)");
        $st->execute([$tenant_id, $year, $year]);
        $seq = ((int)$st->fetchColumn()) + 1;
        // Avoid accidental collisions if a record was manually deleted.
        $chk = $db->prepare("SELECT COUNT(*) FROM partner_pks_contracts WHERE tenant_id = ? AND pks_number = ?");
        do {
            $candidate = str_pad((string)$seq, 3, '0', STR_PAD_LEFT) . "/PKS-T3/ISP/{$month_roman}/{$year}";
            $chk->execute([$tenant_id, $candidate]);
            if ((int)$chk->fetchColumn() === 0) {
                return $candidate;
            }
            $seq++;
        } while ($seq < 9999);
    } catch (Exception $e) {}
    return str_pad((string)$seq, 3, '0', STR_PAD_LEFT) . "/PKS-T3/ISP/{$month_roman}/{$year}";
}

/** Indonesian long date format: e.g. "28 Desember 2026". */
function pks_format_date_id(?string $date): string {
    $d = trim((string)$date);
    if ($d === '' || !strtotime($d)) return '-';
    $bulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $ts = strtotime($d);
    return (int)date('j', $ts) . ' ' . ($bulan[(int)date('n', $ts)] ?? date('m', $ts)) . ' ' . date('Y', $ts);
}

/** Indonesian weekday name: e.g. "Senin". */
function pks_day_name_id(?string $date): string {
    $d = trim((string)$date);
    if ($d === '' || !strtotime($d)) return '-';
    $hari = [0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu'];
    return $hari[(int)date('w', strtotime($d))] ?? '-';
}

/** Convert integer (0 .. 999,999,999,999) to Indonesian words. */
function pks_terbilang(int $n): string {
    if ($n < 0) return 'minus ' . pks_terbilang(abs($n));
    if ($n === 0) return 'nol';
    $words = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    if ($n < 12) return $words[$n];
    if ($n < 20) return pks_terbilang($n - 10) . ' belas';
    if ($n < 100) return trim(pks_terbilang((int)floor($n / 10)) . ' puluh ' . ($n % 10 > 0 ? pks_terbilang($n % 10) : ''));
    if ($n < 200) return trim('seratus ' . ($n > 100 ? pks_terbilang($n - 100) : ''));
    if ($n < 1000) return trim(pks_terbilang((int)floor($n / 100)) . ' ratus ' . ($n % 100 > 0 ? pks_terbilang($n % 100) : ''));
    if ($n < 2000) return trim('seribu ' . ($n > 1000 ? pks_terbilang($n - 1000) : ''));
    if ($n < 1000000) return trim(pks_terbilang((int)floor($n / 1000)) . ' ribu ' . ($n % 1000 > 0 ? pks_terbilang($n % 1000) : ''));
    if ($n < 1000000000) return trim(pks_terbilang((int)floor($n / 1000000)) . ' juta ' . ($n % 1000000 > 0 ? pks_terbilang($n % 1000000) : ''));
    if ($n < 1000000000000) return trim(pks_terbilang((int)floor($n / 1000000000)) . ' miliar ' . ($n % 1000000000 > 0 ? pks_terbilang($n % 1000000000) : ''));
    return number_format($n, 0, ',', '.');
}

/** Build readable KBLI license summary from tenant settings. */
function pks_build_kbli_summary(array $settings): string {
    $parts = [];
    $map = [
        'kbli_61101_license' => 'KBLI 61101 (Jaringan Tetap Kabel)',
        'kbli_61102_license' => 'KBLI 61102 (Jaringan Tetap Tertutup/Nirkabel)',
        'kbli_61104_license' => 'KBLI 61104 (Jasa Akses Internet/ISP)',
    ];
    foreach ($map as $col => $label) {
        $val = trim((string)($settings[$col] ?? ''));
        if ($val !== '') {
            $parts[] = $label . ': ' . $val;
        }
    }
    return implode("\n", $parts);
}

/** Effective PKS lifecycle status with UI badge and remaining days. */
function pks_effective_status(array $pks): array {
    $raw = trim((string)($pks['status'] ?? 'Aktif'));
    if ($raw === 'Draft') {
        return ['code' => 'draft', 'label' => 'Draft', 'badge' => 'ui-badge-muted', 'days_left' => null];
    }
    if ($raw === 'Dibatalkan') {
        return ['code' => 'cancelled', 'label' => 'Dibatalkan', 'badge' => 'ui-badge-danger', 'days_left' => null];
    }
    if ($raw === 'Berakhir') {
        return ['code' => 'ended', 'label' => 'Berakhir', 'badge' => 'ui-badge-muted', 'days_left' => 0];
    }

    $end = trim((string)($pks['end_date'] ?? ''));
    $days_left = null;
    if ($end !== '' && strtotime($end)) {
        $today_ts = strtotime(date('Y-m-d'));
        $end_ts = strtotime(date('Y-m-d', strtotime($end)));
        $days_left = (int)floor(($end_ts - $today_ts) / 86400);
        if ($days_left < 0) {
            return ['code' => 'expired', 'label' => 'Kedaluwarsa', 'badge' => 'ui-badge-danger', 'days_left' => $days_left];
        }
        if ($days_left <= 30) {
            return ['code' => 'expiring', 'label' => 'Segera Berakhir', 'badge' => 'ui-badge-warning', 'days_left' => $days_left];
        }
    }
    return ['code' => 'active', 'label' => 'Aktif', 'badge' => 'ui-badge-success', 'days_left' => $days_left];
}

/** Synchronize an active PKS back to the linked partner customer row (`customers`). */
function pks_sync_to_partner(PDO $db, int $tenant_id, array $pks): bool {
    $pid = (int)($pks['partner_customer_id'] ?? 0);
    if ($pid <= 0 || ($pks['status'] ?? '') !== 'Aktif') return false;

    $basis = function_exists('partner_levy_normalize_basis')
        ? partner_levy_normalize_basis($pks['omset_basis'] ?? 'billed')
        : 'billed';
    $bhp_active = !empty($pks['bhp_active']) ? 1 : 0;
    $uso_active = !empty($pks['uso_active']) ? 1 : 0;
    $bhp_rate = max(0.0, min(100.0, (float)($pks['bhp_rate'] ?? 0.5)));
    $uso_rate = max(0.0, min(100.0, (float)($pks['uso_rate'] ?? 1.25)));
    $bw_fee = max(0.0, (float)($pks['bandwidth_commitment_fee'] ?? 0));
    $bw_pkg = trim((string)($pks['bandwidth_package'] ?? ''));

    $sets = [
        'pks_number = ?',
        'pks_start_date = ?',
        'pks_end_date = ?',
        'bhp_active = ?',
        'bhp_rate = ?',
        'uso_active = ?',
        'uso_rate = ?',
        'omset_basis = ?',
    ];
    $params = [
        trim((string)($pks['pks_number'] ?? '')),
        trim((string)($pks['start_date'] ?? '')),
        trim((string)($pks['end_date'] ?? '')),
        $bhp_active,
        $bhp_rate,
        $uso_active,
        $uso_rate,
        $basis,
    ];
    if ($bw_fee > 0) {
        $sets[] = 'monthly_fee = ?';
        $params[] = $bw_fee;
    }
    if ($bw_pkg !== '') {
        $sets[] = 'package_name = ?';
        $params[] = $bw_pkg;
    }
    $params[] = $pid;
    $params[] = $tenant_id;

    try {
        $sql = "UPDATE customers SET " . implode(', ', $sets) . " WHERE id = ? AND tenant_id = ? AND type = 'partner'";
        $st = $db->prepare($sql);
        $st->execute($params);
        return $st->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
}

/** Find the latest PKS contract row for a given partner customer ID. */
function pks_find_latest_for_partner(PDO $db, int $tenant_id, int $partner_customer_id): ?array {
    if ($partner_customer_id <= 0) return null;
    try {
        $st = $db->prepare("SELECT * FROM partner_pks_contracts WHERE tenant_id = ? AND partner_customer_id = ? ORDER BY CASE WHEN status = 'Aktif' THEN 0 ELSE 1 END, id DESC LIMIT 1");
        $st->execute([$tenant_id, $partner_customer_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Exception $e) {
        return null;
    }
}
