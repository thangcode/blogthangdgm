<?php
session_start();

header('Content-Type: application/json; charset=UTF-8');

require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/mailer.php';

if (!is_admin_logged_in()) {
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized'
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode([
        'success' => false,
        'message' => 'Invalid request method'
    ]);
    exit;
}

require_valid_csrf_token(true);

$customTo = trim((string) ($_POST['test_to'] ?? ''));
if ($customTo !== '' && !filter_var($customTo, FILTER_VALIDATE_EMAIL)) {
    echo json_encode([
        'success' => false,
        'message' => 'Địa chỉ email nhận thử không hợp lệ.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
$withAttachment = !empty($_POST['with_attachment']);

$toEmail = trim((string)get_setting('smtp_to_email', get_setting('contact_email', '')));
$toEmail2 = trim((string)get_setting('smtp_to_email_2', ''));
$toEmail3 = trim((string)get_setting('smtp_to_email_3', ''));
$siteName = trim((string)get_setting('site_name', 'ShopSieuSale'));
$host = trim((string)get_setting('smtp_host', ''));
$port = trim((string)get_setting('smtp_port', ''));
$secure = trim((string)get_setting('smtp_secure', 'tls'));

// Danh sách email nhận (nếu có nhập email test riêng thì chỉ gửi đúng địa chỉ đó như form nhận tài liệu)
$allRecipients = ($customTo !== '') ? [$customTo] : array_filter([$toEmail, $toEmail2, $toEmail3], fn($e) => $e !== '');
$targetDisplay = implode(', ', $allRecipients);

$mailOptions = ['debug' => false];
$tmpPdf = '';
if ($withAttachment) {
    $tmpPdf = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smtp_test_doc_' . bin2hex(random_bytes(4)) . '.pdf';
    $minimalPdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 144]/Contents 4 0 R>>endobj\n4 0 obj<</Length 44>>stream\nBT /F1 12 Tf 24 100 Td (SMTP Test PDF) Tj ET\nendstream\nendobj\nxref\n0 5\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \n0000000178 00000 n \ntrailer<</Size 5/Root 1 0 R>>\nstartxref\n271\n%%EOF\n";
    @file_put_contents($tmpPdf, $minimalPdf);
    $mailOptions['attachments'] = [['path' => $tmpPdf, 'name' => 'tai-lieu-kiem-tra-smtp.pdf', 'mime' => 'application/pdf']];
    $mailOptions['no_admin_cc'] = true;
    $mailOptions['align_reply_to'] = true;
}

$result = send_smtp_email(
    '[' . $siteName . '] SMTP test' . ($withAttachment ? ' (Kèm file tài liệu PDF)' : ''),
    '<p>Email kiểm tra SMTP từ trang quản trị' . ($withAttachment ? ' (mô phỏng luồng gửi tài liệu đính kèm PDF).' : '.') . '</p><p>Time: <strong>' . date('Y-m-d H:i:s') . '</strong></p>',
    'Email test SMTP from admin settings. Time: ' . date('Y-m-d H:i:s'),
    $customTo,
    $customTo !== '' ? 'Người nhận thử' : '',
    $mailOptions
);
if ($tmpPdf !== '' && is_file($tmpPdf)) {
    @unlink($tmpPdf);
}

if ($result['success']) {
    echo json_encode([
        'success' => true,
        'message' => 'Gửi email test thành công.',
        'target' => $targetDisplay,
        'smtp' => $host . ':' . $port . ' (' . $secure . ')',
        'site' => $siteName
    ]);
    exit;
}

error_log('SMTP test failed (' . $host . ':' . $port . '): ' . ($result['message'] ?? 'unknown'));
$rawDetail = mb_substr(trim((string) ($result['message'] ?? '')), 0, 220, 'UTF-8');
echo json_encode([
    'success' => false,
    'message' => 'Gửi email test thất bại. Vui lòng kiểm tra lại cấu hình SMTP Host, Port, tài khoản hoặc mật khẩu ứng dụng.',
    'debug'   => $rawDetail,
    'target' => $targetDisplay,
    'smtp' => $host . ':' . $port . ' (' . $secure . ')'
], JSON_UNESCAPED_UNICODE);
