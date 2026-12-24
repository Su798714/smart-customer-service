<?php
/**
 * HTTP 冒烟测试：真实登录、报障、受理、解决、验证、关闭，以及接口观测。
 *
 * 先启动应用（示例）：
 *   php -S 127.0.0.1:8099 -t .
 * 再执行：
 *   php tests/http_smoke.php http://127.0.0.1:8099
 *
 * 脚本会创建临时用户/工单/会话并在结束时清理数据库记录。
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/TestSuite.php';

final class HttpClient
{
    private string $cookieFile;

    public function __construct(private string $baseUrl)
    {
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'kefu_http_cookie_');
        if ($this->cookieFile === false) {
            throw new RuntimeException('无法创建 cookie 临时文件');
        }
    }

    public function request(string $method, string $path, array $options = []): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $headers = [];
        $headerFn = static function ($ch, string $line) use (&$headers): int {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, 'HTTP/')) {
                $headers = [];
            } elseif (str_contains($trimmed, ':')) {
                [$key, $value] = explode(':', $trimmed, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }
            return strlen($line);
        };
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_HEADERFUNCTION => $headerFn,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: */*', 'Expect:'],
        ];
        if (isset($options['json'])) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($options['json'], JSON_UNESCAPED_UNICODE);
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json; charset=utf-8';
        } elseif (isset($options['form'])) {
            $opts[CURLOPT_POSTFIELDS] = http_build_query($options['form']);
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP 请求失败：{$method} {$path}：{$error}");
        }
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $headers, 'body' => (string)$body, 'json' => json_decode((string)$body, true)];
    }

    public function dispose(): void
    {
        if (is_file($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
    }
}

function extract_csrf(string $html): string
{
    if (!preg_match('/name="_token" value="([a-f0-9]+)"/', $html, $matches)) {
        throw new RuntimeException('页面中未找到 CSRF Token');
    }
    return $matches[1];
}

$baseUrl = rtrim((string)($argv[1] ?? 'http://127.0.0.1:8099'), '/');
$pdo = db();
$adminRow = $pdo->query("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetch();
if (!$adminRow) {
    fwrite(STDERR, "缺少管理员账号\n");
    exit(2);
}
$adminId = (int)$adminRow['id'];

$suffix = strtolower(bin2hex(random_bytes(3)));
$tempUsername = 'smk_' . $suffix;
$tempPassword = 'SmokeTest123';
$incidentId = 0;
$incidentNo = '';
$conversationId = 0;
$tempUserId = 0;
$clients = [];
$newClient = static function (string $name) use (&$clients, $baseUrl): HttpClient {
    $clients[$name] = new HttpClient($baseUrl);
    return $clients[$name];
};
$t = new TestSuite();

try {
    $t->run('健康检查接口：匿名可访问、返回 up、带 X-Request-ID', function (TestSuite $t) use ($newClient): void {
        $response = $newClient('anon')->request('GET', '/api/health.php');
        $t->assertSame(200, $response['status']);
        $t->assertSame(true, $response['json']['ok'] ?? null);
        $t->assertSame('up', $response['json']['status'] ?? null);
        $t->assertSame('up', $response['json']['checks']['database']['status'] ?? null);
        $t->assertTrue(!empty($response['headers']['x-request-id']), '响应应带 X-Request-ID');
        $t->assertTrue(!str_contains($response['body'], '8889'), '健康接口不应泄露数据库连接细节');
    });

    $t->run('未登录保护：报障页和管理页重定向到登录页', function (TestSuite $t) use ($newClient): void {
        $client = $newClient('anon2');
        $reports = $client->request('GET', '/user/reports.php');
        $t->assertSame(302, $reports['status']);
        $t->assertContains('login.php', $reports['headers']['location'] ?? '');
        $adminPage = $client->request('GET', '/admin/incidents.php');
        $t->assertSame(302, $adminPage['status']);
        $t->assertContains('login.php', $adminPage['headers']['location'] ?? '');
        $api = $client->request('POST', '/chat/api.php', ['json' => ['action' => 'start', 'mode' => 'multi', 'category' => '售前咨询']]);
        $t->assertSame(302, $api['status'], '未登录 AJAX 接口不应正常返回业务数据');
    });

    $t->run('端到端：用户报障 → 管理员受理/记录/解决 → 用户验证 → 管理员关闭', function (TestSuite $t) use (
        $newClient, $pdo, $tempUsername, $tempPassword, $adminId, &$tempUserId, &$incidentId, &$incidentNo
    ): void {
        $user = $newClient('smokeUser');
        $register = $user->request('POST', '/register.php', ['form' => [
            'username' => $tempUsername, 'real_name' => 'HTTP冒烟用户', 'email' => '', 'phone' => '',
            'password' => $tempPassword, 'confirm' => $tempPassword,
        ]]);
        $t->assertSame(302, $register['status'], '注册应成功并跳转登录页');
        $tempUserId = (int)$pdo->query("SELECT id FROM users WHERE username=" . $pdo->quote($tempUsername))->fetchColumn();
        $t->assertTrue($tempUserId > 0, '临时用户应已写入');
        $login = $user->request('POST', '/login.php', ['form' => ['username' => $tempUsername, 'password' => $tempPassword]]);
        $t->assertSame(302, $login['status']);
        $t->assertContains('chat/index.php', $login['headers']['location'] ?? '');

        $page = $user->request('GET', '/user/reports.php');
        $t->assertSame(200, $page['status']);
        $t->assertContains('新建故障报修', $page['body']);
        $token = extract_csrf($page['body']);
        $title = '[HTTP冒烟] 接口返回超时-' . $tempUsername;
        $created = $user->request('POST', '/user/reports.php', ['form' => [
            '_token' => $token, 'action' => 'create', 'title' => $title,
            'description' => '测试步骤：点击知识库问题后等待超过 30 秒仍无响应，期望 3 秒内返回答案，实际一直加载。',
            'module' => '接口与集成', 'environment' => 'test', 'severity' => 'P2', 'impact_scope' => 'partial',
            'error_code' => 'SMOKE_TIMEOUT', 'reference_no' => 'HTTP-CASE-001',
        ]]);
        $t->assertSame(302, $created['status'], '提交报障应重定向到详情');
        $t->assertTrue((bool)preg_match('/reports\.php\?id=(\d+)/', $created['headers']['location'] ?? '', $m), '跳转地址应包含新工单 ID');
        $incidentId = (int)$m[1];
        $row = IncidentService::find($pdo, $incidentId);
        $incidentNo = (string)($row['incident_no'] ?? '');
        $t->assertSame($title, $row['title'] ?? null);
        $t->assertSame('pending', $row['status'] ?? null);
        $t->assertSame($tempUserId, (int)($row['reporter_id'] ?? 0));
        $t->assertTrue(strtotime((string)$row['created_at']) !== false, '创建时间应可解析');
        $t->assertTrue(!empty($row['response_due_at']) && !empty($row['resolution_due_at']), '应写入 SLA 截止时间');
        $detail = $user->request('GET', '/user/reports.php?id=' . $incidentId);
        $t->assertSame(200, $detail['status'], '报障详情应可访问，跳转：' . ($detail['headers']['location'] ?? '-'));
        $t->assertContains($title, $detail['body']);
        $t->assertContains('待受理', $detail['body']);

        // CSRF 负向用例：错误 Token 不得追加评论。
        $badCsrf = $user->request('POST', '/user/reports.php', ['form' => [
            '_token' => str_repeat('0', 64), 'action' => 'comment', 'id' => $incidentId, 'content' => '不应写入的评论',
        ]]);
        $t->assertSame(200, $badCsrf['status']);
        $t->assertContains('请求校验失败', $badCsrf['body']);
        $t->assertSame(1, (int)$pdo->query("SELECT COUNT(*) FROM incident_events WHERE incident_id={$incidentId}")->fetchColumn());

        // 管理员登录并受理。
        $admin = $newClient('smokeAdmin');
        $adminLogin = $admin->request('POST', '/login.php', ['form' => ['username' => 'admin', 'password' => 'admin123']]);
        $t->assertSame(302, $adminLogin['status']);
        $t->assertContains('admin/stats.php', $adminLogin['headers']['location'] ?? '');
        $adminDetail = $admin->request('GET', '/admin/incident.php?id=' . $incidentId);
        $t->assertSame(200, $adminDetail['status']);
        $t->assertContains($title, $adminDetail['body']);
        $adminToken = extract_csrf($adminDetail['body']);
        $accept = $admin->request('POST', '/admin/incident.php', ['form' => [
            '_token' => $adminToken, 'action' => 'accept', 'id' => $incidentId, 'note' => '已受理，开始检查接口日志与响应时间。',
        ]]);
        $t->assertSame(302, $accept['status']);
        $row = IncidentService::find($pdo, $incidentId);
        $t->assertSame('processing', $row['status']);
        $t->assertSame($adminId, (int)$row['assignee_id']);
        $t->assertTrue(!empty($row['first_response_at']));

        $internal = $admin->request('POST', '/admin/incident.php', ['form' => [
            '_token' => $adminToken, 'action' => 'comment', 'id' => $incidentId,
            'content' => '内部排查：核对 X-Request-ID、接口返回和 PHP 错误日志。', 'visibility' => 'internal',
        ]]);
        $t->assertSame(302, $internal['status']);
        $public = $admin->request('POST', '/admin/incident.php', ['form' => [
            '_token' => $adminToken, 'action' => 'comment', 'id' => $incidentId,
            'content' => '已完成修复并回归，请报障人协助确认。', 'visibility' => 'public',
        ]]);
        $t->assertSame(302, $public['status']);
        $userView = $user->request('GET', '/user/reports.php?id=' . $incidentId);
        $t->assertContains('已完成修复并回归', $userView['body']);
        $t->assertNotContains('内部排查：核对 X-Request-ID', $userView['body'], '内部记录不得泄露给报障人');

        $resolve = $admin->request('POST', '/admin/incident.php', ['form' => [
            '_token' => $adminToken, 'action' => 'resolve', 'id' => $incidentId,
            'root_cause_category' => '接口或第三方', 'resolution' => '为接口调用补充超时控制、重试与降级提示，并完成知识库命中场景回归验证。',
        ]]);
        $t->assertSame(302, $resolve['status']);
        $row = IncidentService::find($pdo, $incidentId);
        $t->assertSame('pending_verify', $row['status']);
        $t->assertSame('接口或第三方', $row['root_cause_category']);
        $t->assertTrue(!empty($row['resolved_at']));

        // 报障人确认已解决。
        $verifyPage = $user->request('GET', '/user/reports.php?id=' . $incidentId);
        $t->assertContains('请确认问题是否已经解决', $verifyPage['body']);
        $t->assertContains('为接口调用补充超时控制', $verifyPage['body']);
        $userToken = extract_csrf($verifyPage['body']);
        $verify = $user->request('POST', '/user/reports.php', ['form' => [
            '_token' => $userToken, 'action' => 'verify_ok', 'id' => $incidentId, 'note' => '按原步骤复测已恢复正常。',
        ]]);
        $t->assertSame(302, $verify['status']);
        $t->assertSame('resolved', IncidentService::find($pdo, $incidentId)['status']);

        $closed = $admin->request('POST', '/admin/incident.php', ['form' => [
            '_token' => $adminToken, 'action' => 'close', 'id' => $incidentId, 'note' => '回访确认正常，关闭。',
        ]]);
        $t->assertSame(302, $closed['status']);
        $final = IncidentService::find($pdo, $incidentId);
        $t->assertSame('closed', $final['status']);
        $t->assertTrue(!empty($final['closed_at']));
        $types = array_column(IncidentService::events($pdo, $incidentId), 'event_type');
        $t->assertSame(['created', 'accepted', 'comment', 'comment', 'resolved', 'verified', 'closed'], $types);
    });

    $t->run('越权保护：其他登录用户不能查看或评论他人的故障工单', function (TestSuite $t) use ($newClient, $pdo, &$incidentId): void {
        if ($incidentId <= 0) {
            throw new RuntimeException('前置端到端流程未创建工单');
        }
        $other = $newClient('otherUser');
        $login = $other->request('POST', '/login.php', ['form' => ['username' => 'user', 'password' => 'user123']]);
        $t->assertSame(302, $login['status']);
        $ownPage = $other->request('GET', '/user/reports.php');
        $token = extract_csrf($ownPage['body']);
        $peek = $other->request('GET', '/user/reports.php?id=' . $incidentId);
        $t->assertSame(200, $peek['status']);
        $t->assertNotContains('[HTTP冒烟] 接口返回超时', $peek['body'], '不应展示其他用户的报障详情');
        $before = (int)$pdo->query("SELECT COUNT(*) FROM incident_events WHERE incident_id={$incidentId}")->fetchColumn();
        $post = $other->request('POST', '/user/reports.php', ['form' => [
            '_token' => $token, 'action' => 'comment', 'id' => $incidentId, 'content' => '越权评论不应落库',
        ]]);
        $t->assertSame(200, $post['status']);
        $t->assertContains('无权操作', $post['body']);
        $after = (int)$pdo->query("SELECT COUNT(*) FROM incident_events WHERE incident_id={$incidentId}")->fetchColumn();
        $t->assertSame($before, $after);
    });

    $t->run('聊天接口联调：知识库命中、SSE 流式、失败请求均被观测且不记录正文', function (TestSuite $t) use ($newClient, $pdo, &$conversationId): void {
        $client = $newClient('chatUser');
        $login = $client->request('POST', '/login.php', ['form' => ['username' => 'user', 'password' => 'user123']]);
        $t->assertSame(302, $login['status']);
        $start = $client->request('POST', '/chat/api.php', ['json' => [
            'action' => 'start', 'mode' => 'multi', 'category' => '售前咨询', 'authorized' => true,
        ]]);
        $t->assertSame(200, $start['status']);
        $t->assertSame(true, $start['json']['ok'] ?? null);
        $t->assertTrue(!empty($start['headers']['x-request-id']), '聊天接口应返回 X-Request-ID');
        $conversationId = (int)($start['json']['conv_id'] ?? 0);
        $t->assertTrue($conversationId > 0);

        $question = '如何重置密码？';
        $send = $client->request('POST', '/chat/api.php', ['json' => [
            'action' => 'send', 'conv_id' => $conversationId, 'message' => $question, 'chat_type' => 'simple',
        ]]);
        $t->assertSame(200, $send['status']);
        $t->assertSame(true, $send['json']['ok'] ?? null);
        $t->assertSame(1, $send['json']['kb_hit'] ?? null, '该问题应命中知识库，避免消耗模型额度');
        $t->assertContains('个人中心', (string)($send['json']['reply'] ?? ''));

        $bad = $client->request('POST', '/chat/api.php', ['json' => ['action' => 'send', 'conv_id' => $conversationId, 'message' => '']]);
        $t->assertSame(false, $bad['json']['ok'] ?? null);
        $t->assertSame('消息不能为空', $bad['json']['msg'] ?? null);

        $sse = $client->request('POST', '/chat/stream.php', ['json' => [
            'action' => 'send', 'conv_id' => $conversationId, 'message' => '退款政策是什么', 'chat_type' => 'simple',
        ]]);
        $t->assertSame(200, $sse['status']);
        $t->assertContains('text/event-stream', $sse['headers']['content-type'] ?? '');
        $t->assertContains('"type":"delta"', $sse['body']);
        $t->assertContains('"kb_hit":1', $sse['body']);
        $t->assertContains('"type":"done"', $sse['body']);

        $end = $client->request('POST', '/chat/api.php', ['json' => ['action' => 'end', 'conv_id' => $conversationId, 'solved' => 1]]);
        $t->assertSame(true, $end['json']['ok'] ?? null);

        $logs = $pdo->query("SELECT route, ok, request_meta, error_message FROM api_logs WHERE route LIKE 'chat.%' AND created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE) ORDER BY id DESC LIMIT 30")->fetchAll();
        $routes = array_unique(array_column($logs, 'route'));
        foreach (['chat.api.start', 'chat.api.send', 'chat.stream', 'chat.api.end'] as $route) {
            $t->assertTrue(in_array($route, $routes, true), "api_logs 缺少 {$route}");
        }
        $allMeta = implode("\n", array_column($logs, 'request_meta'));
        $allMeta .= "\n" . implode("\n", array_column($logs, 'error_message'));
        $t->assertNotContains($question, $allMeta, '接口观测不应保存用户聊天正文');
        $t->assertNotContains('退款政策是什么', $allMeta, '接口观测不应保存用户聊天正文');
        $t->assertTrue(str_contains($allMeta, '"message_length"'), '应记录脱敏后的消息长度');
        $t->assertTrue(in_array('chat.api.send', array_column(array_filter($logs, static fn($r) => (int)$r['ok'] === 0), 'route'), true));
    });

    $t->run('监控页面与巡检：指标可见、一键巡检写入数据库', function (TestSuite $t) use ($newClient, $pdo): void {
        $admin = $newClient('monitorAdmin');
        $login = $admin->request('POST', '/login.php', ['form' => ['username' => 'admin', 'password' => 'admin123']]);
        $t->assertSame(302, $login['status']);
        $monitor = $admin->request('GET', '/admin/api_monitor.php?hours=24');
        $t->assertSame(200, $monitor['status']);
        $t->assertContains('接口调用明细', $monitor['body']);
        $t->assertContains('chat.api.send', $monitor['body']);
        $t->assertNotContains('如何重置密码', $monitor['body'], '监控页不应显示聊天正文');
        $token = extract_csrf($monitor['body']);
        $before = (int)$pdo->query('SELECT COUNT(*) FROM health_checks')->fetchColumn();
        $run = $admin->request('POST', '/admin/api_monitor.php', ['form' => ['_token' => $token, 'action' => 'run_health']]);
        $t->assertSame(302, $run['status']);
        $t->assertContains('api_monitor.php', $run['headers']['location'] ?? '');
        $after = (int)$pdo->query('SELECT COUNT(*) FROM health_checks')->fetchColumn();
        $t->assertTrue($after > $before, '一键巡检应写入 health_checks');
        $monitorAfter = $admin->request('GET', '/admin/api_monitor.php');
        $t->assertContains('系统巡检', $monitorAfter['body']);
        $t->assertContains('database', $monitorAfter['body']);
    });
} finally {
    foreach ($clients as $client) {
        $client->dispose();
    }
    if ($conversationId > 0) {
        $pdo->prepare('DELETE FROM messages WHERE conversation_id=?')->execute([$conversationId]);
        $pdo->prepare('DELETE FROM conversations WHERE id=?')->execute([$conversationId]);
    }
    if ($incidentId > 0) {
        $pdo->prepare('DELETE FROM incident_events WHERE incident_id=?')->execute([$incidentId]);
        $pdo->prepare('DELETE FROM incidents WHERE id=?')->execute([$incidentId]);
        if ($incidentNo !== '') {
            $pdo->prepare('DELETE FROM logs WHERE detail LIKE ?')->execute(['%' . $incidentNo . '%']);
        }
    }
    if ($tempUserId > 0) {
        $pdo->prepare('DELETE FROM logs WHERE user_id=?')->execute([$tempUserId]);
        $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$tempUserId]);
    }
}

exit($t->summary());
