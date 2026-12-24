<?php
/**
 * 运维巡检：数据库、表结构、日志目录、模型配置、接口质量、故障 SLA、知识库可用条目。
 */
declare(strict_types=1);

final class OpsHealth
{
    public const STATUS_LABELS = ['pass' => '通过', 'warn' => '关注', 'fail' => '异常'];

    public static function run(PDO $pdo): array
    {
        $checks = [];

        // 1) 数据库连通性与响应时间
        $start = hrtime(true);
        try {
            $pdo->query('SELECT 1')->fetchColumn();
            $ms = (int)round((hrtime(true) - $start) / 1e6);
            $db = config('db');
            $checks[] = self::item('database', $db['host'] . ':' . $db['port'], $ms > 500 ? 'warn' : 'pass', $ms,
                $ms > 500 ? '数据库连接正常，但响应超过 500ms' : '数据库连接与基础查询正常');
        } catch (Throwable $e) {
            $checks[] = self::item('database', 'MySQL', 'fail', 0, '数据库不可用：' . $e->getMessage());
            return $checks; // 数据库不可用时其余依赖检查无法执行
        }

        // 2) 关键表完整性
        $start = hrtime(true);
        $required = ['users', 'conversations', 'messages', 'knowledge', 'tickets', 'logs', 'incidents',
            'incident_events', 'api_logs', 'health_checks', 'settings'];
        $existing = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_values(array_diff($required, $existing));
        $checks[] = self::item('schema', count($required) . ' 张关键表', $missing ? 'fail' : 'pass',
            self::elapsedMs($start), $missing ? '缺少表：' . implode('、', $missing) : '关键表结构完整');

        // 3) 日志与运行目录可写
        $start = hrtime(true);
        $dir = dirname(__DIR__) . '/data/logs';
        $writable = false;
        try {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $probe = $dir . '/.health-' . bin2hex(random_bytes(3)) . '.tmp';
            // 以真实写入探测为准：Windows 某些 ACL 下 is_writable() 可能返回 false，但实际可写。
            $writable = is_dir($dir) && @file_put_contents($probe, 'ok') !== false;
            if ($writable) {
                @unlink($probe);
            }
        } catch (Throwable $e) {
            $writable = false;
        }
        $checks[] = self::item('storage', 'data/logs', $writable ? 'pass' : 'fail', self::elapsedMs($start),
            $writable ? '日志目录存在且可写' : '日志目录不可写，请检查目录权限');

        // 4) 模型配置（只检查配置完整性，不发起计费请求）
        $spark = config('spark');
        $configured = !empty($spark['api_password']) && $spark['api_password'] !== 'YOUR_APIPASSWORD_HERE' && !empty($spark['endpoint']);
        $checks[] = self::item('llm_config', (string)($spark['model'] ?? '未配置'), $configured ? 'pass' : 'warn', 0,
            $configured ? '模型地址与凭据已配置；按需在真实咨询中验证上游可用性' : '模型凭据或地址未配置，知识库未命中时将无法回答');

        // 5) 近 24 小时接口调用质量
        try {
            $row = $pdo->query(
                "SELECT COUNT(*) AS total, COALESCE(SUM(ok=1),0) AS ok_count, COALESCE(AVG(duration_ms),0) AS avg_ms
                 FROM api_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)"
            )->fetch();
            $total = (int)$row['total'];
            if ($total === 0) {
                $checks[] = self::item('api_quality', 'api_logs · 24h', 'warn', 0, '近 24 小时暂无接口调用样本');
            } else {
                $rate = (int)$row['ok_count'] / $total * 100;
                $status = $rate < 90 ? 'fail' : ($rate < 98 ? 'warn' : 'pass');
                $checks[] = self::item('api_quality', 'api_logs · 24h', $status, (int)round((float)$row['avg_ms']),
                    sprintf('调用 %d 次，成功率 %.1f%%，平均耗时 %dms', $total, $rate, (int)round((float)$row['avg_ms'])));
            }
        } catch (Throwable $e) {
            $checks[] = self::item('api_quality', 'api_logs · 24h', 'warn', 0, '接口日志暂不可统计：' . $e->getMessage());
        }

        // 6) 未关闭故障的 SLA 风险
        try {
            $stats = IncidentService::stats($pdo);
            $status = ($stats['breached'] > 0 || $stats['at_risk'] > 0) ? 'warn' : 'pass';
            $checks[] = self::item('incident_sla', 'incidents', $status, 0,
                sprintf('未关闭 %d 张；SLA 超时 %d 张、临期 %d 张', $stats['open'], $stats['breached'], $stats['at_risk']));
        } catch (Throwable $e) {
            $checks[] = self::item('incident_sla', 'incidents', 'warn', 0, '故障 SLA 暂不可统计：' . $e->getMessage());
        }

        // 7) 知识库启用条目
        try {
            $active = (int)$pdo->query('SELECT COUNT(*) FROM knowledge WHERE status=1')->fetchColumn();
            $checks[] = self::item('knowledge', 'knowledge · enabled', $active > 0 ? 'pass' : 'warn', 0,
                $active > 0 ? "已启用知识条目 {$active} 条" : '没有启用的知识条目，所有问题都会回退到大模型');
        } catch (Throwable $e) {
            $checks[] = self::item('knowledge', 'knowledge · enabled', 'warn', 0, '知识库不可统计：' . $e->getMessage());
        }

        return $checks;
    }

    /** 保存一轮巡检结果，返回批次号。 */
    public static function store(PDO $pdo, array $checks): string
    {
        $batchId = date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $st = $pdo->prepare(
            'INSERT INTO health_checks (batch_id, check_name, target, status, latency_ms, message) VALUES (?,?,?,?,?,?)'
        );
        foreach ($checks as $check) {
            $st->execute([$batchId, $check['name'], mb_substr($check['target'], 0, 200), $check['status'],
                $check['latency_ms'], mb_substr($check['message'], 0, 500)]);
        }
        return $batchId;
    }

    public static function runAndStore(PDO $pdo): array
    {
        $checks = self::run($pdo);
        $batchId = self::store($pdo, $checks);
        return ['batch_id' => $batchId, 'checks' => $checks, 'overall' => self::overall($checks)];
    }

    public static function latestBatch(PDO $pdo): ?array
    {
        $batchId = $pdo->query('SELECT batch_id FROM health_checks ORDER BY id DESC LIMIT 1')->fetchColumn();
        if (!$batchId) {
            return null;
        }
        $st = $pdo->prepare('SELECT * FROM health_checks WHERE batch_id=? ORDER BY id ASC');
        $st->execute([$batchId]);
        $rows = $st->fetchAll();
        return ['batch_id' => $batchId, 'checks' => $rows, 'checked_at' => $rows[0]['checked_at'] ?? '',
            'overall' => self::overall($rows)];
    }

    public static function overall(array $checks): string
    {
        $statuses = array_column($checks, 'status');
        if (in_array('fail', $statuses, true)) {
            return 'fail';
        }
        return in_array('warn', $statuses, true) ? 'warn' : 'pass';
    }

    private static function item(string $name, string $target, string $status, int $latencyMs, string $message): array
    {
        return ['name' => $name, 'target' => $target, 'status' => $status, 'latency_ms' => max(0, $latencyMs), 'message' => $message];
    }

    private static function elapsedMs(int $start): int
    {
        return (int)round((hrtime(true) - $start) / 1e6);
    }
}
