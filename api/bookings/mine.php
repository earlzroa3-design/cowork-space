<?php
// GET /api/bookings/mine.php   (login required)
require __DIR__ . '/../includes/bootstrap.php';
method('GET');
$pdo = db();
$user = current_user($pdo);
$st = $pdo->prepare('SELECT b.booking_ref, b.status, b.start_time, b.end_time, b.hours, b.guests, b.total_price, b.notes,
                            r.id AS room_id, r.name AS room_name, r.image AS room_image, r.gradient AS room_gradient
                     FROM bookings b JOIN rooms r ON r.id = b.room_id
                     WHERE b.user_id = :u ORDER BY b.start_time DESC LIMIT 100');
$st->execute([':u' => $user['id']]);
$now = db_dt(now_dt());
$rows = [];
foreach ($st->fetchAll() as $b) {
    $b['hours'] = (int)$b['hours'];
    $b['guests'] = (int)$b['guests'];
    $b['total_price'] = (float)$b['total_price'];
    $b['room_id'] = (int)$b['room_id'];
    $b['can_cancel'] = ($b['status'] === 'CONFIRMED' && $b['start_time'] > $now);
    $rows[] = $b;
}
ok(['count' => count($rows), 'bookings' => $rows]);
