<?php
/**
 * 用户管理（管理员）：用户列表 + 点击用户弹出管理弹窗（权限管理 / 重置密码 / 删除）。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

$error = '';
$success = '';
$action = $_POST['action'] ?? '';
$target = (int)($_POST['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ($action === 'add') {
            $username = clean_text($_POST['username'] ?? '');
            $realName = clean_text($_POST['real_name'] ?? '');
            $password = (string)($_POST['password'] ?? '');
            $role = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
            if (!valid_username($username)) {
                $error = '用户名格式不正确（3-20 位中英文、数字或下划线）';
            } elseif (!valid_password($password)) {
                $error = '密码需 6-32 位，含字母和数字';
            } else {
                db()->prepare('INSERT INTO users (username, real_name, password, role) VALUES (?,?,?,?)')
                    ->execute([$username, $realName, password_hash($password, PASSWORD_DEFAULT), $role]);
                log_action('添加用户', "管理员新增用户 {$username}");
                $success = '新用户已添加';
            }
        } elseif ($action === 'role' && $target > 0) {
            $role = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
            db()->prepare('UPDATE users SET role=? WHERE id=? AND id<>?')->execute([$role, $target, current_user()['id']]);
            log_action('权限管理', "用户 #{$target} 角色改为 {$role}");
            $success = '权限已更新';
        } elseif ($action === 'reset' && $target > 0) {
            $np = (string)($_POST['new_password'] ?? '');
            if (!valid_password($np)) {
                $error = '新密码需 6-32 位，含字母和数字';
            } else {
                db()->prepare('UPDATE users SET password=? WHERE id=?')->execute([password_hash($np, PASSWORD_DEFAULT), $target]);
                log_action('重置密码', "重置用户 #{$target} 密码");
                $success = '密码已重置';
            }
        } elseif ($action === 'delete' && $target > 0) {
            if ($target === (int)current_user()['id']) {
                $error = '不能删除自己';
            } else {
                db()->prepare('DELETE FROM users WHERE id=?')->execute([$target]);
                log_action('删除用户', "删除用户 #{$target}");
                $success = '用户已删除';
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$kw = clean_text($_GET['kw'] ?? '');
$sql = 'SELECT id, username, real_name, email, phone, role, created_at FROM users';
$params = [];
if ($kw !== '') {
    $sql .= ' WHERE username LIKE ? OR real_name LIKE ?';
    $params = ["%$kw%", "%$kw%"];
}
$sql .= ' ORDER BY id ASC';
$st = db()->prepare($sql);
$st->execute($params);
$users = $st->fetchAll();

$pageTitle = '用户管理';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>👥 用户管理</h2>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<form class="search-bar" method="get">
    <input class="input" type="text" name="kw" value="<?= e($kw) ?>" placeholder="按用户名/姓名搜索">
    <button class="btn btn-primary" type="submit">搜索</button>
</form>

<div class="card">
    <h3>用户列表</h3>
    <table class="table">
        <thead>
            <tr><th>ID</th><th>用户名</th><th>姓名</th><th>邮箱</th><th>角色</th><th>注册时间</th><th>操作</th></tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr>
                <td><?= $u['id'] ?></td>
                <td><?= e($u['username']) ?></td>
                <td><?= e($u['real_name'] ?: '-') ?></td>
                <td><?= e($u['email'] ?: '-') ?></td>
                <td><span class="tag <?= $u['role'] === 'admin' ? 'tag-red' : '' ?>"><?= $u['role'] === 'admin' ? '管理员' : '用户' ?></span></td>
                <td><?= e($u['created_at']) ?></td>
                <td>
                    <button class="btn btn-sm btn-outline manage-btn" type="button"
                        data-id="<?= $u['id'] ?>"
                        data-username="<?= e($u['username']) ?>"
                        data-realname="<?= e($u['real_name']) ?>"
                        data-email="<?= e($u['email']) ?>"
                        data-role="<?= $u['role'] ?>"
                        data-created="<?= e($u['created_at']) ?>">管理</button>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$users): ?><tr><td colspan="7" class="muted center">暂无用户</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h3>添加新用户</h3>
    <form method="post" class="form-grid">
        <input type="hidden" name="action" value="add">
        <div><label>用户名（登录账号）</label><input class="input" type="text" name="username" placeholder="3-20位中英文/数字/下划线" required></div>
        <div><label>姓名</label><input class="input" type="text" name="real_name" placeholder="选填"></div>
        <div><label>密码</label><input class="input" type="text" name="password" placeholder="6-32位含字母数字" required></div>
        <div><label>角色</label><select class="input" name="role"><option value="user">普通用户</option><option value="admin">管理员</option></select></div>
        <div class="full"><button class="btn btn-primary" type="submit">添加新用户</button></div>
    </form>
</div>

<!-- 用户管理弹窗 -->
<div class="modal-mask" id="userModal" style="display:none;">
    <div class="modal">
        <h3>👤 用户管理</h3>
        <div class="profile-meta" id="userModalInfo" style="margin-top:4px;"></div>

        <div class="modal-section">
            <h4>🔑 权限管理</h4>
            <form method="post">
                <input type="hidden" name="action" value="role">
                <input type="hidden" name="id" class="modal-id">
                <select class="input" name="role" id="modalRole">
                    <option value="user">普通用户</option>
                    <option value="admin">管理员</option>
                </select>
                <button class="btn btn-primary mt" type="submit">保存权限</button>
            </form>
        </div>

        <div class="modal-section">
            <h4>🔒 重置密码</h4>
            <form method="post">
                <input type="hidden" name="action" value="reset">
                <input type="hidden" name="id" class="modal-id">
                <input class="input" type="text" name="new_password" placeholder="6-32位含字母数字" required>
                <button class="btn btn-outline mt" type="submit">重置密码</button>
            </form>
        </div>

        <div class="modal-section">
            <h4>⚠️ 删除用户</h4>
            <form method="post" onsubmit="return confirm('确认删除该用户？此操作不可恢复。');">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" class="modal-id">
                <button class="btn btn-danger mt" type="submit">删除用户</button>
            </form>
        </div>

        <div class="modal-actions">
            <button class="btn btn-outline" id="closeUserModal" type="button">关闭</button>
        </div>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('userModal');
    var info = document.getElementById('userModalInfo');
    var roleSel = document.getElementById('modalRole');

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = (s === null || s === undefined) ? '' : String(s);
        return d.innerHTML;
    }

    document.querySelectorAll('.manage-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.modal-id').forEach(function (inp) { inp.value = btn.getAttribute('data-id'); });
            roleSel.value = btn.getAttribute('data-role');

            var real = btn.getAttribute('data-realname') || '';
            var email = btn.getAttribute('data-email') || '';
            var roleName = btn.getAttribute('data-role') === 'admin' ? '管理员' : '普通用户';

            info.innerHTML =
                '<div class="meta-item"><span class="meta-label">ID</span><span class="meta-value">#' + esc(btn.getAttribute('data-id')) + '</span></div>' +
                '<div class="meta-item"><span class="meta-label">用户名</span><span class="meta-value">' + esc(btn.getAttribute('data-username')) + '</span></div>' +
                '<div class="meta-item"><span class="meta-label">姓名</span><span class="meta-value' + (real ? '' : ' empty') + '">' + (real ? esc(real) : '未填写') + '</span></div>' +
                '<div class="meta-item"><span class="meta-label">邮箱</span><span class="meta-value' + (email ? '' : ' empty') + '">' + (email ? esc(email) : '未填写') + '</span></div>' +
                '<div class="meta-item"><span class="meta-label">角色</span><span class="meta-value">' + roleName + '</span></div>' +
                '<div class="meta-item"><span class="meta-label">注册时间</span><span class="meta-value">' + esc(btn.getAttribute('data-created')) + '</span></div>';

            modal.style.display = 'flex';
        });
    });

    document.getElementById('closeUserModal').addEventListener('click', function () { modal.style.display = 'none'; });
    modal.addEventListener('click', function (ev) { if (ev.target === modal) { modal.style.display = 'none'; } });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
