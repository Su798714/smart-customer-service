<?php
/**
 * 转人工客服：提交工单。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$subject = clean_text($input['subject'] ?? '');
$desc = clean_text($input['description'] ?? '');
$convId = (int)($input['conv_id'] ?? ($_SESSION['conv_id'] ?? 0));
ApiObserver::start('chat.ticket', [
    'conv_id' => $convId,
    'subject_length' => mb_strlen((string)$subject),
    'description_length' => mb_strlen((string)$desc),
]);

if ($subject === '' || $desc === '') {
    ApiObserver::finish(200, false, '主题和描述不能为空');
    echo json_encode(['ok' => false, 'msg' => '主题和描述不能为空'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    db()->prepare('INSERT INTO tickets (user_id, conversation_id, subject, description) VALUES (?,?,?,?)')
        ->execute([current_user()['id'], $convId, $subject, $desc]);
    log_action('提交工单', "主题：{$subject}");
    ApiObserver::finish(200, true);
    echo json_encode(['ok' => true, 'msg' => '工单已提交，客服将尽快回复您'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    ApiObserver::finish(200, false, $e->getMessage());
    echo json_encode(['ok' => false, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
