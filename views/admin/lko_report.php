<?php
/**
 * Laporan LKO Komdigi & Konsolidasi BHP/USO (Salam T3)
 * Accessible to Admin & Bendahara via app_scope_role() === 'admin'.
 */
if (app_scope_role() !== 'admin') {
    echo "<div class='ui-card p-10 text-center'><h2 class='m-0 text-xl font-bold'>Akses ditolak</h2></div>";
    return;
}

$tenant_id = intval($_SESSION['tenant_id'] ?? 1);
$year = isset($_GET['year']) ? max(2020, min(2100, intval($_GET['year']))) : (int)date('Y');
$month = $_GET['month'] ?? 'all';
if ($month !== 'all' && !preg_match('/^(0?[1-9]|1[0-2])$/', $month)) $month = 'all';
$bhp_rate = isset($_GET['bhp_rate']) ? max(0.0, min(100.0, floatval(str_replace(',', '.', (string)$_GET['bhp_rate'])))) : 0.5;
$uso_rate = isset($_GET['uso_rate']) ? max(0.0, min(100.0, floatval(str_replace(',', '.', (string)$_GET['uso_rate'])))) : 1.25;
$basis = (($_GET['basis'] ?? 'billed') === 'paid') ? 'paid' : 'billed';

$lko = lko_build_report($db, $tenant_id, $year, $month, $bhp_rate, $uso_rate, $basis);
$t = $lko['totals'];
$sub = $lko['subscribers'];
$comp = $lko['company'];
$kbli_summary = function_exists('isp_kbli_licenses_summary') ? isp_kbli_licenses_summary($comp) : '';
$rp_lko = fn($n) => 'Rp ' . number_format(round((float)$n), 0, ',', '.');

// CSV Export
if (($_GET['action'] ?? '') === 'export_csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="LKO_Komdigi_' . $year . ($month !== 'all' ? '_' . str_pad((string)(int)$month, 2, '0', STR_PAD_LEFT) : '') . '.csv"');
    $out = fopen('php://output', 'w');
    fputs($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    fputcsv($out, ['LAPORAN KEGIATAN OPERASIONAL (LKO) & REKAP BHP/USO KOMDIGI']);
    fputcsv($out, ['Penyelenggara ISP', $comp['company_name'] ?? '']);
    fputcsv($out, ['No. Izin Komdigi / NIB', $comp['isp_license_number'] ?? '-']);
    if (function_exists('isp_kbli_licenses_filled')) {
        foreach (isp_kbli_licenses_filled($comp) as $kl) {
            fputcsv($out, ['Izin KBLI ' . $kl['code'], $kl['number']]);
        }
    }
    fputcsv($out, ['Periode', $lko['period_label']]);
    fputcsv($out, ['Basis Pendapatan', $lko['basis_label']]);
    fputcsv($out, ['Tarif BHP (%)', $lko['bhp_rate']]);
    fputcsv($out, ['Tarif USO (%)', $lko['uso_rate']]);
    fputcsv($out, []);

    fputcsv($out, ['RINGKASAN KONSOLIDASI']);
    fputcsv($out, ['Pelanggan Retail ISP', $sub['retail']]);
    fputcsv($out, ['Pelanggan Mitra (T3)', $sub['partner_cust']]);
    fputcsv($out, ['Total Pelanggan Konsolidasi', $sub['total']]);
    fputcsv($out, ['Pendapatan Retail ISP', round($t['retail_rev'])]);
    fputcsv($out, ['Pendapatan Pelanggan Mitra', round($t['partner_cust_rev'])]);
    fputcsv($out, ['Pendapatan Invoice Eksternal', round($t['external_rev'])]);
    fputcsv($out, ['Pendapatan POP Tanpa Akun', round($t['unlinked_pop_rev'])]);
    fputcsv($out, ['Eliminasi Tagihan Kolektif Mitra (Anti Double-Count)', round($t['eliminated_pop_rev'])]);
    fputcsv($out, ['TOTAL PENDAPATAN KOTOR KONSOLIDASI', round($t['gross_consolidated'])]);
    fputcsv($out, ['Kewajiban BHP Telekomunikasi', round($t['bhp_due'])]);
    fputcsv($out, ['Kewajiban USO / KPU', round($t['uso_due'])]);
    fputcsv($out, ['TOTAL PNBP (BHP + USO)', round($t['pnbp_total'])]);
    fputcsv($out, []);

    fputcsv($out, ['REKAP BULANAN']);
    fputcsv($out, ['Bulan', 'Retail ISP', 'Pelanggan Mitra', 'Eksternal', 'POP Tanpa Akun', 'Eliminasi Kolektif', 'Pendapatan Kotor Konsolidasi', 'BHP', 'USO', 'Total PNBP']);
    foreach ($lko['monthly'] as $m) {
        fputcsv($out, [
            $m['label'],
            round($m['retail_rev']),
            round($m['partner_cust_rev']),
            round($m['external_rev']),
            round($m['unlinked_pop_rev']),
            round($m['eliminated_pop_rev']),
            round($m['gross_consolidated']),
            round($m['bhp_due']),
            round($m['uso_due']),
            round($m['pnbp_total']),
        ]);
    }
    fputcsv($out, []);

    fputcsv($out, ['KEPATUHAN MITRA & PKS']);
    fputcsv($out, ['Nama Mitra / POP', 'Kode', 'No. PKS', 'Status PKS', 'Masa Berlaku PKS', 'Pelanggan', 'Omset Dihitung', 'Pembayaran Kolektif ISP', 'BHP Mitra', 'USO Mitra', 'Keterangan Konsolidasi']);
    foreach ($lko['partners'] as $pr) {
        fputcsv($out, [
            $pr['pop_name'],
            $pr['pop_code'],
            $pr['pks_number'] ?: '-',
            $pr['pks_status']['label'],
            $pr['pks_status']['period_text'],
            $pr['cust_count'],
            round($pr['omset_counted']),
            round($pr['pop_paid']),
            round($pr['bhp_due']),
            round($pr['uso_due']),
            $pr['elimination_note'],
        ]);
    }
    fputcsv($out, []);

    fputcsv($out, ['SEBARAN PELANGGAN PER AREA', 'Jumlah']);
    foreach ($sub['by_area'] as $area => $cnt) fputcsv($out, [$area, $cnt]);
    fputcsv($out, []);

    fputcsv($out, ['SEBARAN PELANGGAN PER PAKET', 'Jumlah']);
    foreach ($sub['by_package'] as $pkg => $cnt) fputcsv($out, [$pkg, $cnt]);

    fclose($out);
    exit;
}

$cur_y = (int)date('Y');
$years = range($cur_y + 1, max(2022, $cur_y - 4));
$export_qs = http_build_query([
    'page' => 'admin_lko_report',
    'action' => 'export_csv',
    'year' => $year,
    'month' => $lko['month'],
    'bhp_rate' => $bhp_rate,
    'uso_rate' => $uso_rate,
    'basis' => $basis,
]);
?>
<style>
@media print {
    aside, header, nav, .no-print { display: none !important; }
    .app-main { padding: 0 !important; }
    .ui-card { box-shadow: none !important; border-color: #cbd5e1 !important; break-inside: avoid; }
    .lko-print-header { display: block !important; }
}
.lko-print-header { display: none; }
</style>

<!-- Print-only Official Header -->
<div class="lko-print-header mb-4 border-b border-solid border-border pb-3">
    <div class="text-lg font-extrabold"><?= htmlspecialchars($comp['company_name'] ?? 'Penyelenggara ISP') ?></div>
    <div class="text-xs text-muted-foreground">
        Izin Komdigi / NIB: <?= htmlspecialchars($comp['isp_license_number'] ?: '-') ?>
        <?php if ($kbli_summary !== ''): ?> &middot; <?= htmlspecialchars($kbli_summary) ?><?php endif; ?>
        <?php if (!empty($comp['company_address'])): ?> &middot; <?= htmlspecialchars($comp['company_address']) ?><?php endif; ?>
    </div>
    <div class="mt-2 text-base font-bold">Laporan Kegiatan Operasional (LKO) &amp; Rekap PNBP BHP/USO — <?= htmlspecialchars($lko['period_label']) ?></div>
    <div class="text-[11px] text-muted-foreground">Dicetak pada <?= date('d/m/Y H:i') ?> WIB &middot; Basis: <?= htmlspecialchars($lko['basis_label']) ?> &middot; Tarif BHP <?= partner_levy_fmt_rate($bhp_rate) ?>% &middot; Tarif USO <?= partner_levy_fmt_rate($uso_rate) ?>%</div>
</div>

<!-- Page Header -->
<div class="no-print mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h2 class="m-0 text-xl font-bold sm:text-2xl">Laporan LKO Komdigi (Salam T3)</h2>
        <p class="m-0 mt-1 text-sm text-muted-foreground">
            Konsolidasi pendapatan kotor, BHP/USO PNBP, kepatuhan PKS mitra, dan sebaran pelanggan — <?= htmlspecialchars($lko['period_label']) ?>.
            <?php if (!empty($comp['isp_license_number'])): ?>
                <span class="font-medium text-foreground">Izin: <?= htmlspecialchars($comp['isp_license_number']) ?></span>
            <?php else: ?>
                <a href="index.php?page=admin_settings&tab=profil" class="font-medium text-primary">Isi Nomor Izin Komdigi &rarr;</a>
            <?php endif; ?>
            <?php if ($kbli_summary !== ''): ?>
                <span class="block text-xs text-muted-foreground"><?= htmlspecialchars($kbli_summary) ?></span>
            <?php endif; ?>
        </p>
    </div>
    <div class="flex flex-wrap gap-2">
        <a href="index.php?<?= htmlspecialchars($export_qs) ?>" class="ui-btn ui-btn-outline"><i class="fas fa-file-csv"></i> Ekspor CSV</a>
        <button type="button" onclick="window.print()" class="ui-btn ui-btn-primary"><i class="fas fa-print"></i> Cetak / PDF</button>
    </div>
</div>

<!-- Filter Bar -->
<form method="GET" class="no-print ui-card mb-5 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-[110px_170px_190px_110px_110px_auto] lg:items-end">
    <input type="hidden" name="page" value="admin_lko_report">
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tahun</span>
        <select name="year" class="form-control">
            <?php foreach ($years as $y): ?>
                <option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Bulan</span>
        <select name="month" class="form-control">
            <option value="all" <?= $lko['month'] === 'all' ? 'selected' : '' ?>>Semua bulan (Tahunan)</option>
            <?php for ($m = 1; $m <= 12; $m++): $mm = str_pad((string)$m, 2, '0', STR_PAD_LEFT); ?>
                <option value="<?= $mm ?>" <?= $lko['month'] === $mm ? 'selected' : '' ?>><?= lko_month_name($m) ?></option>
            <?php endfor; ?>
        </select>
    </label>
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Basis Pendapatan</span>
        <select name="basis" class="form-control">
            <option value="billed" <?= $basis === 'billed' ? 'selected' : '' ?>>Tagihan terbit (Lunas+Belum)</option>
            <option value="paid" <?= $basis === 'paid' ? 'selected' : '' ?>>Realisasi bayar (Kas masuk)</option>
        </select>
    </label>
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tarif BHP (%)</span>
        <input type="number" name="bhp_rate" class="form-control tabular-nums" step="0.01" min="0" max="100" value="<?= htmlspecialchars((string)$bhp_rate) ?>">
    </label>
    <label class="block">
        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tarif USO (%)</span>
        <input type="number" name="uso_rate" class="form-control tabular-nums" step="0.01" min="0" max="100" value="<?= htmlspecialchars((string)$uso_rate) ?>">
    </label>
    <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-filter"></i> Terapkan</button>
</form>

<!-- Summary KPI Cards -->
<div class="mb-5 grid grid-cols-2 gap-3.5 xl:grid-cols-4">
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Pelanggan Aktif Konsolidasi</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= number_format($sub['total']) ?></div>
        <div class="text-xs text-muted-foreground">Retail <?= number_format($sub['retail']) ?> &middot; Mitra <?= number_format($sub['partner_cust']) ?></div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Pendapatan Kotor Konsolidasi</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums text-primary"><?= $rp_lko($t['gross_consolidated']) ?></div>
        <div class="text-xs text-muted-foreground">Eliminasi kolektif: <?= $rp_lko($t['eliminated_pop_rev']) ?></div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Kewajiban BHP (<?= partner_levy_fmt_rate($bhp_rate) ?>%)</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= $rp_lko($t['bhp_due']) ?></div>
        <div class="text-xs text-muted-foreground">Biaya Hak Penyelenggaraan</div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Kewajiban USO (<?= partner_levy_fmt_rate($uso_rate) ?>%)</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums text-accent-ink"><?= $rp_lko($t['uso_due']) ?></div>
        <div class="text-xs font-semibold text-foreground">Total PNBP: <?= $rp_lko($t['pnbp_total']) ?></div>
    </div>
</div>

<!-- Audit Elimination Notice -->
<div class="ui-card mb-5 p-4 text-xs text-muted-foreground">
    <strong class="text-foreground">Metode Anti Double-Counting:</strong>
    Pendapatan kotor konsolidasi = <strong>Retail ISP</strong> (<?= $rp_lko($t['retail_rev']) ?>)
    + <strong>Pelanggan Mitra</strong> (<?= $rp_lko($t['partner_cust_rev']) ?>)
    + <strong>Invoice Eksternal</strong> (<?= $rp_lko($t['external_rev']) ?>)
    + <strong>POP Tanpa Akun</strong> (<?= $rp_lko($t['unlinked_pop_rev']) ?>).
    Pembayaran tagihan kolektif dari mitra yang sudah punya akun login sebesar <strong><?= $rp_lko($t['eliminated_pop_rev']) ?></strong> dieliminasi agar omset tidak terhitung ganda.
</div>

<!-- Table 1: Monthly Breakdown -->
<section class="ui-card mb-5 overflow-hidden">
    <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
        <h3 class="m-0 text-[15px] font-bold">Rekap Bulanan LKO &amp; PNBP (BHP / USO)</h3>
        <p class="m-0 text-xs text-muted-foreground">Berdasarkan <strong><?= htmlspecialchars(strtolower($lko['basis_label'])) ?></strong> pada <?= htmlspecialchars($lko['period_label']) ?>.</p>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-sm">
            <thead>
                <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                    <th class="px-4 py-2.5">Bulan</th>
                    <th class="px-3 py-2.5 text-right">Retail ISP</th>
                    <th class="px-3 py-2.5 text-right">Pelanggan Mitra</th>
                    <th class="px-3 py-2.5 text-right">Eksternal</th>
                    <th class="px-3 py-2.5 text-right">POP Tanpa Akun</th>
                    <th class="px-3 py-2.5 text-right">Eliminasi</th>
                    <th class="px-3 py-2.5 text-right">Kotor Konsolidasi</th>
                    <th class="px-3 py-2.5 text-right">BHP</th>
                    <th class="px-3 py-2.5 text-right">USO</th>
                    <th class="px-4 py-2.5 text-right">Total PNBP</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lko['monthly'] as $m): ?>
                <tr class="border-t border-solid border-border">
                    <td class="px-4 py-2.5 font-medium whitespace-nowrap"><?= htmlspecialchars($m['label']) ?></td>
                    <td class="px-3 py-2.5 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($m['retail_rev']) ?></td>
                    <td class="px-3 py-2.5 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($m['partner_cust_rev']) ?></td>
                    <td class="px-3 py-2.5 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($m['external_rev']) ?></td>
                    <td class="px-3 py-2.5 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($m['unlinked_pop_rev']) ?></td>
                    <td class="px-3 py-2.5 text-right tabular-nums whitespace-nowrap text-muted-foreground"><?= $rp_lko($m['eliminated_pop_rev']) ?></td>
                    <td class="px-3 py-2.5 text-right font-bold tabular-nums whitespace-nowrap text-primary"><?= $rp_lko($m['gross_consolidated']) ?></td>
                    <td class="px-3 py-2.5 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($m['bhp_due']) ?></td>
                    <td class="px-3 py-2.5 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($m['uso_due']) ?></td>
                    <td class="px-4 py-2.5 text-right font-bold tabular-nums whitespace-nowrap text-accent-ink"><?= $rp_lko($m['pnbp_total']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="border-t border-solid border-border bg-muted font-bold">
                    <td class="px-4 py-3">Total</td>
                    <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($t['retail_rev']) ?></td>
                    <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($t['partner_cust_rev']) ?></td>
                    <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($t['external_rev']) ?></td>
                    <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($t['unlinked_pop_rev']) ?></td>
                    <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap text-muted-foreground"><?= $rp_lko($t['eliminated_pop_rev']) ?></td>
                    <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap text-primary"><?= $rp_lko($t['gross_consolidated']) ?></td>
                    <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($t['bhp_due']) ?></td>
                    <td class="px-3 py-3 text-right tabular-nums whitespace-nowrap"><?= $rp_lko($t['uso_due']) ?></td>
                    <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap text-accent-ink"><?= $rp_lko($t['pnbp_total']) ?></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>

<!-- Table 2: Partner PKS & Compliance -->
<section class="ui-card mb-5 overflow-hidden">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-solid border-border px-4 py-3 sm:px-5">
        <div>
            <h3 class="m-0 text-[15px] font-bold">Kepatuhan Mitra, PKS &amp; Eliminasi Konsolidasi</h3>
            <p class="m-0 text-xs text-muted-foreground">
                PKS Aktif: <strong><?= (int)$lko['pks_counts']['active'] ?></strong> &middot;
                Segera Berakhir: <strong><?= (int)$lko['pks_counts']['expiring'] ?></strong> &middot;
                Kedaluwarsa: <strong><?= (int)$lko['pks_counts']['expired'] ?></strong> &middot;
                Belum Ada: <strong><?= (int)$lko['pks_counts']['none'] ?></strong>
            </p>
        </div>
        <a href="index.php?page=admin_partner_dashboard" class="no-print ui-btn ui-btn-sm ui-btn-outline">Dashboard Mitra</a>
    </div>
    <?php if (empty($lko['partners'])): ?>
        <div class="px-5 py-8 text-center text-sm text-muted-foreground">Belum ada data mitra terdaftar.</div>
    <?php else: ?>
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-sm">
            <thead>
                <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                    <th class="px-4 py-2.5">Mitra / POP</th>
                    <th class="px-3 py-2.5">Nomor &amp; Masa Berlaku PKS</th>
                    <th class="px-3 py-2.5 text-right">Pelanggan</th>
                    <th class="px-3 py-2.5 text-right">Omset Dihitung</th>
                    <th class="px-3 py-2.5 text-right">Bayar Kolektif</th>
                    <th class="px-3 py-2.5 text-right">BHP / USO Mitra</th>
                    <th class="px-4 py-2.5">Status Konsolidasi</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lko['partners'] as $pr): $ps = $pr['pks_status']; ?>
                <tr class="border-t border-solid border-border">
                    <td class="px-4 py-3 align-top">
                        <div class="font-semibold"><?= htmlspecialchars($pr['pop_name']) ?></div>
                        <div class="text-xs text-muted-foreground"><?= $pr['pop_code'] ? htmlspecialchars($pr['pop_code']) : '-' ?><?= $pr['account_name'] ? ' &middot; akun ' . htmlspecialchars($pr['account_name']) : '' ?></div>
                    </td>
                    <td class="px-3 py-3 align-top">
                        <div class="font-medium"><?= $pr['pks_number'] ? htmlspecialchars($pr['pks_number']) : '-' ?></div>
                        <div class="mt-0.5 flex flex-wrap items-center gap-1.5">
                            <span class="ui-badge <?= $ps['badge'] ?>"><?= htmlspecialchars($ps['label']) ?></span>
                            <span class="text-[11px] text-muted-foreground"><?= htmlspecialchars($ps['period_text']) ?></span>
                        </div>
                    </td>
                    <td class="px-3 py-3 text-right align-top tabular-nums"><?= number_format($pr['cust_count']) ?></td>
                    <td class="px-3 py-3 text-right align-top font-semibold tabular-nums whitespace-nowrap"><?= $rp_lko($pr['omset_counted']) ?></td>
                    <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap text-muted-foreground"><?= $rp_lko($pr['pop_paid']) ?></td>
                    <td class="px-3 py-3 text-right align-top tabular-nums whitespace-nowrap">
                        <div class="font-semibold text-accent-ink"><?= $rp_lko($pr['bhp_due'] + $pr['uso_due']) ?></div>
                        <div class="text-[10px] text-muted-foreground">BHP <?= $rp_lko($pr['bhp_due']) ?> &middot; USO <?= $rp_lko($pr['uso_due']) ?></div>
                    </td>
                    <td class="px-4 py-3 align-top text-xs text-muted-foreground"><?= htmlspecialchars($pr['elimination_note']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- Table 3: Area & Package Distribution -->
<div class="grid gap-5 lg:grid-cols-2">
    <section class="ui-card overflow-hidden">
        <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
            <h3 class="m-0 text-[15px] font-bold">Sebaran Pelanggan per Area</h3>
        </div>
        <div class="max-h-72 overflow-y-auto">
            <table class="w-full border-collapse text-sm">
                <thead>
                    <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                        <th class="px-4 py-2">Area</th>
                        <th class="px-4 py-2 text-right">Pelanggan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($sub['by_area'])): ?>
                        <tr><td colspan="2" class="px-4 py-6 text-center text-muted-foreground">Belum ada data pelanggan.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($sub['by_area'] as $area => $cnt): ?>
                    <tr class="border-t border-solid border-border">
                        <td class="px-4 py-2"><?= htmlspecialchars($area) ?></td>
                        <td class="px-4 py-2 text-right font-semibold tabular-nums"><?= number_format($cnt) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="ui-card overflow-hidden">
        <div class="border-b border-solid border-border px-4 py-3 sm:px-5">
            <h3 class="m-0 text-[15px] font-bold">Sebaran Pelanggan per Paket</h3>
        </div>
        <div class="max-h-72 overflow-y-auto">
            <table class="w-full border-collapse text-sm">
                <thead>
                    <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                        <th class="px-4 py-2">Paket</th>
                        <th class="px-4 py-2 text-right">Pelanggan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($sub['by_package'])): ?>
                        <tr><td colspan="2" class="px-4 py-6 text-center text-muted-foreground">Belum ada data pelanggan.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($sub['by_package'] as $pkg => $cnt): ?>
                    <tr class="border-t border-solid border-border">
                        <td class="px-4 py-2"><?= htmlspecialchars($pkg) ?></td>
                        <td class="px-4 py-2 text-right font-semibold tabular-nums"><?= number_format($cnt) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
