<?php
/**
 * 智能客服流式接口（SSE）：对话咨询 / 信息选择 统一流式输出。
 * 知识库命中时一次性返回；未命中时通过 SSE 逐段输出大模型生成内容，降低等待焦虑。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

// 大模型响应可能较慢，解除 PHP 执行时间限制
@set_time_limit(0);
@ini_set('zlib.output_compression', 'Off');
while (ob_get_level()) { @ob_end_clean(); }

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no');

function sse(array $data): void {
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
    @ob_flush();
    flush();
}

function get_conv(int $id, int $uid): ?array {
    $st = db()->prepare('SELECT * FROM conversations WHERE id=? AND user_id=?');
    $st->execute([$id, $uid]);
    return $st->fetch() ?: null;
}

function save_msg(int $convId, string $role, string $content, int $kbHit = 0): void {
    db()->prepare('INSERT INTO messages (conversation_id, role, content, kb_hit) VALUES (?,?,?,?)')
        ->execute([$convId, $role, $content, $kbHit]);
}

function kefu_prompt(string $category): string {
    $prompt = "你是「Smart Customer Service」的客服助手，当前服务分类为【{$category}】。"
        . "请用友好、专业、简洁的中文回答，帮助用户解决问题；若无法解决，请建议用户转人工客服。"
        . "回答不要涉及与客服无关的内容。";
    $ctx = get_system_context();
    if ($ctx !== '') {
        $prompt .= "\n\n请严格依据以下背景与产品信息回答用户关于公司、产品的咨询，不要编造未提供的信息：\n" . $ctx;
    }
    return $prompt;
}

function recent_ctx(int $convId, int $limit = 12): array {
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
$uid = (int)current_user()['id'];
$convId = (int)($input['conv_id'] ?? ($_SESSION['conv_id'] ?? 0));
$action = $input['action'] ?? 'send'; // send=对话咨询, select=信息选择
ApiObserver::start('chat.stream', [
    'action' => is_string($action) ? $action : 'invalid',
    'conv_id' => $convId,
    'chat_type' => isset($input['chat_type']) && is_string($input['chat_type']) ? $input['chat_type'] : null,
    'message_length' => isset($input['message']) && is_string($input['message']) ? mb_strlen($input['message']) : null,
]);
$streamFail = static function (string $message): void {
    ApiObserver::finish(200, false, $message);
    sse(['type' => 'error', 'msg' => $message]);
    exit;
};

$conv = get_conv($convId, $uid);
if (!$conv) {
    $streamFail('会话不存在，请重新开始咨询');
}

$messages = [];
$system = kefu_prompt($conv['category'] ?: '售前咨询');
$doneOptions = null;

if ($action === 'select') {
    /* ---------- 信息选择：点选选项 → 直接流式输出建议 ---------- */
    if ($conv['mode'] !== 'select') {
        $streamFail('会话状态错误');
    }
    $option = clean_text($input['option'] ?? '');
    $tree = require __DIR__ . '/decision_tree.php';
    $cat = $conv['category'] ?: '售前咨询';
    if ($option === '' || !isset($tree[$cat])) {
        $streamFail('选项无效');
    }
    save_msg($convId, 'user', '我选择：' . $option);
    $messages[] = ['role' => 'user', 'content' => "用户在【{$cat}】分类下选择了【{$option}】。请据此直接给出针对性的处理方法或建议，不要再追问用户补充信息。"];
    $system = kefu_prompt($cat);
    $doneOptions = $tree[$cat]['options'];
} else {
    /* ---------- 对话咨询：知识库优先命中，未命中则流式生成 ---------- */
    $msg = clean_text($input['message'] ?? '');
    if ($msg === '') {
        $streamFail('消息不能为空');
    }
    save_msg($convId, 'user', $msg);

    // 1) 知识库优先命中 → 一次性返回（秒回）
    $kb = knowledge_lookup($msg);
    if ($kb !== null) {
        save_msg($convId, 'assistant', $kb['answer'], 1);
        ApiObserver::finish(200, true);
        sse(['type' => 'delta', 'content' => $kb['answer'], 'kb_hit' => 1]);
        sse(['type' => 'done', 'kb_hit' => 1]);
        exit;
    }

    // 2) 未命中 → 大模型流式生成（智能对话携带上下文，简单问答仅当前问题）
    $chatType = ($input['chat_type'] ?? 'smart') === 'simple' ? 'simple' : 'smart';
    $messages = ($conv['mode'] !== 'select' && $chatType === 'smart') ? recent_ctx($convId) : [];
    $messages[] = ['role' => 'user', 'content' => $msg];
}

/* ---------- 大模型流式生成（对话/信息选择共用） ---------- */
$cfg = config('spark');
if (empty($cfg['api_password']) || $cfg['api_password'] === 'YOUR_APIPASSWORD_HERE') {
    $streamFail('尚未配置星火大模型密钥');
}

array_unshift($messages, ['role' => 'system', 'content' => $system]);

$payload = [
    'model'                 => $cfg['model'],
    'messages'              => $messages,
    'stream'                => true,
    'temperature'           => $cfg['temperature'],
    'max_completion_tokens' => $cfg['max_tokens'],
];

$buffer = '';
$full = '';

$ch = curl_init($cfg['endpoint']);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $cfg['api_password'],
        'Accept: text/event-stream',
    ],
    CURLOPT_TIMEOUT        => (int)$cfg['timeout'],
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$buffer, &$full) {
        $buffer .= $chunk;
        while (($p = strpos($buffer, "\n")) !== false) {
            $line = trim(substr($buffer, 0, $p));
            $buffer = substr($buffer, $p + 1);
            if (strpos($line, 'data:') !== 0) {
                continue;
            }
            $data = trim(substr($line, 5));
            if ($data === '' || $data === '[DONE]') {
                continue;
            }
            $j = json_decode($data, true);
            if (!is_array($j)) {
                continue;
            }
            $delta = $j['choices'][0]['delta']['content'] ?? ($j['choices'][0]['message']['content'] ?? '');
            if (is_array($delta)) {
                $delta = implode('', array_column($delta, 'text') ?: []);
            }
            if ($delta !== '' && is_string($delta)) {
                $full .= $delta;
                sse(['type' => 'delta', 'content' => $delta]);
            }
        }
        return strlen($chunk);
    },
]);

$ok = curl_exec($ch);
$err = curl_error($ch);
$http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($ok === false || $err !== '') {
    $streamFail('请求大模型失败，请稍后重试（' . $err . '）');
}
if ($http >= 400) {
    $streamFail('大模型接口返回 HTTP ' . $http . '，请检查密钥或稍后重试');
}

// 极少数情况下流式没有产出内容，做一次非流式兜底
if ($full === '') {
    try {
        $full = SparkClient::chat($messages);
        if ($full !== '') {
            sse(['type' => 'delta', 'content' => $full]);
        }
    } catch (Throwable $e) {
        $full = '';
    }
}

$streamOk = $full !== '';
if ($streamOk) {
    save_msg($convId, 'assistant', $full, 0);
}
ApiObserver::finish(200, $streamOk, $streamOk ? '' : '模型返回内容为空');
sse(['type' => 'done', 'kb_hit' => 0, 'options' => $doneOptions]);
