<?php
/**
 * 用户报障入口：提交系统故障、查看本人报障进度、确认解决或申请重新处理。
 * 与“转人工客服工单”区分：这里处理系统/功能异常，由运维按 SLA 闭环。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

$me = current_user();
$uid = (int)$me['id'];
$myName = trim((string)($me['real_name'] ?: $me['username'])) ?: '用户';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!csrf_valid($_POST['_token'] ?? null)) {
        $error = '请求校验失败，请刷新页面后重试';
    } else {
        try {
            if ($action === 'create') {
                $data = [
                    'title' => $_POST['title'] ?? '', 'description' => $_POST['description'] ?? '',
                    'module' => $_POST['module'] ?? '其他', 'environment' => $_POST['environment'] ?? 'production',
                    'severity' => $_POST['severity'] ?? 'P3', 'impact_scope' => $_POST['impact_scope'] ?? 'unknown',
                    'error_code' => $_POST['error_code'] ?? '', 'reference_no' => $_POST['reference_no'] ?? '',
                    'source' => 'portal',
                ];
                $newId = IncidentService::create(db(), $uid, $myName, $data);
                $created = IncidentService::find(db(), $newId);
                log_action('提交故障报修', ($created['incident_no'] ?? "#{$newId}") . ' ' . ($created['title'] ?? ''));
                flash('故障报修已提交，工单编号 ' . ($created['incident_no'] ?? "#{$newId}"), 'success');
                redirect('reports.php?id=' . $newId);
            }

            $id = (int)($_POST['id'] ?? 0);
            $incident = $id > 0 ? IncidentService::find(db(), $id) : null;
            if (!$incident || (int)$incident['reporter_id'] !== $uid) {
                throw new DomainException('故障工单不存在或无权操作');
            }
            if ($action === 'comment') {
                IncidentService::addComment(db(), $id, $uid, $myName, (string)($_POST['content'] ?? ''), 'public');
                log_action('补充故障信息', $incident['incident_no']);
                flash('补充信息已提交', 'success');
                redirect('reports.php?id=' . $id);
            }
            if ($action === 'verify_ok' || $action === 'verify_fail') {
                IncidentService::verify(db(), $id, $uid, $myName, $action === 'verify_ok', (string)($_POST['note'] ?? ''));
                log_action($action === 'verify_ok' ? '用户确认故障解决' : '用户反馈故障未解决', $incident['incident_no']);
                flash($action === 'verify_ok' ? '已确认解决，感谢反馈' : '已反馈未解决，运维将继续处理', $action === 'verify_ok' ? 'success' : 'warning');
                redirect('reports.php?id=' . $id);
            }
            if ($action === 'reopen') {
                IncidentService::reopen(db(), $id, $uid, $myName, (string)($_POST['reason'] ?? ''));
                log_action('用户申请重新处理', $incident['incident_no']);
                flash('已重新打开，运维将继续处理', 'warning');
                redirect('reports.php?id=' . $id);
            }
            throw new DomainException('未知操作');
        } catch (InvalidArgumentException | DomainException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = '操作失败，请稍后重试';
        }
    }
}

$now = new DateTimeImmutable('now');
$detailId = (int)($_GET['id'] ?? 0);
$detail = null;
$detailEvents = [];
if ($detailId > 0 && $error === '') {
    $candidate = IncidentService::find(db(), $detailId);
    if ($candidate && (int)$candidate['reporter_id'] === $uid) {
        $detail = $candidate;
        $detailEvents = IncidentService::events(db(), $detailId, false);
    } else {
        $error = '故障工单不存在或无权查看';
    }
}

$st = db()->prepare(
    'SELECT i.*, a.username AS assignee_username, a.real_name AS assignee_real_name
     FROM incidents i LEFT JOIN users a ON a.id = i.assignee_id
     WHERE i.reporter_id = ? ORDER BY i.created_at DESC, i.id DESC'
);
$st->execute([$uid]);
$myIncidents = $st->fetchAll();
foreach ($myIncidents as &$row) {
    $row['_sla'] = IncidentService::slaState($row, $now);
}
unset($row);
$openCount = count(array_filter($myIncidents, static fn(array $r): bool => in_array($r['status'], IncidentService::OPEN_STATUSES, true)));

$eventsByType = [
    'created' => ['提交报修', '📝'], 'accepted' => ['已受理', '👤'], 'comment' => ['处理回复', '💬'],
    'resolved' => ['提交解决', '🛠'], 'verified' => ['验证通过', '✅'], 'reopened' => ['重新打开', '🔄'],
    'closed' => ['工单关闭', '📁'], 'escalated' => ['升级上报', '⚠️'],
];

$pageTitle = '故障报修';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head ops-head">
    <div>
        <h2>🚨 故障报修</h2>
        <p class="muted">反馈系统报错、功能异常或响应超时；提交后可查看处理进展、补充信息并确认是否解决。</p>
    </div>
    <?php if ($detail): ?><div class="ops-head-actions"><a class="btn btn-outline" href="reports.php">← 返回报障首页</a></div><?php endif; ?>
</div>

<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

<?php if ($detail): ?>
    <?php $sla = IncidentService::slaState($detail, $now); $status = $detail['status']; ?>
    <div class="card incident-hero">
        <div class="muted mono"><?= e($detail['incident_no']) ?></div>
        <h3><?= e($detail['title']) ?></h3>
        <div class="ops-badges">
            <span class="sev-chip sev-<?= e($detail['severity']) ?>"><?= e(IncidentService::severityLabel($detail['severity'])) ?></span>
            <span class="tag status-<?= e($status) ?>"><?= e(IncidentService::statusLabel($status)) ?></span>
            <span class="sla-pill <?= e(IncidentService::slaCssClass($sla['state'])) ?>"><?= e($sla['label']) ?> · <?= e(IncidentService::slaHint($detail, $sla)) ?></span>
            <?php if ((int)$detail['is_escalated'] === 1): ?><span class="tag tag-escalated">⚠ 已升级至<?= e($detail['escalated_to']) ?></span><?php endif; ?>
        </div>
        <div class="incident-text mt"><?= nl2br(e($detail['description'])) ?></div>
        <div class="meta-grid mt">
            <div><span>功能模块</span><b><?= e($detail['module']) ?></b></div>
            <div><span>发生环境</span><b><?= e(IncidentService::ENVIRONMENTS[$detail['environment']] ?? $detail['environment']) ?></b></div>
            <div><span>影响范围</span><b><?= e(IncidentService::IMPACT_SCOPES[$detail['impact_scope']] ?? $detail['impact_scope']) ?></b></div>
            <div><span>当前负责人</span><b><?= $detail['assignee_id'] ? e(trim((string)($detail['assignee_real_name'] ?: $detail['assignee_username']))) : '等待受理' ?></b></div>
            <div><span>提交时间</span><b><?= e($detail['created_at']) ?></b></div>
            <div><span>首次响应截止</span><b><?= e($detail['response_due_at']) ?></b></div>
        </div>
    </div>

    <?php if (!empty($detail['resolution']) && in_array($status, ['pending_verify', 'resolved', 'closed'], true)): ?>
    <div class="card resolution-card">
        <h3>✅ 解决方案</h3>
        <div class="incident-text"><?= nl2br(e($detail['resolution'])) ?></div>
    </div>
    <?php endif; ?>

    <?php if ($status === 'pending_verify'): ?>
    <div class="card action-needed-card">
        <h3>🔎 请确认问题是否已经解决</h3>
        <p class="muted">运维已提交解决方案。确认解决后工单进入「已解决」；如仍异常，请选择未解决并说明情况。</p>
        <form method="post" class="verify-form">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$detail['id'] ?>">
            <label>反馈说明（可选，选择未解决时建议填写）</label>
            <textarea class="input" name="note" rows="2" placeholder="例如：按原步骤重试已恢复正常 / 仍然提示超时"></textarea>
            <div class="action-pair mt">
                <button class="btn btn-success" type="submit" name="action" value="verify_ok">✅ 问题已解决</button>
                <button class="btn btn-outline btn-danger-text" type="submit" name="action" value="verify_fail">问题仍存在，退回处理</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <div class="ops-detail-grid">
        <div class="card">
            <div class="section-head"><h3>处理进展</h3><span class="muted">公开记录 <?= count($detailEvents) ?> 条</span></div>
            <div class="timeline">
                <?php foreach ($detailEvents as $ev): ?>
                    <?php [$evLabel, $evIcon] = $eventsByType[$ev['event_type']] ?? [$ev['event_type'], '•']; ?>
                    <div class="timeline-item">
                        <div class="timeline-marker"><?= $evIcon ?></div>
                        <div class="timeline-card">
                            <div class="timeline-head"><div><strong><?= e($evLabel) ?></strong> <span class="timeline-actor"><?= e($ev['actor_name']) ?></span></div><time><?= e($ev['created_at']) ?></time></div>
                            <div class="timeline-text"><?= nl2br(e($ev['content'])) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if (in_array($status, IncidentService::OPEN_STATUSES, true)): ?>
            <hr class="soft-divider">
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$detail['id'] ?>"><input type="hidden" name="action" value="comment">
                <label>补充信息 <span class="req">*</span></label>
                <textarea class="input" name="content" rows="2" required maxlength="2000" placeholder="补充复现时间、错误码或新发现的情况"></textarea>
                <button class="btn btn-outline mt" type="submit">提交补充</button>
            </form>
            <?php elseif (in_array($status, ['resolved', 'closed'], true)): ?>
            <hr class="soft-divider">
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$detail['id'] ?>"><input type="hidden" name="action" value="reopen">
                <label>问题又出现了？</label>
                <input class="input" type="text" name="reason" required minlength="2" placeholder="说明复现的现象，申请重新处理">
                <button class="btn btn-outline mt" type="submit">申请重新处理</button>
            </form>
            <?php endif; ?>
        </div>
        <div class="card side-card">
            <h3>🛡 报障小贴士</h3>
            <ul class="plain-list">
                <li>说清“做了什么、看到什么、期望正常是什么”。</li>
                <li>附上发生时间、错误码、相关业务单号，能明显缩短定位时间。</li>
                <li>批量或核心流程不可用时选择较高优先级，并在描述中说明影响人数。</li>
                <li>不要在工单中填写密码、验证码、身份证号、银行卡号等敏感信息。</li>
            </ul>
            <p class="muted small-note">SLA 是处理目标时间，不代表承诺一定在时限内解决所有问题；重大风险会升级至项目经理或技术负责人。</p>
        </div>
    </div>

<?php else: ?>
    <div class="ops-intro card">
        <div>
            <h3>发现问题？把现象和影响说清楚</h3>
            <p class="muted">智能问答答非所问可先转人工客服；页面报错、接口失败、响应超时、数据展示异常等系统问题请提交故障报修。</p>
        </div>
        <div class="ops-intro-stats"><b><?= count($myIncidents) ?></b><span>我的报障</span><b><?= $openCount ?></b><span>处理中</span></div>
    </div>

    <div class="ops-detail-grid">
        <div class="card">
            <h3>📝 新建故障报修</h3>
            <form method="post" id="reportForm">
                <?= csrf_field() ?><input type="hidden" name="action" value="create">
                <label>故障标题 <span class="req">*</span></label>
                <input class="input" type="text" name="title" required minlength="4" maxlength="200" value="<?= e($_POST['title'] ?? '') ?>" placeholder="用一句话描述现象，例如：知识库命中后页面一直显示思考中">
                <div class="form-grid mt-xs">
                    <div><label>功能模块 <span class="req">*</span></label><select class="input" name="module"><?php foreach (IncidentService::MODULES as $mod): ?><option value="<?= e($mod) ?>"><?= e($mod) ?></option><?php endforeach; ?></select></div>
                    <div><label>发生环境 <span class="req">*</span></label><select class="input" name="environment"><?php foreach (IncidentService::ENVIRONMENTS as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
                    <div><label>优先级 <span class="req">*</span></label><select class="input" name="severity"><?php foreach (IncidentService::PRIORITIES as $key => $rule): ?><option value="<?= e($key) ?>" <?= $key === 'P3' ? 'selected' : '' ?>><?= e($rule['label']) ?> · <?= e($rule['hint']) ?></option><?php endforeach; ?></select></div>
                    <div><label>影响范围 <span class="req">*</span></label><select class="input" name="impact_scope"><?php foreach (IncidentService::IMPACT_SCOPES as $key => $label): ?><option value="<?= e($key) ?>" <?= $key === 'single' ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                    <div><label>错误码（可选）</label><input class="input" type="text" name="error_code" maxlength="80" value="<?= e($_POST['error_code'] ?? '') ?>" placeholder="例如：HTTP 500 / ERR_TIMEOUT"></div>
                    <div><label>业务 / 会话单号（可选）</label><input class="input" type="text" name="reference_no" maxlength="100" value="<?= e($_POST['reference_no'] ?? '') ?>" placeholder="请使用脱敏后的编号"></div>
                </div>
                <label>故障描述 <span class="req">*</span></label>
                <textarea class="input" name="description" rows="5" required minlength="10" maxlength="5000" placeholder="请补充：操作步骤、实际现象、期望结果、发生时间、影响哪些用户；如有报错截图可在此描述报错内容。"><?= e($_POST['description'] ?? '') ?></textarea>
                <p class="muted small-note">⚠ 请勿填写密码、验证码、完整身份证号、支付账号等敏感信息。SLA 标准：P1 15 分钟响应 / 2 小时解决；P2 30 分钟 / 4 小时；P3 2 小时 / 8 小时；P4 8 小时 / 48 小时。</p>
                <button class="btn btn-primary btn-lg mt" type="submit">提交故障报修</button>
            </form>
        </div>
        <div class="card side-card">
            <h3>📋 我的报障记录</h3>
            <?php if (!$myIncidents): ?>
                <div class="empty-state"><b>还没有报障记录</b><span>提交后会在这里看到受理、处理和验证进度。</span></div>
            <?php else: ?>
                <div class="my-report-list">
                <?php foreach ($myIncidents as $r): $rs = $r['_sla']; ?>
                    <a class="my-report-item" href="reports.php?id=<?= (int)$r['id'] ?>">
                        <div class="my-report-top"><span class="sev-chip sev-<?= e($r['severity']) ?>"><?= e($r['severity']) ?></span><span class="tag status-<?= e($r['status']) ?>"><?= e(IncidentService::statusLabel($r['status'])) ?></span><time><?= e(date('m-d H:i', strtotime($r['created_at']))) ?></time></div>
                        <b><?= e($r['title']) ?></b>
                        <div class="muted"><span class="mono"><?= e($r['incident_no']) ?></span> · <span class="<?= e(IncidentService::slaCssClass($rs['state'])) ?>-text"><?= e($rs['label']) ?></span></div>
                    </a>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
