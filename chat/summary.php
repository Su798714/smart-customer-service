<?php
/**
 * 后台异步生成会话智能摘要（由结束会话时通过 sendBeacon 触发）。
 * 不阻塞“结束会话”主流程；生成后写入 conversations.summary。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

@set_time_limit(0);
@ignore_user_abort(true); // 页面卸载后仍继续执行

header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}
$convId = (int)($input['conv_id'] ?? 0);
$uid = (int)current_user()['id'];
ApiObserver::start('chat.summary', ['conv_id' => $convId]);

if ($convId <= 0) {
    ApiObserver::finish(200, false, '参数错误');
    echo json_encode(['ok' => false, 'msg' => '参数错误'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 校验归属
$st = db()->prepare('SELECT * FROM conversations WHERE id=? AND user_id=?');
$st->execute([$convId, $uid]);
$conv = $st->fetch();
if (!$conv) {
    ApiObserver::finish(200, false, '会话不存在');
    echo json_encode(['ok' => false, 'msg' => '会话不存在'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 拉取对话内容
$st = db()->prepare('SELECT role, content FROM messages WHERE conversation_id=? ORDER BY id ASC');
$st->execute([$convId]);
$msgs = $st->fetchAll();

if (!$msgs) {
    ApiObserver::finish(200, false, '无对话内容');
    echo json_encode(['ok' => false, 'msg' => '无对话内容'], JSON_UNESCAPED_UNICODE);
    exit;
}

$lines = [];
foreach ($msgs as $m) {
    $who = $m['role'] === 'user' ? '用户' : '客服';
    $lines[] = "{$who}：" . mb_strimwidth($m['content'], 0, 200, '…');
}
$dialog = implode("\n", $lines);

try {
    $summary = SparkClient::chat(
        [['role' => 'user', 'content' => "请用一段话（不超过80字）概括以下客服对话的核心问题与最终结论：\n{$dialog}"]],
        '',
        ['temperature' => 0.3, 'max_tokens' => 200]
    );
} catch (Throwable $e) {
    $summary = '';
}

if ($summary !== '') {
    db()->prepare('UPDATE conversations SET summary=? WHERE id=?')->execute([$summary, $convId]);
}

$summaryOk = $summary !== '';
ApiObserver::finish(200, $summaryOk, $summaryOk ? '' : '摘要生成失败或返回为空');
echo json_encode(['ok' => true, 'summary' => $summary], JSON_UNESCAPED_UNICODE);
