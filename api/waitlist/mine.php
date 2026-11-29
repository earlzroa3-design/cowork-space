<?php
// GET /api/waitlist/mine.php   (login required)
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('GET');
$pdo = db();
$user = current_user($pdo);
$rows = q_all($pdo, "SELECT w.id, w.status, w.start_time, w.end_time, w.guests, w.room_id, w.notified_at, r.name AS room_name
                     FROM waitlist_entries w JOIN rooms r ON r.id = w.room_id WHERE w.user_id = :u ORDER BY w.created_at DESC", [':u' => $user['id']], 50, 0);
ok(['count' => count($rows), 'entries' => $rows]);
