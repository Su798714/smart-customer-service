<?php
/**
 * 公共工具函数集合：重定向、消息提示、鉴权、日志、正则校验、知识库匹配等。
 */
declare(strict_types=1);

/* ---------------- 重定向 & 消息 ---------------- */

/** HTTP 重定向（PHP 重定向知识点）。 */
function redirect(string $url): void {
    header('Location: ' . $url);
    exit;
}

/** 写入一次性提示消息到 Session。 */
function flash(string $msg, string $type = 'info'): void {
    $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
}

/** 取出并清空提示消息。 */
function pull_flash(): array {
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/** HTML 转义，防止 XSS。 */
function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** 生成/读取当前会话的 CSRF Token。 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
}

/** 输出表单隐藏字段。 */
function csrf_field(): string {
    return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
}

/** 校验 POST 请求中的 CSRF Token。 */
function csrf_valid(?string $token): bool {
    return is_string($token) && $token !== '' && isset($_SESSION['csrf_token'])
        && hash_equals((string)$_SESSION['csrf_token'], $token);
}

/* ---------------- 用户与权限 ---------------- */

/** 当前登录用户（Session 中缓存）。 */
function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

/** 需要登录，否则重定向到登录页。 */
function require_login(): void {
    if (current_user() === null) {
        flash('请先登录后再访问该页面', 'warning');
        redirect('login.php');
    }
}

/** 需要管理员权限，否则重定向。 */
function require_admin(): void {
    require_login();
    if (current_user()['role'] !== 'admin') {
        flash('您没有访问该页面的权限', 'danger');
        redirect('index.php');
    }
}

/** 根据角色跳转到对应首页。 */
function redirect_home(): void {
    $u = current_user();
    if ($u && $u['role'] === 'admin') {
        redirect('admin/stats.php');
    }
    redirect('chat/index.php');
}

/* ---------------- 日志（数据库 + 文件） ---------------- */

/**
 * 记录操作日志：同时写入数据库 logs 表与 data/logs 日志文件。
 * 覆盖“数据库操作”与“文件操作”两个知识点。
 */
function log_action(string $action, string $detail = ''): void {
    $user = current_user();
    $uid = $user['id'] ?? 0;
    $uname = $user['username'] ?? 'guest';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    try {
        $st = db()->prepare('INSERT INTO logs (user_id, username, action, detail, ip) VALUES (?,?,?,?,?)');
        $st->execute([$uid, $uname, $action, $detail, $ip]);
    } catch (Throwable $e) {
        // 日志失败不应中断业务
    }
    // 文件日志（文件操作知识点）
    $dir = __DIR__ . '/../data/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $line = sprintf(
        "[%s] [%s] uid=%d user=%s action=%s detail=%s\n",
        date('Y-m-d H:i:s'), $ip, $uid, $uname, $action, $detail
    );
    @file_put_contents($dir . '/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
}

/* ---------------- 正则校验（正则表达式知识点） ---------------- */

/** 用户名：3-20 位，中英文、数字、下划线。 */
function valid_username(string $u): bool {
    return (bool)preg_match('/^[\x{4e00}-\x{9fa5}A-Za-z0-9_]{3,20}$/u', $u);
}

/** 邮箱校验（正则）。 */
function valid_email(string $e): bool {
    return (bool)preg_match('/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/', $e);
}

/** 中国大陆手机号校验（正则）。 */
function valid_phone(string $p): bool {
    return (bool)preg_match('/^1[3-9]\d{9}$/', $p);
}

/** 密码强度：6-32 位，至少含字母和数字。 */
function valid_password(string $p): bool {
    return strlen($p) >= 6 && strlen($p) <= 32
        && preg_match('/[A-Za-z]/', $p)
        && preg_match('/\d/', $p);
}

/** 用正则清洗文本：去除控制字符与多余空白。 */
function clean_text(string $s): string {
    $s = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $s);
    $s = preg_replace('/\s+/u', ' ', $s);
    return trim($s);
}

/* ---------------- 知识库匹配 ---------------- */

/** 把中文文本拆成二元组集合（bigram），用于无分词的相似度计算。 */
function char_bigrams(string $text): array {
    $text = preg_replace('/[^\x{4e00}-\x{9fa5}A-Za-z0-9]/u', '', mb_strtolower($text));
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    $set = [];
    $len = count($chars);
    for ($i = 0; $i < $len - 1; $i++) {
        $set[$chars[$i] . $chars[$i + 1]] = true;
    }
    // 单字也作为特征，提升短文本召回
    foreach ($chars as $c) {
        $set['#' . $c] = true;
    }
    return $set;
}

/* ============================================================================
 * 核心算法：中文相似度匹配（知识库命中判断）
 *
 * 匹配流程：
 *   ① jieba 分词     —— 把句子切成有意义的词，如「如何重置密码」→ 如何/重置/密码
 *   ② 停用词过滤     —— 去掉「如何/怎么/请问/吗/呢」等功能词，减少噪声
 *   ③ 同义词归一化   —— 把「修改→重置」「退货→退款」等统一，提升召回
 *   ④ Dice 系数打分  —— score = 2×|A∩B| / (|A|+|B|)，衡量关键词重合度（0~1）
 *   ⑤ 命中判定       —— knowledge_lookup() 取最高分，≥ 0.55 直接返回知识库答案，
 *                        否则调用大模型（Spark-X2.6-4B）
 * ============================================================================ */

/** 匹配停用词（功能词/虚词，比对时忽略） */
const MATCH_STOPWORDS = [
    '如何', '怎么', '怎样', '咋样', '请问', '是什么', '为什么', '哪里', '哪个', '哪些',
    '多少', '什么', '吗', '呢', '的', '了', '我', '你', '你们', '我们', '请', '帮我',
    '一下', '可以', '才能', '可否', '能否', '是否', '问题', '一个',
];

/** 同义词归一化表：把常见等价词统一为一个，提升匹配召回 */
const MATCH_SYNONYMS = [
    '修改' => '重置', '更改' => '重置', '改动' => '重置',
    '退货' => '退款', '退钱' => '退款',
    '部署' => '安装', '下载' => '安装',
    '登陆' => '登录',
    '开户' => '注册',
    '保修' => '维修', '售后' => '维修',
];

/** jieba 是否可用（vendor 已安装） */
function jieba_ready(): bool {
    return class_exists('Fukuball\\Jieba\\Jieba') && is_file(__DIR__ . '/../vendor/autoload.php');
}

/** 用 jieba 分词；不可用或失败时返回空数组 */
function jieba_segment(string $text): array {
    static $inited = false;
    if (!jieba_ready()) {
        return [];
    }
    try {
        if (!$inited) {
            @ini_set('memory_limit', '1024M');
            \Fukuball\Jieba\Jieba::init();
            \Fukuball\Jieba\Finalseg::init();
            $inited = true;
        }
        $words = \Fukuball\Jieba\Jieba::cut($text);
        return is_array($words) ? $words : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** 提取关键词：分词 → 去停用词 → 同义词归一化 → 去重 */
function extract_keywords(string $text): array {
    $words = jieba_segment($text);
    $out = [];
    foreach ($words as $w) {
        $w = trim((string)$w);
        if ($w === '' || in_array($w, MATCH_STOPWORDS, true)) {
            continue;
        }
        $w = MATCH_SYNONYMS[$w] ?? $w;
        $out[$w] = true;
    }
    return array_keys($out);
}

/** 计算两段文本的相似度（0~1）。优先用关键词 Dice 系数；jieba 不可用时回退字符二元组 Jaccard。 */
function text_similarity(string $a, string $b): float {
    $ka = extract_keywords($a);
    $kb = extract_keywords($b);
    if ($ka && $kb) {
        $inter = count(array_intersect($ka, $kb));
        $sum = count($ka) + count($kb);
        // Dice 系数 = 2*|交集| / (|A|+|B|)，对短查询召回更好
        return $sum > 0 ? (2 * $inter) / $sum : 0.0;
    }
    // 回退：字符二元组 Jaccard
    $sa = char_bigrams($a);
    $sb = char_bigrams($b);
    if (!$sa || !$sb) {
        return 0.0;
    }
    $inter = count(array_intersect_key($sa, $sb));
    $union = count($sa) + count($sb) - $inter;
    return $union > 0 ? $inter / $union : 0.0;
}

/**
 * 在知识库中检索最佳匹配答案。
 * 命中（相似度 >= 阈值）则返回答案并累加命中次数，否则返回 null。
 */
function knowledge_lookup(string $question, float $threshold = 0.55): ?array {
    try {
        $rows = db()->query('SELECT * FROM knowledge WHERE status = 1 ORDER BY hits DESC')->fetchAll();
    } catch (Throwable $e) {
        return null;
    }
    $best = null;
    $bestScore = 0.0;
    foreach ($rows as $row) {
        $s = text_similarity($question, $row['question']);
        // 关键词包含时适当加分
        if (mb_strpos($row['question'], $question) !== false || mb_strpos($question, $row['question']) !== false) {
            $s += 0.3;
        }
        if ($s > $bestScore) {
            $bestScore = $s;
            $best = $row;
        }
    }
    if ($best !== null && $bestScore >= $threshold) {
        db()->prepare('UPDATE knowledge SET hits = hits + 1 WHERE id = ?')->execute([$best['id']]);
        return ['answer' => $best['answer'], 'score' => round($bestScore, 3), 'id' => $best['id']];
    }
    return null;
}

/**
 * 读取系统背景与产品数据（settings 表），用于注入大模型提示词。
 */
function get_system_context(): string {
    try {
        $rows = db()->query('SELECT `key`, `value` FROM settings')->fetchAll();
    } catch (Throwable $e) {
        return '';
    }
    $map = [];
    foreach ($rows as $r) {
        $map[$r['key']] = $r['value'];
    }
    $parts = [];
    if (!empty($map['company_background'])) {
        $parts[] = "【公司背景】\n" . $map['company_background'];
    }
    if (!empty($map['products'])) {
        $parts[] = "【产品信息】\n" . $map['products'];
    }
    return implode("\n\n", $parts);
}
