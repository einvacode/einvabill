<?php
/**
 * Standalone A4 Pre-Print Review & Print/PDF View for PKWT / PKWTT Contract
 * Full 15-Pasal HR-Legal Indonesian Employment Contract compliant with:
 * - UU No. 13/2003 jo. UU Cipta Kerja No. 6/2023
 * - PP No. 35/2021 (PKWT, Waktu Kerja, Istirahat, Kompensasi & PHK)
 * - PP No. 36/2021 jo. PP No. 51/2023 (Pengupahan, Denda, Potongan Maks 50%)
 * - UU No. 2/2004 (PPHI) & UU No. 30/2000 (Rahasia Dagang)
 */
$cid = intval($_GET['id'] ?? 0);
$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);
$u_id = (int)($_SESSION['user_id'] ?? 0);
$scope_role = app_scope_role();
$is_review = (($_GET['mode'] ?? 'review') !== 'print');

$st = $db->prepare("SELECT * FROM hrd_contracts WHERE id = ? AND tenant_id = ? LIMIT 1");
$st->execute([$cid, $tenant_id]);
$contract = $st->fetch(PDO::FETCH_ASSOC);

$back_url = app_print_back_url($scope_role === 'admin' ? 'index.php?page=admin_hrd&tab=contracts' : 'index.php?page=staff_portal&tab=contract');

if (!$contract) {
    echo "<div style='max-width:520px;margin:40px auto;padding:32px;font-family:sans-serif;text-align:center;border:1px solid #cbd5e1;border-radius:10px;'>
            <h2 style='margin:0 0 8px;'>Kontrak Tidak Ditemukan</h2>
            <p style='color:#64748b;margin:0 0 20px;'>Dokumen perjanjian kerja tidak tersedia atau bukan milik organisasi Anda.</p>
            <a href='" . htmlspecialchars($back_url) . "' style='padding:8px 18px;border:1px solid #cbd5e1;border-radius:8px;text-decoration:none;color:#0f172a;font-weight:600;'>&larr; Kembali</a>
          </div>";
    exit;
}

if ($scope_role !== 'admin' && (int)($contract['user_id'] ?? 0) !== $u_id) {
    echo "<div style='max-width:520px;margin:40px auto;padding:32px;font-family:sans-serif;text-align:center;border:1px solid #cbd5e1;border-radius:10px;'>
            <h2 style='margin:0 0 8px;color:#b42318;'>Akses Ditolak</h2>
            <p style='color:#64748b;margin:0 0 20px;'>Anda hanya dapat melihat kontrak kerja milik Anda sendiri.</p>
            <a href='" . htmlspecialchars($back_url) . "' style='padding:8px 18px;border:1px solid #cbd5e1;border-radius:8px;text-decoration:none;color:#0f172a;font-weight:600;'>&larr; Kembali</a>
          </div>";
    exit;
}

$settings = $db->prepare("SELECT company_name, company_tagline, company_address, company_contact, company_logo, isp_license_number FROM settings WHERE tenant_id = ? LIMIT 1");
$settings->execute([$tenant_id]);
$co = $settings->fetch(PDO::FETCH_ASSOC) ?: ['company_name' => 'Perusahaan', 'company_address' => '', 'company_contact' => '', 'company_logo' => ''];

$is_pkwt = ($contract['contract_type'] === 'PKWT');
$pkwt_basis = (($contract['pkwt_basis'] ?? 'duration') === 'project') ? 'project' : 'duration';
$pkwt_project_name = trim((string)($contract['pkwt_project_name'] ?? ''));
$business_field = trim((string)($contract['business_field'] ?? '')) ?: 'Penyelenggara Jasa Akses Internet (ISP) & Jaringan Telekomunikasi';

$work_days_sys = (int)($contract['work_days_system'] ?? 6) === 5 ? 5 : 6;
$absent_divisor = ($work_days_sys === 5) ? 21 : 25;
$weekly_off_days = (int)($contract['weekly_off_days'] ?? ($work_days_sys === 5 ? 2 : 1));
$annual_leave_days = (int)($contract['annual_leave_days'] ?? 12);
$work_hours = trim((string)($contract['work_hours'] ?? '')) ?: hrd_contract_default_work_hours($work_days_sys);

$jd_role_key = '';
if (!empty($contract['jobdesk_id'])) {
    try {
        $st_jd = $db->prepare("SELECT role_key FROM hrd_contract_jobdesks WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st_jd->execute([(int)$contract['jobdesk_id'], $tenant_id]);
        $jd_role_key = (string)($st_jd->fetchColumn() ?: '');
    } catch (Exception $e) {}
}
$asset_ctx = hrd_contract_asset_clause_context(
    (string)($contract['job_title'] ?? ''),
    (string)($contract['department'] ?? ''),
    $jd_role_key
);
$rangkap = (($_GET['rangkap'] ?? '1') === '2') ? 2 : 1;

$base_salary = (float)($contract['base_salary'] ?? 0);
$allowances = (float)($contract['allowances'] ?? 0);
$total_fixed_wage = $base_salary + $allowances;
$absent_per_day = $base_salary > 0 ? round($base_salary / $absent_divisor) : 0;
$max_deduction_50 = round($total_fixed_wage * 0.5);

$meal_daily = (float)($contract['meal_allowance_daily'] ?? 0);
$transport_daily = (float)($contract['transport_allowance_daily'] ?? 0);
$pay_day = (int)($contract['pay_day'] ?? 25);
$pay_day_label = $pay_day >= 31 ? 'akhir bulan' : 'tanggal ' . $pay_day;

$late_tol = (int)($contract['late_tolerance_minutes'] ?? 15);
$late_penalty = (float)($contract['late_penalty_amount'] ?? 15000);
$late_cut_meal = isset($contract['late_cut_meal']) ? ((int)$contract['late_cut_meal'] !== 0) : true;
$nda_years = max(1, (int)($contract['nda_years'] ?? 3));
$overtime_eligible = !isset($contract['overtime_eligible']) || ((int)$contract['overtime_eligible'] !== 0);
$ot_hourly = $total_fixed_wage > 0 ? round($total_fixed_wage / 173.0) : 0;

$est_comp = $is_pkwt ? hrd_contract_calc_compensation($base_salary, $allowances, (int)$contract['duration_months']) : 0.0;
$print_wage_items = hrd_parse_wage_items($contract['wage_items_json'] ?? '');

$signed_place = trim((string)($contract['signed_place'] ?? '')) ?: '....................';
$signed_raw = $contract['signed_date'] ?: $contract['start_date'];
$signed_date = hrd_format_date_id($signed_raw);
$day_names = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
$signed_day = $day_names[(int)date('N', strtotime($signed_raw))] ?? '........';

$ttl = trim(($contract['employee_birth_place'] ?? '') . (!empty($contract['employee_birth_date']) ? ', ' . hrd_format_date_id($contract['employee_birth_date']) : ''), ', ');
$job_lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($contract['job_scope'] ?? '')))));

$logo_src = '';
if (!empty($co['company_logo'])) {
    $raw_logo = trim((string)$co['company_logo']);
    $logo_src = preg_match('/^https?:\/\//i', $raw_logo) ? $raw_logo : ltrim(str_replace(' ', '%20', $raw_logo), '/');
}

$dots = '<span class="dots">........................................................</span>';
$rp = fn($v): string => 'Rp ' . number_format((float)$v, 0, ',', '.');
$edit_url = 'index.php?page=admin_hrd&tab=contracts&edit_id=' . (int)$contract['id'];

// Pre-print completeness checklist
$missing_items = [];
if (trim((string)($contract['employee_nik'] ?? '')) === '') $missing_items[] = 'NIK KTP pekerja (akan dicetak titik-titik manual)';
if ($ttl === '') $missing_items[] = 'Tempat & tanggal lahir pekerja';
if (trim((string)($contract['employee_address'] ?? '')) === '') $missing_items[] = 'Alamat sesuai KTP';
if (trim((string)($contract['employee_phone'] ?? '')) === '') $missing_items[] = 'No. HP / WhatsApp pekerja';
if (empty($job_lines)) $missing_items[] = 'Uraian tugas / jobdesk';
if ($base_salary <= 0) $missing_items[] = 'Nominal Gaji Pokok (saat ini Rp 0)';
if (trim((string)($contract['signer_name'] ?? '')) === '') $missing_items[] = 'Nama perwakilan penandatangan perusahaan';
if ($is_pkwt && $pkwt_basis === 'project' && $pkwt_project_name === '') $missing_items[] = 'Nama proyek/pekerjaan tertentu (PKWT Proyek)';
if ($is_pkwt && !empty($contract['start_date']) && !empty($contract['end_date']) && date('d', strtotime($contract['start_date'])) === date('d', strtotime($contract['end_date']))) {
    $suggested_end = date('Y-m-d', strtotime($contract['end_date'] . ' -1 day'));
    $missing_items[] = 'Tanggal berakhir (' . hrd_format_date_id($contract['end_date']) . ') terhitung kelebihan 1 hari kalender. Untuk masa bulan penuh dari ' . hrd_format_date_id($contract['start_date']) . ', sebaiknya berakhir pada ' . hrd_format_date_id($suggested_end) . '.';
}
if ($work_days_sys === 6 && preg_match('/senin\s*[-–]\s*sabtu/i', $work_hours) && !preg_match('/sabtu\s*(pukul|jam|:|\d)/i', $work_hours)) {
    $missing_items[] = 'Jam kerja 6 hari belum merinci jam kerja hari Sabtu (5 jam). Disarankan: Senin – Jumat pukul 08.00 – 16.00 WIB (istirahat 1 jam) dan Sabtu pukul 08.00 – 13.00 WIB.';
}
if (empty($contract['bpjs_kesehatan']) || empty($contract['bpjs_ketenagakerjaan'])) {
    $missing_items[] = 'Program jaminan sosial wajib (BPJS Kesehatan dan/atau BPJS Ketenagakerjaan) belum dicentang lengkap. Badan usaha PT wajib mengikutsertakan pekerja pada kedua program sesuai UU BPJS.';
}
$base_wage_ratio_warn = ($total_fixed_wage > 0 && ($base_salary / $total_fixed_wage) < 0.75);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review &amp; Cetak <?= htmlspecialchars($contract['contract_type']) ?> - <?= htmlspecialchars($contract['employee_name']) ?> (<?= htmlspecialchars($contract['contract_number']) ?>)</title>
    <style>
        @page { size: A4 portrait; margin: 16mm 18mm; }
        * { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body {
            font-family: "Times New Roman", Georgia, serif;
            font-size: 10.5pt;
            line-height: 1.46;
            color: #111827;
            margin: 0;
            padding: 0 0 64px;
            background: #e9eef5;
        }

        /* Screen-only toolbar & review panel */
        .no-print { font-family: "Segoe UI", Arial, sans-serif; }
        .toolbar {
            position: sticky;
            top: 0;
            z-index: 30;
            background: #0f2a52;
            color: #fff;
            padding: 10px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            box-shadow: 0 2px 10px rgba(15, 23, 42, .22);
        }
        .tb-group { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .tb-title { font-size: 13px; font-weight: 600; opacity: .92; margin-left: 6px; }
        .btn {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 7px 14px; border-radius: 6px;
            font-size: 12.5px; font-weight: 600; cursor: pointer;
            text-decoration: none; border: 1px solid rgba(255,255,255,.3);
            background: rgba(255,255,255,.12); color: #fff;
        }
        .btn:hover { background: rgba(255,255,255,.22); }
        .btn-primary { background: #fff; color: #0f2a52; border-color: #fff; }
        .btn-primary:hover { background: #e2e8f0; }

        .review-card {
            max-width: 210mm;
            margin: 18px auto 14px;
            background: #fff;
            border: 1px solid #cbd5e1;
            border-top: 4px solid #1d4ed8;
            border-radius: 8px;
            padding: 14px 18px;
            box-shadow: 0 4px 18px rgba(15,23,42,.08);
        }
        .review-head {
            display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;
            padding-bottom: 10px; border-bottom: 1px solid #e2e8f0; margin-bottom: 10px;
        }
        .review-head h2 { margin: 0; font-size: 14.5px; color: #0f2a52; }
        .r-badge {
            display: inline-block; padding: 3px 9px; border-radius: 999px;
            font-size: 11px; font-weight: 700;
        }
        .r-ok { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
        .r-warn { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
        .review-grid {
            display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; font-size: 11.5px;
        }
        @media (max-width: 780px) { .review-grid { grid-template-columns: repeat(2, 1fr); } }
        .r-box {
            border: 1px solid #e2e8f0; background: #f8fafc; border-radius: 6px; padding: 7px 9px;
        }
        .r-box .lbl { font-size: 10px; text-transform: uppercase; letter-spacing: .03em; color: #64748b; font-weight: 700; }
        .r-box .val { font-size: 12px; font-weight: 700; color: #0f172a; margin-top: 2px; }
        .r-box .sub { font-size: 10.5px; color: #475569; margin-top: 2px; line-height: 1.3; }
        .checklist {
            margin-top: 10px; padding: 8px 11px; border-radius: 6px; font-size: 11.5px; line-height: 1.45;
        }
        .checklist.ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .checklist.warn { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
        .checklist ul { margin: 4px 0 0 18px; padding: 0; }
        .checklist a { color: #1d4ed8; font-weight: 700; text-decoration: none; }

        /* Legal A4 Sheet */
        .sheet {
            max-width: 210mm;
            margin: 0 auto;
            background: #fff;
            padding: 16mm 18mm 18mm;
            box-shadow: 0 6px 26px rgba(15, 23, 42, .12);
        }
        .kop {
            display: flex; align-items: center; gap: 14px;
            border-bottom: 3px double #111827;
            padding-bottom: 10px; margin-bottom: 14px;
        }
        .kop img { max-height: 50px; max-width: 130px; object-fit: contain; flex-shrink: 0; }
        .kop-text { flex: 1; text-align: center; }
        .kop-name { font-size: 15pt; font-weight: 700; text-transform: uppercase; letter-spacing: .3px; }
        .kop-sub { font-size: 9pt; color: #374151; line-height: 1.3; }
        .title-block { text-align: center; margin: 10px 0 14px; }
        .title-block h1 { font-size: 12.5pt; margin: 0; text-decoration: underline; text-transform: uppercase; letter-spacing: .3px; }
        .title-block .num { font-size: 10pt; margin-top: 3px; font-weight: 700; }
        .pasal { margin-top: 12px; page-break-inside: avoid; break-inside: avoid; }
        .pasal-title {
            text-align: center; font-weight: 700; text-transform: uppercase;
            font-size: 10.2pt; margin: 0 0 5px; letter-spacing: .2px;
        }
        .pasal-title span { display: block; font-size: 9.8pt; }
        table.meta { width: 100%; border-collapse: collapse; margin: 4px 0 8px; font-size: 10.2pt; }
        table.meta td { padding: 1.5px 4px; vertical-align: top; }
        table.meta td.lbl { width: 168px; }
        table.meta td.sep { width: 12px; text-align: center; }
        table.wage { width: 100%; border-collapse: collapse; margin: 4px 0 6px; font-size: 9.8pt; }
        table.wage td { padding: 3px 6px; border: 1px solid #cbd5e1; vertical-align: top; }
        table.wage td.num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; width: 150px; }
        table.wage tr.tot td { font-weight: 700; background: #f8fafc; }
        ol, ul { margin: 3px 0 6px 18px; padding: 0; }
        ol.alpha { list-style-type: lower-alpha; margin-top: 2px; }
        li { margin-bottom: 3px; text-align: justify; }
        p { margin: 3px 0 6px; text-align: justify; }
        .dots { color: #64748b; letter-spacing: .5px; }
        .chk { font-family: "DejaVu Sans", "Segoe UI Symbol", Arial, sans-serif; font-size: 10pt; margin-right: 4px; }
        .sign-grid {
            display: grid; grid-template-columns: 1fr 1fr; gap: 36px;
            margin-top: 22px; page-break-inside: avoid; break-inside: avoid;
        }
        .sign-box { text-align: center; font-size: 10.2pt; }
        .sign-space { height: 68px; display: flex; align-items: center; justify-content: center; }
        .materai { border: 1px dashed #6b7280; padding: 6px 10px; font-size: 8pt; color: #4b5563; display: inline-block; }
        .stamp-only { font-size: 8pt; color: #64748b; font-style: italic; }
        .rangkap-tag { text-align: right; font-family: "Segoe UI", Arial, sans-serif; font-size: 8pt; color: #475569; font-weight: 600; letter-spacing: .02em; margin-bottom: 6px; }
        .btn-rangkap.active { background: #2563eb; border-color: #93c5fd; color: #fff; }
        .hidden-slot { display: none !important; }
        .disnaker-note {
            margin-top: 12px; font-size: 8.2pt; color: #475569; border-top: 1px solid #cbd5e1;
            padding-top: 6px; font-family: "Segoe UI", Arial, sans-serif;
        }
        @media print {
            body { background: #fff; padding: 0; font-size: 10pt; line-height: 1.42; }
            .no-print { display: none !important; }
            .sheet { box-shadow: none; padding: 0; max-width: none; }
        }
    </style>
</head>
<body>

<!-- Screen-only Sticky Toolbar -->
<div class="toolbar no-print">
    <div class="tb-group">
        <a href="<?= htmlspecialchars($back_url) ?>" class="btn">&larr; Kembali</a>
        <span class="tb-title"><?= $is_review ? 'Review Sebelum Cetak' : 'Pratinjau Cetak' ?> &middot; <?= htmlspecialchars($contract['contract_number']) ?></span>
    </div>
    <div class="tb-group">
        <button type="button" id="btnRangkap1" class="btn btn-rangkap <?= $rangkap === 1 ? 'active' : '' ?>" onclick="setRangkap(1)">Rangkap 1 (Arsip PT)</button>
        <button type="button" id="btnRangkap2" class="btn btn-rangkap <?= $rangkap === 2 ? 'active' : '' ?>" onclick="setRangkap(2)">Rangkap 2 (Arsip Karyawan)</button>
        <?php if ($scope_role === 'admin'): ?>
            <a href="<?= htmlspecialchars($edit_url) ?>" class="btn">Edit Data Kontrak</a>
        <?php endif; ?>
        <button type="button" class="btn btn-primary" onclick="window.print()">Konfirmasi &amp; Cetak / Simpan PDF</button>
    </div>
</div>

<!-- Screen-only Pre-Print Review Summary Card -->
<div class="review-card no-print">
    <div class="review-head">
        <div>
            <h2>Review Kelengkapan Dokumen Sebelum Cetak</h2>
        </div>
        <span class="r-badge <?= empty($missing_items) && !$base_wage_ratio_warn ? 'r-ok' : 'r-warn' ?>">
            <?= empty($missing_items) && !$base_wage_ratio_warn ? '✓ Siap Cetak' : 'Perlu Dicek (' . (count($missing_items) + ($base_wage_ratio_warn ? 1 : 0)) . ' catatan)' ?>
        </span>
    </div>
    <div class="review-grid">
        <div class="r-box">
            <div class="lbl">Dokumen &amp; Status</div>
            <div class="val"><?= htmlspecialchars($contract['contract_type']) ?> &middot; <?= htmlspecialchars($contract['status']) ?></div>
            <div class="sub"><?= htmlspecialchars($contract['contract_number']) ?><br><?= $is_pkwt ? ($pkwt_basis === 'project' ? 'Basis: Selesainya Pekerjaan' : 'Basis: Jangka Waktu (' . (int)$contract['duration_months'] . ' bln)') : 'Karyawan Tetap (PKWTT)' ?></div>
        </div>
        <div class="r-box">
            <div class="lbl">Pekerja &amp; Jabatan</div>
            <div class="val"><?= htmlspecialchars($contract['employee_name']) ?></div>
            <div class="sub"><?= htmlspecialchars($contract['job_title']) ?><?= !empty($contract['department']) ? ' · ' . htmlspecialchars($contract['department']) : '' ?><br><?= $work_days_sys ?> hari kerja (&divide; <?= $absent_divisor ?>)</div>
        </div>
        <div class="r-box">
            <div class="lbl">Struktur Upah</div>
            <div class="val"><?= $rp($total_fixed_wage) ?> / bln</div>
            <div class="sub">Pokok <?= $rp($base_salary) ?> &middot; Tetap <?= $rp($allowances) ?><br>Harian: Makan <?= $rp($meal_daily) ?>, Transport <?= $rp($transport_daily) ?></div>
        </div>
        <div class="r-box">
            <div class="lbl">Disiplin &amp; NDA (PP 36/2021)</div>
            <div class="val">Pot. Mangkir <?= $rp($absent_per_day) ?>/hr</div>
            <div class="sub">Telat &gt; <?= $late_tol ?> mnt: <?= $rp($late_penalty) ?><?= $late_cut_meal ? ' + uang makan' : '' ?><br>Maks pot. 50% (<?= $rp($max_deduction_50) ?>) &middot; NDA <?= $nda_years ?> thn<br><?= $overtime_eligible ? 'Lembur: 1/173 (' . $rp($ot_hourly) . '/jam)' : 'Lembur: Pengecualian Pasal 27(3)' ?></div>
        </div>
    </div>

    <?php if (empty($missing_items) && !$base_wage_ratio_warn): ?>
        <div class="checklist ok">
            <strong>Semua data wajib sudah lengkap.</strong> Silakan periksa isi pasal di bawah ini, lalu klik tombol <strong>Konfirmasi &amp; Cetak / Simpan PDF</strong> di kanan atas.
        </div>
    <?php else: ?>
        <div class="checklist warn">
            <strong>Catatan Review Sebelum Cetak:</strong>
            <ul>
                <?php if ($base_wage_ratio_warn): ?>
                    <li>Gaji pokok saat ini kurang dari 75% total upah tetap (Gaji Pokok + Tunjangan Tetap). Sesuai Pasal 7 ayat (2) PP 36/2021, gaji pokok paling sedikit 75%.</li>
                <?php endif; ?>
                <?php foreach ($missing_items as $mi): ?>
                    <li><?= htmlspecialchars($mi) ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($scope_role === 'admin'): ?>
                <div style="margin-top:6px;"><a href="<?= htmlspecialchars($edit_url) ?>">&rarr; Lengkapi data di Form Edit Kontrak</a></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Formal A4 15-Pasal Contract Document -->
<div class="sheet">
    <div id="rangkapSheetLabel" class="rangkap-tag"><?= $rangkap === 2 ? 'Rangkap 2 — Arsip Karyawan (Meterai pada Pihak Pertama)' : 'Rangkap 1 — Arsip Perusahaan (Meterai pada Pihak Kedua)' ?></div>
    <div class="kop">
        <?php if ($logo_src !== ''): ?>
            <img src="<?= htmlspecialchars($logo_src) ?>" alt="Logo">
        <?php endif; ?>
        <div class="kop-text">
            <div class="kop-name"><?= htmlspecialchars($co['company_name'] ?? 'Perusahaan') ?></div>
            <?php if (!empty($co['company_tagline'])): ?>
                <div class="kop-sub"><?= htmlspecialchars($co['company_tagline']) ?></div>
            <?php endif; ?>
            <?php if (!empty($co['company_address']) || !empty($co['company_contact'])): ?>
                <div class="kop-sub"><?= htmlspecialchars(trim(($co['company_address'] ?? '') . (!empty($co['company_contact']) ? ' | Telp/WA: ' . $co['company_contact'] : ''), ' |')) ?></div>
            <?php endif; ?>
            <?php if (!empty($co['isp_license_number'])): ?>
                <div class="kop-sub">No. Izin Komdigi / NIB: <?= htmlspecialchars($co['isp_license_number']) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="title-block">
        <h1><?= $is_pkwt ? 'PERJANJIAN KERJA WAKTU TERTENTU (PKWT)' : 'PERJANJIAN KERJA WAKTU TIDAK TERTENTU (PKWTT)' ?></h1>
        <div class="num">Nomor: <?= htmlspecialchars($contract['contract_number']) ?></div>
    </div>

    <p>Pada hari ini, <strong><?= htmlspecialchars($signed_day) ?></strong>, tanggal <strong><?= htmlspecialchars($signed_date) ?></strong>, bertempat di <strong><?= htmlspecialchars($signed_place) ?></strong>, telah dibuat dan ditandatangani Perjanjian Kerja <?= $is_pkwt ? 'Waktu Tertentu (selanjutnya disebut &ldquo;Perjanjian&rdquo;)' : 'Waktu Tidak Tertentu (selanjutnya disebut &ldquo;Perjanjian&rdquo;)' ?> oleh dan antara:</p>

    <table class="meta">
        <tr><td class="lbl">1. <strong>Nama Perusahaan</strong></td><td class="sep">:</td><td><strong><?= htmlspecialchars($co['company_name'] ?? '-') ?></strong></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Bidang Usaha</td><td class="sep">:</td><td><?= htmlspecialchars($business_field) ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Alamat Perusahaan</td><td class="sep">:</td><td><?= htmlspecialchars($co['company_address'] ?: '-') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Diwakili oleh / Nama</td><td class="sep">:</td><td><strong><?= !empty($contract['signer_name']) ? htmlspecialchars($contract['signer_name']) : $dots ?></strong></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Jabatan</td><td class="sep">:</td><td><?= htmlspecialchars($contract['signer_title'] ?: 'Direktur / Pimpinan') ?></td></tr>
    </table>
    <p>Bertindak untuk dan atas nama perusahaan tersebut di atas, selanjutnya disebut <strong>&ldquo;PIHAK PERTAMA&rdquo;</strong> atau <strong>&ldquo;PERUSAHAAN&rdquo;</strong>.</p>

    <table class="meta">
        <tr><td class="lbl">2. <strong>Nama Lengkap</strong></td><td class="sep">:</td><td><strong><?= !empty($contract['employee_name']) ? htmlspecialchars($contract['employee_name']) : $dots ?></strong></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;NIK (KTP)</td><td class="sep">:</td><td><?= !empty($contract['employee_nik']) ? htmlspecialchars($contract['employee_nik']) : $dots ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Tempat, Tanggal Lahir</td><td class="sep">:</td><td><?= $ttl !== '' ? htmlspecialchars($ttl) : $dots ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Jenis Kelamin</td><td class="sep">:</td><td><?= htmlspecialchars($contract['employee_gender'] ?: 'Laki-laki') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Alamat Sesuai KTP</td><td class="sep">:</td><td><?= !empty($contract['employee_address']) ? htmlspecialchars($contract['employee_address']) : $dots ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;No. Telepon / WA</td><td class="sep">:</td><td><?= !empty($contract['employee_phone']) ? htmlspecialchars($contract['employee_phone']) : $dots ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Jabatan / Posisi</td><td class="sep">:</td><td><strong><?= htmlspecialchars($contract['job_title']) ?></strong><?= !empty($contract['department']) ? ' (' . htmlspecialchars($contract['department']) . ')' : '' ?></td></tr>
    </table>
    <p>Bertindak untuk dan atas nama dirinya sendiri, selanjutnya disebut <strong>&ldquo;PIHAK KEDUA&rdquo;</strong> atau <strong>&ldquo;KARYAWAN&rdquo;</strong>.</p>

    <p>PIHAK PERTAMA dan PIHAK KEDUA secara bersama-sama disebut <strong>&ldquo;PARA PIHAK&rdquo;</strong>. PARA PIHAK sepakat untuk mengikatkan diri dalam Perjanjian ini dengan syarat dan ketentuan sebagai berikut:</p>

    <!-- PASAL 1 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 1<span>Dasar Hukum dan Jenis Perjanjian</span></div>
        <ol>
            <li>Perjanjian ini adalah <?= $is_pkwt ? 'Perjanjian Kerja Waktu Tertentu (PKWT)' : 'Perjanjian Kerja Waktu Tidak Tertentu (PKWTT)' ?> yang tunduk pada ketentuan UU Nomor 13 Tahun 2003 tentang Ketenagakerjaan sebagaimana telah diubah melalui UU Nomor 6 Tahun 2023 (UU Cipta Kerja), PP Nomor 35 Tahun 2021, PP Nomor 36 Tahun 2021 jo. PP Nomor 51 Tahun 2023 tentang Pengupahan, serta peraturan perusahaan yang berlaku.</li>
            <?php if ($is_pkwt): ?>
                <li>Sesuai Pasal 12 ayat (1) PP Nomor 35 Tahun 2021, Perjanjian ini <strong>tidak mensyaratkan masa percobaan kerja (<em>probation</em>)</strong>.</li>
                <li>PIHAK PERTAMA akan mencatatkan Perjanjian ini kepada instansi ketenagakerjaan (Disnaker) sesuai Pasal 14 PP Nomor 35 Tahun 2021.</li>
            <?php else: ?>
                <li>Perjanjian ini menetapkan status hubungan kerja tetap (PKWTT) sesuai peraturan perundang-undangan ketenagakerjaan Republik Indonesia.</li>
            <?php endif; ?>
        </ol>
    </div>

    <!-- PASAL 2 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 2<span>Jangka Waktu dan Jenis <?= $is_pkwt ? 'PKWT' : 'PKWTT' ?></span></div>
        <?php if ($is_pkwt): ?>
            <ol>
                <li>Perjanjian ini dibuat berdasarkan:
                    <ul style="list-style:none;margin-left:4px;">
                        <li><span class="chk"><?= $pkwt_basis === 'duration' ? '&#9745;' : '&#9744;' ?></span> <strong>Jangka Waktu Tertentu</strong>, selama <strong><?= (int)$contract['duration_months'] ?> (<?= htmlspecialchars(hrd_terbilang((int)$contract['duration_months'])) ?>) bulan</strong>, terhitung mulai tanggal <strong><?= hrd_format_date_id($contract['start_date']) ?></strong> sampai dengan tanggal <strong><?= hrd_format_date_id($contract['end_date']) ?></strong>.</li>
                        <li><span class="chk"><?= $pkwt_basis === 'project' ? '&#9745;' : '&#9744;' ?></span> <strong>Selesainya Suatu Pekerjaan Tertentu</strong>, yaitu pekerjaan <strong><?= $pkwt_project_name !== '' ? htmlspecialchars($pkwt_project_name) : $dots ?></strong>, dengan estimasi sejak tanggal <strong><?= hrd_format_date_id($contract['start_date']) ?></strong> s.d. <strong><?= hrd_format_date_id($contract['end_date']) ?></strong>. Apabila pekerjaan selesai lebih cepat dari estimasi, Perjanjian berakhir demi hukum saat pekerjaan dinyatakan selesai secara tertulis oleh PIHAK PERTAMA.</li>
                    </ul>
                </li>
                <li>Perjanjian ini dapat diperpanjang berdasarkan kesepakatan tertulis PARA PIHAK dengan ketentuan total jangka waktu PKWT beserta perpanjangannya tidak melebihi <strong>5 (lima) tahun</strong> sesuai Pasal 8 PP Nomor 35 Tahun 2021.</li>
                <li>Pihak yang bermaksud memperpanjang atau tidak memperpanjang Perjanjian ini wajib memberitahukan secara tertulis sekurang-kurangnya <strong>14 (empat belas) hari kalender</strong> sebelum jangka waktu Perjanjian berakhir.</li>
            </ol>
        <?php else: ?>
            <ol>
                <li>Perjanjian ini berlaku untuk waktu tidak tertentu (karyawan tetap) terhitung mulai tanggal <strong><?= hrd_format_date_id($contract['start_date']) ?></strong>.</li>
                <?php if ((int)$contract['probation_months'] > 0): ?>
                    <li>Sesuai Pasal 60 UU Nomor 13 Tahun 2003, PIHAK KEDUA menjalani masa percobaan (<em>probation</em>) selama <strong><?= (int)$contract['probation_months'] ?> (<?= htmlspecialchars(hrd_terbilang((int)$contract['probation_months'])) ?>) bulan</strong> dengan upah penuh tidak kurang dari upah minimum yang berlaku.</li>
                <?php else: ?>
                    <li>Perjanjian ini berlaku efektif langsung tanpa masa percobaan (<em>probation</em>).</li>
                <?php endif; ?>
            </ol>
        <?php endif; ?>
    </div>

    <!-- PASAL 3 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 3<span>Jabatan, Lingkup Pekerjaan, dan Lokasi Penempatan</span></div>
        <ol>
            <li>PIHAK PERTAMA mempekerjakan PIHAK KEDUA sebagai <strong><?= htmlspecialchars($contract['job_title']) ?></strong><?= !empty($contract['department']) ? ' pada divisi <strong>' . htmlspecialchars($contract['department']) . '</strong>' : '' ?>.</li>
            <li>Lingkup pekerjaan (<em>Job Description</em>) utama PIHAK KEDUA meliputi:
                <?php if (!empty($job_lines)): ?>
                    <ol class="alpha">
                        <?php foreach ($job_lines as $jl): ?>
                            <li><?= htmlspecialchars($jl) ?></li>
                        <?php endforeach; ?>
                        <li>Melaksanakan tugas tambahan yang sah dan wajar dari PIHAK PERTAMA sepanjang berkaitan dengan kepentingan operasional Perusahaan.</li>
                    </ol>
                <?php else: ?>
                    melaksanakan seluruh tugas sesuai jabatan, SOP, dan instruksi kerja yang berlaku di Perusahaan.
                <?php endif; ?>
            </li>
            <li>Lokasi penempatan kerja PIHAK KEDUA adalah di <strong><?= htmlspecialchars($contract['work_location'] ?: ($co['company_address'] ?: 'Kantor & Area Operasional Perusahaan')) ?></strong>, dan PIHAK KEDUA bersedia ditugaskan di area layanan Perusahaan lainnya sesuai kebutuhan operasional.</li>
        </ol>
    </div>

    <!-- PASAL 4 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 4<span>Hari Kerja, Jam Kerja, Istirahat, Cuti, dan Kerja Lembur</span></div>
        <ol>
            <li>Sistem hari kerja yang berlaku adalah <strong><?= $work_days_sys === 5 ? '5 (lima) hari kerja per minggu (Senin s.d. Jumat, 8 jam/hari, 40 jam/minggu)' : '6 (enam) hari kerja per minggu (Senin s.d. Sabtu, 7 jam/hari dan Sabtu 5 jam, total 40 jam/minggu)' ?></strong>.</li>
            <li>Jam operasional kerja ditetapkan: <strong><?= htmlspecialchars($work_hours) ?></strong> (atau sesuai jadwal shift tertulis yang ditetapkan Perusahaan), dengan waktu istirahat selama 1 (satu) jam yang tidak dihitung sebagai jam kerja efektif.</li>
            <li>PIHAK KEDUA wajib melakukan pencatatan kehadiran (<em>clock-in</em> dan <em>clock-out</em>) melalui aplikasi absensi resmi Perusahaan setiap hari kerja.</li>
            <li>PIHAK KEDUA berhak atas istirahat mingguan sebanyak <strong><?= $weekly_off_days ?> (<?= htmlspecialchars(hrd_terbilang($weekly_off_days)) ?>) hari per minggu</strong>, cuti tahunan sebanyak <strong><?= $annual_leave_days ?> (<?= htmlspecialchars(hrd_terbilang($annual_leave_days)) ?>) hari kerja per tahun</strong> sesuai ketentuan hukum dan kebijakan Perusahaan, serta hari libur resmi nasional.</li>
            <?php if ($overtime_eligible): ?>
            <li><strong>Waktu Kerja Lembur &amp; Upah Lembur (Pasal 26&ndash;32 PP Nomor 35 Tahun 2021):</strong>
                <ol class="alpha">
                    <li>Kerja lembur hanya sah apabila dilaksanakan berdasarkan perintah tertulis/digital dari PIHAK PERTAMA dan persetujuan PIHAK KEDUA (Pasal 28 PP 35/2021).</li>
                    <li>Waktu kerja lembur paling lama <strong>4 (empat) jam dalam 1 (satu) hari</strong> dan <strong>18 (delapan belas) jam dalam 1 (satu) minggu</strong>, tidak termasuk kerja lembur pada hari istirahat mingguan atau hari libur resmi (Pasal 26 PP 35/2021).</li>
                    <li>Apabila kerja lembur berlangsung selama <strong>4 (empat) jam atau lebih</strong>, PIHAK PERTAMA wajib menyediakan makanan dan minuman paling sedikit <strong>1.400 (seribu empat ratus) kilokalori</strong> yang tidak dapat digantikan dengan uang (Pasal 29 PP 35/2021).</li>
                    <li>Perhitungan upah lembur menggunakan dasar <strong>Upah Sejam = 1/173 &times; Upah Tetap Sebulan</strong> (Gaji Pokok + Tunjangan Tetap<?= $ot_hourly > 0 ? ', yaitu <strong>' . $rp($ot_hourly) . ' / jam</strong>' : '' ?>) dengan tarif pengali Pasal 31 PP 35/2021:
                        <ul style="margin-top:2px;">
                            <li><strong>Hari kerja biasa:</strong> jam ke-1 = <strong>1,5&times;</strong> upah sejam; jam ke-2 dst. = <strong>2&times;</strong> upah sejam.</li>
                            <?php if ($work_days_sys === 5): ?>
                            <li><strong>Hari istirahat mingguan / libur resmi (5 hari kerja):</strong> jam ke-1 s.d. ke-8 = <strong>2&times;</strong>; jam ke-9 = <strong>3&times;</strong>; jam ke-10 s.d. ke-12 = <strong>4&times;</strong> upah sejam.</li>
                            <?php else: ?>
                            <li><strong>Hari istirahat mingguan / libur resmi (6 hari kerja):</strong> jam ke-1 s.d. ke-7 = <strong>2&times;</strong>; jam ke-8 = <strong>3&times;</strong>; jam ke-9 s.d. ke-11 = <strong>4&times;</strong> upah sejam (bila jatuh pada hari kerja terpendek/Sabtu: jam 1&ndash;5 = 2&times;, jam 6 = 3&times;, jam 7&ndash;9 = 4&times;).</li>
                            <?php endif; ?>
                        </ul>
                    </li>
                </ol>
            </li>
            <?php else: ?>
            <li><strong>Ketentuan Pengecualian Upah Lembur (Pasal 27 ayat (3) PP Nomor 35 Tahun 2021):</strong> Karena posisi PIHAK KEDUA memiliki tanggung jawab manajerial/pemikir/pengendali operasional tertentu dengan waktu kerja tidak terbatas dan tingkat upah lebih tinggi, PIHAK KEDUA tidak berhak atas upah lembur sepanjang masih dalam lingkup tanggung jawab jabatannya.</li>
            <?php endif; ?>
        </ol>
    </div>

    <!-- PASAL 5 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 5<span>Struktur Upah, Tunjangan, dan Pembayaran</span></div>
        <ol>
            <li>PIHAK PERTAMA memberikan upah dan tunjangan kepada PIHAK KEDUA dengan rincian sebagai berikut:
                <table class="wage">
                    <tr><td><strong>Gaji Pokok</strong> / bulan</td><td class="num"><strong><?= $base_salary > 0 ? $rp($base_salary) : 'Rp ....................' ?></strong></td></tr>
                    <?php if (!empty($print_wage_items)): ?>
                        <?php foreach ($print_wage_items as $pwi): ?>
                            <tr><td>Tunjangan Tetap &mdash; <?= htmlspecialchars($pwi['label']) ?> / bulan</td><td class="num"><?= $rp($pwi['amount']) ?></td></tr>
                        <?php endforeach; ?>
                    <?php elseif ($allowances > 0): ?>
                        <tr><td>Tunjangan Tetap <?= !empty($contract['allowance_detail']) ? '(' . htmlspecialchars($contract['allowance_detail']) . ')' : '' ?> / bulan</td><td class="num"><?= $rp($allowances) ?></td></tr>
                    <?php endif; ?>
                    <tr class="tot"><td>Total Upah Tetap (Gaji Pokok + Tunjangan Tetap) / bulan</td><td class="num"><?= $total_fixed_wage > 0 ? $rp($total_fixed_wage) : 'Rp ....................' ?></td></tr>
                    <tr><td>Tunjangan Tidak Tetap &mdash; Uang Makan (berbasis kehadiran aktual)</td><td class="num"><?= $meal_daily > 0 ? $rp($meal_daily) . ' / hari' : 'Rp ............ / hari' ?></td></tr>
                    <tr><td>Tunjangan Tidak Tetap &mdash; Uang Transport (berbasis kehadiran aktual)</td><td class="num"><?= $transport_daily > 0 ? $rp($transport_daily) . ' / hari' : 'Rp ............ / hari' ?></td></tr>
                </table>
                <?php if ($total_fixed_wage > 0): ?>
                    <span style="font-size:9pt;color:#475569;"><em>Terbilang (upah tetap): <?= htmlspecialchars(ucfirst(hrd_terbilang((int)round($total_fixed_wage)))) ?> rupiah per bulan. Besarnya Gaji Pokok paling sedikit 75% dari jumlah Gaji Pokok dan Tunjangan Tetap sesuai Pasal 7 ayat (2) PP Nomor 36 Tahun 2021.</em></span>
                <?php endif; ?>
            </li>
            <li>Tunjangan Tidak Tetap harian hanya dibayarkan berdasarkan jumlah hari kehadiran efektif PIHAK KEDUA dan <strong>tidak dibayarkan</strong> apabila PIHAK KEDUA tidak masuk kerja (mangkir, izin pribadi, cuti, atau sakit di luar ketentuan khusus Perusahaan).</li>
            <li>Pembayaran upah dilakukan setiap <strong><?= htmlspecialchars($pay_day_label) ?></strong> melalui transfer bank ke rekening PIHAK KEDUA atau metode resmi Perusahaan lainnya disertai rincian slip gaji. Apabila jatuh pada hari libur, pembayaran dilakukan pada hari kerja sebelumnya.</li>
            <li>PIHAK KEDUA berhak atas Tunjangan Hari Raya (THR) Keagamaan sesuai ketentuan peraturan menteri ketenagakerjaan yang berlaku.</li>
            <li>PIHAK PERTAMA mengikutsertakan PIHAK KEDUA dalam program
                <?= !empty($contract['bpjs_kesehatan']) ? '<strong>BPJS Kesehatan</strong>' : '' ?><?= (!empty($contract['bpjs_kesehatan']) && !empty($contract['bpjs_ketenagakerjaan'])) ? ' dan ' : '' ?><?= !empty($contract['bpjs_ketenagakerjaan']) ? '<strong>BPJS Ketenagakerjaan</strong>' : '' ?><?= (empty($contract['bpjs_kesehatan']) && empty($contract['bpjs_ketenagakerjaan'])) ? 'jaminan sosial sesuai kesepakatan dan peraturan perundang-undangan' : ' sesuai peraturan perundang-undangan' ?>, dengan rincian pembagian iuran sebagai berikut:
                <ol class="alpha">
                    <?php if (!empty($contract['bpjs_kesehatan'])): ?>
                    <li><strong>BPJS Kesehatan</strong> (Perpres No. 82/2018 jo. Perpres No. 64/2020): total iuran <strong>5%</strong> dari upah tetap bulanan (batas atas perhitungan Rp 12.000.000/bulan), dengan rincian <strong>4% ditanggung PIHAK PERTAMA</strong> dan <strong>1% dipotong dari upah PIHAK KEDUA</strong>.</li>
                    <?php endif; ?>
                    <?php if (!empty($contract['bpjs_ketenagakerjaan'])): ?>
                    <li><strong>BPJS Ketenagakerjaan</strong> (PP No. 44/2015, PP No. 45/2015, PP No. 46/2015, PP No. 37/2021):
                        <ul style="margin-top:2px;">
                            <li><strong>JKK</strong> (0,24%&ndash;1,74% sesuai tingkat risiko) dan <strong>JKM</strong> (0,30%): ditanggung penuh 100% oleh PIHAK PERTAMA.</li>
                            <li><strong>JHT</strong> (5,7%): <strong>3,7% ditanggung PIHAK PERTAMA</strong> dan <strong>2% dipotong dari upah PIHAK KEDUA</strong>.</li>
                            <li><strong>JP</strong> (3%, sesuai skala usaha &amp; batas atas upah berlaku): <strong>2% ditanggung PIHAK PERTAMA</strong> dan <strong>1% dipotong dari upah PIHAK KEDUA</strong>.</li>
                            <li><strong>JKP</strong> (Jaminan Kehilangan Pekerjaan): tanpa potongan tambahan bagi PIHAK KEDUA.</li>
                        </ul>
                    </li>
                    <?php endif; ?>
                    <li>Porsi iuran kewajiban PIHAK KEDUA serta PPh Pasal 21 dipotong langsung dari upah bulanan sesuai ketentuan perundang-undangan dan tercantum pada slip gaji (di luar batas potongan 50% Pasal 65 PP 36/2021).</li>
                </ol>
            </li>
        </ol>
    </div>

    <!-- PASAL 6 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 6<span>Ketentuan Potongan Upah, Denda, dan Disiplin Kerja</span></div>
        <p>Berdasarkan Pasal 40, Pasal 58, Pasal 59, Pasal 63, dan Pasal 65 PP Nomor 36 Tahun 2021, PARA PIHAK menyepakati:</p>
        <ol>
            <li><strong>Mangkir / Alpa (Asas <em>No Work, No Pay</em>):</strong> Setiap 1 (satu) hari ketidakhadiran tanpa izin tertulis yang disetujui atasan atau tanpa surat keterangan dokter sah dikenakan potongan upah sebesar <strong>Gaji Pokok &divide; <?= $absent_divisor ?></strong> (sistem <?= $work_days_sys ?> hari kerja<?= $absent_per_day > 0 ? ', yaitu ' . $rp($absent_per_day) . ' per hari' : '' ?>), ditambah <strong>gugurnya seluruh Tunjangan Tidak Tetap harian</strong> pada hari tersebut. Mangkir selama <strong>5 (lima) hari kerja atau lebih berturut-turut</strong> tanpa keterangan sah setelah dipanggil 2 (dua) kali secara patut dan tertulis dapat dikualifikasikan mengundurkan diri sesuai Pasal 51 PP Nomor 35 Tahun 2021.</li>
            <li><strong>Keterlambatan Masuk Kerja:</strong> Toleransi keterlambatan maksimal <strong><?= $late_tol ?> (<?= htmlspecialchars(hrd_terbilang($late_tol)) ?>) menit</strong> dari jadwal masuk kerja. Keterlambatan melewati batas toleransi tanpa izin/alasan operasional yang disetujui dikenakan denda sebesar <strong><?= $rp($late_penalty) ?> per keterlambatan</strong><?= $late_cut_meal ? ' dan pemotongan Tunjangan Uang Makan harian pada hari tersebut' : '' ?>. Seluruh denda keterlambatan dikelola untuk kepentingan kesejahteraan pekerja sesuai Pasal 59 PP Nomor 36 Tahun 2021.</li>
            <li><strong>Kerusakan atau Kehilangan Aset / Alat Kerja:</strong> Kerusakan, kehilangan, atau selisih kas/material/perangkat kerja (seperti <?= htmlspecialchars($asset_ctx['examples']) ?>) akibat <strong>kesengajaan atau kelalaian berat</strong> yang dibuktikan melalui Berita Acara Pemeriksaan (BAP) wajib diganti rugi oleh PIHAK KEDUA sebesar biaya perbaikan wajar atau nilai penggantian aset.<?php if (!empty($asset_ctx['cash_handling'])): ?> <strong>Khusus Penyalahgunaan / Selisih Setoran Kas:</strong> setiap tindakan penggelapan, penahanan/keterlambatan penyetoran tanpa izin tertulis, rekayasa kuitansi/bukti bayar, atau penggunaan uang tagihan pelanggan maupun kas Perusahaan untuk kepentingan pribadi merupakan <strong>pelanggaran bersifat mendesak</strong> yang menjadi alasan <strong>Pemutusan Hubungan Kerja (PHK) seketika tanpa menunggu SP I&ndash;III</strong> sesuai <strong>Pasal 52 ayat (2) PP Nomor 35 Tahun 2021</strong>, tanpa menghapus kewajiban pengembalian penuh dan proses hukum perdata maupun pidana.<?php endif; ?></li>
            <li><strong>Batas Maksimal Pemotongan Upah (Pasal 65 PP Nomor 36 Tahun 2021):</strong> Jumlah seluruh pemotongan upah dalam 1 (satu) bulan (meliputi denda, ganti rugi kerusakan/kehilangan aset, kasbon, atau kewajiban lainnya di luar potongan mangkir <em>No Work No Pay</em> dan iuran wajib perundang-undangan) <strong>paling banyak 50% (lima puluh persen)</strong> dari setiap pembayaran upah yang seharusnya diterima PIHAK KEDUA. Sisa kewajiban dicicil pada bulan berikutnya atau diperhitungkan saat hubungan kerja berakhir.</li>
            <li><strong>Sanksi Disiplin:</strong> Pelanggaran SOP atau tata tertib dikenakan sanksi berjenjang berupa Teguran Lisan, SP I, SP II, hingga SP III (masing-masing berlaku 6 bulan), atau PHK seketika tanpa menunggu SP I&ndash;III untuk pelanggaran bersifat mendesak (seperti penggelapan, pencurian, penipuan aset atau dana Perusahaan, dan pelanggaran berat lainnya) sesuai Pasal 52 ayat (2) PP Nomor 35 Tahun 2021.</li>
        </ol>
    </div>

    <!-- PASAL 7 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 7<span>Kewajiban dan Hak Para Pihak</span></div>
        <ol>
            <li>PIHAK PERTAMA berkewajiban membayar upah, tunjangan, dan hak normatif tepat waktu, menyediakan peralatan kerja yang layak sesuai standar K3, serta memproses penggantian biaya operasional lapangan yang sah melalui mekanisme <em>reimbursement</em> resmi.</li>
            <li>PIHAK KEDUA berkewajiban melaksanakan tugas secara jujur, profesional, menjaga nama baik Perusahaan, serta mengembalikan seluruh aset, seragam, kartu identitas, perangkat kerja, dokumen, dan akses sistem milik Perusahaan dalam keadaan baik saat hubungan kerja berakhir.</li>
        </ol>
    </div>

    <!-- PASAL 8 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 8<span>Kerahasiaan Data Perusahaan (<em>Non-Disclosure Agreement</em>)</span></div>
        <ol>
            <li>Selama berlangsungnya Perjanjian maupun selama <strong><?= $nda_years ?> (<?= htmlspecialchars(hrd_terbilang($nda_years)) ?>) tahun</strong> setelah berakhirnya Perjanjian, PIHAK KEDUA wajib menjaga kerahasiaan seluruh Informasi Rahasia Perusahaan, termasuk basis data pelanggan, topologi dan kredensial jaringan/router/OLT/server, sistem billing, struktur harga, data keuangan, dan kontrak kemitraan/PKS sesuai UU Nomor 30 Tahun 2000 tentang Rahasia Dagang.</li>
            <li>PIHAK KEDUA dilarang menyalin, menyebarluaskan, menjual, atau memanfaatkan Informasi Rahasia tersebut tanpa izin tertulis dari PIHAK PERTAMA. Pelanggaran atas Pasal ini merupakan pelanggaran bersifat mendesak yang dapat berakibat PHK seketika serta tuntutan perdata maupun pidana.</li>
        </ol>
    </div>

    <!-- PASAL 9 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 9<span>Larangan Konflik Kepentingan</span></div>
        <ol>
            <li>Selama terikat Perjanjian ini, PIHAK KEDUA dilarang bekerja rangkap atau terlibat bisnis pada perusahaan kompetitor sejenis tanpa izin tertulis, dilarang menerima komisi ilegal/suap/pungutan liar dari pelanggan maupun vendor, serta dilarang membujuk pelanggan atau mitra Perusahaan untuk berpindah ke penyedia lain (<em>non-solicitation</em>) selama masa kerja maupun <strong>1 (satu) tahun</strong> setelah hubungan kerja berakhir.</li>
            <li>Setiap potensi benturan kepentingan wajib dilaporkan secara tertulis kepada PIHAK PERTAMA.</li>
        </ol>
    </div>

    <!-- PASAL 10 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 10<span>Berakhirnya Perjanjian dan Ganti Rugi Pengakhiran Dini</span></div>
        <?php if ($is_pkwt): ?>
            <ol>
                <li>Perjanjian berakhir demi hukum apabila jangka waktu berakhir atau pekerjaan selesai, PIHAK KEDUA meninggal dunia, terdapat putusan pengadilan/lembaga PPHI berkekuatan hukum tetap, atau terjadi alasan sah lainnya sesuai Pasal 61 ayat (1) UU Ketenagakerjaan jo. PP Nomor 35 Tahun 2021.</li>
                <li>Berdasarkan <strong>Pasal 62 UU Nomor 13 Tahun 2003 jo. UU Cipta Kerja</strong>, apabila salah satu pihak mengakhiri hubungan kerja <strong>sebelum berakhirnya jangka waktu PKWT</strong> bukan karena alasan sebagaimana ayat (1), maka pihak yang mengakhiri wajib membayar <strong>ganti rugi</strong> kepada pihak lainnya sebesar upah PIHAK KEDUA sampai batas waktu berakhirnya jangka waktu Perjanjian.</li>
            </ol>
        <?php else: ?>
            <ol>
                <li>Pengakhiran hubungan kerja pada PKWTT mengikuti ketentuan tata cara, alasan, serta hak pesangon, uang penghargaan masa kerja, dan uang penggantian hak sebagaimana diatur dalam UU Nomor 6 Tahun 2023 dan PP Nomor 35 Tahun 2021.</li>
                <li>PIHAK KEDUA yang mengundurkan diri atas kemauan sendiri wajib mengajukan surat pengunduran diri tertulis paling lambat 30 (tiga puluh) hari sebelumnya.</li>
            </ol>
        <?php endif; ?>
    </div>

    <!-- PASAL 11 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 11<span><?= $is_pkwt ? 'Uang Kompensasi PKWT' : 'Hak Pasca Berakhirnya Hubungan Kerja' ?></span></div>
        <?php if ($is_pkwt): ?>
            <ol>
                <li>Berdasarkan <strong>Pasal 15, Pasal 16, dan Pasal 17 PP Nomor 35 Tahun 2021</strong>, PIHAK PERTAMA wajib memberikan <strong>Uang Kompensasi</strong> kepada PIHAK KEDUA saat berakhirnya jangka waktu PKWT bagi masa kerja paling sedikit 1 (satu) bulan terus-menerus.</li>
                <li>Besaran Uang Kompensasi adalah <strong>1 (satu) bulan Upah</strong> untuk masa kerja 12 bulan terus-menerus, atau dihitung proporsional dengan rumus <code>(Masa Kerja dalam bulan &divide; 12) &times; 1 Bulan Upah</code> (Gaji Pokok + Tunjangan Tetap).<?= $est_comp > 0 ? ' Estimasi penuh jangka waktu kontrak ini sebesar <strong>' . $rp($est_comp) . '</strong>.' : '' ?></li>
                <li>Apabila salah satu pihak mengakhiri hubungan kerja sebelum jangka waktu PKWT berakhir, PIHAK PERTAMA tetap wajib memberikan Uang Kompensasi sesuai jangka waktu PKWT yang telah dilaksanakan (Pasal 17 PP Nomor 35 Tahun 2021).</li>
            </ol>
        <?php else: ?>
            <ol>
                <li>Segala hak pasca berakhirnya hubungan kerja tetap (PKWTT) termasuk uang pesangon, uang penghargaan masa kerja, dan uang penggantian hak diberikan sesuai ketentuan PP Nomor 35 Tahun 2021.</li>
            </ol>
        <?php endif; ?>
    </div>

    <!-- PASAL 12 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 12<span>Keadaan Kahar (<em>Force Majeure</em>)</span></div>
        <p>PARA PIHAK dibebaskan dari tuntutan atas keterlambatan atau kegagalan pelaksanaan kewajiban apabila disebabkan oleh keadaan kahar di luar kekuasaan manusia (bencana alam, perang, huru-hara, wabah/pandemi resmi, kebakaran besar, atau kebijakan pemerintah yang melumpuhkan operasional). Kelanjutan pelaksanaan Perjanjian akan dimusyawarahkan secara tertulis sesuai ketentuan hukum yang berlaku.</p>
    </div>

    <!-- PASAL 13 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 13<span>Penyelesaian Perselisihan</span></div>
        <ol>
            <li>Setiap perselisihan dalam pelaksanaan Perjanjian ini diselesaikan terlebih dahulu secara musyawarah untuk mufakat melalui <strong>perundingan bipartit</strong> paling lama 30 (tiga puluh) hari kerja.</li>
            <li>Apabila perundingan bipartit tidak mencapai kesepakatan, penyelesaian ditempuh melalui mediasi/konsiliasi pada Dinas Ketenagakerjaan setempat hingga Pengadilan Hubungan Industrial (PHI) sesuai UU Nomor 2 Tahun 2004.</li>
        </ol>
    </div>

    <!-- PASAL 14 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 14<span>Ketentuan Lain-Lain</span></div>
        <ol>
            <li>Apabila salah satu ketentuan dalam Perjanjian ini dinyatakan batal berdasarkan hukum yang berlaku, ketentuan lainnya tetap sah dan mengikat PARA PIHAK.</li>
            <li>Perubahan atau penambahan isi Perjanjian ini hanya sah apabila dibuat secara tertulis dalam bentuk <strong>Addendum</strong> yang ditandatangani PARA PIHAK.</li>
            <?php if (!empty($contract['custom_clauses'])): ?>
                <li><strong>Ketentuan Khusus:</strong> <?= nl2br(htmlspecialchars($contract['custom_clauses'])) ?></li>
            <?php endif; ?>
        </ol>
    </div>

    <!-- PASAL 15 -->
    <div class="pasal">
        <div class="pasal-title">Pasal 15<span>Penutup</span></div>
        <p>Demikian Perjanjian Kerja ini dibuat dan ditandatangani oleh PARA PIHAK dalam keadaan sadar, sehat jasmani dan rohani, serta tanpa paksaan dari pihak mana pun, dalam <strong>2 (dua) rangkap asli</strong> yang mempunyai kekuatan hukum yang sama. Sesuai UU Nomor 10 Tahun 2020 tentang Bea Meterai, masing-masing rangkap dibubuhi 1 (satu) meterai Rp 10.000: <strong>Rangkap 1</strong> bermeterai di sisi tanda tangan PIHAK KEDUA (untuk disimpan PIHAK PERTAMA) dan <strong>Rangkap 2</strong> bermeterai di sisi tanda tangan PIHAK PERTAMA (untuk disimpan PIHAK KEDUA).</p>

        <div class="sign-grid">
            <div class="sign-box">
                <div><strong>PIHAK PERTAMA</strong></div>
                <div style="font-size:9.5pt;color:#4b5563;"><?= htmlspecialchars($co['company_name'] ?? 'Perusahaan') ?></div>
                <div class="sign-space">
                    <span id="p1StampMeterai" class="materai<?= $rangkap === 2 ? '' : ' hidden-slot' ?>">Materai Rp 10.000 &amp; Stempel</span>
                    <span id="p1StampOnly" class="stamp-only<?= $rangkap === 1 ? '' : ' hidden-slot' ?>">(Stempel Perusahaan)</span>
                </div>
                <div><strong><u><?= !empty($contract['signer_name']) ? htmlspecialchars($contract['signer_name']) : '(........................................)' ?></u></strong></div>
                <div style="font-size:9.5pt;color:#4b5563;"><?= htmlspecialchars($contract['signer_title'] ?: 'Direktur / Pimpinan') ?></div>
            </div>
            <div class="sign-box">
                <div><strong>PIHAK KEDUA</strong></div>
                <div style="font-size:9.5pt;color:#4b5563;">Karyawan</div>
                <div class="sign-space">
                    <span id="p2StampMeterai" class="materai<?= $rangkap === 1 ? '' : ' hidden-slot' ?>">Materai Rp 10.000</span>
                </div>
                <div><strong><u><?= !empty($contract['employee_name']) ? htmlspecialchars($contract['employee_name']) : '(........................................)' ?></u></strong></div>
                <div style="font-size:9.5pt;color:#4b5563;">NIK: <?= !empty($contract['employee_nik']) ? htmlspecialchars($contract['employee_nik']) : '................................' ?></div>
            </div>
        </div>
    </div>

    <?php if ($is_pkwt): ?>
    <div class="disnaker-note">
        <strong>Catatan Kepatuhan HRD:</strong> Sesuai Pasal 14 PP Nomor 35 Tahun 2021, PKWT yang telah ditandatangani wajib dicatatkan secara daring ke instansi ketenagakerjaan (Disnaker / portal SIAPkerja Kemenaker) paling lambat 3 (tiga) hari kerja sejak penandatanganan.
    </div>
    <?php endif; ?>
</div>

<script>
function setRangkap(n) {
    n = (n === 2) ? 2 : 1;
    const lbl = document.getElementById('rangkapSheetLabel');
    const b1 = document.getElementById('btnRangkap1');
    const b2 = document.getElementById('btnRangkap2');
    const p1m = document.getElementById('p1StampMeterai');
    const p1s = document.getElementById('p1StampOnly');
    const p2m = document.getElementById('p2StampMeterai');
    if (lbl) {
        lbl.textContent = n === 2
            ? 'Rangkap 2 — Arsip Karyawan (Meterai pada Pihak Pertama)'
            : 'Rangkap 1 — Arsip Perusahaan (Meterai pada Pihak Kedua)';
    }
    if (b1) b1.classList.toggle('active', n === 1);
    if (b2) b2.classList.toggle('active', n === 2);
    if (p1m) p1m.classList.toggle('hidden-slot', n !== 2);
    if (p1s) p1s.classList.toggle('hidden-slot', n !== 1);
    if (p2m) p2m.classList.toggle('hidden-slot', n !== 1);
    try {
        const u = new URL(window.location.href);
        u.searchParams.set('rangkap', String(n));
        window.history.replaceState({}, '', u.toString());
    } catch (e) {}
}
</script>

</body>
</html>
