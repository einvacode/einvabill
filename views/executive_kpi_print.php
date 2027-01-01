<?php
/**
 * Standalone A4 Corporate Print / PDF View:
 * Laporan Eksekutif Keuangan, KPI & Analisis BEP
 *
 * Routed via: index.php?page=executive_kpi_print&year=YYYY&month=MM|all&area=...
 */
if (app_scope_role() !== 'admin') {
    http_response_code(403);
    echo "<!DOCTYPE html><html lang='id'><head><meta charset='UTF-8'><title>Akses Ditolak</title></head>"
       . "<body style='font-family:Segoe UI,Arial,sans-serif;background:#f1f5f9;margin:0;padding:48px 16px;'>"
       . "<div style='max-width:480px;margin:0 auto;background:#fff;border:1px solid #cbd5e1;border-radius:10px;padding:32px;text-align:center;'>"
       . "<h2 style='margin:0 0 8px;color:#b42318;'>Akses Ditolak</h2>"
       . "<p style='color:#475569;margin:0 0 20px;font-size:14px;'>Laporan ini hanya dapat diakses oleh Admin dan Bendahara.</p>"
       . "<a href='index.php' style='display:inline-block;padding:8px 18px;border:1px solid #cbd5e1;border-radius:6px;color:#0f172a;text-decoration:none;font-weight:600;font-size:13px;'>&larr; Kembali</a>"
       . "</div></body></html>";
    exit;
}

$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);
if (function_exists('cash_accounts_ensure')) {
    cash_accounts_ensure($db, $tenant_id);
}

$filter = executive_kpi_resolve_filter($_GET);
$period = $filter['period'];
$area = $filter['area'];
$sel_year = $filter['year'];
$sel_month = $filter['month'];

$data = executive_kpi_compute($db, $tenant_id, $period, $area);
$pf = $data['profit'];
$bep = $data['bep'];
$unit = $data['unit'];
$cf = $data['cashflow'];
$params = $data['params'];
$series = $data['series'];

$st_set = $db->prepare("SELECT company_name, company_tagline, company_address, company_contact, company_logo, isp_license_number, kbli_61101_license, kbli_61102_license, kbli_61104_license FROM settings WHERE tenant_id = ? LIMIT 1");
$st_set->execute([$tenant_id]);
$co = $st_set->fetch(PDO::FETCH_ASSOC) ?: [];

$company_name = trim((string)($co['company_name'] ?? '')) ?: 'PT Penyelenggara ISP';
$company_tagline = trim((string)($co['company_tagline'] ?? ''));
$company_address = trim((string)($co['company_address'] ?? ''));
$company_contact = trim((string)($co['company_contact'] ?? ''));
$isp_license = trim((string)($co['isp_license_number'] ?? ''));
$kbli_summary = '';
if (function_exists('isp_kbli_licenses_summary')) {
    $kbli_summary = trim((string)isp_kbli_licenses_summary($co));
} else {
    $kp = [];
    foreach (['61101' => 'kbli_61101_license', '61102' => 'kbli_61102_license', '61104' => 'kbli_61104_license'] as $code => $col) {
        $v = trim((string)($co[$col] ?? ''));
        if ($v !== '') $kp[] = "KBLI $code: $v";
    }
    $kbli_summary = implode(' · ', $kp);
}

$logo_src = '';
if (!empty($co['company_logo'])) {
    $raw_logo = trim((string)$co['company_logo']);
    $logo_src = preg_match('/^https?:\/\//i', $raw_logo) ? $raw_logo : ltrim(str_replace(' ', '%20', $raw_logo), '/');
}

$back_url = 'index.php?page=admin_executive_kpi&year=' . urlencode($sel_year) . '&month=' . urlencode($sel_month) . ($area !== '' ? '&area=' . urlencode($area) : '');
$doc_code = 'KPI-' . $sel_year . ($sel_month !== 'all' ? str_pad((string)(int)$sel_month, 2, '0', STR_PAD_LEFT) : 'FY') . '-' . $tenant_id;

$capex_bar_w = min(100, max(0, (float)$bep['capex_progress_pct']));
$bep_bar_w = min(100, max(0, (float)$bep['progress_pct']));
$fmt_pct = fn($v): string => str_replace('.', ',', number_format((float)$v, 1, '.', '')) . '%';

$debtors_all = $cf['debtors'] ?? [];
$debtors_shown = array_slice($debtors_all, 0, 25);
$debtors_hidden = max(0, count($debtors_all) - count($debtors_shown));

$bulan_id = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$print_date_id = (int)date('j') . ' ' . ($bulan_id[(int)date('n')] ?? date('F')) . ' ' . date('Y');
$prepared_by = trim((string)($_SESSION['user_name'] ?? '')) ?: 'Bagian Keuangan';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Laporan Eksekutif KPI &amp; BEP - <?= htmlspecialchars($company_name) ?> (<?= htmlspecialchars($period['label']) ?>)</title>
<style>
  @page {
    size: A4 portrait;
    margin: 12mm 13mm 14mm 13mm;
  }
  :root {
    --navy: #0f2a52;
    --blue: #1d4ed8;
    --blue-soft: #eff6ff;
    --ink: #0f172a;
    --muted: #475569;
    --subtle: #64748b;
    --line: #cbd5e1;
    --line-light: #e2e8f0;
    --bg-soft: #f8fafc;
    --green: #047857;
    --green-soft: #ecfdf5;
    --red: #b91c1c;
    --red-soft: #fef2f2;
    --amber: #b45309;
    --amber-soft: #fffbeb;
    --chart-grid: #e2e8f0;
    --chart-label: #475569;
    --chart-axis: #94a3b8;
  }
  * {
    box-sizing: border-box;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  html, body {
    margin: 0;
    padding: 0;
    background: #eef2f6;
    color: var(--ink);
    font-family: "Segoe UI", "Helvetica Neue", Arial, sans-serif;
    font-size: 9.5pt;
    line-height: 1.4;
  }
  svg {
    width: 100%;
    height: auto;
    display: block;
  }

  /* Screen-only toolbar */
  .toolbar {
    position: sticky;
    top: 0;
    z-index: 20;
    background: var(--navy);
    color: #fff;
    padding: 10px 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.18);
  }
  .toolbar-left, .toolbar-right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
  }
  .toolbar-title {
    font-size: 13px;
    font-weight: 600;
    opacity: 0.95;
    margin-left: 6px;
  }
  .tbtn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 14px;
    border-radius: 6px;
    font-size: 12.5px;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    border: 1px solid rgba(255,255,255,0.28);
    background: rgba(255,255,255,0.1);
    color: #fff;
    transition: background 0.15s ease;
  }
  .tbtn:hover { background: rgba(255,255,255,0.2); }
  .tbtn-primary {
    background: #ffffff;
    color: var(--navy);
    border-color: #ffffff;
  }
  .tbtn-primary:hover { background: #e2e8f0; }

  /* Paper sheet */
  .sheet {
    max-width: 210mm;
    margin: 20px auto 32px;
    background: #fff;
    padding: 14mm 14mm 16mm;
    box-shadow: 0 8px 30px rgba(15, 23, 42, 0.12);
    border-radius: 4px;
  }

  /* Letterhead */
  .letterhead {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    padding-bottom: 10px;
    border-bottom: 2.5px solid var(--navy);
    margin-bottom: 12px;
  }
  .brand-wrap {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
  }
  .brand-logo {
    max-height: 48px;
    max-width: 110px;
    object-fit: contain;
    flex-shrink: 0;
  }
  .company-name {
    font-size: 14pt;
    font-weight: 800;
    color: var(--navy);
    letter-spacing: -0.01em;
    line-height: 1.15;
  }
  .company-tag {
    font-size: 8pt;
    color: var(--blue);
    font-weight: 600;
    margin-top: 1px;
  }
  .company-meta {
    font-size: 7.5pt;
    color: var(--muted);
    margin-top: 3px;
    line-height: 1.35;
  }
  .doc-meta {
    text-align: right;
    font-size: 7.5pt;
    color: var(--muted);
    flex-shrink: 0;
    min-width: 165px;
    line-height: 1.45;
  }
  .doc-meta strong { color: var(--ink); }
  .badge-row {
    margin-top: 5px;
    display: flex;
    justify-content: flex-end;
    gap: 4px;
    flex-wrap: wrap;
  }
  .badge {
    display: inline-block;
    padding: 2px 7px;
    border-radius: 999px;
    font-size: 7pt;
    font-weight: 700;
    letter-spacing: 0.03em;
    text-transform: uppercase;
    border: 1px solid transparent;
    white-space: nowrap;
  }
  .badge-ok { background: var(--green-soft); color: var(--green); border-color: #a7f3d0; }
  .badge-bad { background: var(--red-soft); color: var(--red); border-color: #fecaca; }
  .badge-warn { background: var(--amber-soft); color: var(--amber); border-color: #fde68a; }
  .badge-info { background: var(--blue-soft); color: var(--blue); border-color: #bfdbfe; }
  .badge-neutral { background: #f1f5f9; color: var(--muted); border-color: var(--line); }

  /* Document title */
  .doc-title-box {
    text-align: center;
    margin: 4px 0 14px;
    padding: 7px 10px;
    background: var(--bg-soft);
    border: 1px solid var(--line-light);
    border-left: 4px solid var(--navy);
  }
  .doc-title-box h1 {
    margin: 0;
    font-size: 12pt;
    font-weight: 800;
    letter-spacing: 0.05em;
    color: var(--navy);
    text-transform: uppercase;
  }
  .doc-title-box .doc-sub {
    margin: 2px 0 0;
    font-size: 8pt;
    color: var(--muted);
  }

  /* Section blocks */
  .section {
    margin-bottom: 13px;
    break-inside: avoid;
  }
  .section-allow-break {
    margin-bottom: 13px;
  }
  .section-head {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 8px;
    margin: 0 0 7px;
    padding-bottom: 3px;
    border-bottom: 1.5px solid var(--navy);
  }
  .section-head h2 {
    margin: 0;
    font-size: 9pt;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--navy);
  }
  .section-head span {
    font-size: 7.2pt;
    color: var(--subtle);
  }

  /* CAPEX Recovery Banner */
  .capex-box {
    border: 1px solid var(--line);
    border-top: 3px solid var(--blue);
    border-radius: 5px;
    padding: 10px 12px;
    background: #fcfdff;
    margin-bottom: 9px;
  }
  .capex-box.is-bep { border-top-color: var(--green); background: #f8fdfb; }
  .capex-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
  }
  .capex-title {
    font-size: 9.5pt;
    font-weight: 700;
    color: var(--ink);
  }
  .capex-formula {
    font-size: 7.2pt;
    color: var(--subtle);
    margin-top: 2px;
  }
  .capex-pct {
    font-size: 18pt;
    font-weight: 800;
    color: var(--blue);
    line-height: 1;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  .capex-box.is-bep .capex-pct { color: var(--green); }
  .capex-eta {
    font-size: 7.2pt;
    color: var(--muted);
    text-align: right;
    margin-top: 2px;
  }
  .progress-track {
    width: 100%;
    height: 10px;
    background: #e2e8f0;
    border-radius: 999px;
    overflow: hidden;
    margin: 8px 0 9px;
  }
  .progress-fill {
    height: 100%;
    border-radius: 999px;
    background: var(--blue);
  }
  .progress-fill.ok { background: var(--green); }
  .progress-fill.bad { background: var(--red); }
  .capex-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 7px;
  }
  .mini-stat {
    border: 1px solid var(--line-light);
    border-radius: 4px;
    background: #fff;
    padding: 5px 7px;
  }
  .mini-stat .lbl { font-size: 6.8pt; color: var(--subtle); text-transform: uppercase; letter-spacing: 0.03em; }
  .mini-stat .val { font-size: 9pt; font-weight: 800; margin-top: 1px; font-variant-numeric: tabular-nums; color: var(--ink); }
  .mini-stat .sub { font-size: 6.6pt; color: var(--subtle); margin-top: 1px; }

  /* 4-column KPI strip */
  .kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 7px;
  }
  .kpi-card {
    border: 1px solid var(--line);
    border-radius: 5px;
    padding: 7px 9px;
    background: #fff;
  }
  .kpi-card .k-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 4px;
    font-size: 6.9pt;
    font-weight: 700;
    color: var(--muted);
    text-transform: uppercase;
    letter-spacing: 0.02em;
  }
  .kpi-card .k-val {
    font-size: 11.5pt;
    font-weight: 800;
    margin-top: 4px;
    font-variant-numeric: tabular-nums;
    color: var(--ink);
    line-height: 1.15;
  }
  .kpi-card .k-sub {
    font-size: 6.9pt;
    color: var(--subtle);
    margin-top: 3px;
    line-height: 1.3;
  }
  .text-ok { color: var(--green) !important; }
  .text-bad { color: var(--red) !important; }
  .text-blue { color: var(--blue) !important; }
  .text-warn { color: var(--amber) !important; }
  .text-muted { color: var(--subtle) !important; }

  /* Formal Tables */
  table.rpt {
    width: 100%;
    border-collapse: collapse;
    font-size: 8pt;
  }
  table.rpt th,
  table.rpt td {
    padding: 4.5px 7px;
    border: 1px solid var(--line-light);
    vertical-align: top;
  }
  table.rpt thead th {
    background: var(--navy);
    color: #fff;
    font-size: 7pt;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    border-color: var(--navy);
    text-align: left;
  }
  table.rpt td.num,
  table.rpt th.num {
    text-align: right;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }
  table.rpt td.ctr,
  table.rpt th.ctr {
    text-align: center;
    white-space: nowrap;
  }
  table.rpt td.indent { padding-left: 20px; color: var(--muted); }
  table.rpt tr.alt td { background: var(--bg-soft); }
  table.rpt tr.subtotal td {
    background: var(--blue-soft);
    font-weight: 700;
    border-top: 1px solid #bfdbfe;
    border-bottom: 1px solid #bfdbfe;
  }
  table.rpt tr.grand td {
    background: #f1f5f9;
    font-weight: 800;
    font-size: 8.8pt;
    border-top: 2px solid var(--navy);
    border-bottom: 2px solid var(--navy);
  }
  table.rpt thead { display: table-header-group; }
  table.rpt tr { break-inside: avoid; }

  /* Two-column layouts */
  .two-col {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
  }
  .chart-card {
    border: 1px solid var(--line);
    border-radius: 5px;
    padding: 8px 9px;
    background: #fff;
    break-inside: avoid;
  }
  .chart-head {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 6px;
    margin-bottom: 4px;
  }
  .chart-title {
    font-size: 8pt;
    font-weight: 700;
    color: var(--navy);
  }
  .chart-legend {
    display: flex;
    gap: 7px;
    font-size: 6.7pt;
    color: var(--muted);
    white-space: nowrap;
  }
  .legend-dot {
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 2px;
    vertical-align: middle;
    margin-right: 2px;
  }

  /* Aging summary strip */
  .aging-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 7px;
    margin-bottom: 8px;
  }
  .aging-box {
    border: 1px solid var(--line-light);
    border-radius: 4px;
    padding: 6px 8px;
    background: var(--bg-soft);
  }
  .aging-box.warn { background: var(--amber-soft); border-color: #fde68a; }
  .aging-box.bad { background: var(--red-soft); border-color: #fecaca; }
  .aging-box .a-lbl { font-size: 7pt; font-weight: 700; color: var(--muted); }
  .aging-box .a-val { font-size: 9.5pt; font-weight: 800; margin-top: 2px; font-variant-numeric: tabular-nums; }
  .aging-box .a-cnt { font-size: 6.8pt; color: var(--subtle); }

  /* Disclaimer & Signatures */
  .disclaimer {
    margin-top: 10px;
    padding: 7px 10px;
    background: var(--bg-soft);
    border: 1px solid var(--line-light);
    border-left: 3px solid var(--subtle);
    font-size: 7.2pt;
    color: var(--muted);
    line-height: 1.45;
    break-inside: avoid;
  }
  .sign-block {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 40px;
    margin-top: 22px;
    break-inside: avoid;
    font-size: 8.2pt;
  }
  .sign-col { text-align: center; }
  .sign-role { font-weight: 600; color: var(--ink); }
  .sign-space { height: 54px; }
  .sign-line {
    width: 72%;
    margin: 0 auto;
    border-top: 1px solid var(--ink);
    padding-top: 4px;
    font-weight: 700;
    color: var(--ink);
  }
  .sign-sub { font-size: 7.3pt; color: var(--subtle); margin-top: 1px; }

  .doc-footer {
    margin-top: 14px;
    padding-top: 6px;
    border-top: 1px solid var(--line-light);
    display: flex;
    justify-content: space-between;
    font-size: 6.8pt;
    color: var(--subtle);
  }

  .page-break { page-break-before: always; break-before: page; }

  @media print {
    html, body {
      background: #fff;
      font-size: 9pt;
    }
    .toolbar { display: none !important; }
    .sheet {
      max-width: none;
      margin: 0;
      padding: 0;
      box-shadow: none;
      border-radius: 0;
    }
  }
</style>
</head>
<body>

<div class="toolbar">
  <div class="toolbar-left">
    <a class="tbtn" href="<?= htmlspecialchars($back_url) ?>">&larr; Kembali ke Dashboard KPI</a>
    <span class="toolbar-title">Pratinjau Laporan Resmi A4 &middot; <?= htmlspecialchars($period['label']) ?></span>
  </div>
  <div class="toolbar-right">
    <button type="button" class="tbtn tbtn-primary" onclick="window.print()">Cetak / Simpan PDF</button>
  </div>
</div>

<main class="sheet">

  <!-- Kop Surat -->
  <header class="letterhead">
    <div class="brand-wrap">
      <?php if ($logo_src !== ''): ?>
        <img src="<?= htmlspecialchars($logo_src) ?>" alt="Logo <?= htmlspecialchars($company_name) ?>" class="brand-logo">
      <?php endif; ?>
      <div>
        <div class="company-name"><?= htmlspecialchars($company_name) ?></div>
        <?php if ($company_tagline !== ''): ?>
          <div class="company-tag"><?= htmlspecialchars($company_tagline) ?></div>
        <?php endif; ?>
        <div class="company-meta">
          <?php if ($company_address !== ''): ?><?= htmlspecialchars($company_address) ?><br><?php endif; ?>
          <?php if ($company_contact !== ''): ?>Telp. <?= htmlspecialchars($company_contact) ?><?php endif; ?>
          <?php if ($isp_license !== ''): ?><?= $company_contact !== '' ? ' &middot; ' : '' ?>No. Izin ISP: <?= htmlspecialchars($isp_license) ?><?php endif; ?>
          <?php if ($kbli_summary !== ''): ?><br><?= htmlspecialchars($kbli_summary) ?><?php endif; ?>
        </div>
      </div>
    </div>
    <div class="doc-meta">
      <div>No. Dokumen: <strong><?= htmlspecialchars($doc_code) ?></strong></div>
      <div>Periode: <strong><?= htmlspecialchars($period['label']) ?></strong></div>
      <div>Area / POP: <strong><?= $area !== '' ? htmlspecialchars($area) : 'Semua Area' ?></strong></div>
      <div>Dicetak: <strong><?= date('d/m/Y H:i') ?> WIB</strong></div>
      <div class="badge-row">
        <span class="badge <?= $pf['status'] === 'profit' ? 'badge-ok' : ($pf['status'] === 'loss' ? 'badge-bad' : 'badge-neutral') ?>"><?= htmlspecialchars($pf['label']) ?></span>
        <span class="badge <?= $bep['is_capex_bep'] ? 'badge-ok' : ($bep['total_capex'] > 0 ? 'badge-warn' : 'badge-neutral') ?>"><?= $bep['total_capex'] <= 0 ? 'TANPA CAPEX' : ($bep['is_capex_bep'] ? 'CAPEX BEP' : 'PROSES BEP') ?></span>
      </div>
    </div>
  </header>

  <!-- Judul Dokumen -->
  <div class="doc-title-box">
    <h1>Laporan Eksekutif Keuangan, KPI &amp; Analisis BEP</h1>
    <div class="doc-sub">Periode <?= htmlspecialchars($period['label']) ?> &middot; Cakupan: <?= $area !== '' ? 'Area ' . htmlspecialchars($area) : 'Seluruh Area / POP' ?> &middot; Nilai dinyatakan dalam Rupiah (Rp)</div>
  </div>

  <!-- Bagian I: Ringkasan Eksekutif & CAPEX Recovery -->
  <section class="section">
    <div class="section-head">
      <h2>I. Ringkasan Eksekutif &amp; Status BEP Investasi</h2>
      <span>Sejak <?= htmlspecialchars($params['fin_opening_date'] ?: 'awal pencatatan') ?></span>
    </div>

    <div class="capex-box <?= $bep['is_capex_bep'] ? 'is-bep' : '' ?>">
      <div class="capex-top">
        <div>
          <div class="capex-title">CAPEX Recovery Progress (Menuju Payback Period / BEP Investasi)</div>
          <div class="capex-formula">Rumus: (Akumulasi Net Cash Flow &divide; Total CAPEX) &times; 100%</div>
        </div>
        <div>
          <div class="capex-pct"><?= $fmt_pct($bep['capex_progress_pct']) ?></div>
          <div class="capex-eta">
            <?php if ($bep['total_capex'] <= 0): ?>
              Belum ada data CAPEX
            <?php elseif ($bep['is_capex_bep']): ?>
              Balik modal tercapai
            <?php elseif ($bep['payback_months_left'] !== null): ?>
              ETA Payback: <strong><?= (int)$bep['payback_months_left'] ?> bln (<?= htmlspecialchars($bep['payback_eta_label']) ?>)</strong>
            <?php else: ?>
              Memerlukan surplus kas bulanan
            <?php endif; ?>
          </div>
        </div>
      </div>
      <div class="progress-track">
        <div class="progress-fill <?= $bep['is_capex_bep'] ? 'ok' : '' ?>" style="width: <?= $capex_bar_w ?>%;"></div>
      </div>
      <div class="capex-grid">
        <div class="mini-stat">
          <div class="lbl">Total CAPEX</div>
          <div class="val"><?= executive_kpi_rp($bep['total_capex']) ?></div>
          <div class="sub">Item <?= executive_kpi_short_rp($bep['capex_items_total']) ?> &middot; Aset <?= executive_kpi_short_rp($bep['infra_assets_total']) ?> &middot; CPE <?= executive_kpi_short_rp($bep['cpe_assets_total']) ?></div>
        </div>
        <div class="mini-stat">
          <div class="lbl">Akum. Net Cash Flow</div>
          <div class="val <?= $bep['cum_net_profit'] >= 0 ? 'text-ok' : 'text-bad' ?>"><?= executive_kpi_rp($bep['cum_net_profit'], true) ?></div>
          <div class="sub">Masuk <?= executive_kpi_short_rp($bep['cum_cash_in']) ?> &minus; Keluar <?= executive_kpi_short_rp($bep['cum_cash_out']) ?></div>
        </div>
        <div class="mini-stat">
          <div class="lbl">Sisa Belum Kembali</div>
          <div class="val"><?= executive_kpi_rp($bep['capex_remaining']) ?></div>
          <div class="sub">Sudah kembali: <?= executive_kpi_short_rp($bep['capex_recovered']) ?></div>
        </div>
        <div class="mini-stat">
          <div class="lbl">ROI Kumulatif</div>
          <div class="val <?= ($bep['roi_pct'] ?? 0) >= 0 ? 'text-ok' : 'text-bad' ?>"><?= $bep['roi_pct'] !== null ? $fmt_pct($bep['roi_pct']) : '&mdash;' ?></div>
          <div class="sub">Depresiasi/bln: <?= executive_kpi_short_rp($bep['monthly_depreciation']) ?></div>
        </div>
      </div>
    </div>

    <div class="kpi-grid">
      <div class="kpi-card">
        <div class="k-top">
          <span>BEP Pelanggan</span>
          <span class="badge <?= $bep['is_operating_bep'] ? 'badge-ok' : 'badge-bad' ?>"><?= $bep['is_operating_bep'] ? 'BEP' : 'BELUM' ?></span>
        </div>
        <div class="k-val"><?= $bep['bep_customers'] > 0 ? number_format((int)$bep['bep_customers'], 0, ',', '.') . ' pel.' : '&mdash;' ?></div>
        <div class="progress-track" style="height:6px;margin:5px 0;">
          <div class="progress-fill <?= $bep['is_operating_bep'] ? 'ok' : 'bad' ?>" style="width: <?= $bep_bar_w ?>%;"></div>
        </div>
        <div class="k-sub">Aktif: <strong><?= (int)$unit['active_customers'] ?> pel.</strong> &middot; Fixed <?= executive_kpi_short_rp($bep['monthly_fixed_cost']) ?></div>
      </div>

      <div class="kpi-card">
        <div class="k-top">
          <span>Net Operating CF</span>
          <span class="badge <?= $cf['status'] === 'surplus' ? 'badge-ok' : ($cf['status'] === 'deficit' ? 'badge-bad' : 'badge-neutral') ?>"><?= $cf['status'] === 'surplus' ? 'SURPLUS' : ($cf['status'] === 'deficit' ? 'DEFISIT' : 'IMPAS') ?></span>
        </div>
        <div class="k-val <?= $cf['net_cash_flow'] >= 0 ? 'text-blue' : 'text-bad' ?>"><?= executive_kpi_rp($cf['net_cash_flow'], true) ?></div>
        <div class="k-sub">Masuk <?= executive_kpi_short_rp($cf['cash_in']) ?> (PSB <?= executive_kpi_short_rp($cf['psb_fees_in']) ?>)<br>Keluar <?= executive_kpi_short_rp($cf['cash_out']) ?></div>
      </div>

      <div class="kpi-card">
        <div class="k-top">
          <span>Profit Margin</span>
          <span class="badge <?= $pf['status'] === 'profit' ? 'badge-ok' : ($pf['status'] === 'loss' ? 'badge-bad' : 'badge-neutral') ?>"><?= htmlspecialchars($pf['label']) ?></span>
        </div>
        <div class="k-val <?= $pf['net_profit'] >= 0 ? 'text-ok' : 'text-bad' ?>"><?= $fmt_pct($pf['net_margin_pct']) ?></div>
        <div class="k-sub">Gross Margin: <strong><?= $fmt_pct($pf['gross_margin_pct']) ?></strong><br>Laba Bersih: <strong><?= executive_kpi_rp($pf['net_profit'], true) ?></strong></div>
      </div>

      <div class="kpi-card">
        <div class="k-top">
          <span>Collection Rate</span>
          <span class="badge <?= ($cf['collection_rate_pct'] ?? 0) >= 85 ? 'badge-ok' : 'badge-warn' ?>"><?= $cf['collection_rate_pct'] !== null ? $fmt_pct($cf['collection_rate_pct']) : '&mdash;' ?></span>
        </div>
        <div class="k-val"><?= executive_kpi_rp($cf['realized_cash']) ?></div>
        <div class="k-sub">Terbit: <strong><?= executive_kpi_short_rp($cf['billed_total']) ?></strong><br>MRR Aktif: <strong><?= executive_kpi_short_rp($unit['total_mrr']) ?>/bln</strong></div>
      </div>
    </div>
  </section>

  <!-- Bagian II: Laporan Laba Rugi -->
  <section class="section">
    <div class="section-head">
      <h2>II. Laporan Laba Rugi &amp; Struktur Biaya</h2>
      <span>Periode <?= htmlspecialchars($period['label']) ?> (<?= (int)$period['months'] ?> bulan)</span>
    </div>
    <table class="rpt">
      <thead>
        <tr>
          <th style="width:62%;">Uraian Akun</th>
          <th class="num" style="width:18%;">% dr Pendapatan</th>
          <th class="num" style="width:20%;">Nominal (Rp)</th>
        </tr>
      </thead>
      <tbody>
        <?php
        $rev_base = max(0.0, (float)$pf['revenue']);
        $pct_of_rev = fn($v): string => $rev_base > 0 ? $fmt_pct(($v / $rev_base) * 100) : '&mdash;';
        $hpp_val = (float)$pf['opex_entries_hpp'];
        $bhp_uso_val = (float)$pf['bhp_amount'] + (float)$pf['uso_amount'];
        $opex_val = (float)$pf['opex_entries_fixed'] + (float)$pf['opex_entries_var'] + (float)$pf['legacy_expenses'];
        $dep_capex = (float)$pf['dep_capex_monthly'] * (int)$period['months'];
        $dep_cpe = (float)$pf['dep_cpe_monthly'] * (int)$period['months'];
        ?>
        <tr>
          <td><strong>Pendapatan Kas Riil</strong> <span class="text-muted">(Pembayaran Invoice + Biaya Pasang Baru / PSB)</span></td>
          <td class="num">100,0%</td>
          <td class="num"><strong><?= executive_kpi_rp($pf['revenue']) ?></strong></td>
        </tr>
        <tr>
          <td class="indent">HPP — Bandwidth Upstream / NAP &amp; Beban Pokok Langsung</td>
          <td class="num text-muted"><?= $pct_of_rev($hpp_val) ?></td>
          <td class="num text-muted">-<?= executive_kpi_rp($hpp_val) ?></td>
        </tr>
        <tr class="alt">
          <td class="indent">BHP Telekomunikasi (0,5%) &amp; Kontribusi USO (1,25%) <?= $pf['bhp_uso_is_auto'] ? '<em>(estimasi otomatis)</em>' : '(tercatat)' ?></td>
          <td class="num text-muted"><?= $pct_of_rev($bhp_uso_val) ?></td>
          <td class="num text-muted">-<?= executive_kpi_rp($bhp_uso_val) ?></td>
        </tr>
        <tr class="subtotal">
          <td>Laba Kotor (Gross Profit)</td>
          <td class="num"><?= $fmt_pct($pf['gross_margin_pct']) ?></td>
          <td class="num"><?= executive_kpi_rp($pf['gross_profit'], true) ?></td>
        </tr>
        <tr>
          <td class="indent">OPEX Operasional (Tetap, Variabel &amp; Pengeluaran Kas)</td>
          <td class="num text-muted"><?= $pct_of_rev($opex_val) ?></td>
          <td class="num text-muted">-<?= executive_kpi_rp($opex_val) ?></td>
        </tr>
        <tr class="alt">
          <td class="indent">Beban Penyusutan CAPEX &amp; Aset Infrastruktur</td>
          <td class="num text-muted"><?= $pct_of_rev($dep_capex) ?></td>
          <td class="num text-muted">-<?= executive_kpi_rp($dep_capex) ?></td>
        </tr>
        <tr>
          <td class="indent">Beban Penyusutan Inventaris CPE / ONT</td>
          <td class="num text-muted"><?= $pct_of_rev($dep_cpe) ?></td>
          <td class="num text-muted">-<?= executive_kpi_rp($dep_cpe) ?></td>
        </tr>
        <tr class="alt">
          <td class="indent">Estimasi PPh Final (<?= $fmt_pct($params['fin_tax_rate']) ?>)</td>
          <td class="num text-muted"><?= $pct_of_rev($pf['tax']) ?></td>
          <td class="num text-muted">-<?= executive_kpi_rp($pf['tax']) ?></td>
        </tr>
        <tr class="grand">
          <td>LABA / (RUGI) BERSIH (NET PROFIT)</td>
          <td class="num <?= $pf['net_profit'] >= 0 ? 'text-ok' : 'text-bad' ?>"><?= $fmt_pct($pf['net_margin_pct']) ?></td>
          <td class="num <?= $pf['net_profit'] >= 0 ? 'text-ok' : 'text-bad' ?>"><?= executive_kpi_rp($pf['net_profit'], true) ?></td>
        </tr>
      </tbody>
    </table>
  </section>

  <!-- Bagian III: Unit Economics & Struktur CAPEX/Kas -->
  <section class="section">
    <div class="section-head">
      <h2>III. Unit Economics ISP &amp; Ringkasan Modal / Kas</h2>
      <span>Data aktif per tanggal cetak</span>
    </div>
    <div class="two-col">
      <table class="rpt">
        <thead>
          <tr>
            <th>Metrik Unit Economics ISP</th>
            <th class="num">Nilai</th>
          </tr>
        </thead>
        <tbody>
          <tr><td>ARPU (Average Revenue Per User)</td><td class="num"><strong><?= executive_kpi_rp($unit['arpu']) ?></strong></td></tr>
          <tr class="alt"><td>MRR Aktif (Retail + Mitra)</td><td class="num"><strong><?= executive_kpi_rp($unit['total_mrr']) ?>/bln</strong></td></tr>
          <tr><td>CAC Rata-rata (Biaya CPE/ONT)</td><td class="num"><?= $unit['cac_avg'] > 0 ? executive_kpi_rp($unit['cac_avg']) : '&mdash;' ?></td></tr>
          <tr class="alt"><td>Pelanggan Aktif (Retail / Mitra)</td><td class="num"><?= (int)$unit['active_customers'] ?> / <?= (int)$unit['active_partners'] ?></td></tr>
          <tr><td>PSB Baru (Periode Ini)</td><td class="num text-ok"><strong>+<?= (int)$unit['psb_count'] ?> pel.</strong></td></tr>
          <tr class="alt"><td>Putus / Churn (Periode Ini)</td><td class="num <?= $unit['churn_count'] > 0 ? 'text-bad' : '' ?>">-<?= (int)$unit['churn_count'] ?> pel.</td></tr>
          <tr><td>Net Subscriber Growth</td><td class="num <?= $unit['net_subscriber_growth'] >= 0 ? 'text-blue' : 'text-bad' ?>"><strong><?= ($unit['net_subscriber_growth'] >= 0 ? '+' : '') . (int)$unit['net_subscriber_growth'] ?> pel.</strong></td></tr>
          <tr class="alt"><td>Churn Rate Bulanan</td><td class="num <?= $unit['churn_rate_pct'] > 5 ? 'text-bad' : '' ?>"><?= $fmt_pct($unit['churn_rate_pct']) ?></td></tr>
          <tr><td>Inventaris CPE / ONT</td><td class="num"><?= (int)$unit['cpe_installed'] ?> terpasang &middot; <?= (int)$unit['cpe_stock'] ?> stok &middot; <?= (int)$unit['cpe_broken'] ?> rusak</td></tr>
        </tbody>
      </table>

      <table class="rpt">
        <thead>
          <tr>
            <th>Struktur CAPEX, Depresiasi &amp; Likuiditas</th>
            <th class="num">Nilai</th>
          </tr>
        </thead>
        <tbody>
          <tr><td>Item CAPEX Infrastruktur</td><td class="num"><?= executive_kpi_rp($bep['capex_items_total']) ?></td></tr>
          <tr class="alt"><td>Aset Infrastruktur Tercatat</td><td class="num"><?= executive_kpi_rp($bep['infra_assets_total']) ?></td></tr>
          <tr><td>Nilai Inventaris CPE / ONT</td><td class="num"><?= executive_kpi_rp($bep['cpe_assets_total']) ?></td></tr>
          <tr class="subtotal"><td>Total Investasi (CAPEX)</td><td class="num"><?= executive_kpi_rp($bep['total_capex']) ?></td></tr>
          <tr><td>Biaya Tetap (Fixed OPEX) / Bulan</td><td class="num"><?= executive_kpi_rp($bep['monthly_fixed_cost']) ?></td></tr>
          <tr class="alt"><td>Biaya Variabel / Pelanggan</td><td class="num"><?= executive_kpi_rp($bep['var_cost_per_customer']) ?></td></tr>
          <tr><td>Depresiasi Total / Bulan</td><td class="num"><?= executive_kpi_rp($bep['monthly_depreciation']) ?></td></tr>
          <tr class="alt"><td>Burn Rate Bulanan &amp; Runway</td><td class="num"><?= executive_kpi_short_rp($cf['avg_monthly_burn']) ?>/bln &middot; <?= $cf['runway_months'] !== null ? str_replace('.', ',', (string)$cf['runway_months']) . ' bln' : '&infin;' ?></td></tr>
          <tr><td>Saldo Kas &amp; Bank Aktif</td><td class="num text-blue"><strong><?= executive_kpi_rp($cf['total_cash']) ?></strong></td></tr>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Bagian IV: Grafik & Rekapitulasi Bulanan -->
  <section class="section">
    <div class="section-head">
      <h2>IV. Tren Kinerja &amp; Rekapitulasi Bulanan</h2>
      <span><?= count($series) ?> bulan terakhir<?= $area !== '' ? ' &middot; Area ' . htmlspecialchars($area) : '' ?></span>
    </div>

    <div class="two-col" style="margin-bottom:9px;">
      <div class="chart-card">
        <div class="chart-head">
          <div class="chart-title">Cash In vs Cash Out &amp; Garis BEP</div>
          <div class="chart-legend">
            <span><i class="legend-dot" style="background:#2563eb;"></i>In</span>
            <span><i class="legend-dot" style="background:#94a3b8;"></i>Out</span>
            <span><i class="legend-dot" style="background:#dc2626;height:2px;"></i>BEP</span>
          </div>
        </div>
        <?= executive_kpi_bep_svg($series, (float)$bep['bep_monthly_rp']) ?>
      </div>
      <div class="chart-card">
        <div class="chart-head">
          <div class="chart-title">Net Operating Cash Flow &amp; Saldo Kas</div>
          <div class="chart-legend">
            <span><i class="legend-dot" style="background:#10b981;"></i>Surplus</span>
            <span><i class="legend-dot" style="background:#ef4444;"></i>Defisit</span>
            <span><i class="legend-dot" style="background:#1e3a8a;height:2px;"></i>Saldo</span>
          </div>
        </div>
        <?= executive_kpi_cashflow_svg($series) ?>
      </div>
    </div>

    <table class="rpt">
      <thead>
        <tr>
          <th>Bulan</th>
          <th class="num">Cash In (Rp)</th>
          <th class="num">Cash Out (Rp)</th>
          <th class="num">Net Cash Flow</th>
          <th class="num">Est. Laba Bersih</th>
          <th class="num">Collection</th>
          <th class="ctr">Status BEP</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach (array_reverse($series) as $idx => $m): ?>
          <tr class="<?= $idx % 2 === 1 ? 'alt' : '' ?>">
            <td><strong><?= htmlspecialchars($m['label_long']) ?></strong></td>
            <td class="num"><?= executive_kpi_rp($m['revenue']) ?></td>
            <td class="num text-muted"><?= executive_kpi_rp($m['expenses']) ?></td>
            <td class="num <?= $m['net_cash_flow'] >= 0 ? 'text-ok' : 'text-bad' ?>"><strong><?= executive_kpi_rp($m['net_cash_flow'], true) ?></strong></td>
            <td class="num <?= $m['net_profit'] >= 0 ? 'text-ok' : 'text-bad' ?>"><strong><?= executive_kpi_rp($m['net_profit'], true) ?></strong></td>
            <td class="num"><?= $m['rate'] !== null ? $fmt_pct($m['rate']) : '&mdash;' ?></td>
            <td class="ctr">
              <span class="badge <?= $m['bep_reached'] ? 'badge-ok' : 'badge-bad' ?>"><?= $m['bep_reached'] ? 'BEP' : 'BELUM' ?></span>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <!-- Bagian V: Aging Receivables -->
  <section class="section-allow-break">
    <div class="section-head">
      <h2>V. Aging Receivables (Status Piutang Menunggak)</h2>
      <span>Total piutang berjalan: <?= executive_kpi_rp($cf['ar_total']) ?> (<?= (int)$cf['ar_count'] ?> tagihan)</span>
    </div>

    <div class="aging-grid">
      <div class="aging-box">
        <div class="a-lbl">Belum Jatuh Tempo</div>
        <div class="a-val"><?= executive_kpi_rp($cf['ar_not_due']) ?></div>
        <div class="a-cnt"><?= (int)$cf['ar_not_due_n'] ?> tagihan</div>
      </div>
      <div class="aging-box">
        <div class="a-lbl">Menunggak 1&ndash;7 Hari</div>
        <div class="a-val"><?= executive_kpi_rp($cf['bucket_1_7']) ?></div>
        <div class="a-cnt"><?= (int)$cf['cnt_1_7'] ?> tagihan</div>
      </div>
      <div class="aging-box warn">
        <div class="a-lbl text-warn">Menunggak 8&ndash;30 Hari</div>
        <div class="a-val text-warn"><?= executive_kpi_rp($cf['bucket_8_30']) ?></div>
        <div class="a-cnt"><?= (int)$cf['cnt_8_30'] ?> tagihan</div>
      </div>
      <div class="aging-box bad">
        <div class="a-lbl text-bad">Menunggak &gt; 30 Hari</div>
        <div class="a-val text-bad"><?= executive_kpi_rp($cf['bucket_over_30']) ?></div>
        <div class="a-cnt"><?= (int)$cf['cnt_over_30'] ?> tagihan</div>
      </div>
    </div>

    <table class="rpt">
      <thead>
        <tr>
          <th style="width:28%;">Pelanggan</th>
          <th style="width:14%;">Area</th>
          <th style="width:15%;">Paket</th>
          <th class="ctr" style="width:12%;">Jatuh Tempo</th>
          <th class="ctr" style="width:15%;">Aging</th>
          <th class="num" style="width:16%;">Sisa Piutang</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($debtors_shown)): ?>
          <tr>
            <td colspan="6" class="ctr text-muted" style="padding:12px;">Tidak ada piutang menunggak pada periode dan cakupan ini.</td>
          </tr>
        <?php else: foreach ($debtors_shown as $idx => $d):
          $ab_cls = $d['bucket'] === 'over_30' ? 'badge-bad' : ($d['bucket'] === '8_30' ? 'badge-warn' : 'badge-neutral');
        ?>
          <tr class="<?= $idx % 2 === 1 ? 'alt' : '' ?>">
            <td>
              <strong><?= htmlspecialchars($d['name']) ?></strong><br>
              <span class="text-muted" style="font-size:6.8pt;"><?= htmlspecialchars($d['customer_code']) ?></span>
            </td>
            <td><?= htmlspecialchars($d['area'] ?: '-') ?></td>
            <td><?= htmlspecialchars($d['package_name'] ?: '-') ?></td>
            <td class="ctr"><?= date('d/m/Y', strtotime($d['due_date'])) ?></td>
            <td class="ctr"><span class="badge <?= $ab_cls ?>"><?= htmlspecialchars($d['bucket_label']) ?><?= (int)$d['days_overdue'] > 0 ? ' (' . (int)$d['days_overdue'] . ' hr)' : '' ?></span></td>
            <td class="num text-bad"><strong><?= executive_kpi_rp($d['remaining']) ?></strong></td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
    <?php if ($debtors_hidden > 0): ?>
      <div style="font-size:7pt;color:var(--subtle);margin-top:4px;">* Menampilkan 25 tagihan belum lunas terlama. <?= $debtors_hidden ?> tagihan lainnya dapat dilihat langsung pada menu Umur Piutang di aplikasi.</div>
    <?php endif; ?>
  </section>

  <!-- Catatan Audit & Pengesahan -->
  <div class="disclaimer">
    <strong>Catatan Penyajian:</strong>
    Laporan ini dihasilkan secara otomatis berdasarkan arus kas riil (pembayaran tagihan pelanggan + biaya pasang baru dikurangi OPEX/HPP tercatat), depresiasi aset tetap/CPE metode garis lurus, serta data piutang berjalan.
    Seluruh <strong>invoice eksternal (non-pembukuan)</strong> dan data pelanggan sementara (<em>note/temp</em>) secara otomatis <strong>dikecualikan</strong> dari perhitungan pendapatan, arus kas, laba rugi, piutang, BEP, maupun KPI pada dokumen ini.
  </div>

  <div class="sign-block">
    <div class="sign-col">
      <div class="sign-role">Disusun oleh,</div>
      <div class="sign-sub">Bagian Keuangan / Administrasi</div>
      <div class="sign-space"></div>
      <div class="sign-line"><?= htmlspecialchars($prepared_by) ?></div>
      <div class="sign-sub"><?= htmlspecialchars($company_name) ?></div>
    </div>
    <div class="sign-col">
      <div class="sign-role">Mengetahui,</div>
      <div class="sign-sub"><?= htmlspecialchars($print_date_id) ?></div>
      <div class="sign-space"></div>
      <div class="sign-line">Direktur / Pimpinan</div>
      <div class="sign-sub"><?= htmlspecialchars($company_name) ?></div>
    </div>
  </div>

  <footer class="doc-footer">
    <span>Dokumen Internal &middot; <?= htmlspecialchars($company_name) ?></span>
    <span>No. Ref: <?= htmlspecialchars($doc_code) ?> &middot; Dicetak <?= date('d/m/Y H:i') ?> WIB</span>
  </footer>

</main>

</body>
</html>
