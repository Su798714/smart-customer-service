<?php
/**
 * 系统设置（管理员）：配置公司背景与产品数据，用于注入大模型提示词。
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $bg = clean_text($_POST['company_background'] ?? '');
    $products = clean_text($_POST['products'] ?? '');
    try {
        $st = db()->prepare("INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = ?");
        $st->execute(['company_background', $bg, $bg]);
        $st->execute(['products', $products, $products]);
        log_action('更新系统设置', '修改公司背景与产品数据');
        $success = '设置已保存';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$map = [];
try {
    foreach (db()->query('SELECT `key`, `value` FROM settings')->fetchAll() as $r) {
        $map[$r['key']] = $r['value'];
    }
} catch (Throwable $e) {
    // 忽略
}
$bg = $map['company_background'] ?? '';
$products = $map['products'] ?? '';

$pageTitle = '系统设置';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
    <h2>⚙️ 系统设置</h2>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="card">
    <h3>系统背景与产品数据</h3>
    <form method="post">
        <label>公司背景（调用大模型时自动注入，用于回答公司相关咨询）</label>
        <textarea class="input" name="company_background" rows="6" placeholder="公司简介、服务理念、联系方式等"><?= e($bg) ?></textarea>
        <label>产品数据（调用大模型时自动注入，用于回答产品相关咨询）</label>
        <textarea class="input" name="products" rows="8" placeholder="产品版本、功能、价格、配套服务等"><?= e($products) ?></textarea>
        <button class="btn btn-primary mt" type="submit">保存设置</button>
    </form>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
