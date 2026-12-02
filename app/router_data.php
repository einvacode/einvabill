<?php
require_once __DIR__ . '/mikrotik_client.php';

if (!isset($_SESSION['user_role']) || !in_array($_SESSION['user_role'], ['admin', 'partner'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

header('Content-Type: application/json');

$router_id = isset($_REQUEST['router_id']) ? intval($_REQUEST['router_id']) : 0;
if ($router_id <= 0) {
    echo json_encode(['error' => 'Router ID not provided']);
    exit;
}

$tenant_id = intval($_SESSION['tenant_id'] ?? 1);
$stmt = $db->prepare("SELECT * FROM routers WHERE id = ? AND tenant_id = ?");
$stmt->execute([$router_id, $tenant_id]);
$router = $stmt->fetch();

if (!$router) {
    http_response_code(404);
    echo json_encode(['error' => 'Router not found or permission denied']);
    exit;
}

$action = $_REQUEST['action'] ?? 'traffic';
$write_actions = ['toggle_secret', 'kick_active', 'add_secret'];

if (in_array($action, $write_actions, true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
        exit;
    }
    if (($_SESSION['user_role'] ?? '') !== 'admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Hanya admin yang boleh mengubah konfigurasi router']);
        exit;
    }
}

$client = MikrotikClient::fromRow($router, $action === 'status' ? 3 : 4);

if (!$client->connect()) {
    echo json_encode([
        'connected' => false,
        'error' => $client->getLastError() ?: 'Could not connect to router',
        'api_type' => $client->getApiType(),
    ]);
    exit;
}

try {
    if ($action === 'status') {
        $res = $client->getResources();
        echo json_encode([
            'connected' => true,
            'api_type' => $client->getApiType(),
            'version' => $res['version'] ?? null,
            'board' => $res['board-name'] ?? null,
        ]);
    } elseif ($action === 'interfaces') {
        echo json_encode($client->getInterfaces());
    } elseif ($action === 'pppoe_secrets') {
        echo json_encode($client->getPppSecrets());
    } elseif ($action === 'pppoe_active') {
        echo json_encode($client->getPppActive());
    } elseif ($action === 'pppoe_profiles') {
        echo json_encode($client->getPppProfiles());
    } elseif ($action === 'traffic') {
        $interface = (string)($_GET['interface'] ?? 'ether1');
        echo json_encode($client->monitorTraffic($interface));
    } elseif ($action === 'toggle_secret') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) $body = $_POST;
        $secret_id = trim((string)($body['secret_id'] ?? ''));
        $name = trim((string)($body['name'] ?? ''));
        $disable = !empty($body['disable']) && $body['disable'] !== 'false' && $body['disable'] !== '0';

        if ($secret_id === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'ID secret tidak valid']);
        } else {
            $ok = $client->togglePppSecret($secret_id, $disable, $name);
            echo json_encode([
                'ok' => $ok,
                'disabled' => $disable,
                'error' => $ok ? null : ($client->getLastError() ?: 'Gagal mengubah status PPPoE'),
            ]);
        }
    } elseif ($action === 'kick_active') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) $body = $_POST;
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Nama PPPoE kosong']);
        } else {
            $kicked = $client->kickPppActive($name);
            echo json_encode(['ok' => true, 'kicked' => $kicked]);
        }
    } elseif ($action === 'add_secret') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) $body = $_POST;
        $name = trim((string)($body['name'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $profile = trim((string)($body['profile'] ?? 'default'));
        $comment = trim((string)($body['comment'] ?? ''));

        if ($name === '' || $password === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Nama dan password PPPoE wajib diisi']);
        } else {
            $ok = $client->createPppSecret($name, $password, $profile, 'pppoe', $comment);
            echo json_encode([
                'ok' => $ok,
                'error' => $ok ? null : ($client->getLastError() ?: 'Gagal menambah PPPoE secret'),
            ]);
        }
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action']);
    }
} finally {
    $client->disconnect();
}
