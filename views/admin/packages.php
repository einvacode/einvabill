<?php
$action = $_GET['action'] ?? 'list';
$u_id = intval($_SESSION['user_id'] ?? 0);
$u_role = app_scope_role();
$raw_role = $_SESSION['user_role'] ?? 'guest';
$tenant_id = intval($_SESSION['tenant_id'] ?? 1);
$can_delete = ($raw_role !== 'bendahara');

// Pisahkan paket/pelanggan milik ISP pusat dan milik akun POP/mitra agar tidak saling menimpa.
$partner_ids_stmt = $db->prepare("SELECT id FROM users WHERE role = 'partner' AND tenant_id = ?");
$partner_ids_stmt->execute([$tenant_id]);
$partner_ids = array_map('intval', $partner_ids_stmt->fetchAll(PDO::FETCH_COLUMN));
$partner_list = !empty($partner_ids) ? implode(',', $partner_ids) : '0';

$is_partner = ($u_role === 'partner');
$owner_where_sql = $is_partner
    ? "tenant_id = $tenant_id AND created_by = $u_id"
    : "tenant_id = $tenant_id AND (created_by NOT IN ($partner_list) OR created_by = 0 OR created_by IS NULL)";

if ($action === 'add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim((string)($_POST['name'] ?? ''));
    $fee = floatval($_POST['fee'] ?? 0);
    if ($name !== '') {
        $db->prepare("INSERT INTO packages (name, fee, created_by, tenant_id) VALUES (?, ?, ?, ?)")
           ->execute([$name, $fee, $u_id, $tenant_id]);
        header("Location: index.php?page=admin_packages&msg=added");
        exit;
    }
    header("Location: index.php?page=admin_packages");
    exit;
}

if ($action === 'update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = intval($_POST['id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $fee = floatval($_POST['fee'] ?? 0);

    $stmt_old = $db->prepare("SELECT name, created_by, tenant_id FROM packages WHERE id = ? AND tenant_id = ?");
    $stmt_old->execute([$id, $tenant_id]);
    $old_pkg = $stmt_old->fetch();

    $is_owner = false;
    if ($old_pkg) {
        if ($is_partner) {
            $is_owner = (intval($old_pkg['created_by']) === $u_id);
        } elseif ($u_role === 'admin') {
            $is_owner = !in_array(intval($old_pkg['created_by']), $partner_ids, true);
        }
    }

    if ($is_owner && $name !== '') {
        $old_name = $old_pkg['name'];
        $db->prepare("UPDATE packages SET name = ?, fee = ? WHERE id = ? AND tenant_id = ?")
           ->execute([$name, $fee, $id, $tenant_id]);

        // SYNC CUSTOMERS: hanya selaraskan pelanggan dalam cakupan pemilik paket ini.
        if ($is_partner) {
            $db->prepare("UPDATE customers SET package_name = ?, monthly_fee = ? WHERE package_name = ? AND tenant_id = ? AND created_by = ?")
               ->execute([$name, $fee, $old_name, $tenant_id, $u_id]);
        } else {
            $db->prepare("UPDATE customers SET package_name = ?, monthly_fee = ? WHERE package_name = ? AND tenant_id = ? AND (created_by NOT IN ($partner_list) OR created_by = 0 OR created_by IS NULL)")
               ->execute([$name, $fee, $old_name, $tenant_id]);
        }
        header("Location: index.php?page=admin_packages&msg=updated_sync");
        exit;
    }
    header("Location: index.php?page=admin_packages&msg=forbidden");
    exit;
}

if ($action === 'delete') {
    $id = intval($_GET['id'] ?? 0);

    $stmt_chk = $db->prepare("SELECT tenant_id, created_by FROM packages WHERE id = ?");
    $stmt_chk->execute([$id]);
    $check = $stmt_chk->fetch();

    $is_owner = false;
    if ($check && intval($check['tenant_id']) === $tenant_id) {
        if ($is_partner) {
            $is_owner = (intval($check['created_by']) === $u_id);
        } elseif ($u_role === 'admin') {
            $is_owner = !in_array(intval($check['created_by']), $partner_ids, true);
        }
    }

    if ($is_owner) {
        if ($is_partner) {
            $db->prepare("DELETE FROM packages WHERE id = ? AND created_by = ? AND tenant_id = ?")
               ->execute([$id, $u_id, $tenant_id]);
        } else {
            $db->prepare("DELETE FROM packages WHERE id = ? AND tenant_id = ?")
               ->execute([$id, $tenant_id]);
        }
        header("Location: index.php?page=admin_packages&msg=deleted");
        exit;
    }
    header("Location: index.php?page=admin_packages&msg=forbidden");
    exit;
}

if ($action === 'bulk_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $ids = array_values(array_filter(array_map('intval', $_POST['ids'] ?? []), fn($v) => $v > 0));
    if (!empty($ids)) {
        $id_placeholders = implode(',', array_fill(0, count($ids), '?'));
        if ($is_partner) {
            $stmt = $db->prepare("DELETE FROM packages WHERE id IN ($id_placeholders) AND created_by = ? AND tenant_id = ?");
            $stmt->execute(array_merge($ids, [$u_id, $tenant_id]));
        } elseif ($u_role === 'admin') {
            $stmt = $db->prepare("DELETE FROM packages WHERE id IN ($id_placeholders) AND tenant_id = ? AND (created_by NOT IN ($partner_list) OR created_by = 0 OR created_by IS NULL)");
            $stmt->execute(array_merge($ids, [$tenant_id]));
        }

        header("Location: index.php?page=admin_packages&msg=bulk_deleted");
        exit;
    }
    header("Location: index.php?page=admin_packages");
    exit;
}

if ($action === 'sync_all') {
    $packages = $db->query("SELECT name, fee FROM packages WHERE $owner_where_sql")->fetchAll();
    $count = 0;
    foreach ($packages as $p) {
        if ($is_partner) {
            $stmt = $db->prepare("UPDATE customers SET monthly_fee = ? WHERE package_name = ? AND tenant_id = ? AND created_by = ?");
            $stmt->execute([$p['fee'], $p['name'], $tenant_id, $u_id]);
        } else {
            $stmt = $db->prepare("UPDATE customers SET monthly_fee = ? WHERE package_name = ? AND tenant_id = ? AND (created_by NOT IN ($partner_list) OR created_by = 0 OR created_by IS NULL)");
            $stmt->execute([$p['fee'], $p['name'], $tenant_id]);
        }
        $count += $stmt->rowCount();
    }
    header("Location: index.php?page=admin_packages&msg=all_synced&count=$count");
    exit;
}
?>

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'added'): ?>
<div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Tersimpan.</span> Paket baru berhasil ditambahkan.</div>
<?php endif; ?>

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'updated_sync'): ?>
<div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Tersimpan.</span> Paket diperbarui dan tagihan pelanggan terkait disesuaikan otomatis.</div>
<?php endif; ?>

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'all_synced'): ?>
<div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Selesai.</span> Harga <strong><?= intval($_GET['count']) ?></strong> pelanggan diselaraskan dengan paket mereka saat ini.</div>
<?php endif; ?>

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
<div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Terhapus.</span> Paket berhasil dihapus.</div>
<?php endif; ?>

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'bulk_deleted'): ?>
<div class="ui-card mb-5 p-4 text-sm"><span class="font-semibold text-signal">Terhapus.</span> Paket yang dipilih berhasil dihapus.</div>
<?php endif; ?>

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'forbidden'): ?>
<div class="ui-card mb-5 border-danger/40 p-4 text-sm"><span class="font-semibold text-danger">Akses ditolak.</span> Anda hanya dapat mengubah atau menghapus paket milik Anda sendiri.</div>
<?php endif; ?>

<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h2 class="m-0 text-xl font-bold sm:text-2xl"><?= $is_partner ? 'Paket layanan saya' : 'Paket layanan' ?></h2>
        <p class="m-0 mt-1 text-sm text-muted-foreground">
            <?= $is_partner
                ? 'Buat dan atur daftar paket khusus untuk pelanggan POP / mitra Anda.'
                : 'Daftar paket dan biaya bulanan yang dipakai pelanggan.' ?>
        </p>
    </div>
    <div class="flex flex-wrap gap-2">
        <?php if ($can_delete): ?>
            <button id="btnBulkDelete" onclick="submitBulkDelete()" class="ui-btn ui-btn-outline text-danger" style="display:none;"><i class="fas fa-trash"></i> Hapus terpilih (<span id="selectedCount">0</span>)</button>
        <?php endif; ?>
        <a href="index.php?page=admin_packages&action=sync_all" class="ui-btn ui-btn-outline" onclick="return confirm('Sinkronkan SEMUA harga pelanggan <?= $is_partner ? 'Anda ' : '' ?>dengan harga paket terbaru?')" title="Selaraskan semua harga"><i class="fas fa-sync"></i> Sinkronkan harga</a>
        <button onclick="document.getElementById('addPackageModal').style.display='flex'" class="ui-btn ui-btn-primary"><i class="fas fa-plus"></i> Tambah paket</button>
    </div>
</div>

<section class="ui-card overflow-hidden">
    <form id="bulkDeleteForm" action="index.php?page=admin_packages&action=bulk_delete" method="POST">
<?= csrf_field() ?>
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-sm">
            <thead>
                <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                    <?php if ($can_delete): ?>
                        <th class="w-10 px-4 py-2.5 text-center font-semibold"><input type="checkbox" id="checkAll" class="h-4 w-4 cursor-pointer align-middle"></th>
                    <?php endif; ?>
                    <th class="px-3 py-2.5 font-semibold">Nama paket</th>
                    <th class="px-3 py-2.5 font-semibold">Biaya bulanan</th>
                    <th class="px-3 py-2.5 font-semibold">Tanggal dibuat</th>
                    <th class="px-4 py-2.5 text-right font-semibold sm:px-5">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $packages = $db->query("SELECT * FROM packages WHERE $owner_where_sql ORDER BY fee ASC, name ASC")->fetchAll();
                foreach ($packages as $p):
                ?>
                <tr class="border-t border-solid border-border">
                    <?php if ($can_delete): ?>
                        <td class="px-4 py-3 text-center">
                            <input type="checkbox" name="ids[]" value="<?= intval($p['id']) ?>" class="package-checkbox h-4 w-4 cursor-pointer align-middle">
                        </td>
                    <?php endif; ?>
                    <td class="px-3 py-3 font-semibold"><?= htmlspecialchars($p['name']) ?></td>
                    <td class="px-3 py-3 font-semibold tabular-nums">Rp <?= number_format($p['fee'], 0, ',', '.') ?></td>
                    <td class="px-3 py-3 text-xs text-muted-foreground"><?= date('d M Y', strtotime($p['created_at'])) ?></td>
                    <td class="px-4 py-3 text-right sm:px-5">
                        <div class="inline-flex gap-1">
                            <button type="button" onclick='editPackage(<?= intval($p['id']) ?>, <?= htmlspecialchars(json_encode($p['name']), ENT_QUOTES) ?>, <?= floatval($p['fee']) ?>)' class="ui-btn ui-btn-sm ui-btn-outline" title="Edit"><i class="fas fa-edit"></i><span class="hidden sm:inline">Edit</span></button>
                            <?php if ($can_delete): ?>
                                <a data-method="post" href="index.php?page=admin_packages&action=delete&id=<?= intval($p['id']) ?>" onclick="return confirm('Hapus paket ini?')" class="ui-btn ui-btn-sm ui-btn-outline text-danger" title="Hapus"><i class="fas fa-trash"></i><span class="hidden sm:inline">Hapus</span></a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (count($packages) == 0): ?>
                    <tr class="border-t border-solid border-border"><td colspan="<?= $can_delete ? 5 : 4 ?>" class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada paket<?= $is_partner ? ' milik Anda' : '' ?>. Klik "Tambah paket" untuk membuat paket baru.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    </form>
</section>

<!-- Add Package Modal -->
<div id="addPackageModal" class="fixed inset-0 z-[1000] items-center justify-center bg-black/50 p-4" style="display:none;">
    <div class="ui-card w-full max-w-md p-5 sm:p-6">
        <div class="mb-4 flex items-start justify-between gap-4">
            <h3 class="m-0 text-lg font-bold">Tambah paket baru</h3>
            <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('addPackageModal').style.display='none'" aria-label="Tutup"><i class="fas fa-times"></i></button>
        </div>
        <form action="index.php?page=admin_packages&action=add" method="POST">
<?= csrf_field() ?>
            <div class="grid gap-4">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama paket</span>
                    <input type="text" name="name" class="form-control" placeholder="Contoh: 10 Mbps" required>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Biaya bulanan (Rp)</span>
                    <input type="number" name="fee" class="form-control" placeholder="Contoh: 150000" min="0" required>
                </label>
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('addPackageModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary">Simpan paket</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Package Modal -->
<div id="editPackageModal" class="fixed inset-0 z-[1000] items-center justify-center bg-black/50 p-4" style="display:none;">
    <div class="ui-card w-full max-w-md p-5 sm:p-6">
        <div class="mb-4 flex items-start justify-between gap-4">
            <h3 class="m-0 text-lg font-bold">Edit paket</h3>
            <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('editPackageModal').style.display='none'" aria-label="Tutup"><i class="fas fa-times"></i></button>
        </div>
        <form action="index.php?page=admin_packages&action=update" method="POST">
<?= csrf_field() ?>
            <input type="hidden" name="id" id="editPkgId">
            <div class="grid gap-4">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama paket</span>
                    <input type="text" name="name" id="editPkgName" class="form-control" required>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Biaya bulanan (Rp)</span>
                    <input type="number" name="fee" id="editPkgFee" class="form-control" min="0" required>
                </label>
            </div>
            <div class="mt-4 rounded-md border border-solid border-danger/40 bg-danger-soft p-3 text-xs text-danger">
                <strong>Penting:</strong> mengubah paket ini akan otomatis memperbarui biaya bulanan seluruh pelanggan <?= $is_partner ? 'Anda ' : '' ?>yang memakai paket ini.
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('editPackageModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary">Update paket</button>
            </div>
        </form>
    </div>
</div>

<script>
function editPackage(id, name, fee) {
    document.getElementById('editPkgId').value = id;
    document.getElementById('editPkgName').value = name;
    document.getElementById('editPkgFee').value = fee;
    document.getElementById('editPackageModal').style.display = 'flex';
}

const checkAll = document.getElementById('checkAll');
const checkboxes = document.querySelectorAll('.package-checkbox');
const btnBulkDelete = document.getElementById('btnBulkDelete');
const selectedCount = document.getElementById('selectedCount');

checkAll?.addEventListener('change', function() {
    checkboxes.forEach(cb => cb.checked = this.checked);
    updateBulkButton();
});

checkboxes.forEach(cb => {
    cb.addEventListener('change', updateBulkButton);
});

function updateBulkButton() {
    const checkedCount = document.querySelectorAll('.package-checkbox:checked').length;
    if (selectedCount) selectedCount.textContent = checkedCount;
    if (btnBulkDelete) btnBulkDelete.style.display = checkedCount > 0 ? 'inline-flex' : 'none';
}

function submitBulkDelete() {
    if (confirm('Hapus semua paket yang dipilih?')) {
        document.getElementById('bulkDeleteForm').submit();
    }
}
</script>
