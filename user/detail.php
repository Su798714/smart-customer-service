<?php
/**
 * 历史记录详情 AJAX 接口：返回当前用户的某次会话详情（元信息 + 消息 + 摘要）。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

$id = (int)($_GET['id'] ?? 0);
$uid = (int)current_user()['id'];
ApiObserver::start('user.detail', ['conversation_id' => $id]);

$modeMap = ['single' => '对话咨询', 'multi' => '对话咨询', 'select' => '信息选择'];

if ($id <= 0) {
    ApiObserver::finish(200, false, '参数错误');
    echo json_encode(['ok' => false, 'msg' => '参数错误'], JSON_UNESCAPED_UNICODE);
    exit;
}

$st = db()->prepare('SELECT * FROM conversations WHERE id=? AND user_id=?');
$st->execute([$id, $uid]);
$conv = $st->fetch();

if (!$conv) {
    ApiObserver::finish(200, false, '记录不存在');
    echo json_encode(['ok' => false, 'msg' => '记录不存在'], JSON_UNESCAPED_UNICODE);
    exit;
}

$m = db()->prepare('SELECT role, content, kb_hit FROM messages WHERE conversation_id=? ORDER BY id ASC');
$m->execute([$id]);
$messages = $m->fetchAll();

ApiObserver::finish(200, true);
echo json_encode([
    'ok' => true,
    'conv' => [
        'id' => $conv['id'],
        'mode' => $modeMap[$conv['mode']] ?? $conv['mode'],
        'category' => $conv['category'],
        'created_at' => $conv['created_at'],
        'solved' => (int)$conv['solved'],
        'summary' => $conv['summary'],
    ],
    'messages' => $messages,
], JSON_UNESCAPED_UNICODE);
