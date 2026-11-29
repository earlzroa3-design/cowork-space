<?php
// GET /api/bookings/history.php   (login required)
// Like mine.php, but for the bigger "My Bookings" page: shows COMPLETED / NO_SHOW, review info and room details.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
$user = current_user($pdo);
$now = db_dt(now_dt());
$rows = q_all($pdo, 'SELECT b.booking_ref, b.status, b.start_time, b.end_time, b.hours, b.guests, b.total_price, b.notes,
                            b.contact_name, b.contact_email, b.created_at,
                            r.id AS room_id, r.name AS room_name, r.type AS room_type, r.seats AS room_seats,
                            r.image AS room_image, r.gradient AS room_gradient,
                            rv.id AS review_id, rv.status AS review_status, rv.rating AS review_rating
                     FROM bookings b JOIN rooms r ON r.id = b.room_id
                     LEFT JOIN reviews rv ON rv.booking_id = b.id
                     WHERE b.user_id = :u ORDER BY b.start_time DESC', [':u' => (int)$user['id']], 200, 0);
$out = [];
foreach ($rows as $b) {
    $eff = eff_status($b, $now);
    $b['stored_status'] = $b['status'];
    $b['status'] = $eff;
    $b['hours'] = (int)$b['hours'];
    $b['guests'] = (int)$b['guests'];
    $b['total_price'] = (float)$b['total_price'];
    $b['room_id'] = (int)$b['room_id'];
    $b['room_seats'] = (int)$b['room_seats'];
    $b['can_cancel'] = ($eff === 'CONFIRMED' && $b['start_time'] > $now);
    $b['reviewed'] = $b['review_id'] !== null;
    $b['can_review'] = ($eff === 'COMPLETED' && $b['review_id'] === null);
    $b['review_rating'] = $b['review_rating'] === null ? null : (int)$b['review_rating'];
    unset($b['review_id']);
    $out[] = $b;
}
ok(['count' => count($out), 'bookings' => $out, 'account' => account_info($pdo, (int)$user['id'])]);
