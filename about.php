<?php
// Older .htaccess files still rewrite /gioi-thieu/ to this entry point.
$_GET['path'] = 'gioi-thieu';
require __DIR__ . '/router.php';
