<?php
/**
 * 工单管理（管理员）：处理用户“转人工客服”提交的工单。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'reply') {
            $reply = clean_text($_POST['reply'] ?? '');
            $status = $_POST['status'] ?? 'processing';
            if ($reply === '') {
                $error = '回复内容不能为空';
            } else {
                db()->prepare('UPDATE tickets SET reply=?, status=? WHERE id=?')->execute([$reply, $status, $id]);
                log_action('回复工单', "工单 #{$id}");
                $success = '已回复工单';
            }
        } elseif ($action === 'status') {
            $status = $_POST['status'] ?? 'pending';
            db()->prepare('UPDATE tickets SET status=? WHERE id=?')->execute([$status, $id]);
            $success = '状态已更新';
        } elseif ($action === 'delete') {
            db()->prepare('DELETE FROM tickets WHERE id=?')->execute([$id]);
            log_action('删除工单', "工单 #{$id}");
            $success = '工单已删除';
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$filter = $_GET['status'] ?? '';
$sql = 'SELECT t.*, u.username FROM tickets t JOIN users u ON u.id = t.user_id';
$params = [];
if (in_array($filter, ['pending', 'processing', 'resolved'], true)) {
    $sql .= ' WHERE t.status = ?';
    $params[] = $filter;
}
$sql .= ' ORDER BY t.id DESC';
$st = db()->prepare($sql);
$st->execute($params);
$tickets = $st->fetchAll();

$statusMap = ['pending' => '待处理', 'processing' => '处理中', 'resolved' => '已解决'];

$pageTitle = '工单管理';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>🎫 工单管理</h2>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="tabs">
    <a class="tab <?= $filter === '' ? 'active' : '' ?>" href="tickets.php">全部 (<?= count($tickets) ?>)</a>
    <?php foreach ($statusMap as $key => $label): ?>
        <a class="tab <?= $filter === $key ? 'active' : '' ?>" href="tickets.php?status=<?= $key ?>"><?= $label ?></a>
    <?php endforeach; ?>
</div>

<div class="grid-2">
    <div class="card">
        <h3>工单列表</h3>
        <table class="table">
            <thead><tr><th>ID</th><th>用户</th><th>主题</th><th>状态</th><th>时间</th></tr></thead>
            <tbody>
            <?php foreach ($tickets as $t): ?>
                <tr>
                    <td><?= $t['id'] ?></td>
                    <td><?= e($t['username']) ?></td>
                    <td class="ellipsis" title="<?= e($t['subject']) ?>"><a href="?id=<?= $t['id'] ?>"><?= e($t['subject']) ?></a></td>
                    <td><span class="tag tag-<?= $t['status'] ?>"><?= e($statusMap[$t['status']]) ?></span></td>
                    <td><?= e($t['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$tickets): ?><tr><td colspan="5" class="muted center">暂无工单</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="card">
        <?php
        $detail = null;
        if (isset($_GET['id'])) {
            $d = db()->prepare('SELECT t.*, u.username FROM tickets t JOIN users u ON u.id=t.user_id WHERE t.id=?');
            $d->execute([(int)$_GET['id']]);
            $detail = $d->fetch();
        }
        ?>
        <h3>工单详情</h3>
        <?php if (!$detail): ?>
            <p class="muted">请从左侧选择工单查看</p>
        <?php else: ?>
            <div class="detail-meta">
                <span class="tag"><?= e($detail['username']) ?></span>
                <span class="tag tag-<?= $detail['status'] ?>"><?= e($statusMap[$detail['status']]) ?></span>
                <span class="muted"><?= e($detail['created_at']) ?></span>
            </div>
            <h4><?= e($detail['subject']) ?></h4>
            <p class="ticket-desc"><?= nl2br(e($detail['description'])) ?></p>
            <?php if ($detail['reply']): ?>
                <div class="summary-box">💬 已回复：<?= nl2br(e($detail['reply'])) ?></div>
            <?php endif; ?>
            <form method="post" class="mt">
                <input type="hidden" name="action" value="reply">
                <input type="hidden" name="id" value="<?= $detail['id'] ?>">
                <label>回复内容</label>
                <textarea class="input" name="reply" rows="4" required><?= e($detail['reply']) ?></textarea>
                <label>状态</label>
                <select class="input" name="status">
                    <?php foreach ($statusMap as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $detail['status'] === $key ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="btn btn-primary mt" type="submit">保存回复</button>
            </form>
            <form method="post" onsubmit="return confirm('确认删除该工单？');">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $detail['id'] ?>">
                <button class="btn btn-danger mt" type="submit">删除工单</button>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
