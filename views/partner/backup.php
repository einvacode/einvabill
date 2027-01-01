<?php
/**
 * Isolated Per-Partner Backup & Restore Page
 * Accessible by:
 * - partner : always scoped to their own user ID
 * - admin   : manages backup/restore for a specific partner via ?partner_id=<users.id>
 */
$session_role = (string)($_SESSION['user_role'] ?? 'guest');
$session_uid = (int)($_SESSION['user_id'] ?? 0);
$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);

if (!in_array($session_role, ['partner', 'admin'], true)) {
    echo "<div class='ui-card p-10 text-center'>
            <h2 class='m-0 text-xl font-bold'>Akses ditolak</h2>
            <p class='m-0 mt-1 text-sm text-muted-foreground'>Halaman ini hanya untuk akun Mitra dan Admin Utama.</p>
          </div>";
    return;
}

$is_admin_mode = ($session_role === 'admin');
$target_uid = $is_admin_mode ? (int)($_GET['partner_id'] ?? $_POST['partner_id'] ?? 0) : $session_uid;

$st_target = $db->prepare("SELECT id, username, name, customer_id, brand_name FROM users WHERE id = ? AND tenant_id = ? AND role = 'partner' LIMIT 1");
$st_target->execute([$target_uid, $tenant_id]);
$target_partner = $st_target->fetch(PDO::FETCH_ASSOC);

if (!$target_partner) {
    echo "<div class='ui-card p-10 text-center'>
            <h2 class='m-0 text-xl font-bold'>Akun mitra tidak ditemukan</h2>
            <p class='m-0 mt-1 text-sm text-muted-foreground'>Pilih akun mitra yang valid dari Dashboard Mitra untuk mengelola backup &amp; restore.</p>
            <a href='index.php?page=" . ($is_admin_mode ? 'admin_partner_dashboard' : 'partner') . "' class='ui-btn ui-btn-outline mt-4'>&larr; Kembali</a>
          </div>";
    return;
}

$action = (string)($_GET['action'] ?? '');
$base_url = 'index.php?page=partner_backup' . ($is_admin_mode ? '&partner_id=' . $target_uid : '');
$backup_dir = partner_backup_dir($tenant_id, $target_uid);
$pending_file = $backup_dir . '_pending_restore.json';

$pb_redirect = function (string $qs) use ($base_url): void {
    header('Location: ' . $base_url . '&' . $qs);
    exit;
};

// ---------------------------------------------------------------------
// POST Actions (CSRF enforced globally; listed in $post_only_actions)
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== '') {

    // 1. Download fresh JSON backup straight to user's device
    if ($action === 'download') {
        $built = partner_backup_build_payload($db, $tenant_id, $target_uid);
        if (empty($built['ok'])) {
            $pb_redirect('msg=err&err=' . urlencode($built['error'] ?? 'Gagal membuat file backup.'));
        }
        $payload = $built['payload'];
        $slug = partner_backup_slug((string)($target_partner['username'] ?? $target_partner['name'] ?? 'mitra'));
        $filename = 'Backup_Mitra_' . $slug . '_' . date('Y-m-d_His') . '.json';
        $json = (string)json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($json));
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo $json;
        exit;
    }

    // 2. Save snapshot to partner's isolated server backup directory
    if ($action === 'save_local') {
        $res = partner_backup_save_server($db, $tenant_id, $target_uid, 'backup');
        if (!empty($res['ok'])) {
            $pb_redirect('msg=saved&file=' . urlencode($res['filename']));
        }
        $pb_redirect('msg=err&err=' . urlencode($res['error'] ?? 'Gagal menyimpan backup.'));
    }

    // 3. Step 1 of upload restore: validate JSON & checksum, store pending preview
    if ($action === 'restore_preview') {
        if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
            $pb_redirect('msg=err&err=' . urlencode('Pilih file backup .json yang valid terlebih dahulu.'));
        }
        if ((int)$_FILES['backup_file']['size'] > 25 * 1024 * 1024) {
            $pb_redirect('msg=err&err=' . urlencode('Ukuran file melebihi batas maksimal 25 MB.'));
        }
        $raw = (string)@file_get_contents($_FILES['backup_file']['tmp_name']);
        $val = partner_backup_validate_json($raw);
        if (empty($val['ok'])) {
            $pb_redirect('msg=err&err=' . urlencode($val['error'] ?? 'File backup tidak valid.'));
        }
        if (@file_put_contents($pending_file, (string)json_encode($val['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            $pb_redirect('msg=err&err=' . urlencode('Gagal menyiapkan pratinjau restore.'));
        }
        $pb_redirect('preview=1');
    }

    // 4. Step 2 of upload restore: confirm & execute restore with automatic pre_restore snapshot
    if ($action === 'restore_confirm') {
        if (!is_file($pending_file)) {
            $pb_redirect('msg=err&err=' . urlencode('Sesi pratinjau restore tidak ditemukan atau sudah kedaluwarsa. Silakan unggah ulang file backup.'));
        }
        $raw = (string)@file_get_contents($pending_file);
        $val = partner_backup_validate_json($raw);
        if (empty($val['ok'])) {
            @unlink($pending_file);
            $pb_redirect('msg=err&err=' . urlencode($val['error'] ?? 'File pratinjau rusak.'));
        }
        $restore_profile = !empty($_POST['restore_profile']);
        $res = partner_backup_restore($db, $tenant_id, $target_uid, $val['payload'], $restore_profile);
        @unlink($pending_file);
        if (!empty($res['ok'])) {
            $r = $res['restored'];
            $pb_redirect('msg=restored&c=' . $r['customers'] . '&i=' . $r['invoices'] . '&p=' . $r['payments'] . '&pkg=' . $r['packages'] . '&e=' . $r['expenses']);
        }
        $pb_redirect('msg=err&err=' . urlencode($res['error'] ?? 'Gagal memulihkan data.'));
    }

    // 5. Cancel upload preview
    if ($action === 'restore_cancel') {
        if (is_file($pending_file)) @unlink($pending_file);
        $pb_redirect('msg=cancelled');
    }

    // 6. Restore directly from a saved server snapshot
    if ($action === 'restore_local') {
        $file = basename((string)($_POST['file'] ?? $_GET['file'] ?? ''));
        $path = $backup_dir . $file;
        if ($file === '' || strpos($file, '_') === 0 || !is_file($path)) {
            $pb_redirect('msg=err&err=' . urlencode('File cadangan server tidak ditemukan.'));
        }
        $raw = (string)@file_get_contents($path);
        $val = partner_backup_validate_json($raw);
        if (empty($val['ok'])) {
            $pb_redirect('msg=err&err=' . urlencode($val['error'] ?? 'File cadangan tidak valid.'));
        }
        $res = partner_backup_restore($db, $tenant_id, $target_uid, $val['payload'], true);
        if (!empty($res['ok'])) {
            $r = $res['restored'];
            $pb_redirect('msg=restored&c=' . $r['customers'] . '&i=' . $r['invoices'] . '&p=' . $r['payments'] . '&pkg=' . $r['packages'] . '&e=' . $r['expenses']);
        }
        $pb_redirect('msg=err&err=' . urlencode($res['error'] ?? 'Gagal memulihkan cadangan server.'));
    }

    // 7. Download a saved server snapshot
    if ($action === 'download_local') {
        $file = basename((string)($_POST['file'] ?? $_GET['file'] ?? ''));
        $path = $backup_dir . $file;
        if ($file === '' || strpos($file, '_') === 0 || !is_file($path)) {
            $pb_redirect('msg=err&err=' . urlencode('File cadangan server tidak ditemukan.'));
        }
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store, no-cache, must-revalidate');
        readfile($path);
        exit;
    }

    // 8. Delete a saved server snapshot
    if ($action === 'delete_local') {
        $file = basename((string)($_POST['file'] ?? $_GET['file'] ?? ''));
        $path = $backup_dir . $file;
        if ($file !== '' && strpos($file, '_') !== 0 && is_file($path)) {
            @unlink($path);
        }
        $pb_redirect('msg=deleted');
    }
}

// ---------------------------------------------------------------------
// View Data
// ---------------------------------------------------------------------
$stats = partner_backup_stats($db, $tenant_id, $target_uid);
$server_backups = partner_backup_list_server($tenant_id, $target_uid);
$msg = (string)($_GET['msg'] ?? '');
$show_preview = (!empty($_GET['preview']) && is_file($pending_file));
$preview_payload = null;
if ($show_preview) {
    $pv = partner_backup_validate_json((string)@file_get_contents($pending_file));
    if (!empty($pv['ok'])) {
        $preview_payload = $pv['payload'];
    } else {
        @unlink($pending_file);
        $show_preview = false;
    }
}

$pb_rp = fn($n): string => 'Rp ' . number_format((float)$n, 0, ',', '.');
$pb_size = function (int $bytes): string {
    if ($bytes >= 1048576) return round($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return round($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
};
?>

<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <?php if ($is_admin_mode): ?>
            <a href="index.php?page=admin_partner_dashboard&action=detail&id=<?= $target_uid ?>" class="ui-btn ui-btn-sm ui-btn-outline mb-3"><i class="fas fa-arrow-left"></i> Kembali ke detail mitra</a>
        <?php endif; ?>
        <h2 class="m-0 text-xl font-bold sm:text-2xl">Backup &amp; restore data mitra</h2>
        <p class="m-0 mt-1 text-sm text-muted-foreground">
            Cadangkan seluruh pelanggan, paket, tagihan, riwayat pembayaran, dan pengeluaran
            <?= $is_admin_mode ? 'milik mitra <strong class="text-foreground">' . htmlspecialchars($target_partner['name']) . '</strong> (' . htmlspecialchars($target_partner['username']) . ')' : 'milik akun Anda' ?>
            agar aman saat aplikasi utama di-reset.
        </p>
    </div>
</div>

<?php if ($is_admin_mode): ?>
    <div class="ui-card mb-5 border-primary/30 bg-primary-soft/40 p-3.5 text-sm">
        <strong class="text-primary">Mode Admin:</strong> File backup &amp; proses restore di halaman ini terisolasi hanya untuk akun mitra <strong><?= htmlspecialchars($target_partner['name']) ?></strong> (<code><?= htmlspecialchars($target_partner['username']) ?></code>). Data ISP utama dan mitra lain tidak akan tersentuh.
    </div>
<?php endif; ?>

<?php if ($msg === 'saved'): ?>
    <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Tersimpan.</span> Cadangan berhasil disimpan di server sebagai <strong><?= htmlspecialchars((string)($_GET['file'] ?? '')) ?></strong>.</div>
<?php elseif ($msg === 'restored'): ?>
    <div class="ui-card mb-5 p-4 text-sm">
        <span class="font-semibold text-signal">Restore berhasil.</span>
        Dipulihkan: <strong><?= (int)($_GET['c'] ?? 0) ?></strong> pelanggan,
        <strong><?= (int)($_GET['i'] ?? 0) ?></strong> tagihan,
        <strong><?= (int)($_GET['p'] ?? 0) ?></strong> riwayat pembayaran,
        <strong><?= (int)($_GET['pkg'] ?? 0) ?></strong> paket, dan
        <strong><?= (int)($_GET['e'] ?? 0) ?></strong> pengeluaran.
        Data sebelumnya otomatis dicadangkan sebagai pengaman (<code>pre_restore_*</code>).
    </div>
<?php elseif ($msg === 'deleted'): ?>
    <div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold">Terhapus.</span> File cadangan di server telah dihapus.</div>
<?php elseif ($msg === 'cancelled'): ?>
    <div class="ui-card mb-5 p-4 text-sm text-muted-foreground">Pratinjau restore dibatalkan. Tidak ada data yang diubah.</div>
<?php elseif ($msg === 'err'): ?>
    <div class="ui-card mb-5 border-danger/40 p-4 text-sm"><span class="font-semibold text-danger">Gagal.</span> <?= htmlspecialchars((string)($_GET['err'] ?? 'Terjadi kesalahan.')) ?></div>
<?php endif; ?>

<?php if ($show_preview && $preview_payload):
    $orig_partner = $preview_payload['partner'] ?? [];
    $pc = $preview_payload['counts'] ?? [];
    $orig_user = (string)($orig_partner['username'] ?? '');
    $is_diff_partner = ($orig_user !== '' && $orig_user !== (string)$target_partner['username']);
?>
<section class="ui-card mb-5 border-primary/50 p-5">
    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-solid border-border pb-3">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="m-0 text-base font-bold">Pratinjau &amp; konfirmasi restore</h3>
                <span class="ui-badge ui-badge-success"><i class="fas fa-check-circle"></i> Terverifikasi SHA-256</span>
            </div>
            <p class="m-0 mt-1 text-xs text-muted-foreground">
                Asal backup: <strong class="text-foreground"><?= htmlspecialchars((string)($orig_partner['name'] ?? '-')) ?></strong>
                (<code><?= htmlspecialchars($orig_user ?: '-') ?></code>)
                &middot; Tanggal ekspor: <strong class="text-foreground"><?= htmlspecialchars(!empty($preview_payload['exported_at']) ? date('d M Y H:i:s', strtotime($preview_payload['exported_at'])) : '-') ?></strong>
            </p>
        </div>
    </div>

    <?php if ($is_diff_partner): ?>
        <div class="mt-3 rounded-lg border border-solid border-accent/50 bg-accent-soft/50 p-3 text-xs text-accent-ink">
            <strong>Perhatian:</strong> Backup ini berasal dari akun <code><?= htmlspecialchars($orig_user) ?></code>, sedangkan tujuan restore adalah akun <code><?= htmlspecialchars((string)$target_partner['username']) ?></code>. Pastikan memang ingin memulihkan ke akun ini.
        </div>
    <?php endif; ?>

    <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5 text-xs">
            <div class="text-muted-foreground">Pelanggan</div>
            <div class="mt-0.5 text-lg font-extrabold tabular-nums"><?= (int)($pc['customers'] ?? 0) ?></div>
        </div>
        <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5 text-xs">
            <div class="text-muted-foreground">Paket</div>
            <div class="mt-0.5 text-lg font-extrabold tabular-nums"><?= (int)($pc['packages'] ?? 0) ?></div>
        </div>
        <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5 text-xs">
            <div class="text-muted-foreground">Tagihan</div>
            <div class="mt-0.5 text-lg font-extrabold tabular-nums"><?= (int)($pc['invoices'] ?? 0) ?></div>
        </div>
        <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5 text-xs">
            <div class="text-muted-foreground">Item Tagihan</div>
            <div class="mt-0.5 text-lg font-extrabold tabular-nums"><?= (int)($pc['invoice_items'] ?? 0) ?></div>
        </div>
        <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5 text-xs">
            <div class="text-muted-foreground">Pembayaran</div>
            <div class="mt-0.5 text-lg font-extrabold tabular-nums"><?= (int)($pc['payments'] ?? 0) ?></div>
            <div class="text-[10px] text-muted-foreground"><?= $pb_rp($pc['payments_total'] ?? 0) ?></div>
        </div>
        <div class="rounded-lg border border-solid border-border bg-muted/30 p-2.5 text-xs">
            <div class="text-muted-foreground">Pengeluaran</div>
            <div class="mt-0.5 text-lg font-extrabold tabular-nums"><?= (int)($pc['expenses'] ?? 0) ?></div>
            <div class="text-[10px] text-muted-foreground"><?= $pb_rp($pc['expenses_total'] ?? 0) ?></div>
        </div>
    </div>

    <form action="<?= htmlspecialchars($base_url . '&action=restore_confirm') ?>" method="POST" class="mt-4" onsubmit="return confirm('Lanjutkan pemulihan?\n\nData mitra saat ini akan diganti dengan isi file backup.\nSistem akan membuat cadangan otomatis (pre_restore) terlebih dahulu.');">
        <?= csrf_field() ?>
        <?php if ($is_admin_mode): ?><input type="hidden" name="partner_id" value="<?= $target_uid ?>"><?php endif; ?>
        <label class="mb-3 flex items-center gap-2 text-xs text-muted-foreground">
            <input type="checkbox" name="restore_profile" value="1" checked class="h-4 w-4 accent-primary">
            <span>Pulihkan juga profil bisnis, nomor rekening, dan template WhatsApp mitra.</span>
        </label>
        <p class="m-0 mb-3 text-xs text-muted-foreground">
            Sistem akan otomatis mencadangkan kondisi data saat ini (<code>pre_restore_*.json</code>) sebelum memulihkan. Tanggal bayar historis &amp; nominal pembayaran akan dipertahankan persis seperti saat backup.
        </p>
        <div class="flex flex-wrap gap-2">
            <button type="submit" class="ui-btn ui-btn-primary"><i class="fas fa-undo"></i> Ya, Pulihkan Semua Data &amp; Riwayat</button>
            <button type="submit" formaction="<?= htmlspecialchars($base_url . '&action=restore_cancel') ?>" class="ui-btn ui-btn-outline" onclick="return true;">Batalkan</button>
        </div>
    </form>
</section>
<?php endif; ?>

<!-- Ringkasan Data Saat Ini -->
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Pelanggan aktif</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= number_format($stats['customers']) ?></div>
        <div class="text-xs text-muted-foreground"><?= number_format($stats['packages']) ?> paket layanan</div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Total tagihan</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= number_format($stats['invoices']) ?></div>
        <div class="text-xs text-muted-foreground"><?= number_format($stats['invoices_paid']) ?> lunas &middot; <?= number_format($stats['invoices_unpaid']) ?> belum</div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Riwayat pembayaran</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= number_format($stats['payments']) ?></div>
        <div class="text-xs text-muted-foreground"><?= $pb_rp($stats['payments_total']) ?></div>
    </div>
    <div class="ui-card p-4">
        <div class="text-xs font-medium text-muted-foreground">Pengeluaran tercatat</div>
        <div class="mt-1 text-2xl font-extrabold tabular-nums"><?= number_format($stats['expenses']) ?></div>
        <div class="text-xs text-muted-foreground"><?= $pb_rp($stats['expenses_total']) ?></div>
    </div>
</div>

<!-- Backup & Restore Actions -->
<div class="mb-5 grid grid-cols-1 gap-4 md:grid-cols-2">
    <!-- Backup Card -->
    <section class="ui-card p-5">
        <h3 class="m-0 text-[15px] font-bold">Backup data lengkap mitra</h3>
        <p class="m-0 mt-1 mb-3 text-sm text-muted-foreground">Simpan satu file cadangan <code>.json</code> yang terverifikasi SHA-256 sebelum reset aplikasi.</p>
        <ul class="m-0 mb-4 grid grid-cols-1 gap-1 pl-4 text-xs text-muted-foreground sm:grid-cols-2">
            <li>Data &amp; kode pelanggan</li>
            <li>Paket layanan mitra</li>
            <li>Tagihan &amp; rincian item</li>
            <li>Riwayat &amp; tanggal bayar</li>
            <li>Catatan pengeluaran</li>
            <li>Profil bisnis &amp; template WA</li>
        </ul>
        <div class="flex flex-col gap-2">
            <form action="<?= htmlspecialchars($base_url . '&action=download') ?>" method="POST">
                <?= csrf_field() ?>
                <?php if ($is_admin_mode): ?><input type="hidden" name="partner_id" value="<?= $target_uid ?>"><?php endif; ?>
                <button type="submit" class="ui-btn ui-btn-primary w-full"><i class="fas fa-download"></i> Download backup (.json)</button>
            </form>
            <form action="<?= htmlspecialchars($base_url . '&action=save_local') ?>" method="POST" onsubmit="return confirm('Simpan salinan backup mitra ke folder server?');">
                <?= csrf_field() ?>
                <?php if ($is_admin_mode): ?><input type="hidden" name="partner_id" value="<?= $target_uid ?>"><?php endif; ?>
                <button type="submit" class="ui-btn ui-btn-outline w-full"><i class="fas fa-server"></i> Simpan cadangan di server</button>
            </form>
        </div>
        <p class="m-0 mt-3 text-[11px] text-muted-foreground">Saran: simpan juga file hasil download di HP/komputer agar tetap aman meski database server di-reset.</p>
    </section>

    <!-- Restore Upload Card -->
    <section class="ui-card p-5">
        <h3 class="m-0 text-[15px] font-bold">Restore dari file backup</h3>
        <p class="m-0 mt-1 mb-4 text-sm text-muted-foreground">Unggah file <code>.json</code> backup mitra. Sistem akan memeriksa integritas file dan menampilkan pratinjau sebelum memulihkan data.</p>
        <form action="<?= htmlspecialchars($base_url . '&action=restore_preview') ?>" method="POST" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <?php if ($is_admin_mode): ?><input type="hidden" name="partner_id" value="<?= $target_uid ?>"><?php endif; ?>
            <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">File backup mitra (.json, maks. 25 MB)</span>
                <input type="file" name="backup_file" accept=".json,application/json" required class="form-control">
            </label>
            <button type="submit" class="ui-btn ui-btn-outline mt-3 w-full"><i class="fas fa-check-circle"></i> Periksa &amp; pratinjau file backup</button>
        </form>
        <p class="m-0 mt-3 text-[11px] text-muted-foreground">Restore hanya mengganti data milik akun mitra ini dengan pemetaan ID otomatis (aman dari bentrok data ISP atau mitra lain).</p>
    </section>
</div>

<!-- Riwayat Cadangan di Server -->
<section class="ui-card overflow-hidden">
    <div class="flex items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
        <div>
            <h3 class="m-0 text-[15px] font-bold">Riwayat cadangan di server</h3>
            <p class="m-0 text-xs text-muted-foreground"><?= count($server_backups) ?> file tersimpan di folder terisolasi mitra</p>
        </div>
    </div>

    <?php if (!empty($server_backups)): ?>
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-sm">
            <thead>
                <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                    <th class="px-4 py-2.5 sm:px-5">Nama file</th>
                    <th class="px-3 py-2.5">Isi ringkas</th>
                    <th class="px-3 py-2.5">Ukuran</th>
                    <th class="px-3 py-2.5">Tanggal</th>
                    <th class="px-4 py-2.5 text-right sm:px-5">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($server_backups as $b):
                    $bc = $b['counts'] ?? null;
                ?>
                <tr class="border-t border-solid border-border">
                    <td class="px-4 py-3 sm:px-5">
                        <span class="font-semibold break-all"><?= htmlspecialchars($b['name']) ?></span>
                        <?php if ($b['is_auto']): ?>
                            <span class="ui-badge ui-badge-muted ml-1">Otomatis</span>
                        <?php endif; ?>
                    </td>
                    <td class="px-3 py-3 text-xs text-muted-foreground whitespace-nowrap">
                        <?php if (is_array($bc)): ?>
                            <?= (int)($bc['customers'] ?? 0) ?> pel. &middot; <?= (int)($bc['invoices'] ?? 0) ?> tag. &middot; <?= (int)($bc['payments'] ?? 0) ?> bayar
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                    <td class="px-3 py-3 tabular-nums whitespace-nowrap"><?= $pb_size((int)$b['size']) ?></td>
                    <td class="px-3 py-3 text-xs text-muted-foreground whitespace-nowrap"><?= htmlspecialchars($b['date']) ?></td>
                    <td class="px-4 py-3 text-right sm:px-5 whitespace-nowrap">
                        <div class="inline-flex gap-1">
                            <form action="<?= htmlspecialchars($base_url . '&action=download_local') ?>" method="POST" class="inline">
                                <?= csrf_field() ?>
                                <?php if ($is_admin_mode): ?><input type="hidden" name="partner_id" value="<?= $target_uid ?>"><?php endif; ?>
                                <input type="hidden" name="file" value="<?= htmlspecialchars($b['name']) ?>">
                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline" title="Unduh"><i class="fas fa-download"></i><span class="hidden sm:inline">Unduh</span></button>
                            </form>
                            <form action="<?= htmlspecialchars($base_url . '&action=restore_local') ?>" method="POST" class="inline" onsubmit="return confirm('Pulihkan data mitra dari cadangan ini?\n\n<?= htmlspecialchars($b['name']) ?>\n\nData saat ini akan dicadangkan otomatis terlebih dahulu.');">
                                <?= csrf_field() ?>
                                <?php if ($is_admin_mode): ?><input type="hidden" name="partner_id" value="<?= $target_uid ?>"><?php endif; ?>
                                <input type="hidden" name="file" value="<?= htmlspecialchars($b['name']) ?>">
                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline"><i class="fas fa-undo"></i><span class="hidden sm:inline">Pulihkan</span></button>
                            </form>
                            <form action="<?= htmlspecialchars($base_url . '&action=delete_local') ?>" method="POST" class="inline" onsubmit="return confirm('Hapus file cadangan ini secara permanen?');">
                                <?= csrf_field() ?>
                                <?php if ($is_admin_mode): ?><input type="hidden" name="partner_id" value="<?= $target_uid ?>"><?php endif; ?>
                                <input type="hidden" name="file" value="<?= htmlspecialchars($b['name']) ?>">
                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i><span class="hidden sm:inline">Hapus</span></button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="px-5 py-10 text-center text-sm text-muted-foreground">
        <div>Belum ada cadangan mitra tersimpan di server.</div>
        <div class="mt-1 text-xs">Klik "Simpan cadangan di server" atau "Download backup (.json)" untuk membuat cadangan pertama.</div>
    </div>
    <?php endif; ?>
</section>
