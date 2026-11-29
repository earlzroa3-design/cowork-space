<?php
// GET /api/stats.php  - numbers for the homepage "Stats" section
require __DIR__ . '/includes/bootstrap.php';
method('GET');
$pdo = db();
$rooms = (int)$pdo->query('SELECT COUNT(*) FROM rooms WHERE is_active = 1')->fetchColumn();
$bookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'CONFIRMED'")->fetchColumn();
$users = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$avg = $pdo->query('SELECT AVG(rating) FROM reviews WHERE status = \'visible\'')->fetchColumn();
ok([
    'rooms' => $rooms,
    'bookings' => $bookings,
    'members' => $users,
    'happy_clients_pct' => $avg === null ? 0 : (int)round(((float)$avg) / 5 * 100),
]);
