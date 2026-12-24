<?php
/**
 * 一键安装脚本：创建数据库、数据表并写入初始数据。
 * 用法：浏览器访问 http://localhost:8888/smart-customer-service/install.php
 * 安装完成后建议删除本文件。
 */
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$cfg = require __DIR__ . '/config.php';
$db = $cfg['db'];
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/ops_schema.php';
require_once __DIR__ . '/includes/IncidentService.php';
require_once __DIR__ . '/includes/ops_seed.php';

$message = '';
$errors = [];

function install_log(string $msg): void {
    global $message;
    $message .= "✔ " . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . "<br>";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // 1) 先连接 MySQL 服务器（不带库名）并创建数据库
        $dsn = sprintf('mysql:host=%s;port=%d;charset=%s', $db['host'], $db['port'], $db['charset']);
        $pdo = new PDO($dsn, $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db['name']}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$db['name']}`");
        install_log("数据库 {$db['name']} 已就绪");

        // 2) 建表
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL,
            real_name VARCHAR(50) NOT NULL DEFAULT '',
            email VARCHAR(100) NOT NULL DEFAULT '',
            phone VARCHAR(20) NOT NULL DEFAULT '',
            avatar VARCHAR(255) NOT NULL DEFAULT '',
            role ENUM('user','admin') NOT NULL DEFAULT 'user',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL DEFAULT 0,
            username VARCHAR(50) NOT NULL DEFAULT '',
            action VARCHAR(100) NOT NULL,
            detail TEXT,
            ip VARCHAR(45) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_logs_user (user_id), KEY idx_logs_time (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS conversations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            mode ENUM('single','multi','select') NOT NULL DEFAULT 'single',
            category VARCHAR(50) NOT NULL DEFAULT '',
            authorized TINYINT(1) NOT NULL DEFAULT 0,
            summary TEXT,
            solved TINYINT(1) NOT NULL DEFAULT 0,
            rating TINYINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            ended_at DATETIME NULL,
            KEY idx_conv_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            conversation_id INT NOT NULL,
            role ENUM('user','assistant','system') NOT NULL,
            content TEXT NOT NULL,
            kb_hit TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_msg_conv (conversation_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS knowledge (
            id INT AUTO_INCREMENT PRIMARY KEY,
            question VARCHAR(500) NOT NULL,
            answer TEXT NOT NULL,
            category VARCHAR(50) NOT NULL DEFAULT '通用',
            status TINYINT(1) NOT NULL DEFAULT 1,
            hits INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS tickets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            conversation_id INT NOT NULL DEFAULT 0,
            subject VARCHAR(200) NOT NULL,
            description TEXT NOT NULL,
            status ENUM('pending','processing','resolved') NOT NULL DEFAULT 'pending',
            reply TEXT,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_ticket_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
            `key` VARCHAR(100) PRIMARY KEY,
            `value` TEXT NOT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS dismissed_candidates (
            id INT AUTO_INCREMENT PRIMARY KEY,
            message_id INT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_msg (message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // 运维保障中心：故障工单、处理时间线、接口调用日志、巡检记录
        ops_ensure_schema($pdo);
        install_log("基础表与运维保障表创建完成（共 12 张，含 incidents / incident_events / api_logs / health_checks）");

        // 3) 种子数据：管理员 + 演示用户
        $adminHash = password_hash('admin123', PASSWORD_DEFAULT);
        $userHash = password_hash('user123', PASSWORD_DEFAULT);
        $check = $pdo->query("SELECT COUNT(*) FROM users WHERE username='admin'")->fetchColumn();
        if (!$check) {
            $pdo->prepare("INSERT INTO users (username,password,real_name,role) VALUES ('admin',?,'系统管理员','admin')")->execute([$adminHash]);
            install_log("已创建管理员账号：admin / admin123");
        }
        $check = $pdo->query("SELECT COUNT(*) FROM users WHERE username='user'")->fetchColumn();
        if (!$check) {
            $pdo->prepare("INSERT INTO users (username,password,real_name,role) VALUES ('user',?,'演示用户','user')")->execute([$userHash]);
            install_log("已创建演示用户：user / user123");
        }

        // 4) 种子知识库
        $kCount = $pdo->query("SELECT COUNT(*) FROM knowledge")->fetchColumn();
        if (!$kCount) {
            $seed = [
                ['如何重置密码', '您可以在「个人中心 → 修改密码」中重置密码；若忘记原密码，请联系管理员在用户管理中为您重置。', '账户与订单'],
                ['怎么注册账号', '点击登录页的「立即注册」，填写用户名、邮箱和密码即可完成注册。', '账户与订单'],
                ['如何联系人工客服', '在咨询页点击「转人工客服」，填写问题描述提交工单，客服人员会尽快回复您。', '账户与订单'],
                ['退款政策是什么', '自购买之日起 7 天内支持无理由退款，超过 7 天请联系人工客服协商处理。', '售后服务'],
                ['如何申请售后', '请提供订单号与问题描述，在「售后服务」分类下选择对应问题，或直接转人工客服处理。', '售后服务'],
                ['软件如何安装', '请到官网下载最新安装包，双击运行并按照向导提示完成安装即可。', '技术支持'],
                ['系统提示连接失败怎么办', '请先检查网络连接，重启路由器后重试；若仍失败可转人工客服协助排查。', '技术支持'],
            ];
            $st = $pdo->prepare("INSERT INTO knowledge (question,answer,category) VALUES (?,?,?)");
            foreach ($seed as $k) {
                $st->execute([$k[0], $k[1], $k[2]]);
            }
            install_log("已写入 " . count($seed) . " 条知识库样例");
        }

        // 5) 种子系统背景与产品数据
        $sCount = $pdo->query("SELECT COUNT(*) FROM settings")->fetchColumn();
        if (!$sCount) {
            $settingsSeed = require __DIR__ . '/includes/settings_data.php';
            $st = $pdo->prepare("INSERT INTO settings (`key`, `value`) VALUES (?, ?)");
            foreach ($settingsSeed as $k => $v) {
                $st->execute([$k, $v]);
            }
            $st->execute(['__version', 'v2']);
            install_log("已写入系统背景与产品数据");
        }

        $demoIncidents = ops_seed_demo($pdo);
        if ($demoIncidents > 0) {
            install_log("已写入 {$demoIncidents} 条运维故障演示工单（含 SLA 临期、超时、升级上报与处理时间线）");
        }

        $message .= "<br><b>✅ 安装完成！</b> 请 <a href='login.php'>前往登录</a>（管理员 admin/admin123，用户 user/user123）。<br>建议安装成功后删除 install.php。";
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title>安装 - Smart Customer Service</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="auth-body">
<div class="auth-card">
    <h1>⚙️ Smart Customer Service 安装</h1>
    <p>请确认 <code>config.php</code> 中的数据库账号密码正确，然后点击安装。</p>
    <?php if ($message): ?>
        <div class="install-log"><?= $message ?></div>
    <?php endif; ?>
    <?php foreach ($errors as $er): ?>
        <div class="alert alert-danger">❌ <?= e($er) ?></div>
    <?php endforeach; ?>
    <?php if (!$message): ?>
    <form method="post">
        <button type="submit" class="btn btn-primary btn-block">开始安装</button>
    </form>
    <?php endif; ?>
</div>
</body>
</html>
