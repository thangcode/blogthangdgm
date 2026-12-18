<?php
/**
 * API: Nhận yêu cầu tài liệu -> gửi file đính kèm qua email (PHPMailer) + lưu lead.
 * Đọc file LOCAL theo post_id (không nhận đường dẫn từ client) -> chống path traversal.
 */
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/blog.php';
require_once '../includes/mailer.php';

header('Content-Type: application/json; charset=UTF-8');

function dr_json($ok, $msg)
{
    echo json_encode(['success' => $ok, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    dr_json(false, 'Phương thức không hợp lệ.');
}

// CSRF
$csrf = get_request_csrf_token();
if (!verify_csrf_token($csrf)) {
    http_response_code(419);
    dr_json(false, 'Phiên đã hết hạn, vui lòng tải lại trang.');
}

// Honeypot + thời gian tối thiểu (chống bot; không dùng field "website" để tránh Chrome Autofill điền nhầm)
if (trim((string) ($_POST['doc_hp_check'] ?? '')) !== '') {
    dr_json(true, 'Đã gửi! Vui lòng kiểm tra email của bạn.'); // im lặng với bot
}
$ts = (int) ($_POST['form_ts'] ?? 0);
if ($ts > 0 && (time() - $ts) < 2) {
    dr_json(false, 'Bạn thao tác quá nhanh, vui lòng thử lại.');
}

$post_id  = (int) ($_POST['post_id'] ?? 0);
$fullname = trim((string) ($_POST['fullname'] ?? ''));
$email    = trim((string) ($_POST['email'] ?? ''));

if ($post_id <= 0 || $fullname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    dr_json(false, 'Vui lòng nhập đầy đủ họ tên và email hợp lệ.');
}
if (mb_strlen($fullname, 'UTF-8') > 150) {
    $fullname = mb_substr($fullname, 0, 150, 'UTF-8');
}

$ip = get_trusted_client_ip();

// Thông tin theo dõi (giống lead WordPress cũ): trình duyệt, thiết bị, trang nguồn.
$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
$browser = function_exists('traffic_detect_browser') ? traffic_detect_browser($ua) : 'Other';
$deviceType = function_exists('traffic_detect_device_type') ? traffic_detect_device_type($ua) : 'unknown';
$osName = function_exists('traffic_detect_os') ? traffic_detect_os($ua) : 'Other';
$device = mb_substr($deviceType . ' / ' . $osName, 0, 60, 'UTF-8');
$rawSourceUrl = trim((string) ($_POST['source_url'] ?? ($_SERVER['HTTP_REFERER'] ?? '')));
if ($rawSourceUrl !== '' && !(function_exists('app_is_safe_href') ? app_is_safe_href($rawSourceUrl) : (bool) preg_match('#^(https?://|/(?!/))#i', $rawSourceUrl))) {
    $rawSourceUrl = '';
}
$sourceUrl = mb_substr($rawSourceUrl, 0, 255, 'UTF-8');

// Rate limit: tối đa 5 yêu cầu / IP / 10 phút
try {
    $rl = $pdo->prepare("SELECT COUNT(*) FROM document_requests WHERE ip_address = ? AND created_at > (NOW() - INTERVAL 10 MINUTE)");
    $rl->execute([$ip]);
    if ((int) $rl->fetchColumn() >= 5) {
        http_response_code(429);
        dr_json(false, 'Bạn đã gửi quá nhiều yêu cầu. Vui lòng thử lại sau ít phút.');
    }
} catch (Throwable $e) { /* bỏ qua nếu lỗi đếm */ }

// Lấy bài + tài liệu (đường dẫn từ DB, không từ client; cho phép Admin test ngay cả khi bài đang ở chế độ Xem trước bản nháp)
$canPreviewDoc = function_exists('can_preview_unpublished_content') && can_preview_unpublished_content();
try {
    $sqlPost = $canPreviewDoc
        ? "SELECT id, title, slug, thumbnail, document_path, document_name FROM posts WHERE id = ? AND deleted_at IS NULL LIMIT 1"
        : "SELECT id, title, slug, thumbnail, document_path, document_name FROM posts WHERE id = ? AND status = 1 AND deleted_at IS NULL LIMIT 1";
    $s = $pdo->prepare($sqlPost);
    $s->execute([$post_id]);
    $post = $s->fetch();
} catch (Throwable $e) {
    $post = null;
}
if (!$post || empty($post['document_path'])) {
    dr_json(false, 'Tài liệu không tồn tại hoặc đã bị gỡ.');
}

// Đường dẫn file local an toàn (phải nằm trong thư mục documents)
$docDirReal = realpath(ROOT_PATH . 'assets/uploads/documents');
$fileReal   = realpath(ROOT_PATH . $post['document_path']);
$docDirPrefix = ($docDirReal !== false) ? rtrim($docDirReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';
if ($docDirReal === false || $fileReal === false || strpos($fileReal, $docDirPrefix) !== 0 || !is_file($fileReal)) {
    // vẫn lưu lead thất bại để admin biết
    try {
        $pdo->prepare("INSERT INTO document_requests (post_id, fullname, email, file_name, ip_address, source_url, device, browser, status, error_note) VALUES (?,?,?,?,?,?,?,?, 'failed', 'file_missing')")
            ->execute([$post_id, $fullname, $email, (string) $post['document_name'], $ip, $sourceUrl, $device, $browser]);
    } catch (Throwable $e) {}
    dr_json(false, 'Hệ thống chưa tìm thấy file tài liệu. Vui lòng liên hệ quản trị viên.');
}

$realExt = strtolower(pathinfo($fileReal, PATHINFO_EXTENSION));
$rawDocName = trim((string) ($post['document_name'] ?? ''));
if ($rawDocName === '') {
    $docName = basename($fileReal);
} else {
    $nameExt = strtolower(pathinfo($rawDocName, PATHINFO_EXTENSION));
    $docName = ($realExt !== '' && $nameExt !== $realExt) ? ($rawDocName . '.' . $realExt) : $rawDocName;
}
$mimeMap = [
    'pdf'  => 'application/pdf',
    'doc'  => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls'  => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'ppt'  => 'application/vnd.ms-powerpoint',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'zip'  => 'application/zip',
];
$docMime = $mimeMap[$realExt] ?? '';
$siteName = get_setting('site_name', 'Thắng Digital Marketing');
$postUrlAbs = rtrim((string) BASE_URL, '/') . '/' . ltrim((string) $post['slug'], '/') . '/';
$downloadUrl = blog_document_download_url((int) $post['id'], (string) $post['document_path'], 7 * 86400);
$canAttachDirectly = blog_should_attach_document_to_email($fileReal, $realExt);

// Ảnh đại diện bài viết (nếu có) — chuyển sang URL tuyệt đối để hiển thị trong Gmail / Outlook
$thumbUrl = '';
$rawThumb = trim((string) ($post['thumbnail'] ?? ''));
if ($rawThumb !== '') {
    if (preg_match('#^https?://#i', $rawThumb)) {
        $thumbUrl = $rawThumb;
    } elseif (strpos($rawThumb, '//') === 0) {
        $thumbUrl = 'https:' . $rawThumb;
    } else {
        $thumbUrl = rtrim((string) BASE_URL, '/') . '/' . ltrim($rawThumb, '/');
    }
    $thumbUrl = str_replace(' ', '%20', $thumbUrl);
    if (!preg_match('#^https?://#i', $thumbUrl)) {
        $thumbUrl = '';
    }
}

$fileSizeBytes = (int) @filesize($fileReal);
if ($fileSizeBytes >= 1048576) {
    $fileSizeLabel = number_format($fileSizeBytes / 1048576, 2, ',', '.') . ' MB';
} elseif ($fileSizeBytes >= 1024) {
    $fileSizeLabel = number_format($fileSizeBytes / 1024, 1, ',', '.') . ' KB';
} else {
    $fileSizeLabel = $fileSizeBytes . ' B';
}
$extBadge = strtoupper($realExt !== '' ? $realExt : 'FILE');

$deliveryHtmlNote = $canAttachDirectly
    ? 'Tài liệu bạn yêu cầu đã được <strong>đính kèm trực tiếp</strong> trong email này. Bạn cũng có thể tải nhanh qua nút bảo mật bên dưới:'
    : 'Để tránh hộp thư chặn tệp nén chứa mã lệnh hoặc tệp dung lượng lớn, hệ thống đã tạo sẵn <strong>liên kết tải bảo mật riêng</strong> dành cho bạn:';

$thumbBlockHtml = '';
if ($thumbUrl !== '') {
    $thumbBlockHtml = '<tr><td style="padding:24px 28px 4px;">'
        . '<a href="' . mail_h($postUrlAbs) . '" target="_blank" style="display:block;text-decoration:none;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;">'
        . '<img src="' . mail_h($thumbUrl) . '" alt="' . mail_h($post['title']) . '" width="544" style="display:block;width:100%;max-width:544px;height:auto;border:0;outline:none;">'
        . '</a>'
        . '</td></tr>';
}

$subject = 'Tài liệu: ' . $post['title'];
$preheader = 'Tài liệu "' . $docName . '" từ ' . $siteName . ' đã sẵn sàng để bạn tải về.';

$html = '<!doctype html><html lang="vi"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>'
    . '<body style="margin:0;padding:0;background-color:#eef2f6;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">'
    . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">' . mail_h($preheader) . '</div>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#eef2f6;"><tr><td align="center" style="padding:28px 12px;">'
    . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background-color:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #dbe3ee;box-shadow:0 10px 28px rgba(15,23,42,0.07);">'

    // Header Banner
    . '<tr><td style="background-color:#4f46e5;background-image:linear-gradient(135deg,#3730a3 0%,#4f46e5 52%,#7c3aed 100%);padding:26px 28px;color:#ffffff;">'
    . '<div style="display:inline-block;background-color:rgba(255,255,255,0.16);border:1px solid rgba(255,255,255,0.28);border-radius:999px;padding:5px 13px;font-size:12px;line-height:1.5;font-weight:700;letter-spacing:0.4px;color:#eef2ff;">Tài liệu miễn phí &bull; ' . mail_h($siteName) . '</div>'
    . '<h1 style="margin:12px 0 4px;font-size:22px;line-height:1.35;font-weight:800;color:#ffffff;">Tài liệu của bạn đã sẵn sàng!</h1>'
    . '<p style="margin:0;font-size:13.5px;color:#e0e7ff;opacity:0.95;">Cảm ơn bạn đã theo dõi và đăng ký nhận tài liệu tại bài viết.</p>'
    . '</td></tr>'

    // Post Thumbnail (nếu bài viết có ảnh đại diện)
    . $thumbBlockHtml

    // Main Content + Download Card
    . '<tr><td style="padding:22px 28px 10px;color:#1e293b;font-size:15px;line-height:1.65;">'
    . '<p style="margin:0 0 12px;">Xin chào <strong style="color:#0f172a;">' . mail_h($fullname) . '</strong>,</p>'
    . '<p style="margin:0 0 18px;color:#334155;">' . $deliveryHtmlNote . '</p>'

    // Document Card
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;margin:0 0 20px;">'
    . '<tr><td style="padding:18px 20px;">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
    . '<td width="46" valign="top" style="padding-right:12px;">'
    . '<div style="width:44px;height:44px;line-height:44px;text-align:center;border-radius:10px;background-color:#eef2ff;border:1px solid #c7d2fe;color:#4338ca;font-size:12px;font-weight:800;">' . mail_h($extBadge) . '</div>'
    . '</td>'
    . '<td valign="middle">'
    . '<div style="font-size:15px;font-weight:700;color:#0f172a;word-break:break-word;line-height:1.4;">' . mail_h($docName) . '</div>'
    . '<div style="font-size:12.5px;color:#64748b;margin-top:3px;">Dung lượng: ' . mail_h($fileSizeLabel) . ' &bull; Hiệu lực liên kết: 7 ngày</div>'
    . '</td>'
    . '</tr></table>'
    . '<div style="margin-top:16px;">'
    . '<a href="' . mail_h($downloadUrl) . '" target="_blank" style="display:inline-block;background-color:#4f46e5;background-image:linear-gradient(135deg,#4f46e5,#6366f1);color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:10px;font-size:14.5px;font-weight:700;box-shadow:0 4px 12px rgba(79,70,229,0.25);">&#11015;&#65039; Tải xuống tài liệu ngay</a>'
    . '</div>'
    . '</td></tr></table>'

    // Related Article Box
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border-left:4px solid #6366f1;background:#f5f7ff;border-radius:0 10px 10px 0;margin:0 0 18px;">'
    . '<tr><td style="padding:12px 16px;font-size:13.5px;line-height:1.55;color:#334155;">'
    . '<div style="font-size:12px;line-height:1.5;font-weight:700;color:#4f46e5;margin-bottom:3px;">Bài viết hướng dẫn chi tiết</div>'
    . '<a href="' . mail_h($postUrlAbs) . '" target="_blank" style="color:#1e293b;font-weight:700;text-decoration:none;">' . mail_h($post['title']) . ' &rarr;</a>'
    . '</td></tr></table>'
    . '</td></tr>'

    // Ecosystem Links Section
    . '<tr><td style="padding:4px 28px 24px;">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;">'
    . '<tr><td style="padding:16px 18px;">'
    . '<div style="font-size:13px;line-height:1.5;font-weight:800;color:#334155;margin-bottom:10px;">Hệ sinh thái &amp; Kho công cụ ' . mail_h($siteName) . '</div>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13.5px;line-height:1.9;color:#334155;">'
    . '<tr><td style="padding:2px 0;">&#127760; <strong>Trang chủ:</strong> <a href="https://www.thang-dgm.com/" target="_blank" style="color:#4f46e5;text-decoration:none;font-weight:600;">www.thang-dgm.com</a></td></tr>'
    . '<tr><td style="padding:2px 0;">&#128717;&#65039; <strong>Store:</strong> <a href="https://store.thang-dgm.com/" target="_blank" style="color:#4f46e5;text-decoration:none;font-weight:600;">store.thang-dgm.com</a></td></tr>'
    . '<tr><td style="padding:2px 0;">&#129302; <strong>Ministore:</strong> <a href="https://t.me/downloadtools_thangdgm_bot" target="_blank" style="color:#4f46e5;text-decoration:none;font-weight:600;">@downloadtools_thangdgm_bot</a></td></tr>'
    . '</table>'
    . '</td></tr></table>'
    . '</td></tr>'

    // Footer
    . '<tr><td style="padding:16px 28px;background-color:#f8fafc;border-top:1px solid #e2e8f0;text-align:center;color:#64748b;font-size:12px;line-height:1.6;">'
    . 'Trân trọng, <strong style="color:#334155;">' . mail_h($siteName) . '</strong><br>'
    . 'Email tự động gửi theo yêu cầu nhận tài liệu tại <a href="https://www.thang-dgm.com/" style="color:#4f46e5;text-decoration:none;">www.thang-dgm.com</a>.'
    . '</td></tr>'

    . '</table></td></tr></table></body></html>';

$text = "Xin chào $fullname,\n\n"
    . "Tài liệu của bạn đã sẵn sàng: $docName ($fileSizeLabel)\n"
    . "Tải xuống tại (hiệu lực 7 ngày): $downloadUrl\n"
    . "Bài viết hướng dẫn: $postUrlAbs\n\n"
    . "Hệ sinh thái $siteName:\n"
    . "- Trang chủ: www.thang-dgm.com (https://www.thang-dgm.com/)\n"
    . "- Store: store.thang-dgm.com (https://store.thang-dgm.com/)\n"
    . "- Ministore: @downloadtools_thangdgm_bot (https://t.me/downloadtools_thangdgm_bot)\n";

$status = 'failed';
$errNote = null;
$mailOpts = [
    'no_admin_cc'    => true,
    'align_reply_to' => true,
];
if ($canAttachDirectly) {
    $mailOpts['attachments'] = [['path' => $fileReal, 'name' => $docName, 'mime' => $docMime]];
}
$result = send_smtp_email($subject, $html, $text, $email, $fullname, $mailOpts);
if (!empty($result['success'])) {
    $status = 'sent';
} else {
    $errNote = mb_substr((string) ($result['message'] ?? 'send_failed'), 0, 250, 'UTF-8');
}

// Lưu lead
try {
    $pdo->prepare("INSERT INTO document_requests (post_id, fullname, email, file_name, ip_address, source_url, device, browser, status, error_note) VALUES (?,?,?,?,?,?,?,?,?,?)")
        ->execute([$post_id, $fullname, $email, $docName, $ip, $sourceUrl, $device, $browser, $status, $errNote]);
} catch (Throwable $e) {}

if ($status === 'sent') {
    dr_json(true, 'Đã gửi! Vui lòng kiểm tra hộp thư (cả mục Spam) của bạn.');
}
dr_json(false, 'Hiện chưa gửi được email. Chúng tôi đã ghi nhận và sẽ gửi lại sớm.');
