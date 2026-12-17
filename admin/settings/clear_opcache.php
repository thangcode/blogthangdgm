<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

require_admin_login();

header('Content-Type: text/plain; charset=UTF-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo "Method Not Allowed\n";
    exit;
}

require_valid_csrf_token();

if (function_exists('opcache_reset')) {
    opcache_reset();
    echo "OPCache cleared successfully\n";
} else {
    echo "OPCache is not enabled\n";
}
