<?php
/**
 * 智能客服 AJAX 接口。
 * 接收 JSON 请求，处理：开始会话 / 发送消息 / 信息选择 / 结束会话（生成摘要）。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();
@set_time_limit(0); // 大模型调用可能较慢，避免 PHP 超时中断

header('Content-Type: application/json; charset=utf-8');

function json_out(array $data): void {
    $ok = !empty($data['ok']);
    ApiObserver::finish(200, $ok, $ok ? '' : (string)($data['msg'] ?? ''));
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function get_conversation(int $id, int $uid): ?array {
    $st = db()->prepare('SELECT * FROM conversations WHERE id=? AND user_id=?');
    $st->execute([$id, $uid]);
    return $st->fetch() ?: null;
}

function save_message(int $convId, string $role, string $content, int $kbHit = 0): void {
    db()->prepare('INSERT INTO messages (conversation_id, role, content, kb_hit) VALUES (?,?,?,?)')
        ->execute([$convId, $role, $content, $kbHit]);
}

function kefu_system_prompt(string $category): string {
    $prompt = "你是「Smart Customer Service」的客服助手，当前服务分类为【{$category}】。"
        . "请用友好、专业、简洁的中文回答，帮助用户解决问题；若无法解决，请建议用户转人工客服。"
        . "回答不要涉及与客服无关的内容。";
    $ctx = get_system_context();
    if ($ctx !== '') {
        $prompt .= "\n\n请严格依据以下背景与产品信息回答用户关于公司、产品的咨询，不要编造未提供的信息：\n" . $ctx;
    }
    return $prompt;
}

function recent_context(int $convId, int $limit = 12): array {
    $st = db()->prepare('SELECT role, content FROM messages WHERE conversation_id=? AND role IN (\'user\',\'assistant\') ORDER BY id DESC LIMIT ?');
    $st->bindValue(1, $convId, PDO::PARAM_INT);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    $rows = array_reverse($st->fetchAll());
    $msgs = [];
    foreach ($rows as $r) {
        $msgs[] = ['role' => $r['role'], 'content' => $r['content']];
    }
    return $msgs;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}
$action = $input['action'] ?? '';
$uid = (int)current_user()['id'];
$traceAction = in_array($action, ['start', 'send', 'select', 'end', 'load'], true) ? $action : 'unknown';
ApiObserver::start('chat.api.' . $traceAction, [
    'action' => is_string($action) ? $action : 'invalid',
    'conv_id' => isset($input['conv_id']) ? (int)$input['conv_id'] : null,
    'chat_type' => isset($input['chat_type']) && is_string($input['chat_type']) ? $input['chat_type'] : null,
    'message_length' => isset($input['message']) && is_string($input['message']) ? mb_strlen($input['message']) : null,
    'category' => isset($input['category']) && is_string($input['category']) ? mb_substr($input['category'], 0, 30) : null,
]);

try {
    switch ($action) {

        /* ---------- 开始会话 ---------- */
        case 'start': {
            $mode = $input['mode'] ?? 'multi';
            if ($mode === 'single') {
                $mode = 'multi'; // 兼容旧数据：单轮/多轮已合并为「对话咨询」
            }
            if (!in_array($mode, ['multi', 'select'], true)) {
                json_out(['ok' => false, 'msg' => '咨询方式无效']);
            }
            $category = clean_text($input['category'] ?? '');
            $authorized = !empty($input['authorized']) ? 1 : 0;
            $tree = require __DIR__ . '/decision_tree.php';
            if ($category === '' || !isset($tree[$category])) {
                $category = '售前咨询';
            }

            db()->prepare('INSERT INTO conversations (user_id, mode, category, authorized) VALUES (?,?,?,?)')
                ->execute([$uid, $mode, $category, $authorized]);
            $convId = (int)db()->lastInsertId();
            $_SESSION['conv_id'] = $convId;
            log_action('开始咨询', "会话 #{$convId} 方式={$mode} 分类={$category}");

            if ($mode === 'select') {
                $greeting = '您好！我已进入【信息选择】服务模式。' . $tree[$category]['question'];
                save_message($convId, 'assistant', $greeting);
                json_out([
                    'ok' => true, 'conv_id' => $convId,
                    'reply' => $greeting,
                    'options' => $tree[$category]['options'],
                ]);
            }
            $greeting = "您好！我是智能客服助手，很高兴为您服务（当前分类：{$category}）。请问有什么可以帮您？";
            save_message($convId, 'assistant', $greeting);
            json_out(['ok' => true, 'conv_id' => $convId, 'reply' => $greeting]);
        }

        /* ---------- 发送普通消息（对话咨询：简单问答 / 智能对话） ---------- */
        case 'send': {
            $convId = (int)($input['conv_id'] ?? ($_SESSION['conv_id'] ?? 0));
            $msg = clean_text($input['message'] ?? '');
            $conv = get_conversation($convId, $uid);
            if (!$conv) {
                json_out(['ok' => false, 'msg' => '会话不存在']);
            }
            if ($msg === '') {
                json_out(['ok' => false, 'msg' => '消息不能为空']);
            }
            save_message($convId, 'user', $msg);

            // 1) 知识库优先命中（创新功能：知识库自动问答）
            $kb = knowledge_lookup($msg);
            if ($kb !== null) {
                save_message($convId, 'assistant', $kb['answer'], 1);
                json_out(['ok' => true, 'reply' => $kb['answer'], 'kb_hit' => 1]);
            }

            // 2) 未命中则调用星火大模型
            // 智能对话携带上下文，简单问答仅发送当前问题
            $chatType = ($input['chat_type'] ?? 'smart') === 'simple' ? 'simple' : 'smart';
            if ($conv['mode'] !== 'select' && $chatType === 'smart') {
                $messages = recent_context($convId);
            } else {
                $messages = [];
            }
            $messages[] = ['role' => 'user', 'content' => $msg];
            $reply = SparkClient::chat($messages, kefu_system_prompt($conv['category']));
            save_message($convId, 'assistant', $reply);
            json_out(['ok' => true, 'reply' => $reply, 'kb_hit' => 0]);
        }

        /* ---------- 信息选择：用户点选选项，直接输出推荐处理建议 ---------- */
        case 'select': {
            $convId = (int)($input['conv_id'] ?? ($_SESSION['conv_id'] ?? 0));
            $option = clean_text($input['option'] ?? '');
            $conv = get_conversation($convId, $uid);
            if (!$conv || $conv['mode'] !== 'select') {
                json_out(['ok' => false, 'msg' => '会话状态错误']);
            }
            $tree = require __DIR__ . '/decision_tree.php';
            $cat = $conv['category'] ?: '售前咨询';
            if ($option === '' || !isset($tree[$cat])) {
                json_out(['ok' => false, 'msg' => '选项无效']);
            }
            save_message($convId, 'user', '我选择：' . $option);

            // 直接依据所选分类与选项生成处理建议，无需用户再补充信息
            $prompt = "用户在【{$cat}】分类下选择了【{$option}】。请据此直接给出针对性的处理方法或建议，不要再追问用户补充信息。";
            $reply = SparkClient::chat([['role' => 'user', 'content' => $prompt]], kefu_system_prompt($cat));
            save_message($convId, 'assistant', $reply);
            json_out(['ok' => true, 'reply' => $reply, 'options' => $tree[$cat]['options']]);
        }

        /* ---------- 结束会话（智能摘要由 summary.php 后台异步生成） ---------- */
        case 'end': {
            $convId = (int)($input['conv_id'] ?? ($_SESSION['conv_id'] ?? 0));
            $solved = !empty($input['solved']) ? 1 : 0;
            $conv = get_conversation($convId, $uid);
            if (!$conv) {
                json_out(['ok' => false, 'msg' => '会话不存在']);
            }

            // 先用首条用户问题作占位摘要，确保结束流程立即完成、不依赖大模型
            $st = db()->prepare("SELECT content FROM messages WHERE conversation_id=? AND role='user' ORDER BY id ASC LIMIT 1");
            $st->execute([$convId]);
            $firstQ = (string)$st->fetchColumn();
            $summary = $firstQ !== '' ? mb_strimwidth($firstQ, 0, 60, '…') : '';

            db()->prepare('UPDATE conversations SET summary=?, solved=?, ended_at=NOW() WHERE id=?')
                ->execute([$summary, $solved, $convId]);
            unset($_SESSION['conv_id']);
            log_action('结束咨询', "会话 #{$convId} 解决={$solved}");
            flash('感谢您的反馈，本次咨询已结束', 'success');
            json_out(['ok' => true, 'summary' => $summary]);
        }

        /* ---------- 加载会话历史消息 ---------- */
        case 'load': {
            $convId = (int)($input['conv_id'] ?? ($_SESSION['conv_id'] ?? 0));
            $conv = get_conversation($convId, $uid);
            if (!$conv) {
                json_out(['ok' => false, 'msg' => '会话不存在']);
            }
            $st = db()->prepare('SELECT role, content, kb_hit FROM messages WHERE conversation_id=? ORDER BY id ASC');
            $st->execute([$convId]);

            $options = [];
            if ($conv['mode'] === 'select') {
                $tree = require __DIR__ . '/decision_tree.php';
                $cat = $conv['category'] ?: '售前咨询';
                if (isset($tree[$cat])) {
                    $options = $tree[$cat]['options'];
                }
            }
            json_out(['ok' => true, 'messages' => $st->fetchAll(), 'options' => $options]);
        }

        default:
            json_out(['ok' => false, 'msg' => '未知操作']);
    }
} catch (Throwable $e) {
    json_out(['ok' => false, 'msg' => $e->getMessage()]);
}
