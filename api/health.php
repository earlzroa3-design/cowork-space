<?php
// GET /api/health.php  - checks that PHP can reach MySQL and that all tables exist
require __DIR__ . '/includes/bootstrap.php';
method('GET');
$pdo = db();
$counts = [];
foreach (['users', 'auth_sessions', 'rooms', 'bookings', 'reviews'] as $t) {
    $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
}
ok(['database' => cfg('db_name'), 'connected' => true, 'rows' => $counts, 'server_time' => now_dt()->format('c')], 'API and database are working');
