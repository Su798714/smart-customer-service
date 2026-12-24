<?php
/**
 * 运维保障中心 · 接口调用监控与系统巡检（管理员）。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();
require_once __DIR__ . '/../includes/ApiMetrics.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['_token'] ?? null)) {
        flash('请求校验失败，请刷新页面后重试', 'danger');
        redirect('api_monitor.php');
    }
    if (($_POST['action'] ?? '') === 'run_health') {
        try {
            $result = OpsHealth::runAndStore(db());
            $label = OpsHealth::STATUS_LABELS[$result['overall']] ?? $result['overall'];
            log_action('执行系统巡检', '批次 ' . $result['batch_id'] . ' 结果=' . $result['overall']);
            flash("巡检完成，整体状态：{$label}", $result['overall'] === 'fail' ? 'danger' : ($result['overall'] === 'warn' ? 'warning' : 'success'));
        } catch (Throwable $e) {
            flash('巡检执行失败：' . $e->getMessage(), 'danger');
        }
        redirect('api_monitor.php#health');
    }
    flash('未知操作', 'warning');
    redirect('api_monitor.php');
}

$hours = (int)($_GET['hours'] ?? 24);
if (!in_array($hours, [1, 24, 168], true)) {
    $hours = 24;
}
$resultFilter = (string)($_GET['result'] ?? '');
if (!in_array($resultFilter, ['', 'ok', 'error'], true)) {
    $resultFilter = '';
}
$routeFilter = trim((string)($_GET['route'] ?? ''));

$summary = ApiMetrics::summary(db(), $hours);
$routes = ApiMetrics::byRoute(db(), $hours);
$maxRouteTotal = 0;
foreach ($routes as $routeRow) {
    $maxRouteTotal = max($maxRouteTotal, (int)$routeRow['total']);
}

$sql = 'SELECT * FROM api_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL ' . $hours . ' HOUR)';
$params = [];
if ($resultFilter === 'ok') {
    $sql .= ' AND ok = 1';
} elseif ($resultFilter === 'error') {
    $sql .= ' AND ok = 0';
}
if ($routeFilter !== '') {
    $sql .= ' AND route = ?';
    $params[] = $routeFilter;
}
$sql .= ' ORDER BY id DESC LIMIT 80';
$st = db()->prepare($sql);
$st->execute($params);
$logs = $st->fetchAll();

$latestHealth = OpsHealth::latestBatch(db());
$hourTabs = [1 => '近 1 小时', 24 => '近 24 小时', 168 => '近 7 天'];
$healthBadge = static function (string $status): string {
    return ['pass' => 'health-pass', 'warn' => 'health-warn', 'fail' => 'health-fail'][$status] ?? 'health-warn';
};
$pageTitle = '接口监控';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head ops-head">
    <div>
        <h2>📡 接口监控与巡检</h2>
        <p class="muted">记录关键接口的调用结果、耗时与脱敏摘要，用于发现高频错误、慢接口和系统可用性风险。</p>
    </div>
    <div class="ops-head-actions">
        <a class="btn btn-outline" href="incidents.php">🚨 故障工单</a>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="run_health"><button class="btn btn-primary" type="submit">🩺 立即巡检</button></form>
    </div>
</div>

<div class="tabs">
    <?php foreach ($hourTabs as $h => $label): ?><a class="tab <?= $hours === $h ? 'active' : '' ?>" href="api_monitor.php?hours=<?= $h ?>"><?= e($label) ?></a><?php endforeach; ?>
</div>

<div class="stat-cards ops-stat-cards">
    <div class="stat-card"><b><?= $summary['total'] ?></b><span>接口调用次数</span></div>
    <div class="stat-card"><b><?= $summary['total'] ? number_format($summary['success_rate'], 1) . '%' : '—' ?></b><span>调用成功率</span></div>
    <div class="stat-card"><b><?= $summary['avg_ms'] ?><small> ms</small></b><span>平均耗时</span></div>
    <div class="stat-card"><b><?= $summary['p95_ms'] ?><small> ms</small></b><span>P95 耗时</span></div>
    <div class="stat-card <?= $summary['error'] > 0 ? 'stat-danger' : '' ?>"><b><?= $summary['error'] ?></b><span>失败调用</span></div>
</div>

<div class="ops-detail-grid">
    <div>
        <div class="card">
            <div class="section-head">
                <h3>🧾 接口调用明细</h3>
                <div class="filter-tabs">
                    <a class="<?= $resultFilter === '' ? 'active' : '' ?>" href="api_monitor.php?hours=<?= $hours ?><?= $routeFilter !== '' ? '&route=' . urlencode($routeFilter) : '' ?>">全部</a>
                    <a class="<?= $resultFilter === 'ok' ? 'active' : '' ?>" href="api_monitor.php?hours=<?= $hours ?>&result=ok<?= $routeFilter !== '' ? '&route=' . urlencode($routeFilter) : '' ?>">成功</a>
                    <a class="<?= $resultFilter === 'error' ? 'active' : '' ?>" href="api_monitor.php?hours=<?= $hours ?>&result=error<?= $routeFilter !== '' ? '&route=' . urlencode($routeFilter) : '' ?>">失败</a>
                </div>
            </div>
            <div class="table-scroll">
                <table class="table ops-table api-table">
                    <thead><tr><th>时间</th><th>路由</th><th>结果</th><th>状态码</th><th>耗时</th><th>请求摘要（已脱敏）</th><th>追踪号</th></tr></thead>
                    <tbody>
                    <?php foreach ($logs as $log): ?>
                        <?php $metaArr = json_decode((string)$log['request_meta'], true); $metaText = is_array($metaArr) ? json_encode($metaArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '{}'; ?>
                        <tr>
                            <td class="nowrap"><?= e(date('m-d H:i:s', strtotime($log['created_at']))) ?></td>
                            <td><span class="mono route-name"><?= e($log['route']) ?></span><?php if ($log['error_message'] !== ''): ?><div class="api-error-note" title="<?= e($log['error_message']) ?>"><?= e(mb_strimwidth($log['error_message'], 0, 46, '…')) ?></div><?php endif; ?></td>
                            <td><span class="tag <?= $log['ok'] ? 'tag-green' : 'tag-red' ?>"><?= $log['ok'] ? '成功' : '失败' ?></span></td>
                            <td><?= (int)$log['status_code'] ?></td>
                            <td class="<?= (int)$log['duration_ms'] >= 1000 ? 'slow-call' : '' ?>"><?= (int)$log['duration_ms'] ?> ms</td>
                            <td><span class="meta-snippet" title="<?= e($metaText) ?>"><?= e(mb_strimwidth($metaText, 0, 52, '…')) ?></span></td>
                            <td><span class="mono muted" title="<?= e($log['request_id']) ?>"><?= e(substr($log['request_id'], 0, 8)) ?>…</span><div class="muted">uid <?= (int)$log['user_id'] ?></div></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$logs): ?><tr><td colspan="7"><div class="empty-state"><b>暂无符合条件的调用记录</b><span>访问智能客服或健康检查接口后，这里会自动出现观测数据。</span></div></td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted small-note">仅记录路由、耗时、结果与白名单元数据；不保存聊天正文、模型回答、密码或 Token。最多显示最近 80 条。</p>
        </div>
    </div>

    <div>
        <div class="card side-card" id="health">
            <div class="section-head"><h3>🩺 系统巡检</h3><?php if ($latestHealth): ?><span class="tag <?= $healthBadge($latestHealth['overall']) ?>"><?= e(OpsHealth::STATUS_LABELS[$latestHealth['overall']] ?? $latestHealth['overall']) ?></span><?php endif; ?></div>
            <?php if (!$latestHealth): ?>
                <div class="empty-state"><b>尚无巡检记录</b><span>点击页面右上方「立即巡检」，或运行命令行健康检查脚本。</span></div>
            <?php else: ?>
                <p class="muted small-note">最近批次 <span class="mono"><?= e($latestHealth['batch_id']) ?></span> · <?= e($latestHealth['checked_at']) ?></p>
                <div class="health-list">
                    <?php foreach ($latestHealth['checks'] as $check): ?>
                        <div class="health-item">
                            <span class="health-dot <?= e($healthBadge($check['status'])) ?>"></span>
                            <div><div><b><?= e($check['check_name']) ?></b> <span class="muted"><?= e($check['target']) ?></span></div><small><?= e($check['message']) ?></small></div>
                            <span class="health-status <?= e($healthBadge($check['status'])) ?>"><?= e(OpsHealth::STATUS_LABELS[$check['status']] ?? $check['status']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="muted small-note">巡检中的接口质量与故障 SLA 为运营类指标，出现「关注」不等于系统宕机。</p>
            <?php endif; ?>
        </div>

        <div class="card side-card">
            <h3>📊 路由质量汇总</h3>
            <div class="table-scroll">
                <table class="table compact-table">
                    <thead><tr><th>路由</th><th>调用</th><th>成功率</th><th>平均 / 最大</th></tr></thead>
                    <tbody>
                    <?php foreach ($routes as $r): $rate = (int)$r['total'] > 0 ? round((int)$r['ok_count'] / (int)$r['total'] * 100, 1) : 0; ?>
                        <tr>
                            <td><a class="mono route-name" href="api_monitor.php?hours=<?= $hours ?>&route=<?= urlencode($r['route']) ?>" title="查看该路由调用明细"><?= e($r['route']) ?></a><div class="route-bar"><i style="width:<?= (int)round((int)$r['total'] / max(1, $maxRouteTotal) * 100) ?>%"></i></div></td>
                            <td><?= (int)$r['total'] ?></td>
                            <td class="<?= $rate < 90 ? 'text-danger' : '' ?>"><?= e(number_format($rate, 1)) ?>%</td>
                            <td class="nowrap"><?= (int)$r['avg_ms'] ?> / <?= (int)$r['max_ms'] ?> ms</td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$routes): ?><tr><td colspan="4" class="muted center">暂无路由统计数据</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted small-note">Route 即接口路由名，例如 chat.api.send、chat.stream、health。点击路由可查看该接口最近调用记录。</p>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
