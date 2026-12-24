<?php
/**
 * 运维保障中心演示数据（仅在 incidents 表为空时写入）。
 * 使用 IncidentService 真实走一遍状态机，保证 SLA、时间线与统计口径一致。
 */
declare(strict_types=1);

function ops_seed_demo(PDO $pdo): int
{
    if ((int)$pdo->query('SELECT COUNT(*) FROM incidents')->fetchColumn() > 0) {
        return 0;
    }
    $admin = $pdo->query("SELECT id, username, real_name FROM users WHERE role='admin' ORDER BY id ASC LIMIT 1")->fetch();
    $user = $pdo->query("SELECT id, username, real_name FROM users WHERE role='user' ORDER BY id ASC LIMIT 1")->fetch();
    $other = $pdo->query("SELECT id, username, real_name FROM users WHERE role='user' ORDER BY id DESC LIMIT 1")->fetch();
    if (!$admin || !$user) {
        return 0;
    }
    $adminId = (int)$admin['id'];
    $adminName = trim((string)($admin['real_name'] ?: $admin['username'])) ?: '系统管理员';
    $userName = trim((string)($user['real_name'] ?: $user['username'])) ?: $user['username'];
    $other = $other ?: $user;
    $otherName = trim((string)($other['real_name'] ?: $other['username'])) ?: $other['username'];
    $now = new DateTimeImmutable('now');
    $created = 0;

    // 1) P1 待受理：刚提交，SLA 正常，展示紧急故障入口。
    IncidentService::create($pdo, (int)$user['id'], $userName, [
        'title' => '知识库命中后聊天页无响应，多个用户无法继续咨询',
        'description' => '生产环境多名用户反馈：询问退款政策并命中知识库后，页面一直显示“思考中”，无法继续发送消息。刷新后偶发恢复，影响正常咨询。',
        'module' => '智能问答', 'environment' => 'production', 'severity' => 'P1', 'impact_scope' => 'batch',
        'error_code' => 'ERR_SSE_TIMEOUT', 'reference_no' => 'CONV-DEMO-001', 'source' => 'chat',
    ], $now->modify('-8 minutes'));
    $created++;

    // 2) P2 处理中 + 已升级：首次响应达标，时间线完整。
    $id = IncidentService::create($pdo, (int)$user['id'], $userName, [
        'title' => '退款政策问答返回错误的退款天数',
        'description' => '用户询问“退款政策是什么”，知识库命中后回答“15 天无理由退款”，与当前 7 天政策不一致。其他问法暂未复现。',
        'module' => '知识库', 'environment' => 'production', 'severity' => 'P2', 'impact_scope' => 'partial',
        'error_code' => 'KB_ANSWER_MISMATCH', 'reference_no' => '退款政策是什么', 'source' => 'portal',
    ], $now->modify('-90 minutes'));
    IncidentService::accept($pdo, $id, $adminId, $adminName, '已受理，初步判断为知识库同义问法匹配到旧条目，正在核对命中结果。', $now->modify('-70 minutes'));
    IncidentService::escalate($pdo, $id, $adminId, $adminName, '项目经理', '疑似知识库缓存与数据库不一致，可能影响其他退款类问题，需要协调研发排查。', $now->modify('-55 minutes'));
    IncidentService::addComment($pdo, $id, $adminId, $adminName, '已导出命中日志并在测试环境复现，待研发确认旧条目缓存清理方案。', 'internal', $now->modify('-20 minutes'));
    IncidentService::addComment($pdo, $id, $adminId, $adminName, '已定位到旧版退款条目，正在修正并进行回归验证，预计 30 分钟内同步进展。', 'public', $now->modify('-18 minutes'));
    $created++;

    // 3) P3 待验证：SLA 已达标，等待用户确认。
    $id = IncidentService::create($pdo, (int)$user['id'], $userName, [
        'title' => '历史咨询记录详情弹窗偶尔显示空白',
        'description' => '从历史记录点击“查看”后，弹窗内偶尔没有消息内容。刷新页面后再次打开通常可以恢复，疑似详情接口偶发返回空数据。',
        'module' => '会话与历史', 'environment' => 'production', 'severity' => 'P3', 'impact_scope' => 'partial',
        'error_code' => 'HISTORY_EMPTY', 'reference_no' => 'HISTORY-DEMO-018', 'source' => 'portal',
    ], $now->modify('-1 day -2 hours'));
    IncidentService::accept($pdo, $id, $adminId, $adminName, '已复现，检查详情接口返回与前端渲染逻辑。', $now->modify('-1 day -1 hour -50 minutes'));
    IncidentService::resolve($pdo, $id, $adminId, $adminName,
        '为详情接口增加空结果兜底并修正前端加载顺序，回归验证 20 个历史会话均正常显示。',
        '应用程序缺陷', $now->modify('-1 day -1 hour -20 minutes'));
    $created++;

    // 4) P4 已关闭：证明从受理到关闭的完整审计链。
    $id = IncidentService::create($pdo, (int)$user['id'], $userName, [
        'title' => '修改头像后导航栏仍显示旧头像',
        'description' => '在个人中心成功上传新头像并提示更新成功，但页面顶部仍显示旧头像，重新登录后恢复正常。希望优化刷新逻辑。',
        'module' => '账户与权限', 'environment' => 'production', 'severity' => 'P4', 'impact_scope' => 'single',
        'error_code' => 'AVATAR_CACHE', 'reference_no' => 'USER-DEMO-007', 'source' => 'manual',
    ], $now->modify('-3 days'));
    IncidentService::accept($pdo, $id, $adminId, $adminName, '已受理，属于显示缓存问题，不影响账号与咨询数据。', $now->modify('-3 days +10 minutes'));
    IncidentService::resolve($pdo, $id, $adminId, $adminName, '调整头像 URL 版本参数并刷新会话缓存，已验证重新进入页面即可显示新头像。',
        '需求或配置', $now->modify('-3 days +35 minutes'));
    IncidentService::verify($pdo, $id, $adminId, $adminName, true, '已按反馈路径验证通过。', $now->modify('-3 days +50 minutes'));
    IncidentService::close($pdo, $id, $adminId, $adminName, '回访用户确认显示正常，关闭工单。', $now->modify('-3 days +55 minutes'));
    $created++;

    // 5) P2 已超时：用于演示风险识别与优先处理。
    IncidentService::create($pdo, (int)$other['id'], $otherName, [
        'title' => '客服回复内容偶尔只显示前半段',
        'description' => '智能对话模式下，回复较长时页面偶尔只显示前半段，等待后也不再更新。重新发送同一问题可能恢复正常，已影响部分用户的咨询体验。',
        'module' => '智能问答', 'environment' => 'production', 'severity' => 'P2', 'impact_scope' => 'partial',
        'error_code' => 'SSE_EARLY_CLOSE', 'reference_no' => 'CONV-DEMO-023', 'source' => 'chat',
    ], $now->modify('-5 hours'));
    $created++;

    return $created;
}
