<?php
/**
 * 运维保障中心 · 故障工单列表（管理员）。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

$now = new DateTimeImmutable('now');
$stats = IncidentService::stats(db(), $now);

$filter = (string)($_GET['status'] ?? '');
if (!isset(IncidentService::STATUSES[$filter])) {
    $filter = '';
}
$severity = strtoupper((string)($_GET['severity'] ?? ''));
if (!isset(IncidentService::PRIORITIES[$severity])) {
    $severity = '';
}
$kw = clean_text((string)($_GET['kw'] ?? ''));
$attention = !empty($_GET['attention']);
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 20;

$sql = 'SELECT i.*, r.username AS reporter_username, r.real_name AS reporter_real_name,
               a.username AS assignee_username, a.real_name AS assignee_real_name
        FROM incidents i
        LEFT JOIN users r ON r.id = i.reporter_id
        LEFT JOIN users a ON a.id = i.assignee_id
        WHERE 1=1';
$params = [];
if ($filter !== '') {
    $sql .= ' AND i.status = ?';
    $params[] = $filter;
}
if ($severity !== '') {
    $sql .= ' AND i.severity = ?';
    $params[] = $severity;
}
if ($kw !== '') {
    $sql .= ' AND (i.title LIKE ? OR i.incident_no LIKE ? OR i.module LIKE ? OR i.description LIKE ?)';
    $like = '%' . $kw . '%';
    array_push($params, $like, $like, $like, $like);
}
$sql .= " ORDER BY FIELD(i.status,'pending','processing','pending_verify','resolved','closed'),
                   FIELD(i.severity,'P1','P2','P3','P4'), i.created_at DESC, i.id DESC";
$st = db()->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();
foreach ($rows as &$row) {
    $row['_sla'] = IncidentService::slaState($row, $now);
}
unset($row);
if ($attention) {
    $rows = array_values(array_filter($rows, static function (array $r): bool {
        return in_array($r['_sla']['state'], ['breached', 'at_risk'], true) || (int)$r['is_escalated'] === 1;
    }));
}
$total = count($rows);
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);
$rows = array_slice($rows, ($page - 1) * $per, $per);

$queryBase = ['status' => $filter, 'severity' => $severity, 'kw' => $kw, 'attention' => $attention ? '1' : ''];
$link = static function (array $override = []) use ($queryBase): string {
    $q = array_filter(array_merge($queryBase, $override), static fn($v): bool => $v !== '' && $v !== null);
    return 'incidents.php' . ($q ? '?' . http_build_query($q) : '');
};
$displayName = static function (array $row, string $prefix): string {
    $real = trim((string)($row[$prefix . '_real_name'] ?? ''));
    return $real !== '' ? $real : ((string)($row[$prefix . '_username'] ?? '') ?: '未知用户');
};

$pageTitle = '故障工单';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head ops-head">
    <div>
        <h2>🚨 故障工单中心</h2>
        <p class="muted">从报障受理、定位、验证到关闭的闭环；SLA 按 7×24 自然时间计算。</p>
    </div>
    <div class="ops-head-actions">
        <a class="btn btn-outline" href="api_monitor.php">📡 接口监控</a>
        <a class="btn btn-primary" href="../user/reports.php">＋ 新建故障报修</a>
    </div>
</div>

<div class="stat-cards ops-stat-cards">
    <div class="stat-card"><b><?= $stats['open'] ?></b><span>未关闭工单</span></div>
    <div class="stat-card stat-danger"><b><?= $stats['p1_open'] ?></b><span>P1 紧急未关闭</span></div>
    <div class="stat-card stat-danger"><b><?= $stats['breached'] ?></b><span>SLA 已超时</span></div>
    <div class="stat-card stat-warning"><b><?= $stats['at_risk'] ?></b><span>SLA 临期</span></div>
    <div class="stat-card"><b><?= $stats['escalated_open'] ?></b><span>已升级上报</span></div>
</div>

<div class="card ops-filter-card">
    <div class="tabs ops-tabs">
        <a class="tab <?= $filter === '' ? 'active' : '' ?>" href="<?= e($link(['status' => '', 'page' => ''])) ?>">全部 (<?= $stats['total'] ?>)</a>
        <?php foreach (IncidentService::STATUSES as $key => $label): ?>
            <a class="tab <?= $filter === $key ? 'active' : '' ?>" href="<?= e($link(['status' => $key, 'page' => ''])) ?>"><?= e($label) ?> (<?= (int)$stats[$key] ?>)</a>
        <?php endforeach; ?>
    </div>
    <form class="ops-filter" method="get">
        <?php if ($filter !== ''): ?><input type="hidden" name="status" value="<?= e($filter) ?>"><?php endif; ?>
        <select class="input" name="severity" aria-label="优先级">
            <option value="">全部优先级</option>
            <?php foreach (IncidentService::PRIORITIES as $key => $rule): ?>
                <option value="<?= e($key) ?>" <?= $severity === $key ? 'selected' : '' ?>><?= e($rule['label']) ?></option>
            <?php endforeach; ?>
        </select>
        <input class="input" type="text" name="kw" value="<?= e($kw) ?>" placeholder="搜索编号、标题、模块或描述">
        <button class="btn btn-primary" type="submit">筛选</button>
        <label class="check-line ops-check"><input type="checkbox" name="attention" value="1" <?= $attention ? 'checked' : '' ?>> 仅看需关注（临期 / 超时 / 已升级）</label>
        <?php if ($kw !== '' || $severity !== '' || $attention): ?><a class="btn btn-outline" href="<?= e($link(['kw' => '', 'severity' => '', 'attention' => '', 'page' => ''])) ?>">重置</a><?php endif; ?>
    </form>
</div>

<div class="card ops-table-card">
    <div class="table-scroll">
        <table class="table ops-table">
            <thead>
                <tr><th>级别</th><th>故障工单</th><th>模块 / 环境</th><th>状态</th><th>SLA</th><th>负责人</th><th>创建时间</th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <?php $sla = $r['_sla']; ?>
                <tr>
                    <td><span class="sev-chip sev-<?= e($r['severity']) ?>"><?= e(IncidentService::severityLabel($r['severity'])) ?></span></td>
                    <td class="ops-title-cell">
                        <a href="incident.php?id=<?= (int)$r['id'] ?>"><strong><?= e($r['title']) ?></strong></a>
                        <div class="muted"><span class="mono"><?= e($r['incident_no']) ?></span> · <?= e($displayName($r, 'reporter')) ?> 报障</div>
                    </td>
                    <td><?= e($r['module']) ?><div class="muted"><?= e(IncidentService::ENVIRONMENTS[$r['environment']] ?? $r['environment']) ?></div></td>
                    <td>
                        <span class="tag status-<?= e($r['status']) ?>"><?= e(IncidentService::statusLabel($r['status'])) ?></span>
                        <?php if ((int)$r['is_escalated'] === 1): ?><div class="mt-xs"><span class="tag tag-escalated">⚠ 已升级</span></div><?php endif; ?>
                    </td>
                    <td>
                        <span class="sla-pill <?= e(IncidentService::slaCssClass($sla['state'])) ?>"><?= e($sla['label']) ?></span>
                        <div class="muted"><?= e(IncidentService::slaHint($r, $sla)) ?></div>
                    </td>
                    <td><?= e($r['assignee_id'] ? $displayName($r, 'assignee') : '—') ?><div class="muted"><?= $r['assignee_id'] ? '已受理' : '未分配' ?></div></td>
                    <td class="nowrap"><?= e(date('m-d H:i', strtotime($r['created_at']))) ?><div class="muted"><?= e(date('Y', strtotime($r['created_at']))) ?></div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?>
                <tr><td colspan="7"><div class="empty-state"><b>没有符合条件的故障工单</b><span>调整筛选条件，或从用户报障入口提交一条新的故障。</span></div></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1): ?>
    <div class="pager">
        <?php for ($i = 1; $i <= $pages; $i++): ?>
            <a class="page-btn <?= $i === $page ? 'active' : '' ?>" href="<?= e($link(['page' => $i])) ?>"><?= $i ?></a>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
