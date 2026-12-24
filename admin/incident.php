<?php
/**
 * 运维保障中心 · 故障工单详情与闭环处置（管理员）。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$incident = $id > 0 ? IncidentService::find(db(), $id) : null;
$error = '';
$admin = current_user();
$actorId = (int)$admin['id'];
$actorName = trim((string)($admin['real_name'] ?: $admin['username'])) ?: '系统管理员';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $incident) {
    $action = (string)($_POST['action'] ?? '');
    if (!csrf_valid($_POST['_token'] ?? null)) {
        $error = '请求校验失败，请刷新页面后重试';
    } else {
        try {
            switch ($action) {
                case 'accept':
                    IncidentService::accept(db(), $id, $actorId, $actorName, clean_text((string)($_POST['note'] ?? '')));
                    log_action('受理故障工单', $incident['incident_no']);
                    flash('已受理并分配给你', 'success');
                    redirect('incident.php?id=' . $id);
                case 'comment':
                    $visibility = ($_POST['visibility'] ?? 'internal') === 'public' ? 'public' : 'internal';
                    IncidentService::addComment(db(), $id, $actorId, $actorName, (string)($_POST['content'] ?? ''), $visibility);
                    log_action('添加故障处理记录', $incident['incident_no'] . ' visibility=' . $visibility);
                    flash($visibility === 'public' ? '已添加对外回复' : '已添加内部处理记录', 'success');
                    redirect('incident.php?id=' . $id);
                case 'resolve':
                    IncidentService::resolve(db(), $id, $actorId, $actorName, (string)($_POST['resolution'] ?? ''), (string)($_POST['root_cause_category'] ?? ''));
                    log_action('提交故障解决方案', $incident['incident_no']);
                    flash('已提交解决，等待验证', 'success');
                    redirect('incident.php?id=' . $id);
                case 'verify_ok':
                    IncidentService::verify(db(), $id, $actorId, $actorName, true, (string)($_POST['note'] ?? ''));
                    log_action('验证故障已解决', $incident['incident_no']);
                    flash('验证通过，工单已标记为已解决', 'success');
                    redirect('incident.php?id=' . $id);
                case 'verify_fail':
                    IncidentService::verify(db(), $id, $actorId, $actorName, false, (string)($_POST['note'] ?? ''));
                    log_action('验证不通过', $incident['incident_no']);
                    flash('验证不通过，工单已退回处理中', 'warning');
                    redirect('incident.php?id=' . $id);
                case 'close':
                    IncidentService::close(db(), $id, $actorId, $actorName, (string)($_POST['note'] ?? ''));
                    log_action('关闭故障工单', $incident['incident_no']);
                    flash('工单已关闭', 'success');
                    redirect('incident.php?id=' . $id);
                case 'reopen':
                    IncidentService::reopen(db(), $id, $actorId, $actorName, (string)($_POST['reason'] ?? ''));
                    log_action('重新打开故障工单', $incident['incident_no']);
                    flash('工单已重新打开，进入处理中', 'warning');
                    redirect('incident.php?id=' . $id);
                case 'escalate':
                    IncidentService::escalate(db(), $id, $actorId, $actorName, (string)($_POST['target'] ?? ''), (string)($_POST['reason'] ?? ''));
                    log_action('升级上报故障', $incident['incident_no'] . ' → ' . ($_POST['target'] ?? ''));
                    flash('已完成升级上报，风险记录已写入时间线', 'success');
                    redirect('incident.php?id=' . $id);
                default:
                    $error = '未知操作';
            }
        } catch (InvalidArgumentException | DomainException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = '操作失败：' . $e->getMessage();
        }
        $incident = IncidentService::find(db(), $id) ?: $incident;
    }
}

if (!$incident) {
    http_response_code(404);
    $pageTitle = '工单不存在';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="card"><h3>故障工单不存在</h3><p class="muted">链接可能已失效。</p><p class="mt"><a class="btn btn-outline" href="incidents.php">返回故障工单中心</a></p></div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$now = new DateTimeImmutable('now');
$sla = IncidentService::slaState($incident, $now);
$events = IncidentService::events(db(), $id, true);
$eventsByType = [
    'created' => ['提交报修', '📝'], 'accepted' => ['受理工单', '👤'], 'comment' => ['处理记录', '💬'],
    'resolved' => ['提交解决', '🛠'], 'verified' => ['验证通过', '✅'], 'reopened' => ['重新打开', '🔄'],
    'closed' => ['关闭工单', '📁'], 'escalated' => ['升级上报', '⚠️'],
];
$status = (string)$incident['status'];
$isOpen = in_array($status, IncidentService::OPEN_STATUSES, true);
$name = static function (?string $real, ?string $username): string {
    $real = trim((string)$real);
    return $real !== '' ? $real : ((string)$username ?: '未知用户');
};

$pageTitle = '故障详情 ' . $incident['incident_no'];
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head ops-head">
    <div>
        <div class="muted"><a href="incidents.php">故障工单中心</a> / <?= e($incident['incident_no']) ?></div>
        <h2 style="margin-top:6px;">🚨 <?= e($incident['title']) ?></h2>
        <div class="ops-badges">
            <span class="sev-chip sev-<?= e($incident['severity']) ?>"><?= e(IncidentService::severityLabel($incident['severity'])) ?></span>
            <span class="tag status-<?= e($status) ?>"><?= e(IncidentService::statusLabel($status)) ?></span>
            <span class="sla-pill <?= e(IncidentService::slaCssClass($sla['state'])) ?>"><?= e($sla['label']) ?> · <?= e(IncidentService::slaHint($incident, $sla)) ?></span>
            <?php if ((int)$incident['is_escalated'] === 1): ?><span class="tag tag-escalated">⚠ 已上报<?= e($incident['escalated_to'] ? ' · ' . $incident['escalated_to'] : '') ?></span><?php endif; ?>
        </div>
    </div>
    <div class="ops-head-actions">
        <a class="btn btn-outline" href="api_monitor.php">📡 接口监控</a>
        <a class="btn btn-outline" href="incidents.php">← 返回列表</a>
    </div>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

<div class="ops-detail-grid">
    <div>
        <div class="card">
            <h3>故障描述</h3>
            <div class="incident-text"><?= nl2br(e($incident['description'])) ?></div>
            <div class="meta-grid mt">
                <div><span>功能模块</span><b><?= e($incident['module']) ?></b></div>
                <div><span>发生环境</span><b><?= e(IncidentService::ENVIRONMENTS[$incident['environment']] ?? $incident['environment']) ?></b></div>
                <div><span>影响范围</span><b><?= e(IncidentService::IMPACT_SCOPES[$incident['impact_scope']] ?? $incident['impact_scope']) ?></b></div>
                <div><span>报障来源</span><b><?= e(IncidentService::SOURCES[$incident['source']] ?? $incident['source']) ?></b></div>
                <div><span>错误码</span><b class="mono"><?= $incident['error_code'] !== '' ? e($incident['error_code']) : '—' ?></b></div>
                <div><span>业务 / 会话单号</span><b class="mono"><?= $incident['reference_no'] !== '' ? e($incident['reference_no']) : '—' ?></b></div>
                <div><span>报障人</span><b><?= e($name($incident['reporter_real_name'], $incident['reporter_username'])) ?></b></div>
                <div><span>负责人</span><b><?= $incident['assignee_id'] ? e($name($incident['assignee_real_name'], $incident['assignee_username'])) : '未分配' ?></b></div>
            </div>
        </div>

        <?php if (!empty($incident['resolution']) && in_array($status, ['pending_verify', 'resolved', 'closed'], true)): ?>
        <div class="card resolution-card">
            <h3>✅ 解决方案 <small class="muted">根因：<?= e($incident['root_cause_category']) ?></small></h3>
            <div class="incident-text"><?= nl2br(e($incident['resolution'])) ?></div>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="section-head"><h3>处理时间线</h3><span class="muted">共 <?= count($events) ?> 条记录</span></div>
            <div class="timeline">
                <?php foreach ($events as $ev): ?>
                    <?php [$evLabel, $evIcon] = $eventsByType[$ev['event_type']] ?? [$ev['event_type'], '•']; ?>
                    <div class="timeline-item timeline-<?= e($ev['event_type']) ?>">
                        <div class="timeline-marker"><?= $evIcon ?></div>
                        <div class="timeline-card">
                            <div class="timeline-head">
                                <div><strong><?= e($evLabel) ?></strong> <span class="timeline-actor"><?= e($ev['actor_name']) ?></span></div>
                                <time><?= e($ev['created_at']) ?></time>
                            </div>
                            <?php if ($ev['event_type'] === 'comment'): ?>
                                <span class="tag <?= $ev['visibility'] === 'internal' ? 'tag-internal' : 'tag-green' ?>"><?= $ev['visibility'] === 'internal' ? '仅内部可见' : '对报障人可见' ?></span>
                            <?php elseif ($ev['from_status'] && $ev['to_status']): ?>
                                <span class="muted"><?= e(IncidentService::statusLabel($ev['from_status'])) ?> → <?= e(IncidentService::statusLabel($ev['to_status'])) ?></span>
                            <?php endif; ?>
                            <div class="timeline-text"><?= nl2br(e($ev['content'])) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div>
        <div class="card side-card">
            <h3>⏱ SLA 与时限</h3>
            <div class="deadline-row <?= $sla['response_breached'] ? 'is-bad' : '' ?>">
                <div><span>首次响应</span><b><?= e(substr($incident['response_due_at'], 11, 5)) ?> 前</b></div>
                <small><?= empty($incident['first_response_at']) ? '尚未响应 · ' . e(IncidentService::formatDuration($sla['response_remaining'])) : '实际：' . e(substr($incident['first_response_at'], 5, 11)) . ($sla['response_breached'] ? '（超时）' : '（达标）') ?></small>
            </div>
            <div class="deadline-row <?= $sla['resolution_breached'] ? 'is-bad' : '' ?>">
                <div><span>解决时限</span><b><?= e(date('m-d H:i', strtotime($incident['resolution_due_at']))) ?></b></div>
                <small><?= empty($incident['resolved_at']) ? '尚未解决 · ' . e(IncidentService::formatDuration($sla['resolution_remaining'])) : '实际解决：' . e(substr($incident['resolved_at'], 5, 11)) . ($sla['resolution_breached'] ? '（超时）' : '（达标）') ?></small>
            </div>
            <p class="muted small-note">创建于 <?= e($incident['created_at']) ?>；SLA 按自然时间连续计算，重新打开后按原截止时间继续考核。</p>
        </div>

        <?php if ($status === 'pending'): ?>
        <div class="card side-card action-card">
            <h3>👤 受理工单</h3>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="accept">
                <label>受理备注（可选）</label>
                <textarea class="input" name="note" rows="2" placeholder="例如：已复现，开始检查接口与日志"></textarea>
                <button class="btn btn-primary btn-block mt" type="submit">受理并分配给我</button>
            </form>
        </div>
        <?php elseif ($status === 'processing'): ?>
        <div class="card side-card action-card">
            <h3>🛠 提交解决方案</h3>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="resolve">
                <label>根因分类 <span class="req">*</span></label>
                <select class="input" name="root_cause_category" required>
                    <option value="">请选择根因</option>
                    <?php foreach (IncidentService::ROOT_CAUSES as $cause): if ($cause === '待定位') continue; ?>
                        <option value="<?= e($cause) ?>"><?= e($cause) ?></option>
                    <?php endforeach; ?>
                </select>
                <label>解决方案 <span class="req">*</span></label>
                <textarea class="input" name="resolution" rows="5" required minlength="5" placeholder="写明处理措施、影响范围和验证方法"></textarea>
                <button class="btn btn-primary btn-block mt" type="submit">提交解决，进入待验证</button>
            </form>
        </div>
        <?php elseif ($status === 'pending_verify'): ?>
        <div class="card side-card action-card">
            <h3>🔎 验证处理结果</h3>
            <p class="muted">报障人可在报障页确认；管理员也可根据回访结果代为验证。</p>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>">
                <label>验证说明（可选）</label>
                <textarea class="input" name="note" rows="3" placeholder="例如：按原复现步骤验证通过"></textarea>
                <div class="action-pair mt">
                    <button class="btn btn-success" type="submit" name="action" value="verify_ok">验证通过</button>
                    <button class="btn btn-outline btn-danger-text" type="submit" name="action" value="verify_fail">不通过，退回处理</button>
                </div>
            </form>
        </div>
        <?php elseif ($status === 'resolved'): ?>
        <div class="card side-card action-card">
            <h3>📁 关闭工单</h3>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="close">
                <label>关闭备注（可选）</label>
                <input class="input" type="text" name="note" placeholder="例如：回访确认正常">
                <button class="btn btn-primary btn-block mt" type="submit">确认关闭</button>
            </form>
            <hr class="soft-divider">
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="reopen">
                <label>重新打开原因 <span class="req">*</span></label>
                <input class="input" type="text" name="reason" required minlength="2" placeholder="问题再次出现或验证未通过">
                <button class="btn btn-outline btn-block mt" type="submit">重新打开</button>
            </form>
        </div>
        <?php elseif ($status === 'closed'): ?>
        <div class="card side-card action-card">
            <h3>🔄 重新打开</h3>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="reopen">
                <label>重新打开原因 <span class="req">*</span></label>
                <textarea class="input" name="reason" rows="3" required minlength="2" placeholder="问题复现或其他需要继续处理的原因"></textarea>
                <button class="btn btn-outline btn-block mt" type="submit">重新打开工单</button>
            </form>
        </div>
        <?php endif; ?>

        <?php if ($isOpen && (int)$incident['is_escalated'] === 0): ?>
        <div class="card side-card escalate-card">
            <h3>⚠️ 重大风险上报</h3>
            <p class="muted">出现批量影响、核心流程受阻、短时间无法定位等情况时，及时升级并留痕。</p>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="escalate">
                <label>上报对象</label>
                <select class="input" name="target">
                    <?php foreach (IncidentService::ESCALATION_TARGETS as $target): ?><option value="<?= e($target) ?>"><?= e($target) ?></option><?php endforeach; ?>
                </select>
                <label>风险与上报原因 <span class="req">*</span></label>
                <textarea class="input" name="reason" rows="3" required minlength="4" placeholder="说明影响范围、已尝试的措施和所需支持"></textarea>
                <button class="btn btn-warning btn-block mt" type="submit">升级上报并记录</button>
            </form>
        </div>
        <?php elseif ((int)$incident['is_escalated'] === 1): ?>
        <div class="card side-card escalated-summary">
            <h3>⚠️ 已升级上报</h3>
            <p><b><?= e($incident['escalated_to']) ?></b> · <?= e($incident['escalated_at']) ?></p>
            <div class="incident-text"><?= nl2br(e($incident['escalated_reason'])) ?></div>
        </div>
        <?php endif; ?>

        <div class="card side-card action-card">
            <h3>💬 添加处理记录</h3>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="comment">
                <label>记录内容 <span class="req">*</span></label>
                <textarea class="input" name="content" rows="3" required maxlength="2000" placeholder="记录排查过程、证据、临时方案或客户回复"></textarea>
                <label>可见范围</label>
                <select class="input" name="visibility">
                    <option value="internal">仅内部可见（排查笔记、日志证据）</option>
                    <option value="public">对报障人可见（进展、回复）</option>
                </select>
                <button class="btn btn-outline btn-block mt" type="submit">保存处理记录</button>
            </form>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
