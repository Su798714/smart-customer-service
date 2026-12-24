<?php
/**
 * 统计分析可视化（管理员）：ECharts 展示用户与智能客服的历史交互数据。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

// ---------- 指标卡片 ----------
$totalUsers    = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
$totalConvs    = (int)db()->query('SELECT COUNT(*) FROM conversations')->fetchColumn();
$totalMsgs     = (int)db()->query('SELECT COUNT(*) FROM messages')->fetchColumn();
$solved        = (int)db()->query('SELECT COUNT(*) FROM conversations WHERE solved=1')->fetchColumn();
$kbHits        = (int)db()->query('SELECT COUNT(*) FROM messages WHERE role=\'assistant\' AND kb_hit=1')->fetchColumn();
$llmAnswers    = (int)db()->query('SELECT COUNT(*) FROM messages WHERE role=\'assistant\' AND kb_hit=0')->fetchColumn();
$openTickets   = (int)db()->query('SELECT COUNT(*) FROM tickets WHERE status IN (\'pending\',\'processing\')')->fetchColumn();

$solveRate = $totalConvs ? round($solved / $totalConvs * 100, 1) : 0;
$kbRate = ($kbHits + $llmAnswers) ? round($kbHits / ($kbHits + $llmAnswers) * 100, 1) : 0;

// ---------- 近 14 天咨询趋势 ----------
$days = 14;
$labels = [];
$counts = array_fill(0, $days, 0);
for ($i = $days - 1; $i >= 0; $i--) {
    $labels[] = date('m-d', strtotime("-{$i} day"));
}
$rows = db()->query("SELECT DATE(created_at) d, COUNT(*) c FROM conversations
                     WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL " . ($days - 1) . " DAY)
                     GROUP BY DATE(created_at)")->fetchAll();
foreach ($rows as $r) {
    $idx = array_search($r['d'], $labels) !== false ? array_search($r['d'], $labels) : -1;
    // 精确按日期对位
    for ($i = 0; $i < $days; $i++) {
        $day = date('Y-m-d', strtotime('-' . ($days - 1 - $i) . ' day'));
        if ($day === $r['d']) { $counts[$i] = (int)$r['c']; break; }
    }
}

// ---------- 咨询方式分布 ----------
$modeData = [];
$modeAgg = [];
foreach (db()->query('SELECT mode, COUNT(*) c FROM conversations GROUP BY mode')->fetchAll() as $r) {
    $label = ($r['mode'] === 'select') ? '信息选择' : '对话咨询';
    $modeAgg[$label] = ($modeAgg[$label] ?? 0) + (int)$r['c'];
}
foreach ($modeAgg as $name => $value) {
    $modeData[] = ['name' => $name, 'value' => $value];
}

// ---------- 服务分类分布 ----------
$catNames = [];
$catValues = [];
foreach (db()->query('SELECT category, COUNT(*) c FROM conversations GROUP BY category ORDER BY c DESC LIMIT 10')->fetchAll() as $r) {
    $catNames[] = $r['category'] ?: '未分类';
    $catValues[] = (int)$r['c'];
}

// ---------- 活跃用户 TOP ----------
$userNames = [];
$userValues = [];
foreach (db()->query('SELECT u.username, COUNT(c.id) n FROM conversations c JOIN users u ON u.id=c.user_id GROUP BY c.user_id ORDER BY n DESC LIMIT 10')->fetchAll() as $r) {
    $userNames[] = $r['username'];
    $userValues[] = (int)$r['n'];
}

$pageTitle = '统计分析';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>📊 统计分析可视化</h2>
</div>

<div class="stat-cards">
    <div class="stat-card"><b><?= $totalUsers ?></b><span>用户总数</span></div>
    <div class="stat-card"><b><?= $totalConvs ?></b><span>咨询会话</span></div>
    <div class="stat-card"><b><?= $totalMsgs ?></b><span>消息总数</span></div>
    <div class="stat-card"><b><?= $solveRate ?>%</b><span>问题解决率</span></div>
    <div class="stat-card"><b><?= $kbRate ?>%</b><span>知识库命中率</span></div>
    <div class="stat-card"><b><?= $openTickets ?></b><span>待处理工单</span></div>
</div>

<div class="grid-2">
    <div class="card"><h3>近 14 天咨询趋势</h3><div class="chart" id="chartTrend"><div class="chart-loading"><span class="spinner"></span>加载中…</div></div></div>
    <div class="card"><h3>咨询方式分布</h3><div class="chart" id="chartMode"><div class="chart-loading"><span class="spinner"></span>加载中…</div></div></div>
    <div class="card"><h3>服务分类分布</h3><div class="chart" id="chartCategory"><div class="chart-loading"><span class="spinner"></span>加载中…</div></div></div>
    <div class="card"><h3>知识库命中 vs 大模型</h3><div class="chart" id="chartKb"><div class="chart-loading"><span class="spinner"></span>加载中…</div></div></div>
    <div class="card full"><h3>活跃用户 TOP10</h3><div class="chart" id="chartUser"><div class="chart-loading"><span class="spinner"></span>加载中…</div></div></div>
</div>

<script>
window.STATS = {
    trendLabels: <?= json_encode($labels) ?>,
    trendData: <?= json_encode($counts) ?>,
    modeData: <?= json_encode($modeData) ?>,
    catNames: <?= json_encode($catNames) ?>,
    catValues: <?= json_encode($catValues) ?>,
    userNames: <?= json_encode($userNames) ?>,
    userValues: <?= json_encode($userValues) ?>,
    kbHits: <?= $kbHits ?>,
    llmAnswers: <?= $llmAnswers ?>
};
</script>
<script src="../assets/js/echarts.min.js"></script>
<script>
window.echarts || document.write('<script src="https://cdn.bootcdn.net/ajax/libs/echarts/5.4.3/echarts.min.js"><\/script>');
window.echarts || document.write('<script src="https://cdn.jsdelivr.net/npm/echarts@5.4.3/dist/echarts.min.js"><\/script>');
</script>
<script src="../assets/js/stats.js?v=<?= @filemtime(__DIR__ . '/../assets/js/stats.js') ?>"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
