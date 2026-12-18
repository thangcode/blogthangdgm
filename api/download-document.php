<?php
/**
 * API: Tải tài liệu qua đường dẫn có chữ ký HMAC-SHA256 & thời hạn (gửi trong email nhận tài liệu).
 * Giải quyết triệt để việc Gmail chặn cứng (552-5.7.0) các file .zip chứa script (.bat, .ps1, .js...)
 * hoặc file dung lượng lớn vượt trần 10MB của SMTP, nhưng vẫn khóa không cho tải chùa nếu chưa nhận email.
 */
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/blog.php';

$postId = (int) ($_GET['post_id'] ?? 0);
$exp    = (int) ($_GET['exp'] ?? 0);
$sig    = strtolower(trim((string) ($_GET['sig'] ?? '')));

$deny = static function (int $httpCode, string $message): void {
    http_response_code($httpCode);
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo '<!doctype html><html lang="vi"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Tải tài liệu</title>'
        . '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#f8fafc;color:#1e293b;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:16px}'
        . '.box{max-width:460px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:28px;text-align:center;box-shadow:0 10px 25px rgba(15,23,42,.06)}'
        . 'h1{font-size:1.2rem;margin:0 0 10px;color:#0f172a}p{margin:0 0 18px;color:#475569;line-height:1.6}a{display:inline-block;background:#4f46e5;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:600}</style>'
        . '</head><body><div class="box"><h1>Không thể tải tài liệu</h1><p>'
        . htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
        . '</p><a href="' . htmlspecialchars((string) BASE_URL, ENT_QUOTES, 'UTF-8') . '">Về trang chủ</a></div></body></html>';
    exit;
};

if ($postId <= 0 || $exp <= 0 || !preg_match('/\A[a-f0-9]{64}\z/', $sig)) {
    $deny(400, 'Liên kết tải tài liệu không hợp lệ.');
}

if ($exp < time()) {
    $deny(410, 'Liên kết tải tài liệu này đã hết hạn (sau 7 ngày). Vui lòng quay lại bài viết và nhập lại email để nhận liên kết mới.');
}

$canPreview = function_exists('can_preview_unpublished_content') && can_preview_unpublished_content();
try {
    $sql = $canPreview
        ? "SELECT id, slug, document_path, document_name FROM posts WHERE id = ? AND deleted_at IS NULL LIMIT 1"
        : "SELECT id, slug, document_path, document_name FROM posts WHERE id = ? AND status = 1 AND deleted_at IS NULL LIMIT 1";
    $st = $pdo->prepare($sql);
    $st->execute([$postId]);
    $post = $st->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $post = null;
}

if (!$post || empty($post['document_path'])) {
    $deny(404, 'Tài liệu không còn tồn tại trên hệ thống.');
}

if (!blog_verify_document_download_sig($postId, (string) $post['document_path'], $exp, $sig)) {
    $deny(403, 'Chữ ký bảo mật không khớp hoặc tài liệu đã được cập nhật mới. Vui lòng yêu cầu lại tài liệu tại bài viết.');
}

$docDirReal = realpath(ROOT_PATH . 'assets/uploads/documents');
$fileReal   = realpath(ROOT_PATH . $post['document_path']);
$docDirPrefix = ($docDirReal !== false) ? rtrim($docDirReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';

if ($docDirReal === false || $fileReal === false || strpos($fileReal, $docDirPrefix) !== 0 || !is_file($fileReal)) {
    $deny(404, 'Hệ thống chưa tìm thấy tệp tài liệu trên máy chủ.');
}

$realExt = strtolower(pathinfo($fileReal, PATHINFO_EXTENSION));
$rawDocName = trim((string) ($post['document_name'] ?? ''));
if ($rawDocName === '') {
    $downloadName = basename($fileReal);
} else {
    $nameExt = strtolower(pathinfo($rawDocName, PATHINFO_EXTENSION));
    $downloadName = ($realExt !== '' && $nameExt !== $realExt) ? ($rawDocName . '.' . $realExt) : $rawDocName;
}
$downloadName = str_replace(["\r", "\n", '"', '\\', '/'], '_', $downloadName);
$asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $downloadName) ?: ('document.' . ($realExt ?: 'bin'));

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
$mime = $mimeMap[$realExt] ?? 'application/octet-stream';
$size = (int) filesize($fileReal);

while (ob_get_level() > 0) {
    @ob_end_clean();
}

header('Content-Description: File Transfer');
header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
header('Content-Length: ' . $size);
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

readfile($fileReal);
exit;
