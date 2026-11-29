<?php
// GET /api/admin/rooms.php   (admin only) -> every room (also inactive ones) with booking and rating numbers
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
require_admin($pdo);
$now = db_dt(now_dt());
$rows = q_all($pdo, "SELECT r.*,
   (SELECT COUNT(*) FROM bookings b WHERE b.room_id = r.id) AS bookings_total,
   (SELECT COUNT(*) FROM bookings b WHERE b.room_id = r.id AND b.status = 'CONFIRMED' AND b.end_time >= :n1) AS upcoming,
   (SELECT COUNT(*) FROM reviews v WHERE v.room_id = r.id AND v.status = 'visible') AS reviews_count,
   (SELECT AVG(v.rating) FROM reviews v WHERE v.room_id = r.id AND v.status = 'visible') AS avg_rating
   FROM rooms r ORDER BY r.id", [':n1' => $now]);
$out = [];
foreach ($rows as $r) {
    $room = room_row($r);
    $room['is_active'] = (int)$r['is_active'] === 1;
    $room['bookings_total'] = (int)$r['bookings_total'];
    $room['upcoming'] = (int)$r['upcoming'];
    $room['reviews_count'] = (int)$r['reviews_count'];
    $room['avg_rating'] = $r['avg_rating'] === null ? 0 : round((float)$r['avg_rating'], 1);
    $out[] = $room;
}
ok(['count' => count($out), 'rooms' => $out]);
