<?php
/**
 * Standalone A4 Print View for PKWT / PKWTT Employment Contract
 * Compliant with UU No. 13/2003, UU Cipta Kerja No. 6/2023, and PP No. 35/2021.
 */
$cid = intval($_GET['id'] ?? 0);
$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);
$u_id = (int)($_SESSION['user_id'] ?? 0);
$scope_role = app_scope_role();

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

$settings = $db->prepare("SELECT company_name, company_tagline, company_address, company_contact, company_logo FROM settings WHERE tenant_id = ? LIMIT 1");
$settings->execute([$tenant_id]);
$co = $settings->fetch(PDO::FETCH_ASSOC) ?: ['company_name' => 'Perusahaan', 'company_address' => '', 'company_contact' => '', 'company_logo' => ''];

$is_pkwt = ($contract['contract_type'] === 'PKWT');
$total_wage = (float)$contract['base_salary'] + (float)$contract['allowances'];
$est_comp = $is_pkwt ? hrd_contract_calc_compensation((float)$contract['base_salary'], (float)$contract['allowances'], (int)$contract['duration_months']) : 0.0;
$signed_place = trim((string)($contract['signed_place'] ?? '')) ?: 'Indonesia';
$signed_date = hrd_format_date_id($contract['signed_date'] ?: $contract['start_date']);
$ttl = trim(($contract['employee_birth_place'] ?? '') . (!empty($contract['employee_birth_date']) ? ', ' . hrd_format_date_id($contract['employee_birth_date']) : ''), ', ');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($contract['contract_type']) ?> - <?= htmlspecialchars($contract['employee_name']) ?> (<?= htmlspecialchars($contract['contract_number']) ?>)</title>
    <style>
        @page { size: A4; margin: 18mm 20mm; }
        * { box-sizing: border-box; }
        body { font-family: "Times New Roman", Georgia, serif; font-size: 11.5pt; line-height: 1.5; color: #111827; margin: 0; padding: 24px 16px 64px; background: #f1f5f9; }
        .toolbar { max-width: 210mm; margin: 0 auto 16px; display: flex; justify-content: space-between; align-items: center; gap: 8px; font-family: sans-serif; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; }
        .btn-primary { background: #0f3a47; color: #fff; border-color: #0f3a47; }
        .sheet { max-width: 210mm; margin: 0 auto; background: #fff; padding: 20mm 22mm; box-shadow: 0 4px 24px rgba(15, 23, 42, .08); }
        .kop { display: flex; align-items: center; gap: 16px; border-bottom: 3px double #111827; padding-bottom: 12px; margin-bottom: 18px; }
        .kop img { max-height: 54px; max-width: 140px; object-fit: contain; }
        .kop-text { flex: 1; text-align: center; }
        .kop-name { font-size: 16pt; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; }
        .kop-sub { font-size: 9.5pt; color: #374151; }
        .title-block { text-align: center; margin: 14px 0 18px; }
        .title-block h1 { font-size: 13pt; margin: 0; text-decoration: underline; text-transform: uppercase; }
        .title-block .num { font-size: 10.5pt; margin-top: 4px; font-weight: 600; }
        .pasal { margin-top: 14px; page-break-inside: avoid; }
        .pasal-title { text-align: center; font-weight: 700; text-transform: uppercase; font-size: 11pt; margin-bottom: 6px; }
        table.meta { width: 100%; border-collapse: collapse; margin: 6px 0 10px; }
        table.meta td { padding: 2px 4px; vertical-align: top; }
        table.meta td.lbl { width: 170px; }
        table.meta td.sep { width: 14px; text-align: center; }
        ol, ul { margin: 4px 0 8px 20px; padding: 0; }
        li { margin-bottom: 4px; text-align: justify; }
        p { margin: 4px 0 8px; text-align: justify; }
        .sign-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 32px; margin-top: 28px; page-break-inside: avoid; }
        .sign-box { text-align: center; }
        .sign-space { height: 74px; display: flex; align-items: center; justify-content: center; }
        .materai { border: 1px dashed #9ca3af; padding: 6px 10px; font-size: 8.5pt; color: #6b7280; }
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
    <button type="button" class="btn btn-primary" onclick="window.print()">Cetak / Simpan PDF</button>
</div>

<div class="sheet">
    <div class="kop">
        <?php if (!empty($co['company_logo'])): ?>
            <img src="<?= htmlspecialchars($co['company_logo']) ?>" alt="Logo">
        <?php endif; ?>
        <div class="kop-text">
            <div class="kop-name"><?= htmlspecialchars($co['company_name'] ?? 'Perusahaan') ?></div>
            <?php if (!empty($co['company_tagline'])): ?>
                <div class="kop-sub"><?= htmlspecialchars($co['company_tagline']) ?></div>
            <?php endif; ?>
            <?php if (!empty($co['company_address']) || !empty($co['company_contact'])): ?>
                <div class="kop-sub"><?= htmlspecialchars(trim(($co['company_address'] ?? '') . (!empty($co['company_contact']) ? ' | Telp/WA: ' . $co['company_contact'] : ''), ' |')) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="title-block">
        <h1><?= $is_pkwt ? 'PERJANJIAN KERJA WAKTU TERTENTU (PKWT)' : 'PERJANJIAN KERJA WAKTU TIDAK TERTENTU (PKWTT)' ?></h1>
        <div class="num">Nomor: <?= htmlspecialchars($contract['contract_number']) ?></div>
    </div>

    <p>Pada hari ini, tanggal <strong><?= htmlspecialchars($signed_date) ?></strong>, bertempat di <strong><?= htmlspecialchars($signed_place) ?></strong>, yang bertanda tangan di bawah ini:</p>

    <table class="meta">
        <tr><td class="lbl">1. Nama</td><td class="sep">:</td><td><strong><?= htmlspecialchars($contract['signer_name'] ?: 'Pimpinan Perusahaan') ?></strong></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Jabatan</td><td class="sep">:</td><td><?= htmlspecialchars($contract['signer_title'] ?: 'Direktur / Pimpinan') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Perusahaan</td><td class="sep">:</td><td><?= htmlspecialchars($co['company_name'] ?? '-') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Alamat</td><td class="sep">:</td><td><?= htmlspecialchars($co['company_address'] ?: '-') ?></td></tr>
    </table>
    <p>Dalam hal ini bertindak untuk dan atas nama perusahaan tersebut di atas, selanjutnya disebut sebagai <strong>PIHAK PERTAMA (Pengusaha)</strong>.</p>

    <table class="meta">
        <tr><td class="lbl">2. Nama Lengkap</td><td class="sep">:</td><td><strong><?= htmlspecialchars($contract['employee_name']) ?></strong></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;NIK KTP</td><td class="sep">:</td><td><?= htmlspecialchars($contract['employee_nik'] ?: '-') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Tempat/Tgl Lahir</td><td class="sep">:</td><td><?= htmlspecialchars($ttl ?: '-') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Jenis Kelamin</td><td class="sep">:</td><td><?= htmlspecialchars($contract['employee_gender'] ?: 'Laki-laki') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;Alamat</td><td class="sep">:</td><td><?= htmlspecialchars($contract['employee_address'] ?: '-') ?></td></tr>
        <tr><td class="lbl">&nbsp;&nbsp;&nbsp;No. Telepon / WA</td><td class="sep">:</td><td><?= htmlspecialchars($contract['employee_phone'] ?: '-') ?></td></tr>
    </table>
    <p>Dalam hal ini bertindak untuk dan atas nama diri sendiri, selanjutnya disebut sebagai <strong>PIHAK KEDUA (Pekerja)</strong>.</p>

    <p>Berdasarkan Undang-Undang Nomor 13 Tahun 2003 tentang Ketenagakerjaan sebagaimana telah diubah melalui Undang-Undang Nomor 6 Tahun 2023 tentang Penetapan Perppu Cipta Kerja menjadi Undang-Undang serta Peraturan Pemerintah Nomor 35 Tahun 2021, kedua belah pihak sepakat mengikatkan diri dalam perjanjian kerja dengan ketentuan sebagai berikut:</p>

    <div class="pasal">
        <div class="pasal-title">Pasal 1 — Jabatan, Lingkup Pekerjaan &amp; Lokasi Kerja</div>
        <ol>
            <li>PIHAK PERTAMA mempekerjakan PIHAK KEDUA pada jabatan <strong><?= htmlspecialchars($contract['job_title']) ?></strong><?= !empty($contract['department']) ? ' pada divisi <strong>' . htmlspecialchars($contract['department']) . '</strong>' : '' ?>.</li>
            <li>Lokasi kerja / penempatan PIHAK KEDUA ditetapkan di <strong><?= htmlspecialchars($contract['work_location'] ?: ($co['company_address'] ?: 'Kantor & Area Operasional Perusahaan')) ?></strong>.</li>
            <?php if (!empty($contract['job_scope'])): ?>
                <li>Ruang lingkup tugas dan tanggung jawab utama PIHAK KEDUA meliputi: <?= nl2br(htmlspecialchars($contract['job_scope'])) ?>.</li>
            <?php else: ?>
                <li>PIHAK KEDUA wajib melaksanakan seluruh tugas sesuai standar operasional prosedur (SOP) dan instruksi kerja yang berlaku di perusahaan.</li>
            <?php endif; ?>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 2 — Jangka Waktu &amp; Status Hubungan Kerja</div>
        <?php if ($is_pkwt): ?>
            <ol>
                <li>Perjanjian kerja ini dibuat untuk waktu tertentu (<strong>PKWT</strong>) selama <strong><?= (int)$contract['duration_months'] ?> (<?= htmlspecialchars(hrd_terbilang((int)$contract['duration_months'])) ?>) bulan</strong>, terhitung sejak tanggal <strong><?= hrd_format_date_id($contract['start_date']) ?></strong> sampai dengan tanggal <strong><?= hrd_format_date_id($contract['end_date']) ?></strong>.</li>
                <li>Sesuai Pasal 12 PP Nomor 35 Tahun 2021, perjanjian kerja waktu tertentu ini <strong>tidak mensyaratkan adanya masa percobaan (probation)</strong>.</li>
                <li>Apabila diperpanjang, jangka waktu keseluruhan PKWT beserta perpanjangannya tidak boleh melebihi batas maksimal 5 (lima) tahun sesuai Pasal 8 PP Nomor 35 Tahun 2021.</li>
            </ol>
        <?php else: ?>
            <ol>
                <li>Perjanjian kerja ini dibuat untuk waktu tidak tertentu (<strong>PKWTT / Karyawan Tetap</strong>), terhitung mulai tanggal <strong><?= hrd_format_date_id($contract['start_date']) ?></strong>.</li>
                <?php if ((int)$contract['probation_months'] > 0): ?>
                    <li>Sesuai Pasal 60 Undang-Undang Nomor 13 Tahun 2003, PIHAK KEDUA menjalani masa percobaan (probation) selama <strong><?= (int)$contract['probation_months'] ?> (<?= htmlspecialchars(hrd_terbilang((int)$contract['probation_months'])) ?>) bulan</strong> sejak tanggal mulai kerja, dengan hak upah penuh yang tidak boleh lebih rendah dari upah minimum yang berlaku.</li>
                <?php else: ?>
                    <li>Perjanjian kerja waktu tidak tertentu ini berlaku langsung tanpa masa percobaan (probation).</li>
                <?php endif; ?>
            </ol>
        <?php endif; ?>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 3 — Waktu Kerja, Libur Mingguan &amp; Cuti Tahunan</div>
        <ol>
            <li>Waktu kerja yang berlaku adalah <strong><?= htmlspecialchars($contract['work_hours']) ?></strong> dengan hak istirahat / libur mingguan sebanyak <strong><?= (int)($contract['weekly_off_days'] ?? 1) ?> (<?= htmlspecialchars(hrd_terbilang((int)($contract['weekly_off_days'] ?? 1))) ?>) hari dalam 1 (satu) minggu</strong> serta hari libur resmi pemerintah.</li>
            <li>PIHAK KEDUA wajib melakukan pencatatan kehadiran (absensi) melalui aplikasi resmi perusahaan setiap hari kerja.</li>
            <li>PIHAK KEDUA berhak atas cuti tahunan sebanyak <strong><?= (int)($contract['annual_leave_days'] ?? 12) ?> (<?= htmlspecialchars(hrd_terbilang((int)($contract['annual_leave_days'] ?? 12))) ?>) hari kerja dalam 1 (satu) tahun</strong> sesuai ketentuan peraturan perundang-undangan yang berlaku.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 4 — Upah, Tunjangan, THR &amp; Jaminan Sosial</div>
        <?php $print_wage_items = hrd_parse_wage_items($contract['wage_items_json'] ?? ''); ?>
        <ol>
            <li>PIHAK PERTAMA memberikan upah bulanan kepada PIHAK KEDUA dengan rincian sebagai berikut:
                <ul>
                    <li>Gaji Pokok: <strong>Rp <?= number_format((float)$contract['base_salary'], 0, ',', '.') ?></strong></li>
                    <?php if (!empty($print_wage_items)): ?>
                        <?php foreach ($print_wage_items as $pwi): ?>
                            <li><?= htmlspecialchars($pwi['label']) ?>: <strong>Rp <?= number_format((float)$pwi['amount'], 0, ',', '.') ?></strong></li>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <li>Tunjangan Tetap: <strong>Rp <?= number_format((float)$contract['allowances'], 0, ',', '.') ?></strong><?= !empty($contract['allowance_detail']) ? ' (' . htmlspecialchars($contract['allowance_detail']) . ')' : '' ?></li>
                    <?php endif; ?>
                    <li>Total Upah per Bulan: <strong>Rp <?= number_format($total_wage, 0, ',', '.') ?></strong> (<em><?= htmlspecialchars(ucfirst(hrd_terbilang((int)round($total_wage)))) ?> rupiah</em>)</li>
                </ul>
            </li>
            <li>PIHAK KEDUA berhak atas Tunjangan Hari Raya (THR) Keagamaan sesuai ketentuan Peraturan Menteri Ketenagakerjaan yang berlaku (proporsional bagi masa kerja &ge; 1 bulan dan penuh 1 bulan upah bagi masa kerja &ge; 12 bulan).</li>
            <li>PIHAK PERTAMA mengikutsertakan PIHAK KEDUA dalam program jaminan sosial:
                <?= !empty($contract['bpjs_kesehatan']) ? 'BPJS Kesehatan' : '' ?><?= (!empty($contract['bpjs_kesehatan']) && !empty($contract['bpjs_ketenagakerjaan'])) ? ' dan ' : '' ?><?= !empty($contract['bpjs_ketenagakerjaan']) ? 'BPJS Ketenagakerjaan' : '' ?><?= (empty($contract['bpjs_kesehatan']) && empty($contract['bpjs_ketenagakerjaan'])) ? 'sesuai kesepakatan dan ketentuan perundang-undangan yang berlaku' : ' sesuai peraturan perundang-undangan' ?>.
            </li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 5 — Hak, Kewajiban, Alat Kerja &amp; Kerahasiaan</div>
        <ol>
            <li>PIHAK KEDUA wajib menjaga kerahasiaan data pelanggan, kredensial jaringan/router, serta informasi internal perusahaan selama bekerja maupun setelah berakhirnya perjanjian kerja.</li>
            <li>Seluruh alat kerja, perangkat jaringan, kendaraan dinas, dan inventaris yang diserahkan kepada PIHAK KEDUA wajib dirawat dengan baik dan dikembalikan dalam kondisi layak apabila hubungan kerja berakhir.</li>
            <li>Biaya operasional lapangan yang sah dapat diajukan melalui mekanisme <em>reimbursement</em> perusahaan dengan menyertakan bukti transaksi/struk resmi.</li>
        </ol>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 6 — <?= $is_pkwt ? 'Uang Kompensasi Berakhirnya PKWT' : 'Pengakhiran Hubungan Kerja &amp; Hak Pekerja' ?></div>
        <?php if ($is_pkwt): ?>
            <ol>
                <li>Sesuai Pasal 15 dan Pasal 16 Peraturan Pemerintah Nomor 35 Tahun 2021, PIHAK PERTAMA wajib memberikan <strong>uang kompensasi</strong> kepada PIHAK KEDUA pada saat berakhirnya jangka waktu PKWT dengan perhitungan <code>(Masa Kerja / 12) &times; 1 Bulan Upah</code> (estimasi penuh jangka waktu ini sebesar <strong>Rp <?= number_format($est_comp, 0, ',', '.') ?></strong>).</li>
                <li>Apabila salah satu pihak mengakhiri hubungan kerja sebelum berakhirnya jangka waktu yang ditetapkan dalam PKWT bukan karena alasan mendesak/pelanggaran berat atau force majeure, pihak yang mengakhiri wajib membayar ganti rugi sesuai Pasal 62 UU Nomor 13 Tahun 2003 sebesar upah pekerja sampai batas waktu berakhirnya jangka waktu perjanjian.</li>
            </ol>
        <?php else: ?>
            <ol>
                <li>Pengakhiran hubungan kerja pada PKWTT mengikuti ketentuan tata cara, alasan, serta hak uang pesangon, uang penghargaan masa kerja, dan/atau uang penggantian hak sebagaimana diatur dalam UU Nomor 6 Tahun 2023 beserta PP Nomor 35 Tahun 2021.</li>
                <li>Pekerja yang mengundurkan diri atas kemauan sendiri wajib mengajukan permohonan tertulis paling lambat 30 (tiga puluh) hari sebelum tanggal mulai pengunduran diri.</li>
            </ol>
        <?php endif; ?>
    </div>

    <div class="pasal">
        <div class="pasal-title">Pasal 7 — Pembinaan, Sanksi &amp; Penyelesaian Perselisihan</div>
        <ol>
            <li>Pelanggaran terhadap tata tertib perusahaan atau SOP kerja dapat dikenakan sanksi administratif berupa teguran lisan, Surat Peringatan (SP I, II, III), hingga pemutusan hubungan kerja sesuai ketentuan hukum ketenagakerjaan.</li>
            <li>Apabila timbul perselisihan hubungan industrial, kedua belah pihak sepakat menyelesaikannya terlebih dahulu melalui musyawarah bipartit, dan apabila tidak tercapai kesepakatan akan diselesaikan melalui mediasi Dinas Ketenagakerjaan setempat hingga Pengadilan Hubungan Industrial sesuai hukum yang berlaku.</li>
        </ol>
    </div>

    <?php if (!empty($contract['custom_clauses'])): ?>
    <div class="pasal">
        <div class="pasal-title">Pasal 8 — Ketentuan Tambahan</div>
        <p><?= nl2br(htmlspecialchars($contract['custom_clauses'])) ?></p>
    </div>
    <?php endif; ?>

    <p style="margin-top:16px;">Demikian Perjanjian Kerja ini dibuat dalam rangkap 2 (dua) bermeterai cukup yang masing-masing mempunyai kekuatan hukum yang sama setelah ditandatangani oleh kedua belah pihak dalam keadaan sadar dan tanpa paksaan dari pihak mana pun.</p>

    <div class="sign-grid">
        <div class="sign-box">
            <div><strong>PIHAK PERTAMA</strong></div>
            <div style="font-size:10pt;color:#4b5563;"><?= htmlspecialchars($co['company_name'] ?? 'Perusahaan') ?></div>
            <div class="sign-space"></div>
            <div><strong><u><?= htmlspecialchars($contract['signer_name'] ?: 'Pimpinan Perusahaan') ?></u></strong></div>
            <div style="font-size:10pt;color:#4b5563;"><?= htmlspecialchars($contract['signer_title'] ?: 'Direktur / Pimpinan') ?></div>
        </div>
        <div class="sign-box">
            <div><strong>PIHAK KEDUA</strong></div>
            <div style="font-size:10pt;color:#4b5563;">Pekerja</div>
            <div class="sign-space"><span class="materai">Materai Rp 10.000</span></div>
            <div><strong><u><?= htmlspecialchars($contract['employee_name']) ?></u></strong></div>
            <div style="font-size:10pt;color:#4b5563;"><?= htmlspecialchars($contract['job_title']) ?></div>
        </div>
    </div>
</div>
</body>
</html>
