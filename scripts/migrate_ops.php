<?php
/**
 * 运维保障中心迁移脚本（可重复执行）。
 *
 * 用法：
 *   php scripts/migrate_ops.php            仅建表，不写入演示数据
 *   php scripts/migrate_ops.php --seed     建表并在 incidents 为空时写入演示工单
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ops_seed.php';

try {
    ops_ensure_schema(db());
    echo "[OK] 运维保障表结构已就绪\n";
    if (in_array('--seed', $argv ?? [], true)) {
        $count = ops_seed_demo(db());
        echo $count > 0 ? "[OK] 已写入 {$count} 条演示故障工单\n" : "[SKIP] 已有故障工单，未重复写入演示数据\n";
    }
    foreach (['incidents', 'incident_events', 'api_logs', 'health_checks'] as $table) {
        $n = (int)db()->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        echo "  {$table}: {$n} 行\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, '[FAIL] ' . $e->getMessage() . "\n");
    exit(1);
}
