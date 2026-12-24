<?php
/**
 * 轻量接口可观测性组件：记录路由、状态、耗时、调用结果与脱敏后的请求元数据。
 * 只记录白名单式摘要，不保存聊天正文、模型回答、密码、Token 或 Authorization。
 */
declare(strict_types=1);

final class ApiObserver
{
    private static ?array $context = null;
    private static bool $finished = false;
    private static bool $shutdownRegistered = false;

    public static function start(string $route, array $meta = []): void
    {
        $requestId = bin2hex(random_bytes(8));
        self::$context = [
            'request_id' => $requestId,
            'route' => $route,
            'method' => strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'CLI')),
            'endpoint' => (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH),
            'user_id' => (int)(current_user()['id'] ?? 0),
            'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'meta' => self::sanitize($meta),
            'started' => microtime(true),
        ];
        self::$finished = false;
        if (!headers_sent()) {
            header('X-Request-ID: ' . $requestId);
        }
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'shutdown']);
        }
    }

    public static function requestId(): string
    {
        return self::$context['request_id'] ?? '';
    }

    /** 结束当前接口追踪；重复调用安全，记录失败不影响主业务。 */
    public static function finish(int $statusCode, bool $ok, string $note = ''): void
    {
        if (self::$context === null || self::$finished) {
            return;
        }
        self::$finished = true;
        $ctx = self::$context;
        $durationMs = max(0, (int)round((microtime(true) - $ctx['started']) * 1000));
        $meta = json_encode($ctx['meta'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            db()->prepare(
                'INSERT INTO api_logs
                 (request_id, method, route, endpoint, status_code, ok, duration_ms, user_id, ip, request_meta, error_message)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $ctx['request_id'], $ctx['method'], $ctx['route'], mb_substr($ctx['endpoint'], 0, 180),
                $statusCode, $ok ? 1 : 0, $durationMs, $ctx['user_id'], $ctx['ip'],
                $meta === false ? '{}' : $meta, $ok ? '' : self::scrubText($note),
            ]);
        } catch (Throwable $e) {
            // 观测写入失败时兜底到文件日志，不能影响业务接口返回。
            try {
                $dir = __DIR__ . '/../data/logs';
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                $line = sprintf(
                    "[%s] request_id=%s route=%s ok=%d status=%d duration_ms=%d note=%s\n",
                    date('Y-m-d H:i:s'), $ctx['request_id'], $ctx['route'], $ok ? 1 : 0,
                    $statusCode, $durationMs, str_replace(["\r", "\n"], ' ', self::scrubText($note))
                );
                @file_put_contents($dir . '/api-fallback-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
            } catch (Throwable $ignored) {
                // 最末级兜底也失败时静默忽略。
            }
        }
    }

    public static function shutdown(): void
    {
        if (self::$context !== null && !self::$finished) {
            self::finish(500, false, '接口未正常结束');
        }
    }

    /**
     * 递归脱敏请求元数据：敏感键整体替换，长文本截断。
     */
    public static function sanitize(mixed $value, string $key = '', int $depth = 0): mixed
    {
        if ($key !== '' && preg_match('/(pass(word)?|pwd|token|secret|authorization|cookie|api[_-]?key)/i', $key)) {
            return '[REDACTED]';
        }
        if (is_array($value)) {
            if ($depth >= 3) {
                return '[TRUNCATED]';
            }
            $out = [];
            $count = 0;
            foreach ($value as $k => $v) {
                if ($count++ >= 30) {
                    break;
                }
                $out[$k] = self::sanitize($v, (string)$k, $depth + 1);
            }
            return $out;
        }
        if (is_string($value)) {
            $value = self::scrubText($value);
            return mb_strlen($value) > 160 ? mb_substr($value, 0, 160) . '…' : $value;
        }
        if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
            return $value;
        }
        return '[UNSUPPORTED]';
    }

    private static function scrubText(string $text): string
    {
        $text = str_replace(["\r", "\n"], ' ', $text);
        $text = preg_replace('/(Bearer\s+)[^\s,;]+/i', '$1[REDACTED]', $text) ?? $text;
        $text = preg_replace('/((?:api[_-]?key|password|token|secret)\s*[=:]\s*)[^\s,;]+/i', '$1[REDACTED]', $text) ?? $text;
        $text = preg_replace('/\b(?:ak|sk)-[A-Za-z0-9_-]{8,}\b/', '[REDACTED]', $text) ?? $text;
        return mb_substr(trim($text), 0, 500);
    }
}
