<?php
/**
 * 用户登录（含正则校验、PDO 查询、重定向、日志）。
 */
require_once __DIR__ . '/includes/bootstrap.php';

// 已登录直接跳转
if (current_user() !== null) {
    redirect_home();
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = clean_text($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    // 正则校验输入
    if (!valid_username($username)) {
        $error = '用户名格式不正确（3-20 位中英文、数字或下划线）';
    } elseif ($password === '') {
        $error = '请输入密码';
    } else {
        $st = db()->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $st->execute([$username]);
        $user = $st->fetch();

        if ($user && password_verify($password, $user['password'])) {
            unset($user['password']);
            $_SESSION['user'] = $user;
            log_action('登录', "用户 {$user['username']} 登录成功");
            flash('欢迎回来，' . $user['username'] . '！', 'success');
            redirect_home();
        } else {
            $error = '用户名或密码错误';
        }
    }
}

$pageTitle = '登录';
require __DIR__ . '/includes/header.php';
?>
<div class="auth-wrap">
    <div class="auth-card">
        <h1>🤖 Smart Customer Service</h1>
        <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
        <form method="post" novalidate>
            <label>用户名</label>
            <input class="input" type="text" name="username" placeholder="请输入用户名" value="<?= e($_POST['username'] ?? '') ?>" required>
            <label>密码</label>
            <input class="input" type="password" name="password" placeholder="请输入密码" required>
            <button class="btn btn-primary btn-block mt" type="submit">登 录</button>
        </form>
        <p class="muted center">还没有账号？<a href="register.php">立即注册</a></p>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
