<?php
/**
 * 站点入口：根据登录状态与角色跳转。
 */
require_once __DIR__ . '/includes/bootstrap.php';

if (current_user() === null) {
    redirect('login.php');
}
redirect_home();
