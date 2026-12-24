<?php
/**
 * 用户注册（正则校验 + 密码哈希 + PDO 插入 + 日志）。
 */
require_once __DIR__ . '/includes/bootstrap.php';

if (current_user() !== null) {
    redirect_home();
}

$error = '';
$old = ['username' => '', 'email' => '', 'phone' => '', 'real_name' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = [
        'username'  => clean_text($_POST['username'] ?? ''),
        'email'     => clean_text($_POST['email'] ?? ''),
        'phone'     => clean_text($_POST['phone'] ?? ''),
        'real_name' => clean_text($_POST['real_name'] ?? ''),
    ];
    $password = (string)($_POST['password'] ?? '');
    $confirm  = (string)($_POST['confirm'] ?? '');

    // 逐项正则校验
    if (!valid_username($old['username'])) {
        $error = '用户名需为 3-20 位中英文、数字或下划线';
    } elseif ($old['email'] !== '' && !valid_email($old['email'])) {
        $error = '邮箱格式不正确';
    } elseif ($old['phone'] !== '' && !valid_phone($old['phone'])) {
        $error = '手机号格式不正确';
    } elseif (!valid_password($password)) {
        $error = '密码需 6-32 位，且同时包含字母和数字';
    } elseif ($password !== $confirm) {
        $error = '两次输入的密码不一致';
    } else {
        try {
            $st = db()->prepare('INSERT INTO users (username, password, real_name, email, phone) VALUES (?,?,?,?,?)');
            $st->execute([$old['username'], password_hash($password, PASSWORD_DEFAULT), $old['real_name'], $old['email'], $old['phone']]);
            log_action('注册', "新用户 {$old['username']} 注册成功");
            flash('注册成功，请登录', 'success');
            redirect('login.php');
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) {
                $error = '该用户名已被占用，请更换';
            } else {
                $error = '注册失败：' . $e->getMessage();
            }
        }
    }
}

$pageTitle = '注册';
require __DIR__ . '/includes/header.php';
?>
<div class="auth-wrap">
    <div class="auth-card">
        <h1>创建账号</h1>
        <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
        <form method="post" novalidate>
            <label>用户名 <span class="req">*</span></label>
            <input class="input" type="text" name="username" value="<?= e($old['username']) ?>" placeholder="3-20 位中英文/数字/下划线" required>
            <label>姓名</label>
            <input class="input" type="text" name="real_name" value="<?= e($old['real_name']) ?>" placeholder="真实姓名（选填）">
            <label>邮箱</label>
            <input class="input" type="text" name="email" value="<?= e($old['email']) ?>" placeholder="example@mail.com（选填）">
            <label>手机号</label>
            <input class="input" type="text" name="phone" value="<?= e($old['phone']) ?>" placeholder="11 位手机号（选填）">
            <label>密码 <span class="req">*</span></label>
            <input class="input" type="password" name="password" placeholder="6-32 位，含字母和数字" required>
            <label>确认密码 <span class="req">*</span></label>
            <input class="input" type="password" name="confirm" placeholder="再次输入密码" required>
            <button class="btn btn-primary btn-block mt" type="submit">注 册</button>
        </form>
        <p class="muted center">已有账号？<a href="login.php">去登录</a></p>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
