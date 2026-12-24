<?php
/**
 * 轻量健康检查接口（供负载均衡、定时巡检或接口联调使用）。
 * 不返回任何账号、密钥或业务明细。
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
ApiObserver::start('health');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$start = hrtime(true);
try {
    db()->query('SELECT 1')->fetchColumn();
    $latency = (int)round((hrtime(true) - $start) / 1e6);
    http_response_code(200);
    ApiObserver::finish(200, true);
    echo json_encode([
        'ok' => true,
        'status' => 'up',
        'service' => 'smart-customer-service',
        'checks' => ['database' => ['status' => 'up', 'latency_ms' => $latency]],
        'time' => date(DATE_ATOM),
        'request_id' => ApiObserver::requestId(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(503);
    ApiObserver::finish(503, false, '数据库不可用');
    echo json_encode([
        'ok' => false,
        'status' => 'down',
        'service' => 'smart-customer-service',
        'checks' => ['database' => ['status' => 'down']],
        'time' => date(DATE_ATOM),
        'request_id' => ApiObserver::requestId(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
