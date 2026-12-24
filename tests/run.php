<?php
/**
 * 运维保障中心回归测试：领域规则（纯函数）+ 数据库集成 + 可观测性。
 *
 * 运行：php tests/run.php
 * 测试数据以随机主题创建，并在 finally 中删除，不修改真实演示工单。
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ApiMetrics.php';
require_once __DIR__ . '/TestSuite.php';

$t = new TestSuite();
$pdo = db();
$admin = $pdo->query("SELECT id, username, real_name FROM users WHERE role='admin' ORDER BY id ASC LIMIT 1")->fetch();
$user = $pdo->query("SELECT id, username, real_name FROM users WHERE role='user' ORDER BY id ASC LIMIT 1")->fetch();
if (!$admin || !$user) {
    fwrite(STDERR, "缺少 admin/user 基础账号，无法执行集成测试\n");
    exit(2);
}
$adminId = (int)$admin['id'];
$userId = (int)$user['id'];
$adminName = '自动化测试-管理员';
$userName = '自动化测试-用户';

$sample = [
    'title' => '自动化测试：知识库命中后响应异常',
    'description' => '测试步骤：提交知识库问题后页面报错，期望返回知识库答案，实际提示请求失败。',
    'module' => '知识库', 'environment' => 'production', 'severity' => 'P2', 'impact_scope' => 'partial',
    'error_code' => 'ERR_TEST', 'reference_no' => 'CASE-0001', 'source' => 'portal',
];

$cleanup = static function (int $incidentId) use ($pdo): void {
    $pdo->prepare('DELETE FROM incident_events WHERE incident_id=?')->execute([$incidentId]);
    $pdo->prepare('DELETE FROM incidents WHERE id=?')->execute([$incidentId]);
};
$newIncident = static function (array $overrides = [], ?DateTimeImmutable $at = null) use ($pdo, $userId, $userName, $sample): int {
    return IncidentService::create($pdo, $userId, $userName, array_merge($sample, $overrides), $at ?? new DateTimeImmutable('2026-12-24 09:00:00'));
};

/* ------------------------- 纯规则测试 ------------------------- */

$t->run('SLA：四级工单的响应/解决截止时间计算准确', function (TestSuite $t): void {
    $created = new DateTimeImmutable('2026-12-24 10:00:00');
    $expected = [
        'P1' => ['2026-12-24 10:15:00', '2026-12-24 12:00:00'],
        'P2' => ['2026-12-24 10:30:00', '2026-12-24 14:00:00'],
        'P3' => ['2026-12-24 12:00:00', '2026-12-24 18:00:00'],
        'P4' => ['2026-12-24 18:00:00', '2026-12-26 10:00:00'],
    ];
    foreach ($expected as $priority => $times) {
        $due = IncidentService::deadlines($priority, $created);
        $t->assertSame($times[0], $due['response_due_at']->format('Y-m-d H:i:s'), $priority . ' 首次响应');
        $t->assertSame($times[1], $due['resolution_due_at']->format('Y-m-d H:i:s'), $priority . ' 解决时限');
    }
});

$t->run('SLA：待受理工单正常 → 临期 → 首次响应超时', function (TestSuite $t): void {
    $base = ['status' => 'pending', 'created_at' => '2026-12-24 10:00:00', 'response_due_at' => '2026-12-24 10:30:00',
        'resolution_due_at' => '2026-12-24 14:00:00', 'first_response_at' => null, 'resolved_at' => null];
    $normal = IncidentService::slaState($base, new DateTimeImmutable('2026-12-24 10:10:00'));
    $t->assertSame('on_track', $normal['state']);
    $t->assertFalse($normal['response_breached']);
    $risk = IncidentService::slaState($base, new DateTimeImmutable('2026-12-24 10:25:00'));
    $t->assertSame('at_risk', $risk['state']);
    $t->assertTrue($risk['response_at_risk']);
    $breach = IncidentService::slaState($base, new DateTimeImmutable('2026-12-24 10:31:00'));
    $t->assertSame('breached', $breach['state']);
    $t->assertTrue($breach['response_breached']);
    $t->assertFalse($breach['resolution_breached']);
});

$t->run('SLA：响应达标后继续计算解决时限，逾期解决判超时', function (TestSuite $t): void {
    $base = ['status' => 'processing', 'created_at' => '2026-12-24 10:00:00', 'response_due_at' => '2026-12-24 10:30:00',
        'resolution_due_at' => '2026-12-24 14:00:00', 'first_response_at' => '2026-12-24 10:20:00', 'resolved_at' => null];
    $t->assertSame('on_track', IncidentService::slaState($base, new DateTimeImmutable('2026-12-24 12:00:00'))['state']);
    $t->assertSame('at_risk', IncidentService::slaState($base, new DateTimeImmutable('2026-12-24 13:55:00'))['state']);
    $t->assertSame('breached', IncidentService::slaState($base, new DateTimeImmutable('2026-12-24 14:01:00'))['state']);
    $met = $base;
    $met['status'] = 'pending_verify';
    $met['resolved_at'] = '2026-12-24 13:01:00';
    $t->assertSame('met', IncidentService::slaState($met, new DateTimeImmutable('2026-12-24 15:00:00'))['state']);
    $late = $base;
    $late['status'] = 'pending_verify';
    $late['resolved_at'] = '2026-12-24 14:05:00';
    $lateState = IncidentService::slaState($late, new DateTimeImmutable('2026-12-24 15:00:00'));
    $t->assertSame('breached', $lateState['state']);
    $t->assertFalse($lateState['response_breached']);
    $t->assertTrue($lateState['resolution_breached']);
});

$t->run('SLA 展示：剩余时间/超时提示可读且正确', function (TestSuite $t): void {
    $t->assertSame('剩余 1小时1分钟', IncidentService::formatDuration(3661));
    $t->assertSame('已超时 15分钟', IncidentService::formatDuration(-900));
    $pending = ['status' => 'pending', 'created_at' => '2026-12-24 10:00:00', 'response_due_at' => '2026-12-24 10:30:00',
        'resolution_due_at' => '2026-12-24 14:00:00', 'first_response_at' => null, 'resolved_at' => null];
    $sla = IncidentService::slaState($pending, new DateTimeImmutable('2026-12-24 10:10:00'));
    $t->assertSame('剩余 20分钟', IncidentService::slaHint($pending, $sla));
});

$t->run('权限：管理员可查看任意报障，普通用户仅可查看本人', function (TestSuite $t): void {
    $incident = ['reporter_id' => 7];
    $t->assertTrue(IncidentService::userCanView($incident, ['id' => 2, 'role' => 'admin']));
    $t->assertTrue(IncidentService::userCanView($incident, ['id' => 7, 'role' => 'user']));
    $t->assertFalse(IncidentService::userCanView($incident, ['id' => 8, 'role' => 'user']));
});

$t->run('脱敏：敏感字段递归替换、超长文本截断', function (TestSuite $t): void {
    $clean = ApiObserver::sanitize(['action' => 'send', 'password' => 'topsecret', 'nested' => ['token' => 'tok123', 'keep' => 'ok']]);
    $t->assertSame('send', $clean['action']);
    $t->assertSame('[REDACTED]', $clean['password']);
    $t->assertSame('[REDACTED]', $clean['nested']['token']);
    $t->assertSame('ok', $clean['nested']['keep']);
    $t->assertTrue(str_ends_with(ApiObserver::sanitize(str_repeat('长', 200)), '…'));
});

$t->run('指标：P95 与边界值计算正确', function (TestSuite $t): void {
    $t->assertSame(0, ApiMetrics::percentile([], 95));
    $t->assertSame(500, ApiMetrics::percentile([500, 100, 400, 200, 300], 95));
    $t->assertSame(300, ApiMetrics::percentile([500, 100, 400, 200, 300], 50));
    $t->assertSame(42, ApiMetrics::percentile([42], 95));
});

$t->run('巡检：整体状态采用 fail > warn > pass 优先级', function (TestSuite $t): void {
    $t->assertSame('pass', OpsHealth::overall([['status' => 'pass'], ['status' => 'pass']]));
    $t->assertSame('warn', OpsHealth::overall([['status' => 'pass'], ['status' => 'warn']]));
    $t->assertSame('fail', OpsHealth::overall([['status' => 'warn'], ['status' => 'fail']]));
});

/* ------------------------- 数据库集成测试 ------------------------- */

$t->run('建单：生成唯一编号、写入 SLA 截止时间与提交时间线', function (TestSuite $t) use ($newIncident, $cleanup, $userId): void {
    $title = '自动化测试：报价单"含引号"与 <脚本> 字符';
    $id = $newIncident(['title' => $title], new DateTimeImmutable('2026-12-24 09:00:00'));
    try {
        $row = IncidentService::find(db(), $id);
        $t->assertTrue((bool)$row, '应能查询到新工单');
        $t->assertSame($title, $row['title']);
        $t->assertSame('pending', $row['status']);
        $t->assertSame('P2', $row['severity']);
        $t->assertSame($userId, (int)$row['reporter_id']);
        $t->assertSame('2026-12-24 09:00:00', $row['created_at']);
        $t->assertSame('2026-12-24 09:30:00', $row['response_due_at']);
        $t->assertSame('2026-12-24 13:00:00', $row['resolution_due_at']);
        $t->assertTrue((bool)preg_match('/^INC-20261224-[0-9A-F]{4}$/', $row['incident_no']));
        $events = IncidentService::events(db(), $id);
        $t->assertSame(1, count($events));
        $t->assertSame('created', $events[0]['event_type']);
        $t->assertSame('public', $events[0]['visibility']);
    } finally {
        $cleanup($id);
    }
});

$t->run('校验：过短描述、非法优先级与非法模块均被拒绝且不落库', function (TestSuite $t) use ($pdo, $newIncident, $cleanup): void {
    $before = (int)$pdo->query('SELECT COUNT(*) FROM incidents')->fetchColumn();
    $t->assertThrows(InvalidArgumentException::class, fn() => $newIncident(['description' => '太短']), '故障描述');
    $t->assertThrows(InvalidArgumentException::class, fn() => $newIncident(['severity' => 'P9']), '优先级');
    $t->assertThrows(InvalidArgumentException::class, fn() => $newIncident(['module' => '不存在的模块']), '功能模块');
    $after = (int)$pdo->query('SELECT COUNT(*) FROM incidents')->fetchColumn();
    $t->assertSame($before, $after, '校验失败时不应新增工单');
});

$t->run('受理：待受理 → 处理中，写入负责人与首次响应，重复受理被拒绝', function (TestSuite $t) use ($newIncident, $cleanup, $adminId, $adminName): void {
    $id = $newIncident();
    try {
        IncidentService::accept(db(), $id, $adminId, $adminName, '测试受理', new DateTimeImmutable('2026-12-24 09:20:00'));
        $row = IncidentService::find(db(), $id);
        $t->assertSame('processing', $row['status']);
        $t->assertSame($adminId, (int)$row['assignee_id']);
        $t->assertSame('2026-12-24 09:20:00', $row['first_response_at']);
        $t->assertSame($adminId, (int)$row['assignee_id']);
        $t->assertSame('accepted', IncidentService::events(db(), $id)[1]['event_type']);
        $t->assertThrows(DomainException::class,
            fn() => IncidentService::accept(db(), $id, $adminId, $adminName, '', new DateTimeImmutable('2026-12-24 09:21:00')), '待受理');
        $t->assertSame(2, count(IncidentService::events(db(), $id)), '失败的流转不得追加时间线');
    } finally {
        $cleanup($id);
    }
});

$t->run('评论：公开回复对报障人可见，内部排查记录仅管理员可见', function (TestSuite $t) use ($newIncident, $cleanup, $adminId, $adminName, $userId): void {
    $id = $newIncident();
    try {
        IncidentService::addComment(db(), $id, $adminId, $adminName, '内部：核对接口日志与参数', 'internal', new DateTimeImmutable('2026-12-24 09:05:00'));
        IncidentService::addComment(db(), $id, $userId, '报障用户', '补充：问题在 09:03 仍可复现', 'public', new DateTimeImmutable('2026-12-24 09:06:00'));
        $adminView = IncidentService::events(db(), $id, true);
        $publicView = IncidentService::events(db(), $id, false);
        $t->assertSame(3, count($adminView));
        $t->assertSame(2, count($publicView));
        $publicText = implode("\n", array_column($publicView, 'content'));
        $t->assertNotContains('核对接口日志', $publicText);
        $t->assertContains('仍可复现', $publicText);
        $t->assertThrows(InvalidArgumentException::class, fn() => IncidentService::addComment(db(), $id, $adminId, $adminName, '   ', 'public'));
        $t->assertThrows(InvalidArgumentException::class, fn() => IncidentService::addComment(db(), $id, $adminId, $adminName, 'x', 'secret'));
    } finally {
        $cleanup($id);
    }
});

$t->run('解决：仅处理中可提交，必须给出根因与方案，进入待验证', function (TestSuite $t) use ($newIncident, $cleanup, $adminId, $adminName): void {
    $id = $newIncident();
    try {
        $t->assertThrows(DomainException::class, fn() => IncidentService::resolve(db(), $id, $adminId, $adminName, '未受理不应能解决', '基础数据'));
        IncidentService::accept(db(), $id, $adminId, $adminName, '', new DateTimeImmutable('2026-12-24 09:10:00'));
        $t->assertThrows(InvalidArgumentException::class, fn() => IncidentService::resolve(db(), $id, $adminId, $adminName, '未定位不能提交', '待定位'));
        $t->assertThrows(InvalidArgumentException::class, fn() => IncidentService::resolve(db(), $id, $adminId, $adminName, '太短', '基础数据'));
        IncidentService::resolve(db(), $id, $adminId, $adminName, '修正知识库条目并回归 20 个同类问法', '基础数据', new DateTimeImmutable('2026-12-24 10:00:00'));
        $row = IncidentService::find(db(), $id);
        $t->assertSame('pending_verify', $row['status']);
        $t->assertSame('基础数据', $row['root_cause_category']);
        $t->assertSame('2026-12-24 10:00:00', $row['resolved_at']);
        $events = IncidentService::events(db(), $id);
        $last = end($events);
        $t->assertSame('resolved', $last['event_type']);
        $t->assertContains('回归 20 个同类问法', $last['content']);
    } finally {
        $cleanup($id);
    }
});

$t->run('验证失败：待验证 → 处理中，并清空解决时间继续计时', function (TestSuite $t) use ($newIncident, $cleanup, $adminId, $adminName, $userId): void {
    $id = $newIncident();
    try {
        IncidentService::accept(db(), $id, $adminId, $adminName, '', new DateTimeImmutable('2026-12-24 09:10:00'));
        IncidentService::resolve(db(), $id, $adminId, $adminName, '第一次修复方案说明', '应用程序缺陷', new DateTimeImmutable('2026-12-24 10:00:00'));
        IncidentService::verify(db(), $id, $userId, '报障用户', false, '重试后仍报错', new DateTimeImmutable('2026-12-24 10:10:00'));
        $row = IncidentService::find(db(), $id);
        $t->assertSame('processing', $row['status']);
        $t->assertSame(null, $row['resolved_at']);
        $events = IncidentService::events(db(), $id);
        $last = end($events);
        $t->assertSame('reopened', $last['event_type']);
        $t->assertContains('重试后仍报错', $last['content']);
    } finally {
        $cleanup($id);
    }
});

$t->run('完整闭环：验证通过 → 已解决 → 关闭 → 重新打开', function (TestSuite $t) use ($newIncident, $cleanup, $adminId, $adminName, $userId): void {
    $id = $newIncident();
    try {
        IncidentService::accept(db(), $id, $adminId, $adminName, '', new DateTimeImmutable('2026-12-24 09:10:00'));
        IncidentService::resolve(db(), $id, $adminId, $adminName, '修复接口异常返回并补充空值判断', '接口或第三方', new DateTimeImmutable('2026-12-24 09:40:00'));
        IncidentService::verify(db(), $id, $userId, '报障用户', true, '已恢复正常', new DateTimeImmutable('2026-12-24 09:45:00'));
        $t->assertSame('resolved', IncidentService::find(db(), $id)['status']);
        $t->assertThrows(DomainException::class, fn() => IncidentService::close(db(), $id, $userId, '普通用户', '越权关闭'));
        IncidentService::close(db(), $id, $adminId, $adminName, '回访确认', new DateTimeImmutable('2026-12-24 09:50:00'));
        $closed = IncidentService::find(db(), $id);
        $t->assertSame('closed', $closed['status']);
        $t->assertSame('2026-12-24 09:50:00', $closed['closed_at']);
        IncidentService::reopen(db(), $id, $userId, '报障用户', '次日再次复现', new DateTimeImmutable('2026-12-25 09:00:00'));
        $reopened = IncidentService::find(db(), $id);
        $t->assertSame('processing', $reopened['status']);
        $t->assertSame(null, $reopened['resolved_at']);
        $t->assertSame(null, $reopened['closed_at']);
        $events = IncidentService::events(db(), $id);
        $t->assertSame('reopened', end($events)['event_type']);
        $t->assertSame(6, count(IncidentService::events(db(), $id)));
    } finally {
        $cleanup($id);
    }
});

$t->run('升级上报：记录对象与原因，只能上报一次，无效对象被拒绝', function (TestSuite $t) use ($newIncident, $cleanup, $adminId, $adminName): void {
    $id = $newIncident();
    try {
        IncidentService::accept(db(), $id, $adminId, $adminName, '', new DateTimeImmutable('2026-12-24 09:05:00'));
        $t->assertThrows(InvalidArgumentException::class, fn() => IncidentService::escalate(db(), $id, $adminId, $adminName, '无关人员', '接口异常影响扩大'));
        IncidentService::escalate(db(), $id, $adminId, $adminName, '项目经理', '同类反馈增加，可能影响其他知识条目', new DateTimeImmutable('2026-12-24 09:15:00'));
        $row = IncidentService::find(db(), $id);
        $t->assertSame(1, (int)$row['is_escalated']);
        $t->assertSame('项目经理', $row['escalated_to']);
        $t->assertSame('2026-12-24 09:15:00', $row['escalated_at']);
        $events = IncidentService::events(db(), $id);
        $t->assertContains('升级上报至【项目经理】', end($events)['content']);
        $t->assertThrows(DomainException::class, fn() => IncidentService::escalate(db(), $id, $adminId, $adminName, '技术负责人', '重复上报'));
    } finally {
        $cleanup($id);
    }
});

$t->run('SLA 与统计：实际逾期解决会被识别，未关闭统计随建单/清理变化', function (TestSuite $t) use ($newIncident, $cleanup, $adminId, $adminName): void {
    $before = IncidentService::stats(db())['open'];
    $id = $newIncident();
    try {
        $afterCreate = IncidentService::stats(db())['open'];
        $t->assertSame($before + 1, $afterCreate);
        IncidentService::accept(db(), $id, $adminId, $adminName, '', new DateTimeImmutable('2026-12-24 09:20:00'));
        IncidentService::resolve(db(), $id, $adminId, $adminName, '修复处理耗时超过 SLA 的测试场景', '应用程序缺陷', new DateTimeImmutable('2026-12-24 13:01:00'));
        $row = IncidentService::find(db(), $id);
        $sla = IncidentService::slaState($row, new DateTimeImmutable('2026-12-24 13:10:00'));
        $t->assertSame('breached', $sla['state']);
        $t->assertFalse($sla['response_breached'], '首次响应 20 分钟应达标');
        $t->assertTrue($sla['resolution_breached'], '4 小时 1 分钟解决应超时');
        $t->assertContains('解决时限超时', IncidentService::slaHint($row, $sla));
    } finally {
        $cleanup($id);
    }
    $t->assertSame($before, IncidentService::stats(db())['open'], '清理后未关闭数应恢复');
});

$t->run('可观测性：ApiObserver 写入成功且不落库密钥/Token/聊天正文', function (TestSuite $t) use ($pdo): void {
    ApiObserver::start('test.observer', [
        'action' => 'send', 'password' => 'topsecret-password', 'nested' => ['token' => 'tok-secret', 'keep' => 'ok'],
    ]);
    ApiObserver::finish(200, false, 'Bearer sk-supersecret123456 password=topsecret-password invalid');
    $requestId = ApiObserver::requestId();
    $st = $pdo->prepare('SELECT * FROM api_logs WHERE request_id=?');
    $st->execute([$requestId]);
    $log = $st->fetch();
    try {
        $t->assertTrue((bool)$log, '应写入 api_logs');
        $t->assertSame('test.observer', $log['route']);
        $t->assertSame(0, (int)$log['ok']);
        $t->assertContains('[REDACTED]', $log['request_meta']);
        $t->assertNotContains('topsecret-password', $log['request_meta']);
        $t->assertNotContains('tok-secret', $log['request_meta']);
        $t->assertNotContains('supersecret', $log['error_message']);
        $t->assertNotContains('topsecret-password', $log['error_message']);
        $t->assertContains('invalid', $log['error_message']);
    } finally {
        if ($log) {
            $pdo->prepare('DELETE FROM api_logs WHERE id=?')->execute([$log['id']]);
        }
    }
});

$t->run('健康巡检：关键检查项全部执行，数据库检查通过', function (TestSuite $t) use ($pdo): void {
    $checks = OpsHealth::run($pdo);
    $names = array_column($checks, 'name');
    foreach (['database', 'schema', 'storage', 'llm_config', 'api_quality', 'incident_sla', 'knowledge'] as $name) {
        $t->assertTrue(in_array($name, $names, true), "缺少巡检项 {$name}");
    }
    $t->assertSame('pass', $checks[0]['status'], '数据库应可用');
    $t->assertTrue(in_array(OpsHealth::overall($checks), ['pass', 'warn', 'fail'], true), '整体状态应为合法枚举');
    // 接口质量和 SLA 是真实运营指标，会随演示/测试流量变化，因此这里只验证结构与数据库可用性。
});

exit($t->summary());
