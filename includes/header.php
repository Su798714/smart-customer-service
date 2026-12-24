<?php
/**
 * 公共页头（含导航栏）。页面中先 require bootstrap.php 再 require 本文件。
 */
if (!function_exists('e')) {
    require_once __DIR__ . '/../includes/bootstrap.php';
}
$u = current_user();
$siteName = config('site')['name'];
// 根据“应用根目录 → 当前脚本”的相对路径计算站点路径前缀。
// 同时支持部署在 Web 根目录（/admin/...）和子目录（/smart-customer-service/admin/...）。
$base = '/';
$appRoot = realpath(__DIR__ . '/..');
$scriptFile = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
$scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
if ($appRoot !== false && $scriptFile !== false && strncasecmp($scriptFile, $appRoot, strlen($appRoot)) === 0) {
    $relative = str_replace('\\', '/', substr($scriptFile, strlen($appRoot)));
    if ($relative !== '' && str_ends_with($scriptName, $relative)) {
        $prefix = substr($scriptName, 0, strlen($scriptName) - strlen($relative));
        $base = $prefix === '' ? '/' : rtrim($prefix, '/') . '/';
    }
}
$openIncidentCount = 0;
if ($u && ($u['role'] ?? '') === 'admin') {
    try {
        $openIncidentCount = (int)db()->query("SELECT COUNT(*) FROM incidents WHERE status IN ('pending','processing','pending_verify')")->fetchColumn();
    } catch (Throwable $e) {
        $openIncidentCount = 0;
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle ?? $siteName) ?> - <?= e($siteName) ?></title>
<link rel="stylesheet" href="<?= $base ?>assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body>
<nav class="navbar">
    <div class="container navbar-inner">
        <a class="brand" href="<?= $base ?>index.php">🤖 <?= e($siteName) ?></a>
        <ul class="nav-menu">
            <?php if ($u): ?>
                <?php if ($u['role'] === 'admin'): ?>
                    <li class="nav-drop">
                        <a class="nav-trigger" href="<?= $base ?>chat/index.php">💬 智能客服 <span class="caret">▾</span></a>
                        <div class="nav-dropdown">
                            <a href="<?= $base ?>chat/index.php">💬 开始咨询</a>
                            <a href="<?= $base ?>user/history.php">🕘 历史记录</a>
                            <a href="<?= $base ?>user/profile.php">👤 个人中心</a>
                        </div>
                    </li>
                    <li class="nav-drop">
                        <a class="nav-trigger" href="<?= $base ?>admin/stats.php">🛠 管理 <span class="caret">▾</span></a>
                        <div class="nav-dropdown">
                            <a href="<?= $base ?>admin/stats.php">📊 数据统计</a>
                            <a href="<?= $base ?>admin/users.php">👥 用户管理</a>
                            <a href="<?= $base ?>admin/knowledge.php">📚 知识库</a>
                            <a href="<?= $base ?>admin/tickets.php">🎫 客服工单</a>
                            <a href="<?= $base ?>admin/incidents.php">🚨 故障工单 <span class="nav-badge"><?= $openIncidentCount ?></span></a>
                            <a href="<?= $base ?>admin/api_monitor.php">📡 接口监控</a>
                            <a href="<?= $base ?>admin/logs.php">📝 日志管理</a>
                            <a href="<?= $base ?>admin/settings.php">⚙️ 系统设置</a>
                        </div>
                    </li>
                <?php else: ?>
                    <li><a href="<?= $base ?>chat/index.php">💬 智能客服</a></li>
                    <li><a href="<?= $base ?>user/reports.php">🚨 故障报修</a></li>
                    <li><a href="<?= $base ?>user/history.php">🕘 历史记录</a></li>
                    <li><a href="<?= $base ?>user/profile.php">👤 个人中心</a></li>
                <?php endif; ?>
            <?php endif; ?>
        </ul>
        <div class="nav-right">
            <?php if ($u): ?>
                <span class="user-chip"><?= e($u['role'] === 'admin' ? '🛡 ' : '👤 ') . e($u['username']) ?></span>
                <a class="btn btn-sm btn-outline" href="<?= $base ?>logout.php">退出</a>
            <?php else: ?>
                <a class="btn btn-sm btn-outline" href="<?= $base ?>login.php">登录</a>
                <a class="btn btn-sm btn-primary" href="<?= $base ?>register.php">注册</a>
            <?php endif; ?>
        </div>
    </div>
</nav>

<main class="container">
<?php foreach (pull_flash() as $f): ?>
    <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
<?php endforeach; ?>
