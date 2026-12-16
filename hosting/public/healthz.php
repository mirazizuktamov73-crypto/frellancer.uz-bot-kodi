<?php
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$capabilities = [
    'php_82_or_newer' => version_compare(PHP_VERSION, '8.2.0','>='),
    'curl' => extension_loaded('curl'),
    'pdo_sqlite' => extension_loaded('pdo_sqlite'),
    'zip' => extension_loaded('zip'),
];
$ok = !in_array(false,$capabilities,true);
http_response_code($ok ? 200 : 503);
echo json_encode(['ok'=>$ok,'checks'=>$capabilities]);
