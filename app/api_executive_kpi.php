<?php
/**
 * Real-time JSON API Endpoint: Executive Financial & KPI Dashboard.
 *
 * Route: index.php?page=api_executive_kpi&year=2027&month=01&area=...
 * Also accepts period=this_month|last_month|3m|6m|12m|ytd|custom&from=...&to=...
 */
if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

if (app_scope_role() !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Akses ditolak. Endpoint ini hanya untuk Admin dan Bendahara.'], JSON_UNESCAPED_UNICODE);
    return;
}

$tenant_id = (int)($_SESSION['tenant_id'] ?? 1);
if (function_exists('cash_accounts_ensure')) {
    cash_accounts_ensure($db, $tenant_id);
}

try {
    $filter = executive_kpi_resolve_filter($_GET);
    $data = executive_kpi_compute($db, $tenant_id, $filter['period'], $filter['area']);
    echo json_encode([
        'ok'           => true,
        'generated_at' => date('c'),
        'tenant_id'    => $tenant_id,
        'filter'       => [
            'year'   => $filter['year'],
            'month'  => $filter['month'],
            'period' => $filter['period']['preset'],
            'area'   => $filter['area'],
            'from'   => $filter['period']['from'],
            'to'     => $filter['period']['to'],
            'label'  => $filter['period']['label'],
        ],
        'areas' => executive_kpi_list_areas($db, $tenant_id),
        'data'  => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => 'Gagal menghitung KPI eksekutif: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
