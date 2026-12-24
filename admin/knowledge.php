<?php
/**
 * 知识库管理（管理员）——创新功能：知识库自动问答 + 自学习。
 * 支持：增删改查、启用/停用、导出 JSON、把大模型回答“学习”收录进知识库。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

$error = '';
$success = '';
$tab = $_GET['tab'] ?? 'list'; // list | candidates

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add') {
            $q = clean_text($_POST['question'] ?? '');
            $a = clean_text($_POST['answer'] ?? '');
            $cat = clean_text($_POST['category'] ?? '通用');
            if ($q === '' || $a === '') {
                $error = '问题和答案不能为空';
            } else {
                db()->prepare('INSERT INTO knowledge (question,answer,category) VALUES (?,?,?)')->execute([$q, $a, $cat]);
                log_action('新增知识', $q);
                $success = '知识条目已添加';
            }
        } elseif ($action === 'update') {
            $id = (int)($_POST['id'] ?? 0);
            $q = clean_text($_POST['question'] ?? '');
            $a = clean_text($_POST['answer'] ?? '');
            $cat = clean_text($_POST['category'] ?? '通用');
            db()->prepare('UPDATE knowledge SET question=?,answer=?,category=? WHERE id=?')->execute([$q, $a, $cat, $id]);
            log_action('编辑知识', "知识 #{$id}");
            $success = '知识条目已更新';
        } elseif ($action === 'toggle') {
            $id = (int)($_POST['id'] ?? 0);
            db()->exec("UPDATE knowledge SET status = 1 - status WHERE id = {$id}");
            $success = '状态已切换';
        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            db()->prepare('DELETE FROM knowledge WHERE id=?')->execute([$id]);
            log_action('删除知识', "知识 #{$id}");
            $success = '已删除';
        } elseif ($action === 'learn') {
            // 自学习：把候选问答收录进知识库
            $q = clean_text($_POST['question'] ?? '');
            $a = clean_text($_POST['answer'] ?? '');
            $cat = clean_text($_POST['category'] ?? '通用');
            if ($q === '' || $a === '') {
                $error = '问题和答案不能为空';
            } else {
                db()->prepare('INSERT INTO knowledge (question,answer,category) VALUES (?,?,?)')->execute([$q, $a, $cat]);
                log_action('学习收录', $q);
                $success = '已学习收录进知识库';
            }
        } elseif ($action === 'dismiss') {
            // 删除待收录候选：记录其消息 ID，之后不再出现在候选列表
            $mid = (int)($_POST['message_id'] ?? 0);
            if ($mid > 0) {
                db()->prepare('INSERT IGNORE INTO dismissed_candidates (message_id) VALUES (?)')->execute([$mid]);
                log_action('删除待收录', "忽略候选消息 #{$mid}");
                $success = '已删除该待收录问答';
            }
        } elseif ($action === 'export') {
            $rows = db()->query('SELECT question,answer,category,hits FROM knowledge ORDER BY hits DESC')->fetchAll();
            $dir = __DIR__ . '/../data/exports';
            if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
            $file = $dir . '/knowledge-' . date('Ymd-His') . '.json';
            file_put_contents($file, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            log_action('导出知识库', '导出 JSON');
            $success = '已导出：' . basename($file);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// 知识库列表
$kw = clean_text($_GET['kw'] ?? '');
$sql = 'SELECT * FROM knowledge';
$params = [];
if ($kw !== '') {
    $sql .= ' WHERE question LIKE ? OR answer LIKE ?';
    $params = ["%$kw%", "%$kw%"];
}
$sql .= ' ORDER BY id DESC';
$st = db()->prepare($sql);
$st->execute($params);
$items = $st->fetchAll();

// 待收录候选：大模型回答（kb_hit=0）与其前面的用户问题配对；已存在于知识库或已被删除的问题不再收录
$candidates = [];
// 知识库中已有的全部问题（删除后即从该集合消失，从而重新出现在候选中）
$existingQuestions = db()->query('SELECT question FROM knowledge')->fetchAll(PDO::FETCH_COLUMN);
// 已被管理员手动删除（忽略）的候选消息 ID
$dismissedIds = db()->query('SELECT message_id FROM dismissed_candidates')->fetchAll(PDO::FETCH_COLUMN);
$dismissedSet = array_flip($dismissedIds);
$st = db()->query('SELECT m.id AS mid, m.conversation_id, m.role, m.content, c.category
                   FROM messages m JOIN conversations c ON c.id = m.conversation_id
                   WHERE m.role IN (\'user\',\'assistant\') ORDER BY m.conversation_id DESC, m.id ASC LIMIT 800');
$lastUser = [];
foreach ($st->fetchAll() as $row) {
    $cid = $row['conversation_id'];
    if ($row['role'] === 'user') {
        $lastUser[$cid] = $row['content'];
    } elseif (isset($lastUser[$cid])) {
        // 跳过已被删除（忽略）的候选
        if (isset($dismissedSet[$row['mid']])) {
            unset($lastUser[$cid]);
            continue;
        }
        $q = $lastUser[$cid];
        // 去重：若与知识库已有问题相似，则跳过（删除后不再命中，即可重新出现）
        $dup = false;
        foreach ($existingQuestions as $eq) {
            if ($eq !== '' && (text_similarity($q, $eq) >= 0.55 || mb_strpos($eq, $q) !== false || mb_strpos($q, $eq) !== false)) {
                $dup = true;
                break;
            }
        }
        if (!$dup) {
            $candidates[] = [
                'question' => mb_strimwidth($q, 0, 60, '…'),
                'answer' => mb_strimwidth($row['content'], 0, 120, '…'),
                'question_full' => $q,
                'answer_full' => $row['content'],
                'category' => $row['category'],
                'message_id' => (int)$row['mid'],
            ];
        }
        unset($lastUser[$cid]); // 每个会话只取最近一条候选
    }
}
$candidates = array_slice($candidates, 0, 20);

$pageTitle = '知识库管理';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>📚 知识库管理</h2>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="tabs">
    <a class="tab <?= $tab === 'list' ? 'active' : '' ?>" href="?tab=list">知识条目 (<?= count($items) ?>)</a>
    <a class="tab <?= $tab === 'candidates' ? 'active' : '' ?>" href="?tab=candidates">待收录问答 (<?= count($candidates) ?>)</a>
</div>

<?php if ($tab === 'list'): ?>
<form class="search-bar" method="get">
    <input type="hidden" name="tab" value="list">
    <input class="input" type="text" name="kw" value="<?= e($kw) ?>" placeholder="搜索问题或答案">
    <button class="btn btn-primary" type="submit">搜索</button>
    <button class="btn btn-outline" type="submit" form="exportForm">📥 导出 JSON</button>
</form>
<form id="exportForm" method="post" style="display:none;"><input type="hidden" name="action" value="export"></form>

<div class="grid-2">
    <div class="card">
        <h3>知识条目</h3>
        <table class="table">
            <thead><tr><th>ID</th><th>问题</th><th>分类</th><th>命中</th><th>状态</th><th>操作</th></tr></thead>
            <tbody>
            <?php foreach ($items as $k): ?>
                <tr>
                    <td><?= $k['id'] ?></td>
                    <td class="ellipsis" title="<?= e($k['question']) ?>"><?= e($k['question']) ?></td>
                    <td><span class="tag tag-blue"><?= e($k['category']) ?></span></td>
                    <td><?= $k['hits'] ?></td>
                    <td><?= $k['status'] ? '✅ 启用' : '⛔ 停用' ?></td>
                    <td class="op-btns">
                        <a class="btn btn-sm btn-outline" href="?tab=list&edit=<?= $k['id'] ?>&kw=<?= e($kw) ?>">编辑</a>
                        <form method="post" style="display:inline">
                            <input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $k['id'] ?>">
                            <button class="btn btn-sm btn-outline" type="submit"><?= $k['status'] ? '停用' : '启用' ?></button>
                        </form>
                        <form method="post" style="display:inline" onsubmit="return confirm('确认删除？');">
                            <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $k['id'] ?>">
                            <button class="btn btn-sm btn-danger" type="submit">删除</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$items): ?><tr><td colspan="6" class="muted center">暂无知识条目</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="card">
        <?php
        $editItem = null;
        if (isset($_GET['edit'])) {
            $e = db()->prepare('SELECT * FROM knowledge WHERE id=?');
            $e->execute([(int)$_GET['edit']]);
            $editItem = $e->fetch();
        }
        ?>
        <h3><?= $editItem ? '编辑知识' : '添加知识' ?></h3>
        <form method="post">
            <input type="hidden" name="action" value="<?= $editItem ? 'update' : 'add' ?>">
            <?php if ($editItem): ?><input type="hidden" name="id" value="<?= $editItem['id'] ?>"><?php endif; ?>
            <label>问题</label>
            <input class="input" type="text" name="question" value="<?= e($editItem['question'] ?? '') ?>" required>
            <label>答案</label>
            <textarea class="input" name="answer" rows="4" required><?= e($editItem['answer'] ?? '') ?></textarea>
            <label>分类</label>
            <input class="input" type="text" name="category" value="<?= e($editItem['category'] ?? '通用') ?>">
            <button class="btn btn-primary mt" type="submit"><?= $editItem ? '保存修改' : '添加' ?></button>
        </form>
    </div>
</div>

<?php else: ?>
<div class="card">
    <h3>待收录问答（大模型回答 · 自学习）</h3>
    <?php if (!$candidates): ?><p class="muted">暂无候选</p><?php endif; ?>
    <?php foreach ($candidates as $i => $c): ?>
    <div class="candidate">
        <div class="candidate-q"><b>Q：</b><?= e($c['question']) ?></div>
        <div class="candidate-a"><b>A：</b><?= e($c['answer']) ?></div>
        <div class="candidate-actions">
            <form method="post">
                <input type="hidden" name="action" value="learn">
                <input type="hidden" name="question" value="<?= e($c['question_full']) ?>">
                <input type="hidden" name="answer" value="<?= e($c['answer_full']) ?>">
                <input type="hidden" name="category" value="<?= e($c['category']) ?>">
                <button class="btn btn-sm btn-primary" type="submit">📥 学习收录</button>
            </form>
            <form method="post" onsubmit="return confirm('确认删除该待收录问答？删除后不再显示。');">
                <input type="hidden" name="action" value="dismiss">
                <input type="hidden" name="message_id" value="<?= (int)$c['message_id'] ?>">
                <button class="btn btn-sm btn-outline" type="submit">🗑 删除</button>
            </form>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
