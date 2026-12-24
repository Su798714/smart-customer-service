<?php
/**
 * 接口调用日志的聚合指标：成功率、平均耗时、P95、按路由统计。
 */
declare(strict_types=1);

final class ApiMetrics
{
    public static function percentile(array $values, float $percent): int
    {
        $values = array_values(array_map('intval', $values));
        if (!$values) {
            return 0;
        }
        sort($values, SORT_NUMERIC);
        $index = (int)ceil(($percent / 100) * count($values)) - 1;
        $index = max(0, min(count($values) - 1, $index));
        return (int)$values[$index];
    }

    public static function summary(PDO $pdo, int $hours = 24): array
    {
        $hours = max(1, min(168, $hours));
        $row = $pdo->query(
            "SELECT COUNT(*) AS total, COALESCE(SUM(ok=1),0) AS ok_count, COALESCE(SUM(ok=0),0) AS error_count,
                    COALESCE(AVG(duration_ms),0) AS avg_ms, COALESCE(MAX(duration_ms),0) AS max_ms
             FROM api_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$hours} HOUR)"
        )->fetch();
        $durations = $pdo->query(
            "SELECT duration_ms FROM api_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$hours} HOUR)"
        )->fetchAll(PDO::FETCH_COLUMN);
        $total = (int)$row['total'];
        $ok = (int)$row['ok_count'];
        return [
            'total' => $total,
            'ok' => $ok,
            'error' => (int)$row['error_count'],
            'success_rate' => $total > 0 ? round($ok / $total * 100, 1) : 0.0,
            'avg_ms' => (int)round((float)$row['avg_ms']),
            'p95_ms' => self::percentile($durations, 95),
            'max_ms' => (int)$row['max_ms'],
        ];
    }

    public static function byRoute(PDO $pdo, int $hours = 24): array
    {
        $hours = max(1, min(168, $hours));
        return $pdo->query(
            "SELECT route, COUNT(*) AS total, COALESCE(SUM(ok=1),0) AS ok_count, COALESCE(SUM(ok=0),0) AS error_count,
                    ROUND(AVG(duration_ms),0) AS avg_ms, MAX(duration_ms) AS max_ms
             FROM api_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$hours} HOUR)
             GROUP BY route ORDER BY total DESC, route ASC"
        )->fetchAll();
    }
}
