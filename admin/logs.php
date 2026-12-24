<?php
/**
 * 日志管理（管理员）：查看/清空日志、导出 CSV（文件操作 + fputcsv）。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'clear') {
        db()->exec('TRUNCATE TABLE logs');
        log_action('清空日志', '管理员清空了全部操作日志');
        $success = '日志已清空';
    } elseif ($action === 'export') {
        $rows = db()->query('SELECT * FROM logs ORDER BY id DESC LIMIT 5000')->fetchAll();
        $dir = __DIR__ . '/../data/exports';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $file = $dir . '/logs-' . date('Ymd-His') . '.csv';
        $fp = fopen($file, 'w');
        // 写入 BOM 以便 Excel 正确识别中文
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, ['ID', '用户', '动作', '详情', 'IP', '时间']);
        foreach ($rows as $r) {
            fputcsv($fp, [$r['id'], $r['username'], $r['action'], $r['detail'], $r['ip'], $r['created_at']]);
        }
        fclose($fp);
        log_action('导出日志', '导出日志 CSV');
        $success = '已导出：' . basename($file);
    }
}

$page = max(1, (int)($_GET['page'] ?? 1));
$per = 20;
$offset = ($page - 1) * $per;
$total = (int)db()->query('SELECT COUNT(*) FROM logs')->fetchColumn();
$st = db()->prepare('SELECT * FROM logs ORDER BY id DESC LIMIT ? OFFSET ?');
$st->bindValue(1, $per, PDO::PARAM_INT);
$st->bindValue(2, $offset, PDO::PARAM_INT);
$st->execute();
$logs = $st->fetchAll();
$pages = max(1, (int)ceil($total / $per));

$pageTitle = '日志管理';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>📝 日志管理</h2>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="toolbar">
    <form method="post" onsubmit="return confirm('确认清空所有日志？');">
        <input type="hidden" name="action" value="clear">
        <button class="btn btn-danger" type="submit">清空日志</button>
    </form>
    <form method="post">
        <input type="hidden" name="action" value="export">
        <button class="btn btn-outline" type="submit">📥 导出 CSV</button>
    </form>
</div>

<div class="card">
    <table class="table">
        <thead><tr><th>ID</th><th>用户</th><th>动作</th><th>详情</th><th>IP</th><th>时间</th></tr></thead>
        <tbody>
        <?php foreach ($logs as $l): ?>
            <tr>
                <td><?= $l['id'] ?></td>
                <td><?= e($l['username']) ?></td>
                <td><span class="tag"><?= e($l['action']) ?></span></td>
                <td class="ellipsis" title="<?= e($l['detail']) ?>"><?= e($l['detail']) ?></td>
                <td><?= e($l['ip']) ?></td>
                <td><?= e($l['created_at']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$logs): ?><tr><td colspan="6" class="muted center">暂无日志</td></tr><?php endif; ?>
        </tbody>
    </table>
    <div class="pager">
        <?php for ($i = 1; $i <= $pages; $i++): ?>
            <a class="page-btn <?= $i === $page ? 'active' : '' ?>" href="?page=<?= $i ?>"><?= $i ?></a>
        <?php endfor; ?>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
