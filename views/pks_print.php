<?php
/**
 * Standalone A4 Print / PDF View for Partner PKS (Perjanjian Kerja Sama)
 * Compliant with Komdigi Salam T3, fixed bandwidth commitment, and monthly BHP & USO
 * calculated from revenue (both paid and unpaid customer invoices).
 */
$pks_id = (int)($_GET['id'] ?? 0);
$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);
$u_id = (int)($_SESSION['user_id'] ?? 0);
$raw_role = (string)($_SESSION['user_role'] ?? 'guest');
$scope_role = app_scope_role();

$st = $db->prepare("SELECT * FROM partner_pks_contracts WHERE id = ? AND tenant_id = ? LIMIT 1");
$st->execute([$pks_id, $tenant_id]);
$pks = $st->fetch(PDO::FETCH_ASSOC);

$back_url = app_print_back_url($scope_role === 'admin' ? 'index.php?page=admin_pks' : 'index.php?page=partner_isp_invoices');

if (!$pks) {
    echo "<div style='max-width:520px;margin:40px auto;padding:32px;font-family:sans-serif;text-align:center;border:1px solid #cbd5e1;border-radius:10px;'>
            <h2 style='margin:0 0 8px;'>Dokumen PKS Tidak Ditemukan</h2>
            <p style='color:#64748b;margin:0 0 20px;'>Perjanjian Kerja Sama tidak tersedia atau bukan milik organisasi Anda.</p>
            <a href='" . htmlspecialchars($back_url) . "' style='padding:8px 18px;border:1px solid #cbd5e1;border-radius:8px;text-decoration:none;color:#0f172a;font-weight:600;'>&larr; Kembali</a>
          </div>";
    exit;
}

// Strict RBAC check for Partner role: only allow viewing their own PKS
if ($scope_role !== 'admin') {
    $allowed_partner_cid = 0;
    if ($raw_role === 'partner' && $u_id > 0) {
        $st_u = $db->prepare("SELECT customer_id FROM users WHERE id = ? AND tenant_id = ? AND role = 'partner' LIMIT 1");
        $st_u->execute([$u_id, $tenant_id]);
        $allowed_partner_cid = (int)($st_u->fetchColumn() ?: 0);
    }
    if ($allowed_partner_cid <= 0 || $allowed_partner_cid !== (int)($pks['partner_customer_id'] ?? 0)) {
        echo "<div style='max-width:520px;margin:40px auto;padding:32px;font-family:sans-serif;text-align:center;border:1px solid #cbd5e1;border-radius:10px;'>
                <h2 style='margin:0 0 8px;color:#b42318;'>Akses Ditolak</h2>
                <p style='color:#64748b;margin:0 0 20px;'>Anda hanya dapat melihat dokumen PKS milik kemitraan Anda sendiri.</p>
                <a href='" . htmlspecialchars($back_url) . "' style='padding:8px 18px;border:1px solid #cbd5e1;border-radius:8px;text-decoration:none;color:#0f172a;font-weight:600;'>&larr; Kembali</a>
              </div>";
        exit;
    }
}

$st_set = $db->prepare("SELECT company_name, company_tagline, company_address, company_contact, company_logo, bank_account, isp_license_number, kbli_61101_license, kbli_61102_license, kbli_61104_license FROM settings WHERE tenant_id = ? LIMIT 1");
$st_set->execute([$tenant_id]);
$co = $st_set->fetch(PDO::FETCH_ASSOC) ?: [];

$isp_name = trim((string)($pks['first_party_company_name'] ?? '')) ?: trim((string)($co['company_name'] ?? 'PT Penyelenggara ISP'));
$isp_address = trim((string)($pks['first_party_address'] ?? '')) ?: trim((string)($co['company_address'] ?? '-'));
$isp_contact = trim((string)($co['company_contact'] ?? ''));
$isp_license = trim((string)($pks['first_party_isp_license'] ?? '')) ?: trim((string)($co['isp_license_number'] ?? ''));
$isp_kbli = trim((string)($pks['first_party_kbli_licenses'] ?? '')) ?: pks_build_kbli_summary($co);
$isp_nib = trim((string)($pks['first_party_nib'] ?? ''));
$bank_info = trim((string)($pks['bank_account_info'] ?? '')) ?: trim((string)($co['bank_account'] ?? '-'));

$signed_place = trim((string)($pks['signed_place'] ?? '')) ?: 'Indonesia';
$signed_date = $pks['signed_date'] ?: $pks['start_date'];
$bw_fee = (float)($pks['bandwidth_commitment_fee'] ?? 0);
$bhp_rate = (float)($pks['bhp_rate'] ?? 0.5);
$uso_rate = (float)($pks['uso_rate'] ?? 1.25);
$bhp_active = !empty($pks['bhp_active']);
$uso_active = !empty($pks['uso_active']);
$duration = max(1, (int)($pks['duration_months'] ?? 12));
$due_day = max(1, min(28, (int)($pks['billing_due_day'] ?? 10)));
$late_penalty = (float)($pks['late_penalty_pct'] ?? 0);
$sla_uptime = (float)($pks['sla_uptime_pct'] ?? 99.0);
$basis_key = function_exists('partner_levy_normalize_basis') ? partner_levy_normalize_basis($pks['omset_basis'] ?? 'billed') : 'billed';
$basis_label = function_exists('partner_levy_basis_label') ? partner_levy_basis_label($basis_key) : 'Tagihan terbit (lunas + belum lunas)';
$eff = pks_effective_status($pks);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PKS <?= htmlspecialchars($pks['pks_number']) ?> - <?= htmlspecialchars($pks['second_party_company'] ?: $pks['second_party_name']) ?></title>
    <style>
        @page { size: A4; margin: 18mm 20mm; }
        * { box-sizing: border-box; }
        body { font-family: "Times New Roman", Georgia, serif; font-size: 11pt; line-height: 1.5; color: #0f172a; margin: 0; padding: 24px 16px 64px; background: #f1f5f9; }
        .toolbar { max-width: 210mm; margin: 0 auto 16px; display: flex; justify-content: space-between; align-items: center; gap: 8px; font-family: system-ui, -apple-system, sans-serif; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; }
        .btn-primary { background: #1e3a8a; color: #fff; border-color: #1e3a8a; }
        .sheet { max-width: 210mm; margin: 0 auto; background: #fff; padding: 20mm 21mm; box-shadow: 0 4px 24px rgba(15, 23, 42, .08); }
        .kop { display: flex; align-items: center; gap: 16px; border-bottom: 3px double #0f172a; padding-bottom: 12px; margin-bottom: 18px; }
        .kop img { max-height: 56px; max-width: 140px; object-fit: contain; }
        .kop-text { flex: 1; text-align: center; }
        .kop-name { font-size: 15.5pt; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; color: #0f172a; }
        .kop-sub { font-size: 9pt; color: #334155; line-height: 1.35; }
        .title-block { text-align: center; margin: 14px 0 18px; }
        .title-block h1 { font-size: 12.5pt; margin: 0; text-decoration: underline; text-transform: uppercase; line-height: 1.35; }
        .title-block .num { font-size: 10.5pt; margin-top: 5px; font-weight: 700; }
        .pasal { margin-top: 13px; page-break-inside: avoid; }
        .pasal-title { text-align: center; font-weight: 700; text-transform: uppercase; font-size: 10.5pt; margin-bottom: 5px; color: #0f172a; }
        table.meta { width: 100%; border-collapse: collapse; margin: 6px 0 8px; }
        table.meta td { padding: 2px 4px; vertical-align: top; }
        table.meta td.lbl { width: 175px; }
        table.meta td.sep { width: 14px; text-align: center; }
        ol, ul { margin: 4px 0 6px 20px; padding: 0; }
        li { margin-bottom: 4px; text-align: justify; }
        p { margin: 4px 0 7px; text-align: justify; }
        .callout { border: 1px solid #bfdbfe; background: #eff6ff; padding: 8px 12px; margin: 8px 0; border-radius: 4px; font-size: 10.5pt; }
        .sign-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 32px; margin-top: 26px; page-break-inside: avoid; }
        .sign-box { text-align: center; }
        .sign-space { height: 74px; display: flex; align-items: center; justify-content: center; }
        .materai { border: 1px dashed #94a3b8; padding: 6px 10px; font-size: 8.5pt; color: #64748b; }
        .lampiran { margin-top: 28px; padding-top: 14px; border-top: 2px solid #cbd5e1; page-break-before: auto; page-break-inside: avoid; }
        .lampiran h2 { font-size: 11pt; text-transform: uppercase; margin: 0 0 8px; text-align: center; }
        table.summary { width: 100%; border-collapse: collapse; font-size: 10pt; }
        table.summary th, table.summary td { border: 1px solid #94a3b8; padding: 6px 9px; text-align: left; vertical-align: top; }
        table.summary th { background: #f1f5f9; width: 38%; }
        @media print {
            body { background: #fff; padding: 0; }
            .toolbar { display: none !important; }
            .sheet { box-shadow: none; padding: 0; max-width: none; }
        }
    </style>
</head>
<body>
<div class="toolbar">
    <a href="<?= htmlspecialchars($back_url) ?>" class="btn">&larr; Kembali</a>
    <div style="display:flex;align-items:center;gap:10px;">
        <span style="font-size:12px;color:#475569;">Status: <strong><?= htmlspecialchars($eff['label']) ?></strong></span>
        <button type="button" class="btn btn-primary" onclick="window.print()">Cetak / Simpan PDF</button>
    </div>
</div>

<div class="sheet">
    <!-- Kop Surat Resmi PT ISP -->
    <div class="kop">
        <?php if (!empty($co['company_logo'])): ?>
            <img src="<?= htmlspecialchars($co['company_logo']) ?>" alt="Logo">
        <?php endif; ?>
        <div class="kop-text">
            <div class="kop-name"><?= htmlspecialchars($isp_name) ?></div>
            <?php if (!empty($co['company_tagline'])): ?>
                <div class="kop-sub"><?= htmlspecialchars($co['company_tagline']) ?></div>
            <?php endif; ?>
            <div class="kop-sub"><?= htmlspecialchars($isp_address) ?><?= $isp_contact !== '' ? ' | Telp/WA: ' . htmlspecialchars($isp_contact) : '' ?></div>
            <?php if ($isp_license !== '' || $isp_nib !== ''): ?>
                <div class="kop-sub">
                    <?= $isp_nib !== '' ? 'NIB: ' . htmlspecialchars($isp_nib) : '' ?>
                    <?= ($isp_nib !== '' && $isp_license !== '') ? ' | ' : '' ?>
                    <?= $isp_license !== '' ? 'Izin ISP: ' . htmlspecialchars($isp_license) : '' ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="title-block">
        <h1><?= htmlspecialchars($pks['title'] ?: 'PERJANJIAN KERJA SAMA KEMITRAAN JASA AKSES INTERNET (SALAM T3)') ?></h1>
        <div class="num">Nomor: <?= htmlspecialchars($pks['pks_number']) ?></div>
    </div>

    <p>Pada hari ini, <strong><?= htmlspecialchars(pks_day_name_id($signed_date)) ?></strong> tanggal <strong><?= htmlspecialchars(pks_format_date_id($signed_date)) ?></strong>, bertempat di <strong><?= htmlspecialchars($signed_place) ?></strong>, kami yang bertanda tangan di bawah ini:</p>

    <table class="meta">
        <tr><td class="lbl">1. Nama</td><td class="sep">:</td><td><strong><?= htmlspecialchars($pks['first_party_signer_name'] ?: 'Pimpinan Perusahaan') ?></strong></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Jabatan</td><td class="sep">:</td><td><?= htmlspecialchars($pks['first_party_signer_title'] ?: 'Direktur Utama') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Perusahaan</td><td class="sep">:</td><td><strong><?= htmlspecialchars($isp_name) ?></strong></td></tr>
        <?php if ($isp_nib !== ''): ?><tr><td class="lbl">&nbsp;&nbsp;&nbsp;NIB</td><td class="sep">:</td><td><?= htmlspecialchars($isp_nib) ?></td></tr><?php endif; ?>
        <?php if ($isp_license !== ''): ?><tr><td class="lbl">&nbsp;&nbsp;&nbsp;No. Izin ISP</td><td class="sep">:</td><td><?= htmlspecialchars($isp_license) ?></td></tr><?php endif; ?>
        <?php if ($isp_kbli !== ''): ?><tr><td class="lbl">&nbsp;&nbsp;&nbsp;Izin KBLI</td><td class="sep">:</td><td><?= nl2br(htmlspecialchars($isp_kbli)) ?></td></tr><?php endif; ?>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Alamat</td><td class="sep">:</td><td><?= htmlspecialchars($isp_address) ?></td></tr>
    </table>
    <p>Bertindak untuk dan atas nama <strong><?= htmlspecialchars($isp_name) ?></strong> sebagai Penyelenggara Jasa Akses Internet resmi, selanjutnya disebut sebagai <strong>PIHAK PERTAMA</strong>.</p>

    <table class="meta">
        <tr><td class="lbl">2. Nama Lengkap</td><td class="sep">:</td><td><strong><?= htmlspecialchars($pks['second_party_name']) ?></strong></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Jabatan</td><td class="sep">:</td><td><?= htmlspecialchars($pks['second_party_title'] ?: 'Pemilik / Pimpinan Mitra') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Nama Usaha / Brand</td><td class="sep">:</td><td><?= htmlspecialchars($pks['second_party_company'] ?: '-') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;NIK / NPWP</td><td class="sep">:</td><td><?= htmlspecialchars($pks['second_party_nik_npwp'] ?: '-') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;No. Telepon / WA</td><td class="sep">:</td><td><?= htmlspecialchars($pks['second_party_phone'] ?: '-') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Alamat</td><td class="sep">:</td><td><?= htmlspecialchars($pks['second_party_address'] ?: '-') ?></td></tr>
    </table>
    <p>Bertindak untuk dan atas nama diri sendiri / usaha kemitraan tersebut di atas, selanjutnya disebut sebagai <strong>PIHAK KEDUA (Mitra)</strong>.</p>

    <p>Dengan berpedoman pada Undang-Undang Nomor 36 Tahun 1999 tentang Telekomunikasi sebagaimana diubah melalui Undang-Undang Nomor 6 Tahun 2023 tentang Penetapan Perppu Cipta Kerja menjadi Undang-Undang, Peraturan Pemerintah Nomor 46 Tahun 2021 tentang Pos, Telekomunikasi, dan Penyiaran, ketentuan pemungutan BHP Telekomunikasi dan Kontribusi Pelayanan Universal (KPU/USO), serta pedoman penertiban kemitraan <strong>Salam T3 Kementerian Komunikasi dan Digital (Komdigi)</strong>, kedua belah pihak sepakat mengikatkan diri dalam Perjanjian Kerja Sama (selanjutnya disebut <strong>&ldquo;Perjanjian&rdquo;</strong>) dengan syarat dan ketentuan berikut:</p>

    <div class="pasal">
        <div class="pasal-title">Pasal 1 — Maksud, Tujuan &amp; Wilayah Kerja Sama</div>
        <ol>
            <li>PIHAK PERTAMA menunjuk PIHAK KEDUA sebagai mitra kerja sama resmi dalam pemasaran, instalasi lokal, pemeliharaan jaringan distribusi akhir, serta pelayanan pelanggan jasa akses internet di bawah izin resmi PIHAK PERTAMA.</li>
            <li>Wilayah operasional kemitraan PIHAK KEDUA ditetapkan pada area <strong><?= htmlspecialchars($pks['second_party_area'] ?: 'sesuai titik layanan yang disetujui tertulis oleh PIHAK PERTAMA') ?></strong>.</li>
            <li>Hubungan kerja sama ini tidak mengalihkan kepemilikan izin penyelenggaraan telekomunikasi PIHAK PERTAMA kepada PIHAK KEDUA.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 2 — Kepatuhan Salam T3 Komdigi &amp; Billing Terpusat</div>
        <ol>
            <?php if (!empty($pks['t3_centralized_billing'])): ?>
                <li><strong>Billing Terpusat:</strong> Seluruh data pelanggan, paket layanan, penerbitan tagihan, pencatatan pembayaran, dan pelaporan operasional PIHAK KEDUA <strong>wajib dikelola secara terpusat di dalam sistem billing resmi milik PIHAK PERTAMA</strong>. PIHAK KEDUA dilarang mencatat tagihan pelanggan di luar sistem tanpa sepengetahuan PIHAK PERTAMA.</li>
            <?php endif; ?>
            <?php if (!empty($pks['t3_official_receipt'])): ?>
                <li><strong>Identitas Resmi Nota Pelanggan:</strong> Setiap bukti tagihan / kuitansi / nota yang diterima oleh pelanggan akhir wajib mencantumkan identitas hukum resmi dan nomor perizinan milik <strong><?= htmlspecialchars($isp_name) ?></strong> sebagai Penyelenggara Jasa Akses Internet berizin.</li>
            <?php endif; ?>
            <?php if (!empty($pks['t3_no_subreseller'])): ?>
                <li><strong>Larangan Sub-Reseller Tanpa Izin:</strong> PIHAK KEDUA dilarang mengalihkan, menyewakan kembali, atau menjual kembali kapasitas bandwidth kepada pihak ketiga (sub-reseller/RT-RW Net ilegal) tanpa persetujuan tertulis dari PIHAK PERTAMA dan dokumen PKS resmi terpisah.</li>
            <?php endif; ?>
            <li>Pelanggaran terhadap ketentuan Pasal ini dapat berakibat penghentian layanan sementara (isolir) hingga pemutusan Perjanjian secara sepihak oleh PIHAK PERTAMA tanpa kewajiban ganti rugi.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 3 — Komitmen Bandwidth Bulanan Tetap</div>
        <ol>
            <li>PIHAK PERTAMA menyediakan kapasitas bandwidth kepada PIHAK KEDUA berupa paket <strong><?= htmlspecialchars($pks['bandwidth_package'] ?: 'Layanan Bandwidth Kemitraan') ?></strong><?= !empty($pks['bandwidth_capacity']) ? ' dengan kapasitas <strong>' . htmlspecialchars($pks['bandwidth_capacity']) . '</strong>' : '' ?>.</li>
            <li>Atas penyediaan kapasitas bandwidth tersebut, PIHAK KEDUA menyepakati <strong>komitmen pembayaran bandwidth tetap setiap bulan</strong> sebesar <strong><?= partner_levy_rp($bw_fee) ?></strong> (<em><?= htmlspecialchars(pks_terbilang((int)round($bw_fee))) ?> rupiah</em>).</li>
            <li>Nilai komitmen bandwidth tetap wajib dibayarkan penuh setiap bulan berjalan sesuai kapasitas yang telah ditetapkan, terlepas dari tingkat pemakaian (<em>utilization</em>) maupun status pembayaran pelanggan akhir PIHAK KEDUA.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 4 — Pungutan BHP Telekomunikasi &amp; Kontribusi USO</div>
        <div class="callout">
            <strong>Kewajiban Pembayaran Tetap Setiap Bulan:</strong> Komitmen bandwidth tetap sebagaimana Pasal 3 <strong>ditambah</strong> BHP Telekomunikasi dan Kontribusi USO pada Pasal ini merupakan kewajiban bulanan PIHAK KEDUA kepada PIHAK PERTAMA yang <strong>wajib dibayar setiap bulan baik pelanggan PIHAK KEDUA sudah membayar maupun belum membayar (menunggak)</strong>.
        </div>
        <ol>
            <li>Selain komitmen bandwidth tetap pada Pasal 3, PIHAK KEDUA wajib menyetorkan pungutan regulasi yang dihitung dari omset bulanan pelanggan PIHAK KEDUA sebagai berikut:
                <ul>
                    <li><strong>BHP Telekomunikasi:</strong> <?= $bhp_active ? '<strong>' . partner_levy_fmt_rate($bhp_rate) . '%</strong> per bulan dari omset.' : 'Tidak diaktifkan.' ?></li>
                    <li><strong>Kontribusi KPU / USO:</strong> <?= $uso_active ? '<strong>' . partner_levy_fmt_rate($uso_rate) . '%</strong> per bulan dari omset.' : 'Tidak diaktifkan.' ?></li>
                </ul>
            </li>
            <li>Dasar pengenaan omset ditetapkan menggunakan skema <strong><?= htmlspecialchars($basis_label) ?></strong>. Apabila tagihan periode berjalan belum terbit di sistem, maka dasar perhitungan menggunakan fallback estimasi MRR pelanggan aktif yang terdaftar pada sistem billing PIHAK PERTAMA.</li>
            <li>Perhitungan BHP dan USO dilakukan secara otomatis setiap bulan dari sistem billing terpusat dan diakumulasikan ke dalam satu tagihan kewajiban kemitraan bersama komitmen bandwidth tetap.</li>
            <li>Segala bentuk tunggakan pelanggan akhir PIHAK KEDUA sepenuhnya menjadi tanggung jawab penagihan internal PIHAK KEDUA dan <strong>tidak menunda, mengurangi, ataupun menghapus kewajiban pembayaran komitmen bandwidth tetap, BHP, dan USO PIHAK KEDUA kepada PIHAK PERTAMA</strong>.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 5 — Tata Cara Penagihan, Pembayaran &amp; Denda</div>
        <ol>
            <li>Tagihan kewajiban bulanan (komitmen bandwidth tetap + BHP + USO) diterbitkan oleh PIHAK PERTAMA setiap bulan dan wajib dilunasi oleh PIHAK KEDUA paling lambat pada <strong>tanggal <?= $due_day ?> (<?= htmlspecialchars(pks_terbilang($due_day)) ?>)</strong> setiap bulannya.</li>
            <li>Seluruh pembayaran wajib ditransfer ke rekening resmi milik PIHAK PERTAMA: <strong><?= htmlspecialchars($bank_info) ?></strong>.</li>
            <?php if ($late_penalty > 0): ?>
                <li>Keterlambatan pembayaran melewati batas jatuh tempo dapat dikenakan denda sebesar <strong><?= partner_levy_fmt_rate($late_penalty) ?>%</strong> per bulan dari nominal tagihan yang belum dibayarkan.</li>
            <?php endif; ?>
            <li>Apabila pembayaran melewati batas jatuh tempo dan peringatan tertulis dari PIHAK PERTAMA tidak diindahkan, PIHAK PERTAMA berhak melakukan penangguhan layanan sementara (isolir) hingga seluruh kewajiban dilunasi.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 6 — Hak, Kewajiban &amp; SLA Layanan</div>
        <ol>
            <li>PIHAK PERTAMA berkewajiban menjaga ketersediaan jaringan utama (<em>uptime</em>) dengan target <strong>Service Level Agreement (SLA) <?= partner_levy_fmt_rate($sla_uptime) ?>%</strong> per bulan di luar pemeliharaan terjadwal dan keadaan kahar (<em>force majeure</em>).</li>
            <li>PIHAK PERTAMA berhak mengakses seluruh data pelanggan dan pendapatan dalam sistem billing terpusat untuk keperluan penyusunan Laporan Keuangan Operasional (LKO) Komdigi serta pelaporan PNBP BHP dan USO resmi.</li>
            <li>PIHAK KEDUA wajib memastikan kebenaran data pelanggan (nama, alamat/area, paket, dan tarif), memberikan dukungan teknis tingkat pertama kepada pelanggan di wilayahnya, serta menjaga nama baik dan kepatuhan hukum PIHAK PERTAMA.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 7 — Jangka Waktu &amp; Perpanjangan Perjanjian</div>
        <ol>
            <li>Perjanjian ini berlaku selama <strong><?= $duration ?> (<?= htmlspecialchars(pks_terbilang($duration)) ?>) bulan</strong>, terhitung mulai tanggal <strong><?= htmlspecialchars(pks_format_date_id($pks['start_date'])) ?></strong> sampai dengan tanggal <strong><?= htmlspecialchars(pks_format_date_id($pks['end_date'])) ?></strong>.</li>
            <li>Selambat-lambatnya 30 (tiga puluh) hari kalender sebelum berakhirnya masa berlaku, kedua belah pihak dapat melakukan evaluasi dan kesepakatan tertulis untuk memperpanjang atau memperbarui Perjanjian ini.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 8 — Kerahasiaan &amp; Perlindungan Data</div>
        <p>Kedua belah pihak sepakat untuk menjaga kerahasiaan data teknis, data pelanggan akhir, skema harga kemitraan, serta informasi bisnis lainnya sesuai ketentuan peraturan perundang-undangan perlindungan data pribadi yang berlaku di Indonesia, kecuali diwajibkan oleh instansi pemerintah/Komdigi atau hukum yang sah.</p>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 9 — Keadaan Kahar (Force Majeure) &amp; Pengakhiran</div>
        <ol>
            <li>Tidak satu pun pihak dianggap lalai apabila pelaksanaan kewajiban terhalang oleh keadaan kahar (bencana alam, kebakaran, gangguan jaringan nasional di luar kendali, kebijakan pemerintah, atau peperangan) dengan pemberitahuan tertulis maksimal 3x24 jam.</li>
            <li>Pengakhiran lebih awal sebelum masa berlaku berakhir tidak menghapus kewajiban pembayaran komitmen bandwidth tetap, BHP, dan USO atas periode berjalan maupun tunggakan sebelumnya.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 10 — Penyelesaian Perselisihan</div>
        <p>Segala perselisihan yang timbul akibat pelaksanaan Perjanjian ini akan diselesaikan terlebih dahulu secara musyawarah untuk mufakat. Apabila dalam waktu 30 (tiga puluh) hari kalender tidak tercapai mufakat, kedua belah pihak sepakat menyelesaikannya melalui jalur hukum pada domisili hukum Pengadilan Negeri setempat di wilayah kedudukan PIHAK PERTAMA.</p>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 11 — Ketentuan Tambahan &amp; Penutup</div>
        <?php if (!empty(trim((string)($pks['custom_clauses'] ?? '')))): ?>
            <p><?= nl2br(htmlspecialchars((string)$pks['custom_clauses'])) ?></p>
        <?php endif; ?>
        <p>Hal-hal lain yang belum diatur dalam Perjanjian ini akan dituangkan dalam adendum tertulis yang ditandatangani oleh kedua belah pihak dan merupakan bagian yang tidak terpisahkan dari Perjanjian ini. Demikian Perjanjian ini dibuat dalam rangkap 2 (dua) bermaterai cukup dan mempunyai kekuatan hukum yang sama bagi masing-masing pihak.</p>
    </div>

    <div class="sign-grid">
        <div class="sign-box">
            <div><strong>PIHAK PERTAMA</strong></div>
            <div><?= htmlspecialchars($isp_name) ?></div>
            <div class="sign-space"><span class="materai">Materai Rp 10.000</span></div>
            <div><strong style="text-decoration:underline;"><?= htmlspecialchars($pks['first_party_signer_name'] ?: '________________________') ?></strong></div>
            <div style="font-size:10pt;color:#475569;"><?= htmlspecialchars($pks['first_party_signer_title'] ?: 'Direktur Utama') ?></div>
        </div>
        <div class="sign-box">
            <div><strong>PIHAK KEDUA (MITRA)</strong></div>
            <div><?= htmlspecialchars($pks['second_party_company'] ?: 'Mitra Kemitraan') ?></div>
            <div class="sign-space"><span class="materai">Materai Rp 10.000</span></div>
            <div><strong style="text-decoration:underline;"><?= htmlspecialchars($pks['second_party_name']) ?></strong></div>
            <div style="font-size:10pt;color:#475569;"><?= htmlspecialchars($pks['second_party_title'] ?: 'Pemilik / Pimpinan Mitra') ?></div>
        </div>
    </div>

    <!-- Lampiran Ringkasan Komersial & Kepatuhan T3 -->
    <div class="lampiran">
        <h2>Lampiran — Ringkasan Komersial &amp; Kepatuhan Salam T3 Komdigi</h2>
        <table class="summary">
            <tr><th>Nomor / Masa Berlaku PKS</th><td><?= htmlspecialchars($pks['pks_number']) ?> &middot; <?= htmlspecialchars(pks_format_date_id($pks['start_date'])) ?> s/d <?= htmlspecialchars(pks_format_date_id($pks['end_date'])) ?> (<?= $duration ?> bulan)</td></tr>
            <tr><th>Komitmen Bandwidth Tetap</th><td><strong><?= partner_levy_rp($bw_fee) ?> / bulan</strong><?= !empty($pks['bandwidth_package']) ? ' (' . htmlspecialchars($pks['bandwidth_package']) . ')' : '' ?><?= !empty($pks['bandwidth_capacity']) ? ' &middot; ' . htmlspecialchars($pks['bandwidth_capacity']) : '' ?></td></tr>
            <tr><th>Tarif BHP Telekomunikasi</th><td><?= $bhp_active ? partner_levy_fmt_rate($bhp_rate) . '% dari omset bulanan' : 'Tidak aktif' ?></td></tr>
            <tr><th>Tarif Kontribusi USO</th><td><?= $uso_active ? partner_levy_fmt_rate($uso_rate) . '% dari omset bulanan' : 'Tidak aktif' ?></td></tr>
            <tr><th>Basis Pengenaan Omset</th><td><strong><?= htmlspecialchars($basis_label) ?></strong> — wajib dibayar tiap bulan baik pelanggan bayar maupun belum.</td></tr>
            <tr><th>Jatuh Tempo &amp; Rekening</th><td>Tanggal <?= $due_day ?> tiap bulan &middot; <?= htmlspecialchars($bank_info) ?></td></tr>
            <tr><th>Kepatuhan Salam T3</th><td>
                Billing Terpusat: <strong><?= !empty($pks['t3_centralized_billing']) ? 'Ya' : 'Tidak' ?></strong> &middot;
                Nota Resmi PT ISP: <strong><?= !empty($pks['t3_official_receipt']) ? 'Ya' : 'Tidak' ?></strong> &middot;
                Larangan Sub-Reseller: <strong><?= !empty($pks['t3_no_subreseller']) ? 'Ya' : 'Tidak' ?></strong>
            </td></tr>
        </table>
    </div>
</div>
</body>
</html>
