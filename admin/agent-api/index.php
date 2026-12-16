<?php
// admin/agent-api/index.php — Quản trị Cổng API cho AI Agent (Công tắc, API Keys, Logs & Prompt mẫu)
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/url-helper.php';
require_once '../../includes/agent-api.php';

require_admin_login();
agent_api_ensure_schema($pdo);

$current_page = 'agent-api';
$allowedTabs = ['keys', 'logs', 'docs'];
$activeTab = in_array($_GET['tab'] ?? 'keys', $allowedTabs, true) ? (string) $_GET['tab'] : 'keys';

// ==================== XỬ LÝ FORM POST (PRG + CSRF) ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf_token();
    $formAction = trim((string) ($_POST['form_action'] ?? ''));

    // 1. Lưu cấu hình cổng tổng (Bật/Tắt cổng, Chính sách xuất bản, Rate limit, Tác giả mặc định)
    if ($formAction === 'save_gateway_settings') {
        $enabled = isset($_POST['agent_api_enabled']) ? '1' : '0';
        $policy = in_array($_POST['agent_api_post_policy'] ?? '', ['allow_agent', 'force_draft'], true)
            ? (string) $_POST['agent_api_post_policy']
            : 'allow_agent';
        $rateLimit = max(5, min(600, (int) ($_POST['agent_api_rate_limit'] ?? 60)));
        $defaultAuthor = mb_substr(trim((string) ($_POST['agent_api_default_author'] ?? 'AI Agent')), 0, 150, 'UTF-8');
        if ($defaultAuthor === '') {
            $defaultAuthor = 'AI Agent';
        }

        agent_api_upsert_setting($pdo, 'agent_api_enabled', $enabled);
        agent_api_upsert_setting($pdo, 'agent_api_post_policy', $policy);
        agent_api_upsert_setting($pdo, 'agent_api_rate_limit', (string) $rateLimit);
        agent_api_upsert_setting($pdo, 'agent_api_default_author', $defaultAuthor);

        if (function_exists('log_activity')) {
            log_activity('update', 'agent_api', 0, 'Cập nhật cấu hình Cổng Agent API (enabled=' . $enabled . ', policy=' . $policy . ')');
        }
        $_SESSION['agent_api_flash'] = ['type' => 'success', 'msg' => 'Đã lưu cấu hình Cổng Agent API.'];
        redirect(BASE_URL . 'admin/agent-api/index.php?tab=keys');
    }

    // 2. Tạo API Key mới
    if ($formAction === 'create_key') {
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 120, 'UTF-8');
        if ($name === '') {
            $_SESSION['agent_api_flash'] = ['type' => 'danger', 'msg' => 'Vui lòng nhập tên định danh cho Agent / API Key.'];
            redirect(BASE_URL . 'admin/agent-api/index.php?tab=keys');
        }
        $scopes = agent_api_normalize_scopes($_POST['scopes'] ?? []);
        if ($scopes === '') {
            $scopes = 'read';
        }
        $forceDraft = isset($_POST['force_draft']) ? 1 : 0;
        $defaultAuthor = mb_substr(trim((string) ($_POST['default_author'] ?? '')), 0, 150, 'UTF-8');
        $allowedIps = trim((string) ($_POST['allowed_ips'] ?? ''));

        $generated = agent_api_generate_raw_key();
        $stmt = $pdo->prepare(
            "INSERT INTO agent_api_keys
                (name, key_prefix, key_hash, scopes, force_draft, default_author, allowed_ips, status, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, NOW(), NOW())"
        );
        $stmt->execute([
            $name,
            $generated['prefix'],
            $generated['hash'],
            $scopes,
            $forceDraft,
            $defaultAuthor,
            $allowedIps !== '' ? $allowedIps : null,
            (int) ($_SESSION['user_id'] ?? 1),
        ]);
        $newKeyId = (int) $pdo->lastInsertId();

        if (function_exists('log_activity')) {
            log_activity('create', 'agent_api_key', $newKeyId, 'Tạo Agent API Key: ' . $name . ' (' . $generated['prefix'] . ')');
        }

        $_SESSION['agent_api_new_secret'] = [
            'name' => $name,
            'raw'  => $generated['raw'],
            'mode' => 'created',
        ];
        $_SESSION['agent_api_flash'] = ['type' => 'success', 'msg' => 'Đã tạo API Key mới cho "' . $name . '". Hãy sao chép mã khóa bên dưới ngay!'];
        redirect(BASE_URL . 'admin/agent-api/index.php?tab=keys');
    }

    // 3. Cập nhật cấu hình API Key đã có
    if ($formAction === 'update_key') {
        $id = (int) ($_POST['key_id'] ?? 0);
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 120, 'UTF-8');
        if ($id <= 0 || $name === '') {
            $_SESSION['agent_api_flash'] = ['type' => 'danger', 'msg' => 'Thông tin cập nhật Key không hợp lệ.'];
            redirect(BASE_URL . 'admin/agent-api/index.php?tab=keys');
        }
        $scopes = agent_api_normalize_scopes($_POST['scopes'] ?? []);
        if ($scopes === '') {
            $scopes = 'read';
        }
        $forceDraft = isset($_POST['force_draft']) ? 1 : 0;
        $status = isset($_POST['status']) && (int) $_POST['status'] === 0 ? 0 : 1;
        $defaultAuthor = mb_substr(trim((string) ($_POST['default_author'] ?? '')), 0, 150, 'UTF-8');
        $allowedIps = trim((string) ($_POST['allowed_ips'] ?? ''));

        $pdo->prepare(
            "UPDATE agent_api_keys
             SET name = ?, scopes = ?, force_draft = ?, default_author = ?, allowed_ips = ?, status = ?, updated_at = NOW()
             WHERE id = ?"
        )->execute([
            $name,
            $scopes,
            $forceDraft,
            $defaultAuthor,
            $allowedIps !== '' ? $allowedIps : null,
            $status,
            $id,
        ]);

        if (function_exists('log_activity')) {
            log_activity('update', 'agent_api_key', $id, 'Cập nhật Agent API Key #' . $id . ': ' . $name);
        }
        $_SESSION['agent_api_flash'] = ['type' => 'success', 'msg' => 'Đã cập nhật API Key "' . $name . '".'];
        redirect(BASE_URL . 'admin/agent-api/index.php?tab=keys');
    }

    // 4. Bật / Tạm khóa nhanh 1 API Key
    if ($formAction === 'toggle_key') {
        $id = (int) ($_POST['key_id'] ?? 0);
        if ($id > 0) {
            $st = $pdo->prepare("SELECT name, status FROM agent_api_keys WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $next = ((int) $row['status'] === 1) ? 0 : 1;
                $pdo->prepare("UPDATE agent_api_keys SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$next, $id]);
                if (function_exists('log_activity')) {
                    log_activity('update', 'agent_api_key', $id, ($next ? 'Mở khóa' : 'Tạm khóa') . ' Agent API Key: ' . $row['name']);
                }
                $_SESSION['agent_api_flash'] = [
                    'type' => 'success',
                    'msg'  => ($next ? 'Đã kích hoạt lại' : 'Đã tạm khóa') . ' Key "' . $row['name'] . '".',
                ];
            }
        }
        redirect(BASE_URL . 'admin/agent-api/index.php?tab=keys');
    }

    // 5. Cấp lại (Rotate) mã bí mật mới cho 1 Key
    if ($formAction === 'rotate_key') {
        $id = (int) ($_POST['key_id'] ?? 0);
        if ($id > 0) {
            $st = $pdo->prepare("SELECT name FROM agent_api_keys WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $generated = agent_api_generate_raw_key();
                $pdo->prepare("UPDATE agent_api_keys SET key_prefix = ?, key_hash = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$generated['prefix'], $generated['hash'], $id]);
                if (function_exists('log_activity')) {
                    log_activity('update', 'agent_api_key', $id, 'Cấp lại mã bí mật cho Agent API Key: ' . $row['name']);
                }
                $_SESSION['agent_api_new_secret'] = [
                    'name' => (string) $row['name'],
                    'raw'  => $generated['raw'],
                    'mode' => 'rotated',
                ];
                $_SESSION['agent_api_flash'] = ['type' => 'warning', 'msg' => 'Đã cấp mã Key mới cho "' . $row['name'] . '". Mã cũ đã bị vô hiệu hóa ngay lập tức.'];
            }
        }
        redirect(BASE_URL . 'admin/agent-api/index.php?tab=keys');
    }

    // 6. Thu hồi / Xóa hẳn API Key
    if ($formAction === 'delete_key') {
        $id = (int) ($_POST['key_id'] ?? 0);
        if ($id > 0) {
            $st = $pdo->prepare("SELECT name, key_prefix FROM agent_api_keys WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $pdo->prepare("DELETE FROM agent_api_keys WHERE id = ?")->execute([$id]);
                if (function_exists('log_activity')) {
                    log_activity('delete', 'agent_api_key', $id, 'Thu hồi & xóa Agent API Key: ' . $row['name'] . ' (' . $row['key_prefix'] . ')');
                }
                $_SESSION['agent_api_flash'] = ['type' => 'success', 'msg' => 'Đã thu hồi và xóa API Key "' . $row['name'] . '".'];
            }
        }
        redirect(BASE_URL . 'admin/agent-api/index.php?tab=keys');
    }

    // 7. Dọn dẹp Logs
    if ($formAction === 'clear_old_logs') {
        $del = $pdo->exec("DELETE FROM agent_api_logs WHERE created_at < (NOW() - INTERVAL 30 DAY)");
        if (function_exists('log_activity')) {
            log_activity('delete', 'agent_api_logs', 0, 'Xóa ' . (int) $del . ' dòng log Agent API cũ hơn 30 ngày');
        }
        $_SESSION['agent_api_flash'] = ['type' => 'success', 'msg' => 'Đã xóa ' . number_format((int) $del) . ' bản ghi log cũ hơn 30 ngày.'];
        redirect(BASE_URL . 'admin/agent-api/index.php?tab=logs');
    }

    if ($formAction === 'clear_all_logs') {
        $pdo->exec("TRUNCATE TABLE agent_api_logs");
        if (function_exists('log_activity')) {
            log_activity('delete', 'agent_api_logs', 0, 'Xóa toàn bộ nhật ký Agent API');
        }
        $_SESSION['agent_api_flash'] = ['type' => 'success', 'msg' => 'Đã xóa toàn bộ nhật ký gọi Agent API.'];
        redirect(BASE_URL . 'admin/agent-api/index.php?tab=logs');
    }
}

// ==================== ĐỌC DỮ LIỆU HIỂN THỊ ====================
$flash = $_SESSION['agent_api_flash'] ?? null;
unset($_SESSION['agent_api_flash']);

$newSecret = $_SESSION['agent_api_new_secret'] ?? null;
unset($_SESSION['agent_api_new_secret']);

$gateway = agent_api_settings();
$allScopes = agent_api_all_scopes();
$endpointUrl = BASE_URL . 'api/agent.php';
$openApiUrl = $endpointUrl . '?action=openapi';

try {
    $keys = $pdo->query("SELECT * FROM agent_api_keys ORDER BY status DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $keys = [];
}

$activeKeyCount = 0;
foreach ($keys as $k) {
    if ((int) $k['status'] === 1) {
        $activeKeyCount++;
    }
}

// Thống kê nhanh 24h qua
$stats24h = ['total' => 0, 'ok' => 0, 'err' => 0, 'posts' => 0, 'media' => 0];
try {
    $rowStat = $pdo->query(
        "SELECT
            COUNT(*) AS total_req,
            SUM(CASE WHEN http_status BETWEEN 200 AND 299 THEN 1 ELSE 0 END) AS ok_req,
            SUM(CASE WHEN http_status >= 400 THEN 1 ELSE 0 END) AS err_req,
            SUM(CASE WHEN action = 'post_create' AND http_status BETWEEN 200 AND 299 THEN 1 ELSE 0 END) AS created_posts,
            SUM(CASE WHEN action IN ('media_upload','ai_generate_image') AND http_status BETWEEN 200 AND 299 THEN 1 ELSE 0 END) AS created_media
         FROM agent_api_logs
         WHERE created_at >= (NOW() - INTERVAL 24 HOUR)"
    )->fetch(PDO::FETCH_ASSOC);
    if ($rowStat) {
        $stats24h['total'] = (int) ($rowStat['total_req'] ?? 0);
        $stats24h['ok'] = (int) ($rowStat['ok_req'] ?? 0);
        $stats24h['err'] = (int) ($rowStat['err_req'] ?? 0);
        $stats24h['posts'] = (int) ($rowStat['created_posts'] ?? 0);
        $stats24h['media'] = (int) ($rowStat['created_media'] ?? 0);
    }
} catch (Throwable $e) {
}

// Dữ liệu tab Logs (có lọc + phân trang)
$logs = [];
$logTotal = 0;
$logPage = max(1, (int) ($_GET['page'] ?? 1));
$logLimit = 25;
$logPages = 1;
$filterSearch = trim((string) ($_GET['search'] ?? ''));
$filterKeyId = (int) ($_GET['key_id'] ?? 0);
$filterAction = trim((string) ($_GET['log_action'] ?? ''));
$filterResult = trim((string) ($_GET['result'] ?? ''));
$distinctLogActions = [];

if ($activeTab === 'logs') {
    $where = ['1=1'];
    $params = [];
    if ($filterSearch !== '') {
        $where[] = '(ip_address LIKE ? OR response_message LIKE ? OR request_summary LIKE ? OR key_name LIKE ?)';
        $like = '%' . $filterSearch . '%';
        array_push($params, $like, $like, $like, $like);
    }
    if ($filterKeyId > 0) {
        $where[] = 'key_id = ?';
        $params[] = $filterKeyId;
    }
    if ($filterAction !== '') {
        $where[] = 'action = ?';
        $params[] = $filterAction;
    }
    if ($filterResult === 'ok') {
        $where[] = 'http_status BETWEEN 200 AND 299';
    } elseif ($filterResult === 'error') {
        $where[] = 'http_status >= 400';
    }

    $whereSql = implode(' AND ', $where);
    try {
        $stCnt = $pdo->prepare("SELECT COUNT(*) FROM agent_api_logs WHERE {$whereSql}");
        $stCnt->execute($params);
        $logTotal = (int) $stCnt->fetchColumn();
        $logPages = max(1, (int) ceil($logTotal / $logLimit));
        if ($logPage > $logPages) {
            $logPage = $logPages;
        }
        $offset = ($logPage - 1) * $logLimit;

        $stLogs = $pdo->prepare("SELECT * FROM agent_api_logs WHERE {$whereSql} ORDER BY id DESC LIMIT {$logLimit} OFFSET {$offset}");
        $stLogs->execute($params);
        $logs = $stLogs->fetchAll(PDO::FETCH_ASSOC);

        $distinctLogActions = $pdo->query("SELECT DISTINCT action FROM agent_api_logs WHERE action <> '' ORDER BY action ASC")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
    }
}

require_once '../includes/header.php';
?>

<style>
    .agent-code-mono {
        font-family: 'Fira Code', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 0.84rem;
    }
    .agent-stat-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 1.1rem 1.25rem;
        transition: border-color 0.18s ease;
    }
    .agent-stat-card:hover {
        border-color: #cbd5e1;
    }
    .agent-stat-icon {
        width: 42px;
        height: 42px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.2rem;
        flex-shrink: 0;
    }
    .agent-secret-box {
        background: #0f172a;
        color: #f8fafc;
        border-radius: 14px;
        border: 1px solid #334155;
        padding: 1.25rem 1.5rem;
    }
    .agent-pre {
        background: #0f172a;
        color: #e2e8f0;
        border-radius: 12px;
        padding: 1rem 1.15rem;
        overflow-x: auto;
        margin-bottom: 0;
        line-height: 1.55;
    }
    .scope-pill {
        display: inline-block;
        padding: 0.2rem 0.55rem;
        border-radius: 6px;
        font-size: 0.75rem;
        font-weight: 600;
        background: #eef2ff;
        color: #4338ca;
        margin: 1px 2px;
    }
    .nav-tabs-agent {
        border-bottom: 1px solid #e2e8f0;
        gap: 0.35rem;
    }
    .nav-tabs-agent .nav-link {
        border: none;
        border-bottom: 2px solid transparent;
        color: #64748b;
        font-weight: 600;
        padding: 0.7rem 1.1rem;
        border-radius: 8px 8px 0 0;
        transition: color 0.15s ease, border-color 0.15s ease;
    }
    .nav-tabs-agent .nav-link:hover {
        color: #1e293b;
        background: rgba(99, 102, 241, 0.05);
    }
    .nav-tabs-agent .nav-link.active {
        color: #4f46e5;
        background: transparent;
        border-bottom-color: #4f46e5;
    }
</style>

<div class="container-fluid py-3">
    <!-- Header -->
    <div class="d-flex justify-content-between flex-wrap align-items-center pb-3 mb-4 border-bottom gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <h1 class="h3 fw-bold text-dark mb-0">
                    <i class="bi bi-plug-fill text-primary me-2"></i>Cổng API cho AI Agent
                </h1>
                <?php if ($gateway['enabled']): ?>
                    <span class="badge bg-success rounded-pill px-3 py-2"><i class="bi bi-broadcast me-1"></i>ĐANG MỞ</span>
                <?php else: ?>
                    <span class="badge bg-secondary rounded-pill px-3 py-2"><i class="bi bi-slash-circle me-1"></i>ĐANG TẮT</span>
                <?php endif; ?>
            </div>
            <p class="text-muted mb-0 small">
                Mở kết nối chuẩn REST cho mọi AI Agent (Antigravity, Claude, ChatGPT, Cursor, n8n...) tự động tạo ảnh và đăng bài viết lên website.
            </p>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <div class="input-group input-group-sm" style="max-width: 390px;">
                <span class="input-group-text bg-light fw-semibold">Endpoint</span>
                <input type="text" class="form-control agent-code-mono bg-white" id="topEndpointInput" value="<?php echo e($endpointUrl); ?>" readonly aria-label="Agent API Endpoint">
                <button class="btn btn-outline-primary" type="button" onclick="copyTextById('topEndpointInput', this)" title="Sao chép Endpoint">
                    <i class="bi bi-clipboard"></i> Copy
                </button>
            </div>
            <button type="button" class="btn btn-primary btn-sm rounded-pill px-3 py-2 fw-semibold" id="btnOpenCreateKey">
                <i class="bi bi-plus-lg me-1"></i> Tạo API Key mới
            </button>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-<?php echo e($flash['type']); ?> alert-dismissible fade show rounded-3 shadow-sm" role="alert">
            <?php echo e($flash['msg']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Đóng"></button>
        </div>
    <?php endif; ?>

    <?php if ($newSecret): ?>
        <!-- Hộp hiển thị API Key đầy đủ (chỉ hiện đúng 1 lần duy nhất sau khi tạo/cấp lại) -->
        <div class="agent-secret-box mb-4 shadow-sm">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                <div>
                    <span class="badge bg-warning text-dark fw-bold mb-2">
                        <i class="bi bi-key-fill me-1"></i>CHỈ HIỂN THỊ 1 LẦN DUY NHẤT
                    </span>
                    <h5 class="mb-1 fw-bold text-white">
                        API Key cho Agent: <span class="text-info"><?php echo e($newSecret['name']); ?></span>
                    </h5>
                    <p class="small text-light opacity-75 mb-0">
                        Vì lý do bảo mật, hệ thống chỉ lưu bản băm SHA-256. Hãy lưu lại Key này ngay trước khi rời trang.
                    </p>
                </div>
            </div>
            <div class="row g-2 align-items-center mt-2">
                <div class="col-lg-8">
                    <div class="input-group">
                        <span class="input-group-text bg-dark text-secondary border-secondary"><i class="bi bi-shield-lock"></i></span>
                        <input type="text" id="oneTimeKeyInput" class="form-control bg-dark text-warning border-secondary agent-code-mono fw-bold"
                               value="<?php echo e($newSecret['raw']); ?>" readonly aria-label="API Key vừa tạo">
                        <button type="button" class="btn btn-warning fw-semibold" onclick="copyTextById('oneTimeKeyInput', this)">
                            <i class="bi bi-clipboard-check me-1"></i> Copy API Key
                        </button>
                    </div>
                </div>
                <div class="col-lg-4">
                    <button type="button" class="btn btn-outline-info w-100 fw-semibold"
                            onclick="copyReadyPrompt(<?php echo e(json_encode($newSecret['raw'])); ?>, this)">
                        <i class="bi bi-robot me-1"></i> Copy luôn Prompt giao việc cho Agent
                    </button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Thống kê nhanh -->
    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3">
            <div class="agent-stat-card d-flex align-items-center gap-3">
                <div class="agent-stat-icon <?php echo $gateway['enabled'] ? 'bg-success bg-opacity-10 text-success' : 'bg-secondary bg-opacity-10 text-secondary'; ?>">
                    <i class="bi <?php echo $gateway['enabled'] ? 'bi-unlock-fill' : 'bi-lock-fill'; ?>"></i>
                </div>
                <div>
                    <div class="text-muted small">Trạng thái cổng</div>
                    <div class="fw-bold fs-6 text-dark">
                        <?php echo $gateway['enabled'] ? 'Đang cho phép kết nối' : 'Đang đóng toàn bộ'; ?>
                    </div>
                    <div class="small text-muted">
                        Chế độ: <?php echo $gateway['post_policy'] === 'force_draft' ? 'Ép lưu Nháp' : 'Theo quyền Agent'; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="agent-stat-card d-flex align-items-center gap-3">
                <div class="agent-stat-icon bg-primary bg-opacity-10 text-primary">
                    <i class="bi bi-key-fill"></i>
                </div>
                <div>
                    <div class="text-muted small">API Keys hoạt động</div>
                    <div class="fw-bold fs-5 text-dark"><?php echo $activeKeyCount; ?> <span class="text-muted fw-normal fs-6">/ <?php echo count($keys); ?> key</span></div>
                    <div class="small text-muted">Giới hạn: <?php echo (int) $gateway['rate_limit']; ?> req/phút/key</div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="agent-stat-card d-flex align-items-center gap-3">
                <div class="agent-stat-icon bg-info bg-opacity-10 text-info">
                    <i class="bi bi-activity"></i>
                </div>
                <div>
                    <div class="text-muted small">Lượt gọi API (24h)</div>
                    <div class="fw-bold fs-5 text-dark"><?php echo number_format($stats24h['total']); ?></div>
                    <div class="small">
                        <span class="text-success fw-semibold"><?php echo number_format($stats24h['ok']); ?> OK</span>
                        <span class="text-muted mx-1">•</span>
                        <span class="text-danger fw-semibold"><?php echo number_format($stats24h['err']); ?> lỗi</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="agent-stat-card d-flex align-items-center gap-3">
                <div class="agent-stat-icon bg-warning bg-opacity-10 text-warning">
                    <i class="bi bi-file-earmark-richtext"></i>
                </div>
                <div>
                    <div class="text-muted small">Nội dung tạo mới (24h)</div>
                    <div class="fw-bold fs-5 text-dark"><?php echo number_format($stats24h['posts']); ?> bài viết</div>
                    <div class="small text-muted"><?php echo number_format($stats24h['media']); ?> ảnh đã upload/tạo</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Navigation Tabs -->
    <ul class="nav nav-tabs nav-tabs-agent mb-4">
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab === 'keys' ? 'active' : ''; ?>" href="?tab=keys">
                <i class="bi bi-sliders me-1"></i> Cấu hình & API Keys
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab === 'logs' ? 'active' : ''; ?>" href="?tab=logs">
                <i class="bi bi-journal-code me-1"></i> Nhật ký gọi API (Logs)
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab === 'docs' ? 'active' : ''; ?>" href="?tab=docs">
                <i class="bi bi-book me-1"></i> Prompt mẫu & Tài liệu cho Agent
            </a>
        </li>
    </ul>

    <?php if ($activeTab === 'keys'): ?>
        <!-- ==================== TAB 1: CẤU HÌNH & API KEYS ==================== -->
        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-header bg-white py-3 px-4 border-bottom">
                <h5 class="mb-0 fw-bold"><i class="bi bi-toggle-on text-primary me-2"></i>Công tắc Cổng & Chính sách chung</h5>
            </div>
            <div class="card-body p-4">
                <form method="POST" action="?tab=keys">
                    <input type="hidden" name="csrf_token" value="<?php echo e(generate_csrf_token()); ?>">
                    <input type="hidden" name="form_action" value="save_gateway_settings">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <div class="p-3 rounded-3 border bg-light">
                                <div class="form-check form-switch mb-1">
                                    <input class="form-check-input" type="checkbox" role="switch" id="switchApiEnabled"
                                           name="agent_api_enabled" value="1" <?php echo $gateway['enabled'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-bold text-dark" for="switchApiEnabled">
                                        Cho phép kết nối cổng Agent API
                                    </label>
                                </div>
                                <div class="small text-muted">Khi tắt, mọi request từ tất cả các Agent sẽ bị từ chối ngay (HTTP 503).</div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-muted" for="selPostPolicy">Chính sách đăng bài</label>
                            <select class="form-select" id="selPostPolicy" name="agent_api_post_policy">
                                <option value="allow_agent" <?php echo $gateway['post_policy'] === 'allow_agent' ? 'selected' : ''; ?>>
                                    Cho phép đăng thẳng (theo quyền Key)
                                </option>
                                <option value="force_draft" <?php echo $gateway['post_policy'] === 'force_draft' ? 'selected' : ''; ?>>
                                    Luôn ép lưu Nháp để Admin duyệt
                                </option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-muted" for="inpRateLimit">Giới hạn (req/phút)</label>
                            <input type="number" class="form-control" id="inpRateLimit" name="agent_api_rate_limit"
                                   min="5" max="600" value="<?php echo (int) $gateway['rate_limit']; ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small text-muted" for="inpDefAuthor">Tác giả mặc định</label>
                            <input type="text" class="form-control" id="inpDefAuthor" name="agent_api_default_author"
                                   maxlength="150" value="<?php echo e($gateway['default_author']); ?>">
                        </div>
                        <div class="col-md-1 d-grid">
                            <button type="submit" class="btn btn-primary fw-semibold">
                                <i class="bi bi-check2"></i> Lưu
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Danh sách API Keys -->
        <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
            <div class="card-header bg-white d-flex justify-content-between align-items-center py-3 px-4 border-bottom">
                <div>
                    <h5 class="mb-0 fw-bold"><i class="bi bi-key text-primary me-2"></i>Danh sách API Keys của các Agent</h5>
                </div>
                <button type="button" class="btn btn-primary btn-sm rounded-pill px-3" id="btnAddKeyCard">
                    <i class="bi bi-plus-lg me-1"></i> Thêm API Key
                </button>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4 py-3 small text-uppercase fw-bold text-muted">Agent / Tên Key</th>
                                <th class="py-3 small text-uppercase fw-bold text-muted">Mã nhận diện</th>
                                <th class="py-3 small text-uppercase fw-bold text-muted">Quyền hạn (Scopes)</th>
                                <th class="py-3 small text-uppercase fw-bold text-muted">Chế độ bài</th>
                                <th class="py-3 small text-uppercase fw-bold text-muted">Hoạt động cuối</th>
                                <th class="py-3 small text-uppercase fw-bold text-muted">Trạng thái</th>
                                <th class="pe-4 py-3 small text-uppercase fw-bold text-muted text-end">Thao tác</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($keys)): ?>
                                <tr>
                                    <td colspan="7" class="text-center py-5 text-muted">
                                        <i class="bi bi-key fs-2 d-block mb-2 opacity-50"></i>
                                        Chưa có API Key nào. Hãy bấm <strong>"Tạo API Key mới"</strong> để cấp quyền cho Agent đầu tiên.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($keys as $k):
                                    $kScopes = agent_api_key_scopes_list($k);
                                    $isActive = ((int) $k['status'] === 1);
                                ?>
                                    <tr>
                                        <td class="ps-4">
                                            <div class="fw-bold text-dark"><?php echo e($k['name']); ?></div>
                                            <div class="small text-muted">
                                                <?php if (!empty($k['default_author'])): ?>
                                                    Tác giả: <?php echo e($k['default_author']); ?>
                                                <?php else: ?>
                                                    Tạo ngày <?php echo date('d/m/Y', strtotime((string) $k['created_at'])); ?>
                                                <?php endif; ?>
                                                <?php if (!empty($k['allowed_ips'])): ?>
                                                    <span class="badge bg-light text-dark border ms-1" title="<?php echo e($k['allowed_ips']); ?>">
                                                        <i class="bi bi-shield-check text-success"></i> Giới hạn IP
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <code class="agent-code-mono bg-light border px-2 py-1 rounded text-dark"><?php echo e($k['key_prefix']); ?>••••••••</code>
                                        </td>
                                        <td>
                                            <?php foreach ($kScopes as $sc): ?>
                                                <span class="scope-pill"><?php echo e($sc); ?></span>
                                            <?php endforeach; ?>
                                        </td>
                                        <td>
                                            <?php if ((int) $k['force_draft'] === 1 || $gateway['post_policy'] === 'force_draft'): ?>
                                                <span class="badge bg-warning bg-opacity-15 text-dark border border-warning">Chỉ lưu Nháp</span>
                                            <?php else: ?>
                                                <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25">Được xuất bản</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="small">
                                            <?php if (!empty($k['last_used_at'])): ?>
                                                <div class="text-dark fw-medium"><?php echo date('d/m/Y H:i', strtotime((string) $k['last_used_at'])); ?></div>
                                                <div class="text-muted">IP: <?php echo e($k['last_used_ip'] ?: '-'); ?> • <?php echo number_format((int) $k['requests_count']); ?> req</div>
                                            <?php else: ?>
                                                <span class="text-muted">Chưa gọi lần nào</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($isActive): ?>
                                                <span class="badge bg-success rounded-pill">Đang bật</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary rounded-pill">Tạm khóa</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="pe-4 text-end">
                                            <div class="d-inline-flex gap-1">
                                                <button type="button" class="btn btn-sm btn-light border btn-edit-key"
                                                        title="Sửa quyền & cấu hình Key"
                                                        data-id="<?php echo (int) $k['id']; ?>"
                                                        data-name="<?php echo e($k['name']); ?>"
                                                        data-scopes="<?php echo e(implode(',', $kScopes)); ?>"
                                                        data-force_draft="<?php echo (int) $k['force_draft']; ?>"
                                                        data-default_author="<?php echo e($k['default_author'] ?? ''); ?>"
                                                        data-allowed_ips="<?php echo e($k['allowed_ips'] ?? ''); ?>"
                                                        data-status="<?php echo (int) $k['status']; ?>">
                                                    <i class="bi bi-pencil text-primary"></i>
                                                </button>

                                                <form method="POST" action="?tab=keys" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo e(generate_csrf_token()); ?>">
                                                    <input type="hidden" name="form_action" value="toggle_key">
                                                    <input type="hidden" name="key_id" value="<?php echo (int) $k['id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-light border"
                                                            title="<?php echo $isActive ? 'Tạm khóa Key này' : 'Kích hoạt lại Key này'; ?>">
                                                        <i class="bi <?php echo $isActive ? 'bi-pause-fill text-warning' : 'bi-play-fill text-success'; ?>"></i>
                                                    </button>
                                                </form>

                                                <form method="POST" action="?tab=keys" class="d-inline"
                                                      onsubmit="return confirm('Cấp lại mã Key mới? Mã Key cũ sẽ ngừng hoạt động ngay lập tức.');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo e(generate_csrf_token()); ?>">
                                                    <input type="hidden" name="form_action" value="rotate_key">
                                                    <input type="hidden" name="key_id" value="<?php echo (int) $k['id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-light border" title="Cấp lại (xoay) mã bí mật mới">
                                                        <i class="bi bi-arrow-repeat text-info"></i>
                                                    </button>
                                                </form>

                                                <form method="POST" action="?tab=keys" class="d-inline"
                                                      onsubmit="return confirm('Thu hồi và xóa vĩnh viễn API Key này?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo e(generate_csrf_token()); ?>">
                                                    <input type="hidden" name="form_action" value="delete_key">
                                                    <input type="hidden" name="key_id" value="<?php echo (int) $k['id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-light border" title="Thu hồi & xóa Key">
                                                        <i class="bi bi-trash text-danger"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($activeTab === 'logs'): ?>
        <!-- ==================== TAB 2: NHẬT KÝ GỌI API (LOGS) ==================== -->
        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-body p-3 px-4">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <form method="GET" action="" class="row g-2 align-items-center flex-grow-1">
                        <input type="hidden" name="tab" value="logs">
                        <div class="col-md-3">
                            <input type="text" class="form-control form-control-sm" name="search"
                                   placeholder="Tìm IP, nội dung, thông báo..." value="<?php echo e($filterSearch); ?>">
                        </div>
                        <div class="col-md-3">
                            <select class="form-select form-select-sm" name="key_id">
                                <option value="0">-- Tất cả Agent Keys --</option>
                                <?php foreach ($keys as $k): ?>
                                    <option value="<?php echo (int) $k['id']; ?>" <?php echo $filterKeyId === (int) $k['id'] ? 'selected' : ''; ?>>
                                        <?php echo e($k['name'] . ' (' . $k['key_prefix'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select class="form-select form-select-sm" name="log_action">
                                <option value="">-- Mọi Action --</option>
                                <?php foreach ($distinctLogActions as $act): ?>
                                    <option value="<?php echo e($act); ?>" <?php echo $filterAction === $act ? 'selected' : ''; ?>>
                                        <?php echo e($act); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select class="form-select form-select-sm" name="result">
                                <option value="">-- Mọi kết quả --</option>
                                <option value="ok" <?php echo $filterResult === 'ok' ? 'selected' : ''; ?>>Thành công (2xx)</option>
                                <option value="error" <?php echo $filterResult === 'error' ? 'selected' : ''; ?>>Lỗi (4xx / 5xx)</option>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex gap-1">
                            <button type="submit" class="btn btn-sm btn-primary flex-grow-1"><i class="bi bi-funnel"></i> Lọc</button>
                            <a href="?tab=logs" class="btn btn-sm btn-outline-secondary" title="Xóa bộ lọc"><i class="bi bi-x-lg"></i></a>
                        </div>
                    </form>

                    <div class="d-flex gap-2">
                        <form method="POST" action="?tab=logs" onsubmit="return confirm('Xóa các dòng log cũ hơn 30 ngày?');">
                            <input type="hidden" name="csrf_token" value="<?php echo e(generate_csrf_token()); ?>">
                            <input type="hidden" name="form_action" value="clear_old_logs">
                            <button type="submit" class="btn btn-sm btn-outline-secondary">
                                <i class="bi bi-calendar-minus me-1"></i>Dọn &gt;30 ngày
                            </button>
                        </form>
                        <form method="POST" action="?tab=logs" onsubmit="return confirm('Xóa TOÀN BỘ nhật ký Agent API?');">
                            <input type="hidden" name="csrf_token" value="<?php echo e(generate_csrf_token()); ?>">
                            <input type="hidden" name="form_action" value="clear_all_logs">
                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                <i class="bi bi-trash me-1"></i>Xóa hết
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
            <div class="card-header bg-white py-3 px-4 border-bottom d-flex justify-content-between align-items-center">
                <h5 class="mb-0 fw-bold"><i class="bi bi-list-columns-reverse text-primary me-2"></i>Nhật ký truy cập API</h5>
                <span class="small text-muted">Tổng cộng: <strong><?php echo number_format($logTotal); ?></strong> lượt gọi</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" style="font-size: 0.88rem;">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-4 py-3">Thời gian</th>
                            <th class="py-3">Agent / Key</th>
                            <th class="py-3">Action</th>
                            <th class="py-3">HTTP</th>
                            <th class="py-3">Tài nguyên</th>
                            <th class="py-3">Phản hồi</th>
                            <th class="py-3">IP &amp; Tốc độ</th>
                            <th class="pe-4 py-3 text-end">Chi tiết</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logs)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-5 text-muted">Chưa có bản ghi nhật ký nào khớp điều kiện lọc.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($logs as $lg):
                                $code = (int) $lg['http_status'];
                                $badge = ($code >= 200 && $code < 300) ? 'bg-success' : ($code >= 500 ? 'bg-danger' : 'bg-warning text-dark');
                                $resLink = '';
                                if ($lg['resource_type'] === 'post' && !empty($lg['resource_id'])) {
                                    $resLink = BASE_URL . 'admin/posts/edit.php?id=' . (int) $lg['resource_id'];
                                } elseif ($lg['resource_type'] === 'ai_job' && !empty($lg['resource_id'])) {
                                    $resLink = BASE_URL . 'admin/ai/jobs.php';
                                } elseif ($lg['resource_type'] === 'media') {
                                    $resLink = BASE_URL . 'admin/media_library/index.php';
                                }
                            ?>
                                <tr>
                                    <td class="ps-4 text-nowrap"><?php echo date('d/m/Y H:i:s', strtotime((string) $lg['created_at'])); ?></td>
                                    <td>
                                        <?php if ($lg['key_name'] !== ''): ?>
                                            <span class="fw-semibold text-dark"><?php echo e($lg['key_name']); ?></span>
                                        <?php else: ?>
                                            <span class="text-muted fst-italic">Chưa xác thực</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge bg-light text-dark border me-1"><?php echo e($lg['method']); ?></span>
                                        <code class="agent-code-mono text-primary"><?php echo e($lg['action']); ?></code>
                                    </td>
                                    <td><span class="badge <?php echo $badge; ?>"><?php echo $code; ?></span></td>
                                    <td>
                                        <?php if (!empty($lg['resource_type'])): ?>
                                            <?php if ($resLink !== ''): ?>
                                                <a href="<?php echo e($resLink); ?>" target="_blank" class="text-decoration-none fw-medium">
                                                    <?php echo e($lg['resource_type']); ?> #<?php echo (int) $lg['resource_id']; ?>
                                                    <i class="bi bi-box-arrow-up-right small"></i>
                                                </a>
                                            <?php else: ?>
                                                <?php echo e($lg['resource_type'] . ' #' . (int) $lg['resource_id']); ?>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-truncate" style="max-width: 260px;" title="<?php echo e($lg['response_message']); ?>">
                                        <?php echo e($lg['response_message']); ?>
                                    </td>
                                    <td class="small text-muted text-nowrap">
                                        <div><?php echo e($lg['ip_address'] ?: '-'); ?></div>
                                        <div><?php echo number_format((int) $lg['duration_ms']); ?> ms</div>
                                    </td>
                                    <td class="pe-4 text-end">
                                        <button type="button" class="btn btn-sm btn-light border btn-view-log"
                                                aria-label="Xem chi tiết log"
                                                data-time="<?php echo e($lg['created_at']); ?>"
                                                data-agent="<?php echo e($lg['key_name'] ?: 'Chưa xác thực'); ?>"
                                                data-action="<?php echo e($lg['method'] . ' ' . $lg['action']); ?>"
                                                data-status="<?php echo (int) $lg['http_status']; ?>"
                                                data-ip="<?php echo e($lg['ip_address']); ?>"
                                                data-ua="<?php echo e($lg['user_agent']); ?>"
                                                data-req="<?php echo e($lg['request_summary'] ?? '{}'); ?>"
                                                data-resp="<?php echo e($lg['response_message']); ?>">
                                            <i class="bi bi-eye"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($logPages > 1): ?>
                <div class="card-footer bg-white py-3 px-4">
                    <nav aria-label="Phân trang nhật ký">
                        <ul class="pagination pagination-sm mb-0 justify-content-end">
                            <?php
                            $qBase = $_GET;
                            $qBase['tab'] = 'logs';
                            for ($p = max(1, $logPage - 3); $p <= min($logPages, $logPage + 3); $p++):
                                $qBase['page'] = $p;
                            ?>
                                <li class="page-item <?php echo $p === $logPage ? 'active' : ''; ?>">
                                    <a class="page-link" href="?<?php echo e(http_build_query($qBase)); ?>"><?php echo $p; ?></a>
                                </li>
                            <?php endfor; ?>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <!-- ==================== TAB 3: PROMPT MẪU & TÀI LIỆU CHO AGENT ==================== -->
        <div class="row g-4">
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-header bg-white py-3 px-4 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0 fw-bold"><i class="bi bi-magic text-primary me-2"></i>Prompt mẫu giao việc cho mọi AI Agent</h5>
                            <div class="small text-muted">Dán đoạn này vào Antigravity, Claude, ChatGPT, Cursor, Windsurf... là Agent tự hiểu và đăng bài được ngay.</div>
                        </div>
                        <button type="button" class="btn btn-primary btn-sm rounded-pill px-3" onclick="copyTextById('agentMasterPrompt', this)">
                            <i class="bi bi-clipboard me-1"></i> Copy Prompt
                        </button>
                    </div>
                    <div class="card-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted" for="promptKeyFill">Điền nhanh API Key vào Prompt mẫu (tùy chọn, chỉ xử lý trên trình duyệt):</label>
                            <input type="text" id="promptKeyFill" class="form-control form-control-sm agent-code-mono"
                                   placeholder="Dán agk_... vào đây để tự động thay <YOUR_API_KEY> bên dưới">
                        </div>
                        <textarea id="agentMasterPrompt" class="form-control agent-code-mono bg-light" rows="20" readonly>Bạn được cấp quyền đăng bài viết và quản lý ảnh trên website thông qua REST API sau:
- Endpoint: <?php echo e($endpointUrl); ?>

- Header xác thực bắt buộc cho mọi request:
  X-API-Key: <YOUR_API_KEY>
  (hoặc Authorization: Bearer <YOUR_API_KEY>)

Quy trình chuẩn khi tôi yêu cầu bạn viết bài cho website:
1) Lấy danh mục hiện có:
   GET <?php echo e($endpointUrl); ?>?action=categories
2) Tạo hoặc upload ảnh đại diện & ảnh minh họa cho bài viết (chọn 1 trong 2 cách):
   - Cách A (bạn tự tạo ảnh hoặc có sẵn file/base64/URL ảnh):
     POST <?php echo e($endpointUrl); ?>?action=media_upload
     Body JSON: {"image_url": "https://...", "alt": "Mô tả ảnh"} (hoặc gửi "image_base64", hoặc multipart "file").
   - Cách B (nhờ model AI trên website tự vẽ ảnh):
     POST <?php echo e($endpointUrl); ?>?action=ai_generate_image
     Body JSON: {"prompt": "Mô tả chi tiết ảnh minh họa bằng tiếng Anh", "alt": "Mô tả ảnh tiếng Việt"}
   -> Lưu lại giá trị `media.file_path` (để gắn làm thumbnail) và `media.url` (để nhúng <img src="..."> vào bài).
3) Đăng bài viết chuẩn SEO:
   POST <?php echo e($endpointUrl); ?>?action=post_create
   Content-Type: application/json
   Body JSON:
   {
     "title": "Tiêu đề bài viết chuẩn SEO",
     "summary": "Tóm tắt hấp dẫn 2-3 câu chứa từ khóa chính",
     "content_format": "html",
     "content": "<h2>Mở đầu...</h2><p>Nội dung chi tiết HTML (hoặc Markdown nếu đặt content_format='markdown'). Không dùng thẻ h1 trong bài. Nếu có bảng <table>, tiêu đề cột <th> phải ngắn gọn 2-4 từ trên 1 dòng.</p>",
     "thumbnail": "assets/uploads/media/...",
     "thumbnail_alt": "Alt ảnh đại diện",
     "categories": ["slug-hoac-id-chuyen-muc"],
     "tags": ["Tag 1", "Tag 2"],
     "focus_keyword": "từ khóa chính",
     "meta_title": "Meta title <= 65 ký tự",
     "meta_description": "Meta description <= 155 ký tự",
     "status": "published"
   }
4) Sau khi tạo xong, trả về đường dẫn `post.url` và `post.edit_url` cho tôi kiểm tra.</textarea>
                    </div>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-header bg-white py-3 px-4 border-bottom">
                        <h5 class="mb-0 fw-bold"><i class="bi bi-diagram-3 text-primary me-2"></i>OpenAPI &amp; Tích hợp No-Code</h5>
                    </div>
                    <div class="card-body p-4">
                        <p class="small text-muted mb-2">
                            Dùng đường dẫn OpenAPI 3.1.0 dưới đây để <strong>Import from URL</strong> vào OpenAI Custom GPT Actions, Dify, Coze hoặc Postman:
                        </p>
                        <div class="input-group input-group-sm mb-3">
                            <input type="text" class="form-control agent-code-mono bg-light" id="openApiInput" value="<?php echo e($openApiUrl); ?>" readonly aria-label="OpenAPI Schema URL">
                            <button class="btn btn-outline-primary" type="button" onclick="copyTextById('openApiInput', this)">
                                <i class="bi bi-clipboard"></i> Copy
                            </button>
                        </div>

                        <h6 class="fw-bold mt-4 mb-2 small text-uppercase text-muted">Danh sách Actions hỗ trợ</h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered small mb-0">
                                <thead class="bg-light">
                                    <tr>
                                        <th>Action</th>
                                        <th>Method</th>
                                        <th>Quyền</th>
                                        <th>Chức năng</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr><td><code>ping</code></td><td>GET</td><td>Mọi key</td><td>Kiểm tra kết nối &amp; quyền</td></tr>
                                    <tr><td><code>categories</code></td><td>GET</td><td><code>read</code></td><td>Danh sách chuyên mục</td></tr>
                                    <tr><td><code>tags</code></td><td>GET</td><td><code>read</code></td><td>Danh sách tags</td></tr>
                                    <tr><td><code>posts</code></td><td>GET</td><td><code>read</code></td><td>Tìm / liệt kê bài viết</td></tr>
                                    <tr><td><code>post_get</code></td><td>GET</td><td><code>read</code></td><td>Chi tiết 1 bài theo id/slug</td></tr>
                                    <tr><td><code>media_upload</code></td><td>POST</td><td><code>media</code></td><td>Up ảnh (file / base64 / URL)</td></tr>
                                    <tr><td><code>ai_generate_image</code></td><td>POST</td><td><code>ai, media</code></td><td>Nhờ AI trên web tạo ảnh</td></tr>
                                    <tr><td><code>post_create</code></td><td>POST</td><td><code>post:create</code></td><td>Tạo bài viết mới</td></tr>
                                    <tr><td><code>post_update</code></td><td>POST</td><td><code>post:update</code></td><td>Sửa bài viết đã có</td></tr>
                                    <tr><td><code>ai_write_enqueue</code></td><td>POST</td><td><code>ai, post:create</code></td><td>Đẩy chủ đề vào hàng đợi AI</td></tr>
                                    <tr><td><code>ai_job_status</code></td><td>GET</td><td><code>read</code></td><td>Xem tiến độ job AI</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card border-0 shadow-sm rounded-4">
                    <div class="card-header bg-white py-3 px-4 border-bottom">
                        <h5 class="mb-0 fw-bold"><i class="bi bi-terminal text-primary me-2"></i>Ví dụ gọi nhanh bằng cURL</h5>
                    </div>
                    <div class="card-body p-3">
                        <pre class="agent-pre agent-code-mono">curl -X POST "<?php echo e($endpointUrl); ?>?action=post_create" \
  -H "X-API-Key: agk_your_secret_key" \
  -H "Content-Type: application/json" \
  -d '{
    "title": "Hướng dẫn chạy quảng cáo hiệu quả",
    "content_format": "markdown",
    "content": "## 1. Tổng quan\nNội dung bài viết...",
    "categories": ["facebook-ads"],
    "tags": ["Facebook Ads", "Marketing"],
    "status": "draft"
  }'</pre>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- ==================== MODAL TẠO / SỬA API KEY ==================== -->
<div class="modal fade" id="modalAgentKey" tabindex="-1" aria-labelledby="modalAgentKeyTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="?tab=keys" class="modal-content border-0 shadow rounded-4">
            <input type="hidden" name="csrf_token" value="<?php echo e(generate_csrf_token()); ?>">
            <input type="hidden" name="form_action" id="keyFormAction" value="create_key">
            <input type="hidden" name="key_id" id="keyIdInput" value="0">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold" id="modalAgentKeyTitle">Tạo API Key mới cho Agent</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="keyNameInput">Tên định danh Agent <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="keyNameInput" name="name" required maxlength="120"
                           placeholder="Ví dụ: Antigravity, Claude Code, ChatGPT, n8n Automation...">
                </div>

                <div class="mb-3">
                    <label class="form-label fw-semibold d-block">Quyền hạn được cấp (Scopes)</label>
                    <div class="border rounded-3 p-3 bg-light">
                        <?php foreach ($allScopes as $scKey => $scLabel): ?>
                            <div class="form-check mb-2">
                                <input class="form-check-input key-scope-cb" type="checkbox" name="scopes[]"
                                       value="<?php echo e($scKey); ?>" id="scope_<?php echo e(str_replace(':', '_', $scKey)); ?>" checked>
                                <label class="form-check-label" for="scope_<?php echo e(str_replace(':', '_', $scKey)); ?>">
                                    <code class="agent-code-mono text-primary me-1"><?php echo e($scKey); ?></code> — <?php echo e($scLabel); ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="keyForceDraft" name="force_draft" value="1">
                        <label class="form-check-label fw-semibold" for="keyForceDraft">Chỉ cho phép lưu bài ở trạng thái Nháp (Draft)</label>
                    </div>
                    <div class="small text-muted">Bật tùy chọn này nếu bạn muốn tự duyệt bài của riêng Agent này trước khi xuất bản.</div>
                </div>

                <div class="row g-3">
                    <div class="col-md-7">
                        <label class="form-label fw-semibold small" for="keyAuthorInput">Tên tác giả gắn trên bài (tùy chọn)</label>
                        <input type="text" class="form-control form-control-sm" id="keyAuthorInput" name="default_author"
                               maxlength="150" placeholder="Để trống = dùng mặc định chung">
                    </div>
                    <div class="col-md-5" id="keyStatusWrap" style="display:none;">
                        <label class="form-label fw-semibold small" for="keyStatusSelect">Trạng thái Key</label>
                        <select class="form-select form-select-sm" id="keyStatusSelect" name="status">
                            <option value="1">Đang hoạt động</option>
                            <option value="0">Tạm khóa</option>
                        </select>
                    </div>
                </div>

                <div class="mt-3">
                    <label class="form-label fw-semibold small" for="keyAllowedIps">Giới hạn IP / CIDR được phép gọi (tùy chọn)</label>
                    <textarea class="form-control form-control-sm agent-code-mono" id="keyAllowedIps" name="allowed_ips" rows="2"
                              placeholder="Để trống = cho phép mọi IP. Có thể nhập nhiều IP/CIDR, cách nhau bằng dấu phẩy hoặc xuống dòng."></textarea>
                </div>
            </div>
            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Hủy</button>
                <button type="submit" class="btn btn-primary fw-semibold px-4" id="keySubmitBtn">Tạo API Key</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL CHI TIẾT LOG ==================== -->
<div class="modal fade" id="modalLogDetail" tabindex="-1" aria-labelledby="modalLogDetailTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4">
            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold" id="modalLogDetailTitle">Chi tiết lượt gọi Agent API</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-2 small mb-3">
                    <div class="col-sm-6"><strong>Thời gian:</strong> <span id="lgTime"></span></div>
                    <div class="col-sm-6"><strong>Agent Key:</strong> <span id="lgAgent"></span></div>
                    <div class="col-sm-6"><strong>Action:</strong> <code id="lgAction" class="agent-code-mono"></code></div>
                    <div class="col-sm-6"><strong>HTTP Status:</strong> <span id="lgStatus" class="fw-bold"></span></div>
                    <div class="col-sm-6"><strong>IP:</strong> <span id="lgIp"></span></div>
                    <div class="col-sm-6 text-truncate"><strong>User-Agent:</strong> <span id="lgUa"></span></div>
                </div>
                <div class="mb-3">
                    <div class="fw-semibold small text-muted mb-1">Thông điệp phản hồi:</div>
                    <div class="p-2 rounded bg-light border small" id="lgResp"></div>
                </div>
                <div>
                    <div class="fw-semibold small text-muted mb-1">Tóm tắt dữ liệu gửi lên (đã ẩn khóa nhạy cảm):</div>
                    <pre class="agent-pre agent-code-mono small" id="lgReq"></pre>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const AGENT_API_ENDPOINT = <?php echo json_encode($endpointUrl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;

function copyRawText(text, btn) {
    if (!btn) return;
    const orig = btn.innerHTML;
    const done = function () {
        btn.innerHTML = '<i class="bi bi-check2"></i> Đã copy';
        setTimeout(function () { btn.innerHTML = orig; }, 1800);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done);
    } else {
        const ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        done();
    }
}

function copyTextById(id, btn) {
    const el = document.getElementById(id);
    if (!el) return;
    copyRawText(el.value || el.textContent || '', btn);
}

function buildAgentPromptText(apiKey) {
    const keyVal = apiKey || '<YOUR_API_KEY>';
    return [
        'Bạn được cấp quyền đăng bài viết và quản lý ảnh trên website thông qua REST API sau:',
        '- Endpoint: ' + AGENT_API_ENDPOINT,
        '- Header xác thực bắt buộc: X-API-Key: ' + keyVal,
        '',
        'Quy trình chuẩn khi tôi yêu cầu bạn viết bài cho website:',
        '1) Lấy danh mục hiện có: GET ' + AGENT_API_ENDPOINT + '?action=categories',
        '2) Tạo hoặc upload ảnh cho bài viết:',
        '   - Nếu bạn có sẵn file/base64/URL ảnh: POST ' + AGENT_API_ENDPOINT + '?action=media_upload (JSON {"image_url":"...","alt":"..."} hoặc "image_base64" hoặc multipart "file").',
        '   - Hoặc nhờ AI trên web vẽ ảnh: POST ' + AGENT_API_ENDPOINT + '?action=ai_generate_image (JSON {"prompt":"...","alt":"..."}).',
        '   -> Dùng `media.file_path` cho trường `thumbnail` và `media.url` để chèn <img src="..."> trong bài.',
        '3) Tạo bài viết: POST ' + AGENT_API_ENDPOINT + '?action=post_create với JSON:',
        '   {"title":"...","summary":"...","content_format":"html","content":"<h2>...</h2><p>...</p> (tiêu đề cột <th> trong bảng ngắn gọn 2-4 từ)","thumbnail":"...","thumbnail_alt":"...","categories":["..."],"tags":["..."],"focus_keyword":"...","meta_title":"...","meta_description":"...","status":"published"}',
        '4) Trả lại link `post.url` và `post.edit_url` sau khi đăng thành công.'
    ].join('\n');
}

function copyReadyPrompt(apiKey, btn) {
    copyRawText(buildAgentPromptText(apiKey), btn);
}

document.addEventListener('DOMContentLoaded', function () {
    const modalEl = document.getElementById('modalAgentKey');
    const modal = modalEl ? new bootstrap.Modal(modalEl) : null;

    function openCreateModal() {
        if (!modal) return;
        document.getElementById('modalAgentKeyTitle').textContent = 'Tạo API Key mới cho Agent';
        document.getElementById('keyFormAction').value = 'create_key';
        document.getElementById('keyIdInput').value = '0';
        document.getElementById('keyNameInput').value = '';
        document.getElementById('keyForceDraft').checked = false;
        document.getElementById('keyAuthorInput').value = '';
        document.getElementById('keyAllowedIps').value = '';
        document.getElementById('keyStatusWrap').style.display = 'none';
        document.getElementById('keySubmitBtn').textContent = 'Tạo API Key';
        document.querySelectorAll('.key-scope-cb').forEach(function (cb) { cb.checked = true; });
        modal.show();
    }

    const btnTop = document.getElementById('btnOpenCreateKey');
    const btnCard = document.getElementById('btnAddKeyCard');
    if (btnTop) btnTop.addEventListener('click', openCreateModal);
    if (btnCard) btnCard.addEventListener('click', openCreateModal);

    document.querySelectorAll('.btn-edit-key').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!modal) return;
            const scopes = (btn.dataset.scopes || '').split(',').filter(Boolean);
            document.getElementById('modalAgentKeyTitle').textContent = 'Cập nhật API Key: ' + (btn.dataset.name || '');
            document.getElementById('keyFormAction').value = 'update_key';
            document.getElementById('keyIdInput').value = btn.dataset.id || '0';
            document.getElementById('keyNameInput').value = btn.dataset.name || '';
            document.getElementById('keyForceDraft').checked = btn.dataset.force_draft === '1';
            document.getElementById('keyAuthorInput').value = btn.dataset.default_author || '';
            document.getElementById('keyAllowedIps').value = btn.dataset.allowed_ips || '';
            document.getElementById('keyStatusSelect').value = btn.dataset.status || '1';
            document.getElementById('keyStatusWrap').style.display = 'block';
            document.getElementById('keySubmitBtn').textContent = 'Lưu thay đổi';
            document.querySelectorAll('.key-scope-cb').forEach(function (cb) {
                cb.checked = scopes.indexOf(cb.value) !== -1;
            });
            modal.show();
        });
    });

    const logModalEl = document.getElementById('modalLogDetail');
    const logModal = logModalEl ? new bootstrap.Modal(logModalEl) : null;
    document.querySelectorAll('.btn-view-log').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!logModal) return;
            document.getElementById('lgTime').textContent = btn.dataset.time || '';
            document.getElementById('lgAgent').textContent = btn.dataset.agent || '';
            document.getElementById('lgAction').textContent = btn.dataset.action || '';
            document.getElementById('lgStatus').textContent = btn.dataset.status || '';
            document.getElementById('lgIp').textContent = btn.dataset.ip || '';
            document.getElementById('lgUa').textContent = btn.dataset.ua || '';
            document.getElementById('lgResp').textContent = btn.dataset.resp || '';
            let rawReq = btn.dataset.req || '{}';
            try {
                rawReq = JSON.stringify(JSON.parse(rawReq), null, 2);
            } catch (e) {}
            document.getElementById('lgReq').textContent = rawReq;
            logModal.show();
        });
    });

    const promptFill = document.getElementById('promptKeyFill');
    const promptBox = document.getElementById('agentMasterPrompt');
    if (promptFill && promptBox) {
        const template = promptBox.value;
        promptFill.addEventListener('input', function () {
            const k = promptFill.value.trim();
            promptBox.value = k ? template.split('<YOUR_API_KEY>').join(k) : template;
        });
    }
});
</script>

<?php require_once '../includes/footer.php'; ?>
