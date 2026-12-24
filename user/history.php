<?php
/**
 * 历史咨询记录：会话列表；点击某条会话弹出详情弹窗（含对话内容与摘要）。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

$user = current_user();
$modeMap = ['single' => '对话咨询', 'multi' => '对话咨询', 'select' => '信息选择'];

// 会话列表（分页）
$page = max(1, (int)($_GET['page'] ?? 1));
$per = 10;
$offset = ($page - 1) * $per;

$count = db()->prepare('SELECT COUNT(*) FROM conversations WHERE user_id=?');
$count->execute([$user['id']]);
$total = (int)$count->fetchColumn();

$st = db()->prepare('SELECT * FROM conversations WHERE user_id=? ORDER BY created_at DESC LIMIT ? OFFSET ?');
$st->bindValue(1, $user['id'], PDO::PARAM_INT);
$st->bindValue(2, $per, PDO::PARAM_INT);
$st->bindValue(3, $offset, PDO::PARAM_INT);
$st->execute();
$convs = $st->fetchAll();

$pages = max(1, (int)ceil($total / $per));
$pageTitle = '历史咨询记录';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>🕘 历史咨询记录</h2>
</div>

<div class="card">
    <table class="table">
        <thead>
            <tr><th>时间</th><th>方式</th><th>服务分类</th><th>解决</th><th>摘要</th><th>操作</th></tr>
        </thead>
        <tbody>
        <?php if (!$convs): ?>
            <tr><td colspan="6" class="muted center">暂无咨询记录，<a href="../chat/index.php">去咨询</a></td></tr>
        <?php endif; ?>
        <?php foreach ($convs as $c): ?>
            <tr class="clickable-row" data-id="<?= $c['id'] ?>">
                <td><?= e($c['created_at']) ?></td>
                <td><span class="tag"><?= e($modeMap[$c['mode']] ?? $c['mode']) ?></span></td>
                <td><?= e($c['category'] ?: '-') ?></td>
                <td><?= $c['solved'] ? '✅' : '❓' ?></td>
                <td class="ellipsis" title="<?= e($c['summary'] ?? '') ?>"><?= e(mb_strimwidth($c['summary'] ?? '暂无摘要', 0, 36, '…')) ?></td>
                <td><button class="btn btn-sm btn-outline" type="button">查看</button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="pager">
        <?php for ($i = 1; $i <= $pages; $i++): ?>
            <a class="page-btn <?= $i === $page ? 'active' : '' ?>" href="?page=<?= $i ?>"><?= $i ?></a>
        <?php endfor; ?>
    </div>
</div>

<!-- 详情弹窗 -->
<div class="modal-mask history-modal" id="detailModal" style="display:none;">
    <div class="modal">
        <h3>💬 对话详情</h3>
        <div class="detail-meta" id="detailMeta"></div>
        <div id="detailSummary" style="display:none;" class="summary-box"></div>
        <div class="chat-log" id="detailBody"></div>
        <div class="modal-actions">
            <button class="btn btn-outline" id="closeDetail">关闭</button>
        </div>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('detailModal');
    var meta = document.getElementById('detailMeta');
    var summary = document.getElementById('detailSummary');
    var body = document.getElementById('detailBody');

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML.replace(/\n/g, '<br>');
    }

    function openDetail(id) {
        meta.innerHTML = '加载中…';
        summary.style.display = 'none';
        body.innerHTML = '';
        modal.style.display = 'flex';
        fetch('detail.php?id=' + id).then(function (r) { return r.json(); }).then(function (res) {
            if (!res.ok) { body.innerHTML = '<p class="muted">' + esc(res.msg) + '</p>'; return; }
            var c = res.conv;
            meta.innerHTML =
                '<span class="tag">' + esc(c.mode) + '</span>' +
                '<span class="tag tag-blue">' + esc(c.category || '未分类') + '</span>' +
                '<span class="tag ' + (c.solved ? 'tag-green' : 'tag-red') + '">' + (c.solved ? '已解决' : '未解决') + '</span>' +
                '<span class="muted">' + esc(c.created_at) + '</span>';
            if (c.summary) {
                summary.style.display = 'block';
                summary.innerHTML = '📌 会话摘要：' + esc(c.summary);
            }
            if (!res.messages.length) { body.innerHTML = '<p class="muted">暂无对话内容</p>'; return; }
            res.messages.forEach(function (m) {
                var wrap = document.createElement('div');
                wrap.className = 'msg ' + (m.role === 'user' ? 'msg-user' : (m.role === 'system' ? 'msg-system' : 'msg-bot'));
                var bubble = document.createElement('div');
                bubble.className = 'msg-bubble';
                bubble.innerHTML = esc(m.content);
                wrap.appendChild(bubble);
                if (m.role === 'assistant' && m.kb_hit) {
                    var t = document.createElement('div');
                    t.className = 'msg-tag';
                    t.textContent = '⚡ 知识库命中';
                    wrap.appendChild(t);
                }
                body.appendChild(wrap);
            });
        });
    }

    document.querySelectorAll('.clickable-row').forEach(function (row) {
        row.addEventListener('click', function () {
            openDetail(row.getAttribute('data-id'));
        });
    });
    document.getElementById('closeDetail').addEventListener('click', function () {
        modal.style.display = 'none';
    });
    modal.addEventListener('click', function (ev) {
        if (ev.target === modal) { modal.style.display = 'none'; }
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
