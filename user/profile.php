<?php
/**
 * 个人中心：查看/修改资料、上传头像（文件操作）、修改密码。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();

$user = current_user();
$error = '';
$success = '';

// 处理资料更新
if (($_POST['action'] ?? '') === 'profile') {
    $realName = clean_text($_POST['real_name'] ?? '');
    $email = clean_text($_POST['email'] ?? '');
    $phone = clean_text($_POST['phone'] ?? '');

    if ($email !== '' && !valid_email($email)) {
        $error = '邮箱格式不正确';
    } elseif ($phone !== '' && !valid_phone($phone)) {
        $error = '手机号格式不正确';
    } else {
        db()->prepare('UPDATE users SET real_name=?, email=?, phone=? WHERE id=?')
            ->execute([$realName, $email, $phone, $user['id']]);
        $_SESSION['user']['real_name'] = $realName;
        $_SESSION['user']['email'] = $email;
        $_SESSION['user']['phone'] = $phone;
        log_action('修改资料', '更新个人资料');
        $success = '资料已更新';
    }
}

// 处理头像上传（文件操作知识点）
if (($_POST['action'] ?? '') === 'avatar' && isset($_FILES['avatar'])) {
    $f = $_FILES['avatar'];
    if ($f['error'] !== UPLOAD_ERR_OK) {
        $error = '文件上传失败，错误码 ' . $f['error'];
    } else {
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        $allow = ['jpg', 'jpeg', 'png', 'gif'];
        if (!in_array($ext, $allow, true) || !preg_match('/^[a-z]{3,4}$/', $ext)) {
            $error = '只允许 jpg / jpeg / png / gif 格式';
        } elseif ($f['size'] > 2 * 1024 * 1024) {
            $error = '头像不能超过 2MB';
        } else {
            $dir = __DIR__ . '/../assets/uploads/avatars';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $newName = 'u' . $user['id'] . '_' . time() . '.' . $ext;
            $target = $dir . '/' . $newName;
            if (move_uploaded_file($f['tmp_name'], $target)) {
                db()->prepare('UPDATE users SET avatar=? WHERE id=?')->execute(['assets/uploads/avatars/' . $newName, $user['id']]);
                $_SESSION['user']['avatar'] = 'assets/uploads/avatars/' . $newName;
                log_action('上传头像', $newName);
                $success = '头像已更新';
            } else {
                $error = '头像保存失败';
            }
        }
    }
}

// 处理修改密码
if (($_POST['action'] ?? '') === 'password') {
    $old = (string)($_POST['old_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    $row = db()->prepare('SELECT password FROM users WHERE id=?');
    $row->execute([$user['id']]);
    $hash = $row->fetchColumn();

    if (!password_verify($old, $hash)) {
        $error = '原密码不正确';
    } elseif (!valid_password($new)) {
        $error = '新密码需 6-32 位，且同时包含字母和数字';
    } elseif ($new !== $confirm) {
        $error = '两次输入的新密码不一致';
    } else {
        db()->prepare('UPDATE users SET password=? WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
        log_action('修改密码', '修改登录密码');
        $success = '密码已修改';
    }
}

// 重新拉取最新资料
$st = db()->prepare('SELECT * FROM users WHERE id=?');
$st->execute([$user['id']]);
$u = $st->fetch();

$pageTitle = '个人中心';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>👤 个人中心</h2>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="profile-grid">
    <!-- 左侧：资料卡片 -->
    <div class="card profile-summary">
        <?php $avatarSrc = $u['avatar'] ? '../' . $u['avatar'] : '../assets/img/avatar.png'; ?>
        <img class="avatar-lg" src="<?= e($avatarSrc) ?>" alt="头像">
        <div class="uname"><?= e($u['username']) ?></div>
        <div class="role-badge">
            <span class="tag <?= $u['role'] === 'admin' ? 'tag-red' : 'tag-blue' ?>">
                <?= $u['role'] === 'admin' ? '🛡 管理员' : '👤 普通用户' ?>
            </span>
        </div>
        <div class="profile-meta">
            <div class="meta-item"><span class="meta-label">姓名</span><span class="meta-value<?= $u['real_name'] ? '' : ' empty' ?>"><?= e($u['real_name'] ?: '未填写') ?></span></div>
            <div class="meta-item"><span class="meta-label">邮箱</span><span class="meta-value<?= $u['email'] ? '' : ' empty' ?>"><?= e($u['email'] ?: '未填写') ?></span></div>
            <div class="meta-item"><span class="meta-label">手机号</span><span class="meta-value<?= $u['phone'] ? '' : ' empty' ?>"><?= e($u['phone'] ?: '未填写') ?></span></div>
            <div class="meta-item"><span class="meta-label">注册时间</span><span class="meta-value"><?= e($u['created_at']) ?></span></div>
        </div>
        <form method="post" enctype="multipart/form-data" class="mt">
            <input type="hidden" name="action" value="avatar">
            <label>更换头像</label>
            <input class="input" type="file" name="avatar" accept=".jpg,.jpeg,.png,.gif" required>
            <button class="btn btn-primary btn-block mt" type="submit">上传头像</button>
        </form>
    </div>

    <!-- 右侧：基本资料 + 修改密码 -->
    <div>
        <div class="card">
            <h3>基本资料</h3>
            <form method="post" class="form-grid">
                <input type="hidden" name="action" value="profile">
                <div class="full">
                    <label>用户名（不可修改）</label>
                    <input class="input" type="text" value="<?= e($u['username']) ?>" disabled>
                </div>
                <div>
                    <label>姓名</label>
                    <input class="input" type="text" name="real_name" value="<?= e($u['real_name']) ?>" placeholder="请输入姓名">
                </div>
                <div>
                    <label>邮箱</label>
                    <input class="input" type="text" name="email" value="<?= e($u['email']) ?>" placeholder="example@mail.com">
                </div>
                <div>
                    <label>手机号</label>
                    <input class="input" type="text" name="phone" value="<?= e($u['phone']) ?>" placeholder="11 位手机号">
                </div>
                <div class="full">
                    <button class="btn btn-primary" type="submit">保存资料</button>
                </div>
            </form>
        </div>

        <div class="card">
            <h3>修改密码</h3>
            <form method="post" class="form-grid">
                <input type="hidden" name="action" value="password">
                <div><label>原密码</label><input class="input" type="password" name="old_password" required></div>
                <div><label>新密码</label><input class="input" type="password" name="new_password" placeholder="6-32位含字母数字" required></div>
                <div class="full"><label>确认新密码</label><input class="input" type="password" name="confirm_password" required></div>
                <div class="full"><button class="btn btn-primary" type="submit">修改密码</button></div>
            </form>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
