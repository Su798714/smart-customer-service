<?php
/**
 * 应用引导文件：启动会话、加载配置、连接数据库、引入公共函数。
 */
declare(strict_types=1);

// 统一使用业务所在地时区，保证 SLA 截止时间与页面显示一致。
date_default_timezone_set('Asia/Shanghai');

// 会话开始
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 载入配置
function config(string $key = null) {
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/../config.php';
    }
    if ($key === null) {
        return $cfg;
    }
    return $cfg[$key] ?? null;
}

// 载入 Composer 自动加载（jieba-php 中文分词，若已安装）
$autoloadFile = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoloadFile)) {
    require_once $autoloadFile;
}

// 载入公共函数
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/SparkClient.php';
require_once __DIR__ . '/IncidentService.php';
require_once __DIR__ . '/ApiObserver.php';
require_once __DIR__ . '/OpsHealth.php';
require_once __DIR__ . '/ops_schema.php';

/**
 * 获取/创建 PDO 数据库连接（单例）。
 */
function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $db = config('db');
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $db['host'], $db['port'], $db['name'], $db['charset']
    );
    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $pdo;
}

// 轻量自动迁移：确保系统设置表存在并初始化（兼容已安装的旧数据库）
// 修改默认设定时，递增下面的版本号即可自动覆盖更新
try {
    db()->exec("CREATE TABLE IF NOT EXISTS settings (
        `key` VARCHAR(100) PRIMARY KEY,
        `value` TEXT NOT NULL,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    db()->exec("CREATE TABLE IF NOT EXISTS dismissed_candidates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        message_id INT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_msg (message_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ops_ensure_schema(db());
    $seed = require __DIR__ . '/settings_data.php';
    $ver = db()->query("SELECT `value` FROM settings WHERE `key` = '__version'")->fetchColumn();
    if ($ver !== 'v2') {
        $st = db()->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = ?');
        foreach ($seed as $k => $v) {
            $st->execute([$k, $v, $v]);
        }
        $st->execute(['__version', 'v2', 'v2']);
    }
} catch (Throwable $e) {
    // 数据库尚未安装或连接失败时忽略
}
