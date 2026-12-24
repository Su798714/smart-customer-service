<?php
/**
 * 星火大模型 HTTP API 客户端（Spark-X2.6-4B）。
 * 使用 PHP cURL 调用 OpenAI 兼容的 chat/completions 接口。
 */
declare(strict_types=1);

class SparkClient
{
    /**
     * 发送一次对话请求，返回助手回复文本。
     *
     * @param array  $messages 消息数组：[['role'=>'system|user|assistant','content'=>'...'], ...]
     * @param string $system   可选系统提示词（客服人设）。
     * @param array  $opts     可选覆盖参数（temperature / max_tokens）。
     * @throws RuntimeException
     */
    public static function chat(array $messages, string $system = '', array $opts = []): string
    {
        $cfg = config('spark');

        if (empty($cfg['api_password']) || $cfg['api_password'] === 'YOUR_APIPASSWORD_HERE') {
            throw new RuntimeException('尚未配置星火大模型 APIPassword，请编辑 config.php 填写真实密钥。');
        }

        // 组装消息（系统提示词放在最前）
        $msgs = $messages;
        if ($system !== '') {
            array_unshift($msgs, ['role' => 'system', 'content' => $system]);
        }

        $payload = [
            'model'                 => $cfg['model'],
            'messages'              => $msgs,
            'stream'                => false,
            'temperature'           => $opts['temperature'] ?? $cfg['temperature'],
            'max_completion_tokens' => $opts['max_tokens'] ?? $cfg['max_tokens'],
        ];

        $ch = curl_init($cfg['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $cfg['api_password'],
            ],
            CURLOPT_TIMEOUT        => (int)$cfg['timeout'],
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);

        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('请求大模型失败：' . $err);
        }
        if ($http >= 400) {
            throw new RuntimeException("大模型接口返回 HTTP {$http}：" . mb_substr($raw, 0, 300));
        }

        $data = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('大模型响应不是合法 JSON：' . mb_substr($raw, 0, 300));
        }
        if (isset($data['error']) && !empty($data['error'])) {
            throw new RuntimeException('大模型返回错误：' . json_encode($data['error'], JSON_UNESCAPED_UNICODE));
        }

        // 兼容不同返回结构
        $content = $data['choices'][0]['message']['content'] ?? '';
        if ($content === '' && isset($data['choices'][0]['text'])) {
            $content = $data['choices'][0]['text'];
        }
        if (is_array($content)) {
            $content = implode('', array_column($content, 'text') ?: []);
        }

        return trim((string)$content);
    }
}
