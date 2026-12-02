<?php
require_once __DIR__ . '/../../app/mikrotik_client.php';

$action = $_GET['action'] ?? 'list';
$u_id = intval($_SESSION['user_id'] ?? 0);
$u_role = $_SESSION['user_role'] ?? 'admin';
$tenant_id = intval($_SESSION['tenant_id'] ?? 1);

if ($action === 'save_router' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = !empty($_POST['id']) ? intval($_POST['id']) : null;
    $name = trim((string)($_POST['name'] ?? ''));
    $host = trim((string)($_POST['host'] ?? ''));
    $api_type = trim((string)($_POST['api_type'] ?? 'api'));
    if (!in_array($api_type, ['api', 'rest_http', 'rest_https'], true)) {
        $api_type = 'api';
    }
    $default_port = $api_type === 'rest_https' ? 443 : ($api_type === 'rest_http' ? 80 : 8728);
    $port = intval($_POST['port'] ?? 0) ?: $default_port;
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $verify_ssl = ($api_type === 'rest_https' && !empty($_POST['verify_ssl'])) ? 1 : 0;

    if ($id) {
        $stmt_chk = $db->prepare("SELECT tenant_id, password FROM routers WHERE id = ?");
        $stmt_chk->execute([$id]);
        $existing = $stmt_chk->fetch();
        $is_owner = ($u_role === 'admin' && $existing && intval($existing['tenant_id']) === $tenant_id);
        if ($is_owner) {
            // Keep existing password if left blank during edit
            $final_pass = ($password !== '') ? $password : (string)$existing['password'];
            $db->prepare("UPDATE routers SET name=?, host=?, port=?, username=?, password=?, api_type=?, verify_ssl=? WHERE id=? AND tenant_id=?")
               ->execute([$name, $host, $port, $username, $final_pass, $api_type, $verify_ssl, $id, $tenant_id]);
        }
    } else {
        $db->prepare("INSERT INTO routers (name, host, port, username, password, api_type, verify_ssl, created_by, tenant_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$name, $host, $port, $username, $password, $api_type, $verify_ssl, $u_id, $tenant_id]);
    }
    header("Location: index.php?page=admin_router");
    exit;
}

if ($action === 'delete_router') {
    $id = intval($_GET['id'] ?? 0);
    $stmt_chk = $db->prepare("SELECT tenant_id FROM routers WHERE id = ?");
    $stmt_chk->execute([$id]);
    $check = $stmt_chk->fetchColumn();
    $is_owner = ($u_role === 'admin' && intval($check) === $tenant_id);
    if ($is_owner) {
        $db->prepare("DELETE FROM routers WHERE id = ? AND tenant_id = ?")->execute([$id, $tenant_id]);
    }
    header("Location: index.php?page=admin_router");
    exit;
}

// Helper formatting inside view
if (!function_exists('formatBytes')) {
    function formatBytes($bytes, $precision = 2) {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max((float)$bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}

$api_type_badge = function (?string $t): array {
    switch ($t) {
        case 'rest_https': return ['REST HTTPS', 'ui-badge-signal'];
        case 'rest_http':  return ['REST HTTP', 'ui-badge-accent'];
        default:           return ['Native API', 'ui-badge-muted'];
    }
};
?>

<?php if ($action === 'list'): ?>
<?php
    try {
        $stmt_rt = $db->prepare("SELECT * FROM routers WHERE tenant_id = ? ORDER BY id DESC");
        $stmt_rt->execute([$tenant_id]);
        $routers = $stmt_rt->fetchAll();
    } catch (Exception $e) {
        $routers = [];
    }
?>
<div class="mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h2 class="m-0 text-xl font-bold sm:text-2xl">Manajemen router</h2>
        <p class="m-0 mt-1 text-sm text-muted-foreground">Mendukung RouterOS v7+ REST API (HTTP/HTTPS) dan Native API (port 8728).</p>
    </div>
    <button type="button" class="ui-btn ui-btn-primary w-full sm:w-auto" onclick="openAddRouterModal()"><i class="fas fa-plus"></i> Tambah router</button>
</div>

<section class="ui-card overflow-hidden">
    <div class="table-container overflow-x-auto">
        <table class="w-full border-collapse text-sm">
            <thead>
                <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                    <th class="px-4 py-2.5 font-semibold">Label perangkat</th>
                    <th class="px-4 py-2.5 font-semibold">Tipe koneksi</th>
                    <th class="px-4 py-2.5 font-semibold">IP / host</th>
                    <th class="px-4 py-2.5 font-semibold">Status API</th>
                    <th class="px-4 py-2.5 text-right font-semibold">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($routers as $rt):
                    [$type_lbl, $type_cls] = $api_type_badge($rt['api_type'] ?? 'api');
                    $rt_safe = [
                        'id' => intval($rt['id']),
                        'name' => $rt['name'],
                        'host' => $rt['host'],
                        'port' => intval($rt['port']),
                        'username' => $rt['username'],
                        'api_type' => $rt['api_type'] ?? 'api',
                        'verify_ssl' => intval($rt['verify_ssl'] ?? 0),
                    ];
                ?>
                <tr class="border-t border-solid border-border">
                    <td class="px-4 py-3 font-semibold"><?= htmlspecialchars($rt['name']) ?></td>
                    <td class="px-4 py-3"><span class="ui-badge <?= $type_cls ?>"><?= $type_lbl ?></span></td>
                    <td class="px-4 py-3 font-mono text-xs"><?= htmlspecialchars($rt['host']) ?>:<?= intval($rt['port']) ?></td>
                    <td class="px-4 py-3">
                        <div class="router-status" data-router-id="<?= intval($rt['id']) ?>">
                            <i class="fas fa-spinner fa-spin text-muted-foreground"></i>
                        </div>
                    </td>
                    <td class="px-4 py-3 text-right">
                        <div class="inline-flex flex-wrap justify-end gap-1">
                            <a href="index.php?page=admin_router&action=view&id=<?= intval($rt['id']) ?>" class="ui-btn ui-btn-sm ui-btn-primary">Dashboard</a>
                            <button type="button" onclick='editRouter(<?= htmlspecialchars(json_encode($rt_safe), ENT_QUOTES) ?>)' class="ui-btn ui-btn-sm ui-btn-outline">Edit</button>
                            <a data-method="post" href="index.php?page=admin_router&action=delete_router&id=<?= intval($rt['id']) ?>" class="ui-btn ui-btn-sm ui-btn-outline text-danger" onclick="return confirm('Hapus router ini permanen?')">Hapus</a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (count($routers) == 0): ?>
                    <tr class="border-t border-solid border-border"><td colspan="5" class="px-5 py-10 text-center text-sm text-muted-foreground">Belum ada perangkat router yang dimasukkan. Klik "Tambah router" untuk menghubungkan MikroTik via REST API atau Native API.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- Modal Router -->
<div id="addRouterModal" class="fixed inset-0 z-[9999] items-center justify-center bg-black/50 p-4" style="display:none;">
    <div class="ui-card w-full max-w-md p-5 sm:p-6">
        <div class="mb-4 flex items-start justify-between gap-4">
            <h3 id="modalTitle" class="m-0 text-lg font-bold">Tambah router baru</h3>
            <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('addRouterModal').style.display='none'" aria-label="Tutup">✕</button>
        </div>
        <form action="index.php?page=admin_router&action=save_router" method="POST">
<?= csrf_field() ?>
            <input type="hidden" name="id" id="rt_id">
            <div class="grid gap-4">
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Nama label (misal: Mikrotik Pusat Server)</span>
                    <input type="text" name="name" id="rt_name" class="form-control" required>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Tipe koneksi API</span>
                    <select name="api_type" id="rt_api_type" class="form-control" onchange="onRouterApiTypeChange()">
                        <option value="rest_https">REST API — HTTPS (RouterOS v7+, port 443)</option>
                        <option value="rest_http">REST API — HTTP (RouterOS v7+, port 80)</option>
                        <option value="api">Native API — TCP (RouterOS v6/v7, port 8728)</option>
                    </select>
                </label>
                <div class="grid gap-3 sm:grid-cols-[2fr_1fr]">
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Alamat IP / host</span>
                        <input type="text" name="host" id="rt_host" class="form-control" placeholder="192.168.88.1" required>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-muted-foreground">Port</span>
                        <input type="number" name="port" id="rt_port" class="form-control" value="443" required>
                    </label>
                </div>
                <label id="rt_ssl_wrap" class="inline-flex cursor-pointer items-center gap-2 text-xs text-muted-foreground">
                    <input type="checkbox" name="verify_ssl" id="rt_verify_ssl" value="1">
                    <span>Verifikasi sertifikat SSL (matikan untuk sertifikat self-signed MikroTik)</span>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Username router</span>
                    <input type="text" name="username" id="rt_user" class="form-control" required>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-medium text-muted-foreground">Password router</span>
                    <input type="password" name="password" id="rt_pass" class="form-control" placeholder="Masukkan password">
                </label>
                <div id="rt_rest_hint" class="rounded-md bg-muted p-3 text-xs leading-relaxed text-muted-foreground">
                    <strong>REST API (ROS v7.1+):</strong> Pastikan service <code class="font-mono">www-ssl</code> atau <code class="font-mono">www</code> aktif di menu <em>IP → Services</em> dan user memiliki izin grup <code class="font-mono">rest</code> / <code class="font-mono">api</code>.
                </div>
            </div>
            <div class="form-actions-row mt-6 flex justify-end gap-2">
                <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('addRouterModal').style.display='none'">Batal</button>
                <button type="submit" class="ui-btn ui-btn-primary">Simpan router</button>
            </div>
        </form>
    </div>
</div>

<script>
const DEFAULT_ROUTER_PORTS = { rest_https: 443, rest_http: 80, api: 8728 };

function onRouterApiTypeChange(forcePort = false) {
    const type = document.getElementById('rt_api_type').value;
    const portEl = document.getElementById('rt_port');
    const cur = parseInt(portEl.value, 10);
    if (forcePort || !cur || [80, 443, 8728, 8729].includes(cur)) {
        portEl.value = DEFAULT_ROUTER_PORTS[type] || 8728;
    }
    document.getElementById('rt_ssl_wrap').style.display = (type === 'rest_https') ? 'inline-flex' : 'none';
    document.getElementById('rt_rest_hint').style.display = (type === 'api') ? 'none' : 'block';
}

function openAddRouterModal() {
    document.getElementById('rt_id').value = '';
    document.getElementById('rt_name').value = '';
    document.getElementById('rt_host').value = '';
    document.getElementById('rt_api_type').value = 'rest_https';
    document.getElementById('rt_port').value = 443;
    document.getElementById('rt_verify_ssl').checked = false;
    document.getElementById('rt_user').value = '';
    document.getElementById('rt_pass').value = '';
    document.getElementById('rt_pass').placeholder = 'Masukkan password';
    document.getElementById('modalTitle').innerText = 'Tambah router baru';
    onRouterApiTypeChange(true);
    document.getElementById('addRouterModal').style.display = 'flex';
}

function editRouter(rt) {
    document.getElementById('rt_id').value = rt.id;
    document.getElementById('rt_name').value = rt.name || '';
    document.getElementById('rt_host').value = rt.host || '';
    document.getElementById('rt_api_type').value = rt.api_type || 'api';
    document.getElementById('rt_port').value = rt.port || DEFAULT_ROUTER_PORTS[rt.api_type || 'api'];
    document.getElementById('rt_verify_ssl').checked = !!parseInt(rt.verify_ssl || 0, 10);
    document.getElementById('rt_user').value = rt.username || '';
    document.getElementById('rt_pass').value = '';
    document.getElementById('rt_pass').placeholder = 'Kosongkan jika password tidak diubah';
    document.getElementById('modalTitle').innerText = 'Edit Router';
    onRouterApiTypeChange(false);
    document.getElementById('addRouterModal').style.display = 'flex';
}

document.addEventListener('DOMContentLoaded', function() {
    const statusEls = document.querySelectorAll('.router-status[data-router-id]');
    const ids = [...new Set(Array.from(statusEls).map(el => parseInt(el.getAttribute('data-router-id'), 10)).filter(id => id > 0))];
    if (ids.length === 0) return;
    ids.forEach(id => {
        fetch(`index.php?page=router_data&router_id=${id}&action=status`)
            .then(res => res.json())
            .then(data => {
                statusEls.forEach(el => {
                    if (parseInt(el.getAttribute('data-router-id'), 10) !== id) return;
                    if (data && data.connected) {
                        const ver = data.version ? ` <span class="text-[11px] text-muted-foreground">v${String(data.version).replace(/</g, '&lt;')}</span>` : '';
                        el.innerHTML = '<span class="ui-badge ui-badge-signal">Connected</span>' + ver;
                    } else {
                        const err = (data && data.error) ? String(data.error).replace(/"/g, '&quot;') : 'Tidak dapat terhubung';
                        el.innerHTML = `<span class="ui-badge ui-badge-danger" title="${err}">Disconnected</span>`;
                    }
                });
            })
            .catch(() => {
                statusEls.forEach(el => {
                    if (parseInt(el.getAttribute('data-router-id'), 10) !== id) return;
                    el.innerHTML = '<span class="ui-badge ui-badge-danger">Disconnected</span>';
                });
            });
    });
});
</script>
<?php endif; ?>

<?php if ($action === 'view'): ?>
<?php
    $id = intval($_GET['id'] ?? 0);
    $stmt_rt = $db->prepare("SELECT * FROM routers WHERE id = ? AND tenant_id = ?");
    $stmt_rt->execute([$id, $tenant_id]);
    $router = $stmt_rt->fetch();

    if (!$router) {
        header("Location: index.php?page=admin_router");
        exit;
    }

    [$type_lbl, $type_cls] = $api_type_badge($router['api_type'] ?? 'api');

    $connected = false;
    $client = MikrotikClient::fromRow($router, 4);
    $resources = [];
    $active_ppp = [];
    $all_secrets = [];
    $interfaces = [];
    $profiles = [];
    $error_msg = '';

    if ($client->connect()) {
        $connected = true;
        $resources = $client->getResources();
        $active_ppp = $client->getPppActive();
        $all_secrets = $client->getPppSecrets();
        usort($all_secrets, fn($a, $b) => strnatcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
        $interfaces = $client->getInterfaces();
        $profiles = $client->getPppProfiles();
        $client->disconnect();
    } else {
        $error_msg = $client->getLastError() ?: "Koneksi ke Router '{$router['name']}' gagal.";
    }
?>
<div class="router-dashboard">
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="m-0 text-xl font-bold sm:text-2xl">Monitoring: <?= htmlspecialchars($router['name']) ?></h2>
                <span class="ui-badge <?= $type_cls ?>"><?= $type_lbl ?></span>
            </div>
            <?php if ($connected): ?>
                <p class="m-0 mt-1 font-mono text-xs text-muted-foreground">
                    <?= htmlspecialchars($router['host']) ?>:<?= intval($router['port']) ?>
                    <?php if (!empty($resources['board-name'])): ?> · <?= htmlspecialchars($resources['board-name']) ?><?php endif; ?>
                    <?php if (!empty($resources['version'])): ?> · RouterOS <?= htmlspecialchars($resources['version']) ?><?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
        <a href="index.php?page=admin_router" class="ui-btn ui-btn-outline"><i class="fas fa-arrow-left"></i> Kembali ke list router</a>
    </div>

    <?php if (!$connected): ?>
        <div class="ui-card mx-auto max-w-xl border-danger/40 p-5 text-sm sm:p-6">
            <span class="font-semibold text-danger">Koneksi router gagal.</span> <?= htmlspecialchars($error_msg) ?>
        </div>
    <?php else: ?>
        <div class="metrics-grid mb-5 grid grid-cols-2 gap-3 xl:grid-cols-4">
            <div class="metric-card ui-card p-4">
                <div class="metric-title text-xs font-medium text-muted-foreground">CPU load</div>
                <div class="metric-value mt-1 text-2xl font-extrabold tabular-nums"><?= htmlspecialchars($resources['cpu-load'] ?? 0) ?>%</div>
            </div>
            <div class="metric-card ui-card p-4">
                <div class="metric-title text-xs font-medium text-muted-foreground">Uptime</div>
                <div class="metric-value mt-1 text-xl font-extrabold tabular-nums"><?= htmlspecialchars($resources['uptime'] ?? '-') ?></div>
            </div>
            <div class="metric-card ui-card p-4">
                <div class="metric-title text-xs font-medium text-muted-foreground">Sisa memori</div>
                <div class="metric-value mt-1 text-2xl font-extrabold tabular-nums"><?= formatBytes($resources['free-memory'] ?? 0) ?></div>
            </div>
            <div class="metric-card ui-card p-4">
                <div class="metric-title text-xs font-medium text-muted-foreground">Koneksi aktif PPPoE</div>
                <div class="metric-value mt-1 text-2xl font-extrabold tabular-nums"><?= count($active_ppp) ?></div>
            </div>
        </div>

        <section class="ui-card mb-5 overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <h3 class="m-0 text-[15px] font-bold">Live traffic</h3>
                <select id="interfaceSelect" class="form-control w-auto" onchange="changeInterface()">
                    <?php foreach ($interfaces as $iface): ?>
                        <?php if (!isset($iface['name'])) continue; ?>
                        <option value="<?= htmlspecialchars($iface['name']) ?>"><?= htmlspecialchars($iface['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="p-4 sm:p-5">
                <div style="position: relative; height: 300px; width: 100%;">
                    <canvas id="trafficChart"></canvas>
                </div>
            </div>
        </section>

        <?php
            $active_names = [];
            foreach ($active_ppp as $act) {
                if (isset($act['name'])) $active_names[$act['name']] = $act;
            }
            $disabled_count = 0;
            foreach ($all_secrets as $s) {
                $d = $s['disabled'] ?? false;
                if ($d === true || $d === 'true' || $d === 'yes') $disabled_count++;
            }
        ?>
        <section class="ui-card overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-solid border-border px-4 py-3 sm:px-5">
                <div>
                    <h3 class="m-0 text-[15px] font-bold">Registri PPPoE secrets</h3>
                    <p class="m-0 text-xs text-muted-foreground">
                        <span class="tabular-nums"><?= count($all_secrets) ?></span> total ·
                        <span class="tabular-nums"><?= count($active_ppp) ?></span> online ·
                        <span class="tabular-nums"><?= $disabled_count ?></span> isolir/nonaktif
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <input type="text" id="pppoeSearch" class="form-control w-44 text-xs" placeholder="Cari PPPoE..." oninput="filterPppoeRows()">
                    <button type="button" onclick="document.getElementById('addSecretModal').style.display='flex'" class="ui-btn ui-btn-sm ui-btn-primary"><i class="fas fa-plus"></i> Tambah secret</button>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="table w-full border-collapse text-sm">
                    <thead>
                        <tr class="text-left text-[11px] font-semibold text-muted-foreground">
                            <th class="px-4 py-2.5 font-semibold">No</th>
                            <th class="px-4 py-2.5 font-semibold">PPPoE name / secret</th>
                            <th class="px-4 py-2.5 font-semibold">Profile</th>
                            <th class="px-4 py-2.5 text-center font-semibold">Status</th>
                            <th class="px-4 py-2.5 font-semibold">IP address</th>
                            <th class="px-4 py-2.5 font-semibold">Uptime</th>
                            <th class="px-4 py-2.5 text-right font-semibold">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="pppoeTableBody">
                        <?php if (count($all_secrets) > 0): ?>
                            <?php $no = 1; foreach ($all_secrets as $secret):
                                $sid = $secret['.id'] ?? '';
                                $name = $secret['name'] ?? '';
                                $isDisabled = (($secret['disabled'] ?? false) === true || ($secret['disabled'] ?? '') === 'true' || ($secret['disabled'] ?? '') === 'yes');
                                $isOnline = isset($active_names[$name]);
                                $activeData = $isOnline ? $active_names[$name] : null;
                            ?>
                                <tr class="pppoe-row border-t border-solid border-border" data-search="<?= htmlspecialchars(strtolower($name . ' ' . ($secret['profile'] ?? '') . ' ' . ($secret['comment'] ?? ''))) ?>">
                                    <td class="px-4 py-3 tabular-nums text-muted-foreground"><?= $no++ ?></td>
                                    <td class="px-4 py-3">
                                        <div class="font-semibold <?= $isOnline ? 'text-foreground' : 'text-muted-foreground' ?>"><?= htmlspecialchars($name) ?></div>
                                        <?php if (!empty($secret['comment'])): ?>
                                            <div class="text-[11px] text-muted-foreground"><?= htmlspecialchars($secret['comment']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="rounded-md bg-muted px-2 py-0.5 font-mono text-xs">
                                            <?= htmlspecialchars($secret['profile'] ?? '-') ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        <?php if ($isDisabled): ?>
                                            <span class="ui-badge ui-badge-danger">Isolir</span>
                                        <?php elseif ($isOnline): ?>
                                            <span class="ui-badge ui-badge-signal">Online</span>
                                        <?php else: ?>
                                            <span class="ui-badge ui-badge-muted">Offline</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-3 font-mono text-xs">
                                        <?= $isOnline ? htmlspecialchars($activeData['address'] ?? '-') : '<span class="text-muted-foreground">—</span>' ?>
                                    </td>
                                    <td class="px-4 py-3 text-xs tabular-nums">
                                        <?= $isOnline ? htmlspecialchars($activeData['uptime'] ?? '-') : '<span class="text-muted-foreground">—</span>' ?>
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        <div class="inline-flex gap-1">
                                            <?php if ($sid !== ''): ?>
                                                <button type="button"
                                                    onclick='togglePppSecret(<?= htmlspecialchars(json_encode($sid), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($name), ENT_QUOTES) ?>, <?= $isDisabled ? 'false' : 'true' ?>, this)'
                                                    class="ui-btn ui-btn-sm ui-btn-outline <?= $isDisabled ? 'text-signal' : 'text-danger' ?>"
                                                    title="<?= $isDisabled ? 'Aktifkan kembali (buka isolir)' : 'Nonaktifkan / isolir secret & putus sesi' ?>">
                                                    <i class="fas <?= $isDisabled ? 'fa-unlock' : 'fa-ban' ?>"></i>
                                                    <span class="hidden sm:inline"><?= $isDisabled ? 'Aktifkan' : 'Isolir' ?></span>
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($isOnline): ?>
                                                <button type="button"
                                                    onclick='kickPppActive(<?= htmlspecialchars(json_encode($name), ENT_QUOTES) ?>, this)'
                                                    class="ui-btn ui-btn-sm ui-btn-outline"
                                                    title="Putus sesi aktif agar reconnect">
                                                    <i class="fas fa-plug-circle-xmark"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr class="border-t border-solid border-border"><td colspan="7" class="px-5 py-10 text-center text-sm text-muted-foreground">Tidak ada PPPoE Secret terdaftar di router ini.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Modal Tambah PPPoE Secret -->
        <div id="addSecretModal" class="fixed inset-0 z-[9999] items-center justify-center bg-black/50 p-4" style="display:none;">
            <div class="ui-card w-full max-w-md p-5 sm:p-6">
                <div class="mb-4 flex items-start justify-between gap-4">
                    <h3 class="m-0 text-lg font-bold">Tambah PPPoE secret</h3>
                    <button type="button" class="ui-btn ui-btn-sm ui-btn-ghost" onclick="document.getElementById('addSecretModal').style.display='none'" aria-label="Tutup">✕</button>
                </div>
                <form onsubmit="submitAddSecret(event)">
                    <div class="grid gap-4">
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Username PPPoE</span>
                            <input type="text" id="sec_name" class="form-control" placeholder="pelanggan01" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Password PPPoE</span>
                            <input type="text" id="sec_pass" class="form-control" required>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Profile</span>
                            <select id="sec_profile" class="form-control">
                                <?php if (!empty($profiles)): ?>
                                    <?php foreach ($profiles as $pr): if (!isset($pr['name'])) continue; ?>
                                        <option value="<?= htmlspecialchars($pr['name']) ?>"><?= htmlspecialchars($pr['name']) ?></option>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <option value="default">default</option>
                                <?php endif; ?>
                            </select>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-medium text-muted-foreground">Catatan / comment (opsional)</span>
                            <input type="text" id="sec_comment" class="form-control" placeholder="Nama pelanggan / alamat">
                        </label>
                    </div>
                    <div class="mt-6 flex justify-end gap-2">
                        <button type="button" class="ui-btn ui-btn-outline" onclick="document.getElementById('addSecretModal').style.display='none'">Batal</button>
                        <button type="submit" id="btnSaveSecret" class="ui-btn ui-btn-primary">Simpan ke router</button>
                    </div>
                </form>
            </div>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
        <script>
            let trafficChart;
            let currentInterface = document.getElementById('interfaceSelect') ? document.getElementById('interfaceSelect').value : null;
            const maxPoints = 20;
            const routerId = <?= intval($id) ?>;

            let chartLabels = Array(maxPoints).fill('');
            let rxData = Array(maxPoints).fill(0);
            let txData = Array(maxPoints).fill(0);

            function initChart() {
                if (!document.getElementById('trafficChart')) return;
                const ctx = document.getElementById('trafficChart').getContext('2d');
                trafficChart = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: chartLabels,
                        datasets: [
                            {
                                label: 'Rx (Download)',
                                data: rxData,
                                borderColor: 'rgba(52, 152, 219, 1)',
                                backgroundColor: 'rgba(52, 152, 219, 0.1)',
                                borderWidth: 2, fill: true, tension: 0.4
                            },
                            {
                                label: 'Tx (Upload)',
                                data: txData,
                                borderColor: 'rgba(46, 204, 113, 1)',
                                backgroundColor: 'rgba(46, 204, 113, 0.1)',
                                borderWidth: 2, fill: true, tension: 0.4
                            }
                        ]
                    },
                    options: {
                        responsive: true, maintainAspectRatio: false,
                        animation: { duration: 0 },
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    callback: function(value) {
                                        if (value >= 1000000000) return (value / 1000000000).toFixed(1) + ' Gbps';
                                        if (value >= 1000000) return (value / 1000000).toFixed(1) + ' Mbps';
                                        if (value >= 1000) return (value / 1000).toFixed(1) + ' kbps';
                                        return value + ' bps';
                                    }
                                }
                            }
                        },
                        plugins: {
                            tooltip: {
                                callbacks: {
                                    label: function(context) {
                                        let value = context.raw;
                                        if (value >= 1000000000) return context.dataset.label + ': ' + (value / 1000000000).toFixed(1) + ' Gbps';
                                        if (value >= 1000000) return context.dataset.label + ': ' + (value / 1000000).toFixed(1) + ' Mbps';
                                        if (value >= 1000) return context.dataset.label + ': ' + (value / 1000).toFixed(1) + ' kbps';
                                        return context.dataset.label + ': ' + value + ' bps';
                                    }
                                }
                            }
                        }
                    }
                });
            }

            function changeInterface() {
                if (!document.getElementById('interfaceSelect')) return;
                currentInterface = document.getElementById('interfaceSelect').value;
                chartLabels = Array(maxPoints).fill('');
                rxData = Array(maxPoints).fill(0);
                txData = Array(maxPoints).fill(0);
                trafficChart.data.labels = chartLabels;
                trafficChart.data.datasets[0].data = rxData;
                trafficChart.data.datasets[1].data = txData;
                trafficChart.update();
            }

            let isFetchingTraffic = false;
            function updateTrafficData() {
                if (!currentInterface || isFetchingTraffic || document.hidden) return;
                isFetchingTraffic = true;
                fetch(`index.php?page=router_data&router_id=${routerId}&action=traffic&interface=${encodeURIComponent(currentInterface)}`)
                    .then(response => response.json())
                    .then(data => {
                        if (!data.error) {
                            const timeLabel = new Date().toLocaleTimeString('id-ID', { hour12: false, hour: "numeric", minute: "numeric", second: "numeric" });
                            chartLabels.push(timeLabel); chartLabels.shift();
                            rxData.push(data.rx || 0); rxData.shift();
                            txData.push(data.tx || 0); txData.shift();
                            trafficChart.update();
                        }
                    })
                    .catch(err => console.error('Traffic update error:', err))
                    .finally(() => { isFetchingTraffic = false; });
            }

            function filterPppoeRows() {
                const q = (document.getElementById('pppoeSearch')?.value || '').trim().toLowerCase();
                document.querySelectorAll('#pppoeTableBody .pppoe-row').forEach(tr => {
                    tr.style.display = (!q || (tr.dataset.search || '').includes(q)) ? '' : 'none';
                });
            }

            async function togglePppSecret(secretId, name, disable, btn) {
                const label = disable ? `Isolir / nonaktifkan PPPoE "${name}"? Koneksi aktifnya juga akan diputus.` : `Aktifkan kembali PPPoE "${name}"?`;
                if (!confirm(label)) return;
                const old = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
                try {
                    const r = await fetch(`index.php?page=router_data&router_id=${routerId}&action=toggle_secret`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ secret_id: secretId, name, disable })
                    });
                    const d = await r.json();
                    if (!d.ok) throw new Error(d.error || 'Gagal memperbarui secret');
                    location.reload();
                } catch (e) {
                    alert('Error: ' + e.message);
                    btn.disabled = false;
                    btn.innerHTML = old;
                }
            }

            async function kickPppActive(name, btn) {
                if (!confirm(`Putus koneksi aktif PPPoE "${name}" sekarang?`)) return;
                const old = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
                try {
                    const r = await fetch(`index.php?page=router_data&router_id=${routerId}&action=kick_active`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ name })
                    });
                    const d = await r.json();
                    if (!d.ok) throw new Error(d.error || 'Gagal memutus sesi');
                    location.reload();
                } catch (e) {
                    alert('Error: ' + e.message);
                    btn.disabled = false;
                    btn.innerHTML = old;
                }
            }

            async function submitAddSecret(ev) {
                ev.preventDefault();
                const btn = document.getElementById('btnSaveSecret');
                const old = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Menyimpan...';
                try {
                    const r = await fetch(`index.php?page=router_data&router_id=${routerId}&action=add_secret`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            name: document.getElementById('sec_name').value.trim(),
                            password: document.getElementById('sec_pass').value,
                            profile: document.getElementById('sec_profile').value,
                            comment: document.getElementById('sec_comment').value.trim()
                        })
                    });
                    const d = await r.json();
                    if (!d.ok) throw new Error(d.error || 'Gagal menambah PPPoE secret');
                    location.reload();
                } catch (e) {
                    alert('Error: ' + e.message);
                    btn.disabled = false;
                    btn.innerHTML = old;
                }
            }

            document.addEventListener("DOMContentLoaded", function() {
                initChart();
                if (currentInterface) {
                    setInterval(updateTrafficData, 2000);
                }
            });
        </script>
    <?php endif; ?>
</div>
<?php endif; ?>
