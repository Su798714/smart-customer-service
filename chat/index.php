<?php
/**
 * 智能客服主界面。
 * 咨询方式：① 对话咨询（简单问答 / 智能对话可切换）② 信息选择。
 * 包含：用户信息授权、服务分类选择、转人工客服、服务反馈调查。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

$tree = require __DIR__ . '/decision_tree.php';
$categories = array_keys($tree);

// 快捷测试问题（按对话模式分组，随「简单问答/智能对话」切换显示）
$quickQuestions = [
    '简单问答' => [
        '如何重置密码？',
        '你们有哪些产品？',
        '扫地机器人多少钱？',
    ],
    '智能对话' => [
        '你们有扫地机器人吗？',
        '它支持远程控制吗？',
    ],
];

// 读取当前会话（Session 中记录）
$activeConv = null;
if (!empty($_SESSION['conv_id'])) {
    $st = db()->prepare('SELECT * FROM conversations WHERE id=? AND user_id=?');
    $st->execute([(int)$_SESSION['conv_id'], current_user()['id']]);
    $activeConv = $st->fetch();
    if (!$activeConv) {
        unset($_SESSION['conv_id']);
    }
}

$pageTitle = '智能客服';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>💬 智能客服</h2>
</div>

<?php if (!$activeConv): ?>
<!-- ============ 开始咨询面板 ============ -->
<div class="chat-start">
    <div class="card">
        <h3>开始新的咨询</h3>
        <form id="startForm" class="start-form">
            <div class="form-row">
                <label>咨询方式</label>
                <div class="mode-cards">
                    <label class="mode-card">
                        <input type="radio" name="mode" value="multi" checked>
                        <b>💬 对话咨询</b>
                        <small>简单问答 / 智能对话可切换</small>
                    </label>
                    <label class="mode-card">
                        <input type="radio" name="mode" value="select">
                        <b>🎯 信息选择</b>
                        <small>机器人引导选择，推荐处理方法</small>
                    </label>
                </div>
            </div>
            <div class="form-row">
                <label>服务分类</label>
                <select class="input" name="category" id="category">
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= e($c) ?>"><?= e($c) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-row">
                <label class="check-line">
                    <input type="checkbox" name="authorized" id="authorized" checked>
                    授权使用我的信息（仅用于本次咨询，提供更精准服务）
                </label>
            </div>
            <button type="submit" class="btn btn-primary btn-lg" id="startBtn">🚀 开始咨询</button>
        </form>
    </div>
</div>
<?php else: ?>
<!-- ============ 聊天面板 ============ -->
<div class="chat-panel" id="chatPanel"
     data-conv="<?= (int)$activeConv['id'] ?>"
     data-mode="<?= e($activeConv['mode']) ?>">
    <div class="chat-header">
        <div class="chat-meta">
            <span class="tag"><?= $activeConv['mode'] === 'select' ? '🎯 信息选择' : '💬 对话咨询' ?></span>
            <span class="tag tag-blue"><?= e($activeConv['category']) ?></span>
            <?php if ($activeConv['authorized']): ?><span class="tag tag-green">已授权</span><?php endif; ?>
        </div>
        <div class="chat-actions">
            <a class="btn btn-sm btn-outline" href="../user/reports.php">🚨 系统报障</a>
            <button class="btn btn-sm btn-outline" id="humanBtn">🎫 转人工客服</button>
            <button class="btn btn-sm btn-danger" id="endBtn">⏹ 结束会话</button>
        </div>
    </div>

    <?php if ($activeConv['mode'] !== 'select'): ?>
    <div class="chat-toolbar">
        <div class="seg-toggle" id="chatTypeToggle">
            <button class="seg-btn" type="button" data-type="simple"><span class="seg-ico">✍️</span>简单问答</button>
            <button class="seg-btn active" type="button" data-type="smart"><span class="seg-ico">🧠</span>智能对话</button>
        </div>
        <span class="seg-hint" id="chatTypeHint">智能对话：结合上下文语境连续交流</span>
    </div>
    <?php endif; ?>

    <div class="chat-body" id="chatBody"></div>

    <div class="chat-footer">
        <div class="option-row" id="optionRow" style="display:none;"></div>
        <?php if ($activeConv['mode'] !== 'select'): ?>
        <div class="quick-questions" id="quickQuestions"></div>
        <div class="input-row">
            <input class="input" id="chatInput" type="text" placeholder="请输入您的问题…" autocomplete="off">
            <button class="btn btn-primary" id="sendBtn">发送</button>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- 服务反馈调查弹窗 -->
<div class="modal-mask survey-modal" id="surveyModal" style="display:none;">
    <div class="modal">
        <h3>📋 服务反馈</h3>
        <p class="muted">本次咨询是否解决了您的问题？</p>
        <div class="survey-actions">
            <button class="btn btn-outline" id="surveyNo">😔 未解决</button>
            <button class="btn btn-primary" id="surveyYes">😊 已解决</button>
        </div>
    </div>
</div>

<!-- 转人工客服弹窗 -->
<div class="modal-mask" id="humanModal" style="display:none;">
    <div class="modal">
        <h3>🎫 转人工客服</h3>
        <p class="muted">机器人无法解决时，可提交工单，客服人员会尽快回复。</p>
        <label>问题主题</label>
        <input class="input" id="ticketSubject" placeholder="例如：退款进度咨询">
        <label>问题描述</label>
        <textarea class="input" id="ticketDesc" rows="4" placeholder="请描述您遇到的问题"></textarea>
        <div class="modal-actions">
            <button class="btn btn-outline" id="cancelTicket">取消</button>
            <button class="btn btn-primary" id="submitTicket">提交工单</button>
        </div>
    </div>
</div>

<script>
window.CHAT_STATE = {
    convId: <?= (int)$activeConv['id'] ?>,
    mode: <?= json_encode($activeConv['mode']) ?>,
    api: 'api.php',
    ticketApi: 'ticket.php',
    quickQuestions: <?= json_encode($quickQuestions) ?>
};
</script>
<?php endif; ?>
<script src="../assets/js/chat.js?v=<?= @filemtime(__DIR__ . '/../assets/js/chat.js') ?>"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
