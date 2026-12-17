<?php
// admin/logout.php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf_token($_POST['csrf_token'] ?? '')) {
    if (!is_admin_logged_in()) {
        header("Location: login.php");
        exit;
    }
    ?>
    <!DOCTYPE html>
    <html lang="vi">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Đăng xuất - <?php echo e(SITE_NAME); ?></title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body class="bg-light d-flex align-items-center justify-content-center" style="min-height:100vh;">
        <div class="card shadow-sm border-0 p-4 text-center" style="max-width:380px;width:100%;border-radius:16px;">
            <h5 class="mb-2">Xác nhận đăng xuất</h5>
            <p class="text-muted small mb-3">Bạn có chắc chắn muốn kết thúc phiên quản trị hiện tại?</p>
            <form method="POST" action="logout.php" class="d-grid gap-2">
                <input type="hidden" name="csrf_token" value="<?php echo e(generate_csrf_token()); ?>">
                <button type="submit" class="btn btn-danger">Đăng xuất ngay</button>
                <a href="index.php" class="btn btn-outline-secondary">Hủy</a>
            </form>
        </div>
    </body>
    </html>
    <?php
    exit;
}

admin_clear_remember_me(isset($pdo) ? $pdo : null, $_SESSION['user_id'] ?? null);
$_SESSION = [];
session_destroy();
header("Location: login.php");
exit;
?>
