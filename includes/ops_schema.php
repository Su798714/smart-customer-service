<?php
/**
 * 运维保障中心数据库结构（MySQL 5.7+）。
 * 可重复执行，供 install.php、自动迁移与 scripts/migrate_ops.php 共用。
 */
declare(strict_types=1);

function ops_schema_statements(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS incidents (
            id INT AUTO_INCREMENT PRIMARY KEY,
            incident_no VARCHAR(32) NOT NULL,
            reporter_id INT NOT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'portal',
            title VARCHAR(200) NOT NULL,
            description TEXT NOT NULL,
            module VARCHAR(50) NOT NULL,
            environment VARCHAR(20) NOT NULL DEFAULT 'production',
            severity VARCHAR(4) NOT NULL DEFAULT 'P3',
            impact_scope VARCHAR(20) NOT NULL DEFAULT 'unknown',
            error_code VARCHAR(80) NOT NULL DEFAULT '',
            reference_no VARCHAR(100) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            assignee_id INT NULL,
            first_response_at DATETIME NULL,
            resolved_at DATETIME NULL,
            closed_at DATETIME NULL,
            response_due_at DATETIME NOT NULL,
            resolution_due_at DATETIME NOT NULL,
            is_escalated TINYINT(1) NOT NULL DEFAULT 0,
            escalated_at DATETIME NULL,
            escalated_to VARCHAR(50) NOT NULL DEFAULT '',
            escalated_reason VARCHAR(500) NOT NULL DEFAULT '',
            root_cause_category VARCHAR(50) NOT NULL DEFAULT '待定位',
            resolution TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uk_incident_no (incident_no),
            KEY idx_incident_status (status),
            KEY idx_incident_severity (severity),
            KEY idx_incident_reporter (reporter_id),
            KEY idx_incident_assignee (assignee_id),
            KEY idx_incident_created (created_at),
            KEY idx_incident_response_due (response_due_at),
            KEY idx_incident_resolution_due (resolution_due_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS incident_events (
            id INT AUTO_INCREMENT PRIMARY KEY,
            incident_id INT NOT NULL,
            actor_id INT NOT NULL DEFAULT 0,
            actor_name VARCHAR(80) NOT NULL DEFAULT '',
            event_type VARCHAR(30) NOT NULL,
            from_status VARCHAR(20) NULL,
            to_status VARCHAR(20) NULL,
            visibility VARCHAR(10) NOT NULL DEFAULT 'public',
            content TEXT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_event_incident (incident_id, id),
            KEY idx_event_type (event_type),
            KEY idx_event_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS api_logs (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            request_id VARCHAR(32) NOT NULL,
            method VARCHAR(10) NOT NULL DEFAULT 'POST',
            route VARCHAR(80) NOT NULL,
            endpoint VARCHAR(180) NOT NULL DEFAULT '',
            status_code SMALLINT UNSIGNED NOT NULL DEFAULT 200,
            ok TINYINT(1) NOT NULL DEFAULT 0,
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            user_id INT NOT NULL DEFAULT 0,
            ip VARCHAR(45) NOT NULL DEFAULT '',
            request_meta TEXT NULL,
            error_message VARCHAR(500) NOT NULL DEFAULT '',
            created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            KEY idx_api_created (created_at),
            KEY idx_api_route (route, created_at),
            KEY idx_api_ok (ok, created_at),
            KEY idx_api_duration (duration_ms)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS health_checks (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            batch_id VARCHAR(32) NOT NULL,
            check_name VARCHAR(80) NOT NULL,
            target VARCHAR(200) NOT NULL DEFAULT '',
            status VARCHAR(10) NOT NULL,
            latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
            message VARCHAR(500) NOT NULL DEFAULT '',
            checked_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            KEY idx_health_batch (batch_id),
            KEY idx_health_checked (checked_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
}

function ops_ensure_schema(PDO $pdo): void
{
    foreach (ops_schema_statements() as $sql) {
        $pdo->exec($sql);
    }
}
