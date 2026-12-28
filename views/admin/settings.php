<?php
// Auto-migrate if column is missing (prevents fatal error)
try {
    $db->exec("ALTER TABLE settings ADD COLUMN company_qris TEXT");
} catch (Exception $e) {
    // Column already exists or other error we can ignore
}

$active_tab = $_GET['tab'] ?? 'profil';
if (!in_array($active_tab, ['profil', 'whatsapp', 'system'], true)) {
    $active_tab = 'profil';
}
$tenant_id = intval($_SESSION['tenant_id'] ?? 1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted_tab = $_POST['settings_tab'] ?? $active_tab;

    if ($posted_tab === 'whatsapp') {
        $wa_template = $_POST['wa_template'] ?? '';
        $wa_template_paid = $_POST['wa_template_paid'] ?? '';
        $db->prepare("UPDATE settings SET wa_template = ?, wa_template_paid = ? WHERE tenant_id = ?")
           ->execute([$wa_template, $wa_template_paid, $tenant_id]);
        $active_tab = 'whatsapp';
        $success = "Template WhatsApp berhasil disimpan.";
    } elseif ($posted_tab === 'auto_invoice') {
        $auto_enabled = !empty($_POST['auto_invoice_enabled']) ? 1 : 0;
        $auto_lead = max(0, min(15, intval($_POST['auto_invoice_lead_days'] ?? 3)));
        try {
            $db->prepare("UPDATE settings SET auto_invoice_enabled = ?, auto_invoice_lead_days = ? WHERE tenant_id = ?")
               ->execute([$auto_enabled, $auto_lead, $tenant_id]);
            unset($_SESSION['auto_invoice_last_run_' . $tenant_id]);
            $success = "Pengaturan auto tagihan berhasil disimpan.";
        } catch (Exception $e) {
            $error = "Gagal menyimpan pengaturan auto tagihan.";
        }
        $active_tab = 'system';
    } elseif ($posted_tab === 'profil') {
        $company_name = $_POST['company_name'] ?? '';
        $company_tagline = $_POST['company_tagline'] ?? '';
        $company_contact = $_POST['company_contact'] ?? '';
        $company_address = $_POST['company_address'] ?? '';
        $site_url = rtrim($_POST['site_url'] ?? '', '/');
        $bank_account = $_POST['bank_account'] ?? '';
        $company_logo = $_POST['company_logo'] ?? '';
        $company_qris = $_POST['company_qris'] ?? '';

        // Stored paths may only point at our own upload folder.
        foreach (['company_logo', 'company_qris'] as $__pv) {
            if ($$__pv !== '' && !preg_match('~^public/uploads/[A-Za-z0-9_./-]+$~', $$__pv)) { $$__pv = ''; }
        }

        // Handle File Upload (validated: extension allowlist, real MIME type, random name)
        $upload_dir = __DIR__ . '/../../public/uploads';
        if (isset($_FILES['logo_file']) && $_FILES['logo_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $up = save_uploaded_image($_FILES['logo_file'], $upload_dir, 'logo', 800);
            if ($up['ok']) {
                $company_logo = 'public/uploads/' . $up['filename'];
            } else {
                $error = "Logo: " . $up['error'];
            }
        }

        // Handle QRIS Upload
        if (isset($_FILES['qris_file']) && $_FILES['qris_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $up = save_uploaded_image($_FILES['qris_file'], $upload_dir, 'qris', 1200);
            if ($up['ok']) {
                $company_qris = 'public/uploads/' . $up['filename'];
            } else {
                $error = "QRIS: " . $up['error'];
            }
        }

        $stmt = $db->prepare("UPDATE settings SET company_name=?, company_tagline=?, company_contact=?, company_address=?, site_url=?, company_logo=?, company_qris=?, bank_account=? WHERE tenant_id=?");
        $stmt->execute([$company_name, $company_tagline, $company_contact, $company_address, $site_url, $company_logo, $company_qris, $bank_account, $tenant_id]);

        // Laporan keuangan (neraca & laba rugi): saldo awal dan parameter pajak
        $fin_num = fn($k) => (float)preg_replace('/[^0-9.\-]/', '', (string)($_POST[$k] ?? '0'));
        $fin_opening_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['fin_opening_date'] ?? '') ? $_POST['fin_opening_date'] : null;
        try {
            $db->prepare("UPDATE settings SET fin_opening_date=?, fin_opening_cash=?, fin_paid_capital=?, fin_liabilities=?, fin_asset_life_years=?, fin_tax_rate=? WHERE tenant_id=?")
               ->execute([$fin_opening_date, $fin_num('fin_opening_cash'), $fin_num('fin_paid_capital'), $fin_num('fin_liabilities'), max(1, (int)$fin_num('fin_asset_life_years')), max(0, $fin_num('fin_tax_rate')), $tenant_id]);
        } catch (Exception $e) {}

        // Kepatuhan Komdigi / Salam T3
        $isp_license_number = trim((string)($_POST['isp_license_number'] ?? ''));
        $t3_official_receipt = !empty($_POST['t3_official_receipt']) ? 1 : 0;
        $t3_use_isp_bank = !empty($_POST['t3_use_isp_bank']) ? 1 : 0;
        try {
            $db->prepare("UPDATE settings SET isp_license_number=?, t3_official_receipt=?, t3_use_isp_bank=? WHERE tenant_id=?")
               ->execute([$isp_license_number, $t3_official_receipt, $t3_use_isp_bank, $tenant_id]);
        } catch (Exception $e) {}

        $active_tab = 'profil';
        $success = "Profil perusahaan berhasil disimpan.";
    }
}

$settings = $db->query("SELECT * FROM settings WHERE tenant_id = $tenant_id")->fetch();
if (!$settings) {
    $db->prepare("INSERT INTO settings (company_name, tenant_id) VALUES (?, ?)")->execute(['Perusahaan Baru', $tenant_id]);
    $settings = $db->query("SELECT * FROM settings WHERE tenant_id = $tenant_id")->fetch();
}

$tab_meta = [
    'profil'   => ['title' => 'Profil perusahaan', 'desc' => 'Identitas branding, kontak, logo, rekening, QRIS, dan parameter laporan keuangan.'],
    'whatsapp' => ['title' => 'Template WhatsApp', 'desc' => 'Format pesan pengingat tagihan belum lunas dan kuitansi pembayaran lunas.'],
    'system'   => ['title' => 'Sistem & update',   'desc' => 'Auto tagihan, pembaruan aplikasi otomatis, versi terpasang, dan status lisensi.'],
];
?>

<div class="mx-auto max-w-3xl">
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="m-0 text-xl font-bold sm:text-2xl"><?= htmlspecialchars($tab_meta[$active_tab]['title']) ?></h2>
            <p class="m-0 mt-1 text-sm text-muted-foreground"><?= htmlspecialchars($tab_meta[$active_tab]['desc']) ?></p>
        </div>
    </div>

    <?php if (isset($success)): ?>
        <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Tersimpan.</span> <?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <?php if (isset($error)): ?>
        <div class="ui-card mb-5 p-4 text-sm border-danger/40"><span class="font-semibold text-danger">Gagal.</span> <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if ($active_tab === 'profil'): ?>
    <form method="POST" action="index.php?page=admin_settings&tab=profil" enctype="multipart/form-data" class="ui-card p-5 sm:p-6">
<?= csrf_field() ?>
        <input type="hidden" name="settings_tab" value="profil">
        <div class="grid gap-4">
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama perusahaan / branding</span>
                <input type="text" name="company_name" class="form-control" value="<?= htmlspecialchars($settings['company_name'] ?? '') ?>" required>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Slogan (tagline)</span>
                <input type="text" name="company_tagline" class="form-control" value="<?= htmlspecialchars($settings['company_tagline'] ?? '') ?>">
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">WhatsApp utama (pusat bantuan)</span>
                <input type="text" name="company_contact" class="form-control" value="<?= htmlspecialchars($settings['company_contact'] ?? '') ?>" required>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Alamat kantor</span>
                <textarea name="company_address" class="form-control" rows="2"><?= htmlspecialchars($settings['company_address'] ?? '') ?></textarea>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Domain / URL aplikasi (untuk link WA)</span>
                <input type="text" name="site_url" class="form-control" value="<?= htmlspecialchars($settings['site_url'] ?? 'http://fibernodeinternet.com') ?>" placeholder="http://domainanda.com">
                <span class="mt-1 block text-xs text-muted-foreground">Gunakan domain Anda untuk membuat link otomatis di pesan WhatsApp.</span>
            </label>

            <div class="rounded-md border border-solid border-border bg-background p-4">
                <div class="mb-3 text-sm font-semibold">Logo perusahaan</div>
                <div class="mb-3 flex h-40 items-center justify-center overflow-hidden rounded-md border border-solid border-border bg-card p-3">
                    <?php if (!empty($settings['company_logo'])): ?>
                        <img src="<?= htmlspecialchars($settings['company_logo']) ?>" alt="Preview" class="max-h-full max-w-full object-contain">
                    <?php else: ?>
                        <span class="text-xs text-muted-foreground">Belum ada logo</span>
                    <?php endif; ?>
                </div>
                <div class="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-center">
                    <input type="file" name="logo_file" class="form-control" accept="image/*">
                    <button type="button" class="ui-btn ui-btn-outline" onclick="document.querySelector('[name=company_logo]').value=''" title="Hapus URL"><i class="fas fa-times"></i> Hapus URL</button>
                </div>
                <input type="text" name="company_logo" class="form-control mt-2" value="<?= htmlspecialchars($settings['company_logo'] ?? '') ?>" placeholder="Atau tempel URL logo di sini">
                <p class="m-0 mt-2 text-xs text-muted-foreground">Logo kotak maupun persegi panjang akan disesuaikan otomatis.</p>
            </div>

            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Info rekening pembayaran</span>
                <textarea name="bank_account" class="form-control" rows="2" placeholder="BCA: 123xxxx a/n Nama"><?= htmlspecialchars($settings['bank_account'] ?? '') ?></textarea>
            </label>

            <div class="rounded-md border border-solid border-border bg-background p-4">
                <div class="text-sm font-semibold">Laporan keuangan untuk SPT Tahunan</div>
                <p class="m-0 mb-3 mt-1 text-xs text-muted-foreground">Dipakai oleh Laporan Posisi Keuangan dan Laba Rugi di menu Laporan. Isi sesuai kondisi saat pembukuan di aplikasi ini dimulai.</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <input type="hidden" name="fin_opening_date" value="<?= htmlspecialchars($settings['fin_opening_date'] ?? '') ?>">
                    <input type="hidden" name="fin_opening_cash" value="<?= (int)($settings['fin_opening_cash'] ?? 0) ?>">
                    <div class="rounded-md border border-solid border-border bg-card p-3 text-xs text-muted-foreground sm:col-span-2">
                        Saldo kas awal diatur per akun di menu <a href="index.php?page=admin_cash" class="font-medium text-primary">Kas &amp; Bank</a> (saldo awal dan tanggalnya pada tiap akun). Kas di neraca adalah jumlah saldo seluruh akun.
                    </div>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Modal disetor (Rp)</span>
                        <input type="number" name="fin_paid_capital" class="form-control" min="0" step="1" value="<?= (int)($settings['fin_paid_capital'] ?? 0) ?>">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Utang usaha / pinjaman (Rp)</span>
                        <input type="number" name="fin_liabilities" class="form-control" min="0" step="1" value="<?= (int)($settings['fin_liabilities'] ?? 0) ?>">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Masa manfaat aset tetap (tahun)</span>
                        <input type="number" name="fin_asset_life_years" class="form-control" min="1" max="20" step="1" value="<?= (int)($settings['fin_asset_life_years'] ?? 4) ?>">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Tarif PPh final (%)</span>
                        <input type="number" name="fin_tax_rate" class="form-control" min="0" max="100" step="0.01" value="<?= htmlspecialchars((string)($settings['fin_tax_rate'] ?? 0.5)) ?>">
                    </label>
                </div>
                <p class="m-0 mt-3 text-xs text-muted-foreground">Kas di neraca = saldo kas awal + seluruh penerimaan − seluruh pengeluaran sejak tanggal awal. Perangkat jaringan (kelompok 1) umumnya disusutkan 4 tahun; PPh final 0,5% berlaku bagi wajib pajak yang memakai PP 55/2022.</p>
            </div>

            <div class="rounded-md border border-solid border-border bg-background p-4">
                <div class="text-sm font-semibold">Kepatuhan Komdigi / Salam T3</div>
                <p class="m-0 mb-3 mt-1 text-xs text-muted-foreground">Mengatur identitas resmi PT ISP pada nota pelanggan mitra dan header laporan LKO Komdigi.</p>
                <div class="grid gap-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Nomor Izin Penyelenggaraan ISP / NIB (Komdigi)</span>
                        <input type="text" name="isp_license_number" class="form-control" value="<?= htmlspecialchars($settings['isp_license_number'] ?? '') ?>" placeholder="Contoh: JASA-ISP/001/KOMDIGI/2026">
                    </label>
                    <?php
                        $t3_official_on = isset($settings['t3_official_receipt']) ? !empty($settings['t3_official_receipt']) : true;
                        $t3_bank_on = !empty($settings['t3_use_isp_bank']);
                    ?>
                    <label class="flex cursor-pointer items-center gap-2 text-xs font-medium text-foreground">
                        <input type="checkbox" name="t3_official_receipt" value="1" <?= $t3_official_on ? 'checked' : '' ?>>
                        Tampilkan identitas resmi PT ISP pada nota pelanggan mitra (Salam T3)
                    </label>
                    <label class="flex cursor-pointer items-center gap-2 text-xs font-medium text-foreground">
                        <input type="checkbox" name="t3_use_isp_bank" value="1" <?= $t3_bank_on ? 'checked' : '' ?>>
                        Gunakan rekening &amp; QRIS pusat ISP pada nota pelanggan mitra
                    </label>
                </div>
            </div>

            <div class="rounded-md border border-solid border-border bg-background p-4">
                <div class="mb-3 text-sm font-semibold">Foto QRIS pembayaran</div>
                <?php if (!empty($settings['company_qris'])): ?>
                    <div class="mb-3 flex max-h-52 items-center justify-center overflow-hidden rounded-md border border-solid border-border bg-card p-3">
                        <img src="<?= htmlspecialchars($settings['company_qris']) ?>" alt="QRIS" class="max-h-48 max-w-full object-contain">
                    </div>
                <?php endif; ?>
                <input type="file" name="qris_file" class="form-control" accept="image/*">
                <input type="text" name="company_qris" class="form-control mt-2" value="<?= htmlspecialchars($settings['company_qris'] ?? '') ?>" placeholder="Atau tempel URL QRIS di sini">
                <p class="m-0 mt-2 text-xs text-muted-foreground">Unggah foto QRIS perusahaan Anda agar pelanggan bisa membayar dengan memindai.</p>
            </div>
        </div>

        <div class="mt-6 flex justify-end gap-2 border-t border-solid border-border pt-4">
            <button type="submit" class="ui-btn ui-btn-primary w-full sm:w-auto"><i class="fas fa-save"></i> Simpan profil</button>
        </div>
    </form>

    <?php elseif ($active_tab === 'whatsapp'): ?>
    <form method="POST" action="index.php?page=admin_settings&tab=whatsapp" class="ui-card p-5 sm:p-6">
<?= csrf_field() ?>
        <input type="hidden" name="settings_tab" value="whatsapp">
        <div class="grid gap-4">
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Template pesan (belum lunas)</span>
                <textarea name="wa_template" class="form-control" rows="6"><?= htmlspecialchars($settings['wa_template'] ?? '') ?></textarea>
                <span class="mt-1 block text-xs text-muted-foreground">Variabel: {nama}, {id_cust}, {paket}, {bulan}, {tagihan}, {jatuh_tempo}, {rekening}, {tunggakan}, {total_harus}, {link_tagihan}, {perusahaan}</span>
            </label>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Template kuitansi (lunas / sudah bayar)</span>
                <textarea name="wa_template_paid" class="form-control" rows="6" placeholder="Gunakan: {nama}, {tagihan}, {id_cust}, {link_tagihan}"><?= htmlspecialchars($settings['wa_template_paid'] ?? '') ?></textarea>
                <span class="mt-1 block text-xs text-muted-foreground">Variabel: {nama}, {id_cust}, {paket}, {bulan}, {tagihan}, {total_bayar}, {tunggakan}, {sisa_tunggakan}, {status_pembayaran}, {waktu_bayar}, {admin}, {link_tagihan}</span>
            </label>
        </div>

        <div class="mt-6 flex justify-end gap-2 border-t border-solid border-border pt-4">
            <button type="submit" class="ui-btn ui-btn-primary w-full sm:w-auto"><i class="fas fa-save"></i> Simpan template</button>
        </div>
    </form>

    <?php elseif ($active_tab === 'system'): ?>
    <?php
        $auto_cfg = function_exists('auto_invoice_settings')
            ? auto_invoice_settings($db, $tenant_id)
            : [
                'enabled' => isset($settings['auto_invoice_enabled']) ? (int)$settings['auto_invoice_enabled'] : 1,
                'lead_days' => max(0, min(15, (int)($settings['auto_invoice_lead_days'] ?? 3))),
            ];
    ?>
    <div class="ui-card p-5 sm:p-6">
        <div class="grid gap-4">
            <form method="POST" action="index.php?page=admin_settings&tab=system" class="rounded-md border border-solid border-border bg-background p-4">
<?= csrf_field() ?>
                <input type="hidden" name="settings_tab" value="auto_invoice">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div class="text-sm font-semibold">Auto tagihan</div>
                        <p class="m-0 mt-0.5 text-xs text-muted-foreground">Pembuatan tagihan bulanan otomatis sebelum jatuh tempo agar pengingat H-3 sempat terkirim.</p>
                    </div>
                    <a href="index.php?page=admin_auto_invoice" class="ui-btn ui-btn-sm ui-btn-outline shrink-0">Simulasi &amp; riwayat</a>
                </div>
                <div class="mt-3 grid gap-3 sm:grid-cols-[1fr_200px_auto] sm:items-end">
                    <label class="flex cursor-pointer items-center gap-2 text-xs font-medium text-foreground">
                        <input type="checkbox" name="auto_invoice_enabled" value="1" <?= !empty($auto_cfg['enabled']) ? 'checked' : '' ?>>
                        Buat tagihan otomatis saat admin membuka dashboard
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Dibuat (hari sebelum jatuh tempo)</span>
                        <input type="number" name="auto_invoice_lead_days" class="form-control" min="0" max="15" value="<?= (int)$auto_cfg['lead_days'] ?>">
                    </label>
                    <button type="submit" class="ui-btn ui-btn-primary w-full sm:w-auto">Simpan</button>
                </div>
            </form>

            <div class="flex flex-col gap-3 rounded-md border border-solid border-border bg-background p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <div class="text-sm font-semibold">Update aplikasi otomatis</div>
                    <p class="m-0 mt-1 text-xs text-muted-foreground">Fitur terbaru, perbaikan bug, dan optimasi performa langsung dari pusat pembaruan.</p>
                </div>
                <a href="index.php?page=admin_updater" class="ui-btn ui-btn-outline w-full sm:w-auto">Buka pengelola update</a>
            </div>

            <div class="flex flex-col gap-3 rounded-md border border-solid border-border bg-background p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <div class="text-sm font-semibold">Lisensi &amp; informasi versi</div>
                    <p class="m-0 mt-1 text-xs text-muted-foreground">Versi saat ini: <strong class="text-foreground"><?= htmlspecialchars(defined('APP_VERSION') ? 'v' . APP_VERSION : 'v1.5.0-Stable') ?></strong> · Status lisensi: <strong class="text-foreground"><?= htmlspecialchars(LICENSE_ST) ?></strong></p>
                </div>
                <a href="index.php?page=admin_license" class="ui-btn ui-btn-outline w-full sm:w-auto"><i class="fas fa-key"></i> Kelola lisensi</a>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
