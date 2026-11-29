<?php
ini_set('display_errors', '0');          // keep PHP warnings out of the JSON responses
error_reporting(E_ALL);
$__c = require __DIR__ . '/../../config.php';
date_default_timezone_set($__c['timezone']);
require_once __DIR__ . '/helpers.php';

set_exception_handler(function ($e) {
    err(500, 'SERVER_ERROR', 'Server error: ' . $e->getMessage());
});

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $c = require __DIR__ . '/../../config.php';
        $pdo = new PDO(
            "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4",
            $c['db_user'], $c['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES => false]
        );
    }
    return $pdo;
}
cors();
