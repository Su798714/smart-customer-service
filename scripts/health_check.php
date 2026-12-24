<?php
/**
 * 运维巡检命令行入口（适合 cron / Windows 任务计划程序）。
 *
 * 用法：
 *   php scripts/health_check.php
 *   php scripts/health_check.php --json
 *   php scripts/health_check.php --url=http://127.0.0.1:8099/api/health.php
 *
 * 退出码：0=通过或仅有告警；1=存在失败项；2=脚本异常。
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$jsonMode = false;
$remoteUrl = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--json') {
        $jsonMode = true;
    } elseif (str_starts_with($arg, '--url=')) {
        $remoteUrl = substr($arg, 6);
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php scripts/health_check.php [--json] [--url=http://host/api/health.php]\n";
        exit(0);
    }
}

try {
    require_once __DIR__ . '/../includes/bootstrap.php';
    try {
        $pdo = db();
        $checks = OpsHealth::run($pdo);
        $overall = OpsHealth::overall($checks);
    } catch (Throwable $e) {
        $checks = [[
            'name' => 'database', 'target' => 'MySQL', 'status' => 'fail', 'latency_ms' => 0,
            'message' => '无法连接或查询数据库：' . $e->getMessage(),
        ]];
        $batchId = '';
        $overall = 'fail';
    }

    if ($remoteUrl !== '') {
        $start = hrtime(true);
        $ch = curl_init($remoteUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'smart-customer-service-health-cli/1.0',
        ]);
        $raw = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $ms = (int)round((hrtime(true) - $start) / 1e6);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $okRemote = $http === 200 && is_array($decoded) && ($decoded['ok'] ?? false) === true;
        $checks[] = [
            'name' => 'http_health', 'target' => $remoteUrl, 'status' => $okRemote ? 'pass' : 'fail',
            'latency_ms' => $ms, 'message' => $okRemote ? '健康检查接口返回 up' : ($err !== '' ? '请求失败：' . $err : '健康检查返回异常 HTTP ' . $http),
        ];
        $overall = OpsHealth::overall($checks);
    }

    $batchId = '';
    if (isset($pdo) && $pdo instanceof PDO) {
        try {
            $batchId = OpsHealth::store($pdo, $checks);
        } catch (Throwable $e) {
            // 展示巡检结果；落库失败不覆盖前面的检查结果，单独提示。
            $checks[] = ['name' => 'store_result', 'target' => 'health_checks', 'status' => 'warn', 'latency_ms' => 0,
                'message' => '巡检结果写入失败：' . $e->getMessage()];
            $overall = OpsHealth::overall($checks);
        }
    }

    if ($jsonMode) {
        echo json_encode(['time' => date(DATE_ATOM), 'batch_id' => $batchId, 'overall' => $overall, 'checks' => $checks],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;
    } else {
        echo "=== Smart Customer Service · 运维巡检 ===\n";
        echo '时间：' . date('Y-m-d H:i:s') . '  批次：' . ($batchId ?: '-') . "\n";
        foreach ($checks as $check) {
            $status = strtoupper($check['status']);
            echo sprintf("[%-4s] %-15s %-32s %5dms  %s\n", $status, $check['name'], $check['target'], $check['latency_ms'], $check['message']);
        }
        echo '整体状态：' . strtoupper($overall) . "\n";
    }
    exit($overall === 'fail' ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '巡检脚本异常：' . $e->getMessage() . "\n");
    exit(2);
}
