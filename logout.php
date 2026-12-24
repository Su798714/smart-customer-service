<?php
/**
 * 退出登录。
 */
require_once __DIR__ . '/includes/bootstrap.php';

$user = current_user();
if ($user) {
    log_action('退出', "用户 {$user['username']} 退出登录");
}
$_SESSION = [];
session_destroy();
redirect('login.php');
