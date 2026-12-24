<?php
/**
 * 运维故障工单领域服务。
 *
 * 负责：SLA 计算、工单创建、状态流转、升级上报、时间线与统计。
 * 所有写操作使用事务，状态操作通过 SELECT ... FOR UPDATE 锁定工单，避免并发重复处理。
 */
declare(strict_types=1);

final class IncidentService
{
    /** SLA 按 7×24 小时自然时间计算，单位：分钟。 */
    public const PRIORITIES = [
        'P1' => ['label' => 'P1 紧急', 'response_minutes' => 15, 'resolution_minutes' => 120, 'hint' => '核心业务不可用、批量用户受影响'],
        'P2' => ['label' => 'P2 高', 'response_minutes' => 30, 'resolution_minutes' => 240, 'hint' => '主要流程受阻、影响部分用户'],
        'P3' => ['label' => 'P3 中', 'response_minutes' => 120, 'resolution_minutes' => 480, 'hint' => '功能异常但有替代方案'],
        'P4' => ['label' => 'P4 低', 'response_minutes' => 480, 'resolution_minutes' => 2880, 'hint' => '咨询、展示问题或优化建议'],
    ];

    public const STATUSES = [
        'pending' => '待受理',
        'processing' => '处理中',
        'pending_verify' => '待验证',
        'resolved' => '已解决',
        'closed' => '已关闭',
    ];

    public const OPEN_STATUSES = ['pending', 'processing', 'pending_verify'];

    /** 状态机：目标状态 => 动作名称。 */
    public const TRANSITIONS = [
        'pending' => ['processing' => '受理'],
        'processing' => ['pending_verify' => '提交解决'],
        'pending_verify' => ['resolved' => '验证通过', 'processing' => '验证不通过'],
        'resolved' => ['closed' => '关闭工单'],
        'closed' => [],
    ];

    public const MODULES = ['智能问答', '知识库', '会话与历史', '工单服务', '账户与权限', '接口与集成', '其他'];

    public const ENVIRONMENTS = [
        'production' => '生产环境',
        'uat' => '预发布环境',
        'test' => '测试环境',
        'unknown' => '暂不确定',
    ];

    public const IMPACT_SCOPES = [
        'single' => '单个用户',
        'partial' => '部分用户',
        'batch' => '批量用户 / 多个机构',
        'all' => '全部用户',
        'unknown' => '待确认',
    ];

    public const SOURCES = [
        'portal' => '用户门户',
        'chat' => '智能客服',
        'monitor' => '监控告警',
        'manual' => '运维群 / 电话',
    ];

    public const ROOT_CAUSES = [
        '待定位', '需求或配置', '基础数据', '接口或第三方', '应用程序缺陷', '网络或环境', '用户操作', '其他',
    ];

    public const ESCALATION_TARGETS = ['项目经理', '技术负责人', '运维负责人'];

    public static function priority(string $priority): array
    {
        if (!isset(self::PRIORITIES[$priority])) {
            throw new InvalidArgumentException('无效的优先级');
        }
        return self::PRIORITIES[$priority];
    }

    public static function deadlines(string $priority, DateTimeImmutable $createdAt): array
    {
        $rule = self::priority($priority);
        return [
            'response_due_at' => $createdAt->modify('+' . $rule['response_minutes'] . ' minutes'),
            'resolution_due_at' => $createdAt->modify('+' . $rule['resolution_minutes'] . ' minutes'),
        ];
    }

    /**
     * 计算一条工单的 SLA 状态，供列表、详情、统计和自动化测试共用。
     *
     * @return array{state:string,label:string,response_breached:bool,resolution_breached:bool,
     *               response_remaining:int,resolution_remaining:int,response_at_risk:bool,resolution_at_risk:bool}
     */
    public static function slaState(array $incident, ?DateTimeImmutable $now = null): array
    {
        $nowTs = ($now ?? new DateTimeImmutable('now'))->getTimestamp();
        $createdTs = strtotime((string)$incident['created_at']);
        $responseDue = strtotime((string)$incident['response_due_at']);
        $resolutionDue = strtotime((string)$incident['resolution_due_at']);
        if ($createdTs === false || $responseDue === false || $resolutionDue === false) {
            throw new InvalidArgumentException('工单时间字段格式无效');
        }
        $status = (string)$incident['status'];
        $firstResponse = !empty($incident['first_response_at']) ? strtotime((string)$incident['first_response_at']) : null;
        $resolvedAt = !empty($incident['resolved_at']) ? strtotime((string)$incident['resolved_at']) : null;

        // 首次响应：已响应看实际响应时间，未响应看当前是否已经越过截止时间。
        $responseBreached = $firstResponse !== null ? $firstResponse > $responseDue : $nowTs > $responseDue;
        $responseRemaining = $responseDue - $nowTs;
        $responseWindow = max(1, $responseDue - $createdTs);
        $responseAtRisk = $firstResponse === null && $status === 'pending' && !$responseBreached
            && $responseRemaining <= (int)ceil($responseWindow * 0.2);

        // 解决时限：解决时间以 resolved_at 为准；未解决则继续计时。
        $resolutionBreached = $resolvedAt !== null ? $resolvedAt > $resolutionDue : $nowTs > $resolutionDue;
        $resolutionRemaining = $resolutionDue - $nowTs;
        $resolutionWindow = max(1, $resolutionDue - $createdTs);
        $resolutionAtRisk = $resolvedAt === null && !$resolutionBreached && in_array($status, ['pending', 'processing'], true)
            && $resolutionRemaining <= (int)ceil($resolutionWindow * 0.2);

        if ($responseBreached || $resolutionBreached) {
            $state = 'breached';
            $label = 'SLA 已超时';
        } elseif ($responseAtRisk || $resolutionAtRisk) {
            $state = 'at_risk';
            $label = 'SLA 临期';
        } elseif ($resolvedAt !== null || in_array($status, ['pending_verify', 'resolved', 'closed'], true)) {
            $state = 'met';
            $label = 'SLA 已达标';
        } else {
            $state = 'on_track';
            $label = 'SLA 正常';
        }

        return [
            'state' => $state,
            'label' => $label,
            'response_breached' => $responseBreached,
            'resolution_breached' => $resolutionBreached,
            'response_remaining' => $responseRemaining,
            'resolution_remaining' => $resolutionRemaining,
            'response_at_risk' => $responseAtRisk,
            'resolution_at_risk' => $resolutionAtRisk,
        ];
    }

    public static function formatDuration(int $seconds): string
    {
        $over = $seconds < 0;
        $seconds = abs($seconds);
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($days > 0) {
            $parts[] = $days . '天';
        }
        if ($hours > 0) {
            $parts[] = $hours . '小时';
        }
        if ($minutes > 0 && $days === 0) {
            $parts[] = $minutes . '分钟';
        }
        if (!$parts) {
            $parts[] = max(1, $seconds) . '秒';
        }
        return ($over ? '已超时 ' : '剩余 ') . implode('', $parts);
    }

    /** 把 SLA 计算结果转成适合列表/详情展示的一行提示。 */
    public static function slaHint(array $incident, array $sla): string
    {
        if ($sla['state'] === 'breached') {
            $parts = [];
            if ($sla['response_breached']) {
                $parts[] = '首次响应超时';
            }
            if ($sla['resolution_breached']) {
                $parts[] = '解决时限超时';
            }
            return implode('，', $parts);
        }
        if ($sla['state'] === 'met') {
            return '首次响应与解决均在时限内';
        }
        $candidates = [];
        if (empty($incident['first_response_at'])) {
            $candidates[] = $sla['response_remaining'];
        }
        if (empty($incident['resolved_at'])) {
            $candidates[] = $sla['resolution_remaining'];
        }
        $remaining = $candidates ? min($candidates) : $sla['resolution_remaining'];
        return ($sla['state'] === 'at_risk' ? '临期：' : '') . self::formatDuration($remaining);
    }

    public static function userCanView(array $incident, array $user): bool
    {
        return ($user['role'] ?? '') === 'admin' || (int)($incident['reporter_id'] ?? 0) === (int)($user['id'] ?? 0);
    }

    public static function create(PDO $pdo, int $reporterId, string $reporterName, array $data, ?DateTimeImmutable $now = null): int
    {
        $title = clean_text((string)($data['title'] ?? ''));
        $description = clean_text((string)($data['description'] ?? ''));
        $module = (string)($data['module'] ?? '其他');
        $environment = (string)($data['environment'] ?? 'production');
        $severity = strtoupper((string)($data['severity'] ?? 'P3'));
        $impactScope = (string)($data['impact_scope'] ?? 'unknown');
        $source = (string)($data['source'] ?? 'portal');
        $errorCode = mb_substr(clean_text((string)($data['error_code'] ?? '')), 0, 80);
        $referenceNo = mb_substr(clean_text((string)($data['reference_no'] ?? '')), 0, 100);

        if (mb_strlen($title) < 4 || mb_strlen($title) > 200) {
            throw new InvalidArgumentException('故障标题需为 4–200 个字符，请概括现象和影响');
        }
        if (mb_strlen($description) < 10 || mb_strlen($description) > 5000) {
            throw new InvalidArgumentException('故障描述需为 10–5000 个字符，请补充复现步骤和影响范围');
        }
        if (!in_array($module, self::MODULES, true)) {
            throw new InvalidArgumentException('请选择有效的功能模块');
        }
        if (!isset(self::ENVIRONMENTS[$environment])) {
            throw new InvalidArgumentException('请选择有效的环境');
        }
        if (!isset(self::PRIORITIES[$severity])) {
            throw new InvalidArgumentException('请选择有效的优先级');
        }
        if (!isset(self::IMPACT_SCOPES[$impactScope])) {
            throw new InvalidArgumentException('请选择有效的影响范围');
        }
        if (!isset(self::SOURCES[$source])) {
            throw new InvalidArgumentException('无效的故障来源');
        }

        $now ??= new DateTimeImmutable('now');
        $createdAt = $now->format('Y-m-d H:i:s');
        $deadlines = self::deadlines($severity, $now);

        $pdo->beginTransaction();
        try {
            $incidentNo = self::generateIncidentNo($pdo, $now);
            $st = $pdo->prepare(
                'INSERT INTO incidents
                 (incident_no, reporter_id, source, title, description, module, environment, severity, impact_scope,
                  error_code, reference_no, status, response_due_at, resolution_due_at, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,\'pending\',?,?,?,?)'
            );
            $st->execute([
                $incidentNo, $reporterId, $source, $title, $description, $module, $environment, $severity, $impactScope,
                $errorCode, $referenceNo, $deadlines['response_due_at']->format('Y-m-d H:i:s'),
                $deadlines['resolution_due_at']->format('Y-m-d H:i:s'), $createdAt, $createdAt,
            ]);
            $id = (int)$pdo->lastInsertId();
            self::insertEvent($pdo, $id, $reporterId, $reporterName, 'created', null, 'pending', 'public',
                "提交故障报修，优先级 {$severity}，影响范围：" . self::IMPACT_SCOPES[$impactScope], $createdAt);
            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function accept(PDO $pdo, int $incidentId, int $actorId, string $actorName, string $note = '', ?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable('now');
        $at = $now->format('Y-m-d H:i:s');
        self::transaction($pdo, function (PDO $pdo) use ($incidentId, $actorId, $actorName, $note, $at): void {
            self::assertRole($pdo, $actorId, ['admin'], '只有管理员可以受理工单');
            $incident = self::lock($pdo, $incidentId);
            if ($incident['status'] !== 'pending') {
                throw new DomainException('只有「待受理」的工单可以受理');
            }
            $first = $incident['first_response_at'] ?: $at;
            $pdo->prepare('UPDATE incidents SET status=?, assignee_id=?, first_response_at=?, updated_at=? WHERE id=?')
                ->execute(['processing', $actorId, $first, $at, $incidentId]);
            self::insertEvent($pdo, $incidentId, $actorId, $actorName, 'accepted', 'pending', 'processing', 'public',
                $note !== '' ? $note : '已受理，开始定位问题', $at);
        });
    }

    public static function addComment(PDO $pdo, int $incidentId, int $actorId, string $actorName, string $content, string $visibility = 'internal', ?DateTimeImmutable $now = null): void
    {
        $content = clean_text($content);
        if ($content === '' || mb_strlen($content) > 2000) {
            throw new InvalidArgumentException('处理记录不能为空，且不超过 2000 个字符');
        }
        if (!in_array($visibility, ['public', 'internal'], true)) {
            throw new InvalidArgumentException('无效的可见范围');
        }
        $at = ($now ?? new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        self::transaction($pdo, function (PDO $pdo) use ($incidentId, $actorId, $actorName, $content, $visibility, $at): void {
            $incident = self::lock($pdo, $incidentId);
            $role = self::actorRole($pdo, $actorId);
            if ($role !== 'admin' && (int)$incident['reporter_id'] !== $actorId) {
                throw new DomainException('只有管理员或报障人本人可以添加记录');
            }
            if ($visibility === 'internal' && $role !== 'admin') {
                throw new DomainException('只有管理员可以添加内部记录');
            }
            self::insertEvent($pdo, $incidentId, $actorId, $actorName, 'comment', null, null, $visibility, $content, $at);
        });
    }

    public static function resolve(PDO $pdo, int $incidentId, int $actorId, string $actorName, string $resolution, string $rootCause, ?DateTimeImmutable $now = null): void
    {
        $resolution = clean_text($resolution);
        if (mb_strlen($resolution) < 5 || mb_strlen($resolution) > 3000) {
            throw new InvalidArgumentException('解决方案需为 5–3000 个字符');
        }
        if (!in_array($rootCause, self::ROOT_CAUSES, true) || $rootCause === '待定位') {
            throw new InvalidArgumentException('提交解决时请选择明确的根因分类');
        }
        $at = ($now ?? new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        self::transaction($pdo, function (PDO $pdo) use ($incidentId, $actorId, $actorName, $resolution, $rootCause, $at): void {
            self::assertRole($pdo, $actorId, ['admin'], '只有管理员可以提交解决方案');
            $incident = self::lock($pdo, $incidentId);
            if ($incident['status'] !== 'processing') {
                throw new DomainException('只有「处理中」的工单可以提交解决');
            }
            $pdo->prepare('UPDATE incidents SET status=?, resolution=?, root_cause_category=?, resolved_at=?, updated_at=? WHERE id=?')
                ->execute(['pending_verify', $resolution, $rootCause, $at, $at, $incidentId]);
            self::insertEvent($pdo, $incidentId, $actorId, $actorName, 'resolved', 'processing', 'pending_verify', 'public',
                "提交解决方案（根因：{$rootCause}）：{$resolution}", $at);
        });
    }

    public static function verify(PDO $pdo, int $incidentId, int $actorId, string $actorName, bool $accepted, string $note = '', ?DateTimeImmutable $now = null): void
    {
        $note = clean_text($note);
        $at = ($now ?? new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        self::transaction($pdo, function (PDO $pdo) use ($incidentId, $actorId, $actorName, $accepted, $note, $at): void {
            $incident = self::lock($pdo, $incidentId);
            $role = self::actorRole($pdo, $actorId);
            if ($role !== 'admin' && (int)$incident['reporter_id'] !== $actorId) {
                throw new DomainException('只有管理员或报障人本人可以验证该工单');
            }
            if ($incident['status'] !== 'pending_verify') {
                throw new DomainException('只有「待验证」的工单可以验证');
            }
            if ($accepted) {
                $pdo->prepare('UPDATE incidents SET status=?, updated_at=? WHERE id=?')
                    ->execute(['resolved', $at, $incidentId]);
                self::insertEvent($pdo, $incidentId, $actorId, $actorName, 'verified', 'pending_verify', 'resolved', 'public',
                    $note !== '' ? $note : '验证通过，问题已解决', $at);
            } else {
                // 验证不通过：清空解决时间，重新计时；原解决记录保留在时间线中供审计。
                $pdo->prepare('UPDATE incidents SET status=?, resolved_at=NULL, updated_at=? WHERE id=?')
                    ->execute(['processing', $at, $incidentId]);
                self::insertEvent($pdo, $incidentId, $actorId, $actorName, 'reopened', 'pending_verify', 'processing', 'public',
                    $note !== '' ? '验证不通过：' . $note : '验证不通过，退回继续处理', $at);
            }
        });
    }

    public static function close(PDO $pdo, int $incidentId, int $actorId, string $actorName, string $note = '', ?DateTimeImmutable $now = null): void
    {
        $note = clean_text($note);
        $at = ($now ?? new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        self::transaction($pdo, function (PDO $pdo) use ($incidentId, $actorId, $actorName, $note, $at): void {
            self::assertRole($pdo, $actorId, ['admin'], '只有管理员可以关闭工单');
            $incident = self::lock($pdo, $incidentId);
            if ($incident['status'] !== 'resolved') {
                throw new DomainException('只有「已解决」的工单可以关闭');
            }
            $pdo->prepare('UPDATE incidents SET status=?, closed_at=?, updated_at=? WHERE id=?')
                ->execute(['closed', $at, $at, $incidentId]);
            self::insertEvent($pdo, $incidentId, $actorId, $actorName, 'closed', 'resolved', 'closed', 'public',
                $note !== '' ? $note : '工单已关闭', $at);
        });
    }

    public static function reopen(PDO $pdo, int $incidentId, int $actorId, string $actorName, string $reason, ?DateTimeImmutable $now = null): void
    {
        $reason = clean_text($reason);
        if (mb_strlen($reason) < 2 || mb_strlen($reason) > 1000) {
            throw new InvalidArgumentException('重新处理需填写原因（2–1000 个字符）');
        }
        $at = ($now ?? new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        self::transaction($pdo, function (PDO $pdo) use ($incidentId, $actorId, $actorName, $reason, $at): void {
            $incident = self::lock($pdo, $incidentId);
            $role = self::actorRole($pdo, $actorId);
            if ($role !== 'admin' && (int)$incident['reporter_id'] !== $actorId) {
                throw new DomainException('只有管理员或报障人本人可以重新打开工单');
            }
            if (!in_array($incident['status'], ['resolved', 'closed'], true)) {
                throw new DomainException('只有「已解决」或「已关闭」的工单可以重新打开');
            }
            $from = $incident['status'];
            $pdo->prepare('UPDATE incidents SET status=?, resolved_at=NULL, closed_at=NULL, updated_at=? WHERE id=?')
                ->execute(['processing', $at, $incidentId]);
            self::insertEvent($pdo, $incidentId, $actorId, $actorName, 'reopened', $from, 'processing', 'public',
                '重新打开：' . $reason, $at);
        });
    }

    public static function escalate(PDO $pdo, int $incidentId, int $actorId, string $actorName, string $target, string $reason, ?DateTimeImmutable $now = null): void
    {
        $reason = clean_text($reason);
        if (!in_array($target, self::ESCALATION_TARGETS, true)) {
            throw new InvalidArgumentException('无效的上报对象');
        }
        if (mb_strlen($reason) < 4 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('上报原因需为 4–500 个字符');
        }
        $at = ($now ?? new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        self::transaction($pdo, function (PDO $pdo) use ($incidentId, $actorId, $actorName, $target, $reason, $at): void {
            self::assertRole($pdo, $actorId, ['admin'], '只有管理员可以执行升级上报');
            $incident = self::lock($pdo, $incidentId);
            if (!in_array($incident['status'], self::OPEN_STATUSES, true)) {
                throw new DomainException('只有未关闭的工单可以升级上报');
            }
            if ((int)$incident['is_escalated'] === 1) {
                throw new DomainException('该工单已经上报，无需重复操作');
            }
            $pdo->prepare('UPDATE incidents SET is_escalated=1, escalated_at=?, escalated_to=?, escalated_reason=?, updated_at=? WHERE id=?')
                ->execute([$at, $target, $reason, $at, $incidentId]);
            self::insertEvent($pdo, $incidentId, $actorId, $actorName, 'escalated', null, null, 'public',
                "升级上报至【{$target}】：{$reason}", $at);
        });
    }

    public static function find(PDO $pdo, int $incidentId): ?array
    {
        $st = $pdo->prepare(
            'SELECT i.*, r.username AS reporter_username, r.real_name AS reporter_real_name,
                    a.username AS assignee_username, a.real_name AS assignee_real_name
             FROM incidents i
             LEFT JOIN users r ON r.id = i.reporter_id
             LEFT JOIN users a ON a.id = i.assignee_id
             WHERE i.id = ?'
        );
        $st->execute([$incidentId]);
        return $st->fetch() ?: null;
    }

    public static function events(PDO $pdo, int $incidentId, bool $includeInternal = true): array
    {
        $sql = 'SELECT * FROM incident_events WHERE incident_id = ?';
        if (!$includeInternal) {
            $sql .= " AND visibility = 'public'";
        }
        $sql .= ' ORDER BY id ASC';
        $st = $pdo->prepare($sql);
        $st->execute([$incidentId]);
        return $st->fetchAll();
    }

    public static function stats(PDO $pdo, ?DateTimeImmutable $now = null): array
    {
        $rows = $pdo->query('SELECT * FROM incidents')->fetchAll();
        $stats = [
            'total' => count($rows), 'open' => 0, 'pending' => 0, 'processing' => 0, 'pending_verify' => 0,
            'resolved' => 0, 'closed' => 0, 'p1_open' => 0, 'escalated_open' => 0, 'breached' => 0,
            'at_risk' => 0, 'attention' => 0,
        ];
        foreach ($rows as $row) {
            $status = (string)$row['status'];
            if (isset($stats[$status]) && $status !== 'total') {
                $stats[$status]++;
            }
            if (in_array($status, self::OPEN_STATUSES, true)) {
                $stats['open']++;
                if ($row['severity'] === 'P1') {
                    $stats['p1_open']++;
                }
                if ((int)$row['is_escalated'] === 1) {
                    $stats['escalated_open']++;
                }
                $sla = self::slaState($row, $now);
                if ($sla['state'] === 'breached') {
                    $stats['breached']++;
                } elseif ($sla['state'] === 'at_risk') {
                    $stats['at_risk']++;
                }
            }
        }
        $stats['attention'] = $stats['breached'] + $stats['at_risk'];
        return $stats;
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUSES[$status] ?? $status;
    }

    public static function severityLabel(string $severity): string
    {
        return self::PRIORITIES[$severity]['label'] ?? $severity;
    }

    public static function slaCssClass(string $state): string
    {
        return ['breached' => 'sla-breached', 'at_risk' => 'sla-at-risk', 'met' => 'sla-met', 'on_track' => 'sla-on-track'][$state] ?? 'sla-on-track';
    }

    private static function transaction(PDO $pdo, callable $callback): void
    {
        $pdo->beginTransaction();
        try {
            $callback($pdo);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function lock(PDO $pdo, int $incidentId): array
    {
        $st = $pdo->prepare('SELECT * FROM incidents WHERE id=? FOR UPDATE');
        $st->execute([$incidentId]);
        $incident = $st->fetch();
        if (!$incident) {
            throw new DomainException('故障工单不存在');
        }
        return $incident;
    }

    private static function actorRole(PDO $pdo, int $actorId): string
    {
        $st = $pdo->prepare('SELECT role FROM users WHERE id=?');
        $st->execute([$actorId]);
        return (string)($st->fetchColumn() ?: 'guest');
    }

    private static function assertRole(PDO $pdo, int $actorId, array $allowedRoles, string $message): void
    {
        if (!in_array(self::actorRole($pdo, $actorId), $allowedRoles, true)) {
            throw new DomainException($message);
        }
    }

    private static function insertEvent(PDO $pdo, int $incidentId, int $actorId, string $actorName, string $type, ?string $from, ?string $to, string $visibility, string $content, string $at): void
    {
        $pdo->prepare(
            'INSERT INTO incident_events (incident_id, actor_id, actor_name, event_type, from_status, to_status, visibility, content, created_at)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([$incidentId, $actorId, $actorName !== '' ? $actorName : '系统', $type, $from, $to, $visibility, $content, $at]);
    }

    private static function generateIncidentNo(PDO $pdo, DateTimeImmutable $now): string
    {
        for ($i = 0; $i < 10; $i++) {
            $no = 'INC-' . $now->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
            $st = $pdo->prepare('SELECT COUNT(*) FROM incidents WHERE incident_no=?');
            $st->execute([$no]);
            if ((int)$st->fetchColumn() === 0) {
                return $no;
            }
        }
        throw new RuntimeException('生成故障编号失败，请重试');
    }
}
