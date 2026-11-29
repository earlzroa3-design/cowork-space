<?php
// GET /api/bookings/manage.php   (login required)
// Everything the "My schedule" page needs: bookings with what you can do now (check in, reschedule, cancel, calendar) + your waitlist.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('GET');
$pdo = db();
$user = current_user($pdo);
release_expired($pdo);
$now = now_dt(); $nowDb = db_dt($now);
$grace = setting($pdo, 'grace_minutes'); $early = setting($pdo, 'checkin_early_minutes');

$rows = q_all($pdo, 'SELECT b.booking_ref, b.status, b.start_time, b.end_time, b.hours, b.guests, b.total_price, b.checked_in_at, b.series_id,
                            r.id AS room_id, r.name AS room_name, r.type AS room_type, r.floor AS room_floor, c.event_uid,
                            (SELECT COUNT(*) FROM booking_guests g WHERE g.booking_id = b.id) AS guest_invites
                     FROM bookings b JOIN rooms r ON r.id = b.room_id LEFT JOIN calendar_events c ON c.booking_id = b.id
                     WHERE b.user_id = :u ORDER BY b.start_time DESC', [':u' => $user['id']], 100, 0);
$list = [];
foreach ($rows as $b) {
    $conf = ($b['status'] === 'CONFIRMED');
    $future = $b['start_time'] > $nowDb;
    $start = parse_dt($b['start_time']);
    $opens = db_dt((clone $start)->modify("-$early minutes"));
    $closes = db_dt((clone $start)->modify("+$grace minutes"));
    $b['display_status'] = eff_status($b, $nowDb);
    $b['hours'] = (int)$b['hours']; $b['guests'] = (int)$b['guests']; $b['total_price'] = (float)$b['total_price'];
    $b['room_id'] = (int)$b['room_id']; $b['guest_invites'] = (int)$b['guest_invites'];
    $b['can_cancel'] = $conf && $future;
    $b['can_reschedule'] = $conf && $future;
    $b['can_check_in'] = $conf && !$b['checked_in_at'] && $nowDb >= $opens && $nowDb <= $closes && $b['end_time'] > $nowDb;
    $b['check_in_opens'] = $opens; $b['check_in_closes'] = $closes;
    $list[] = $b;
}
$wl = q_all($pdo, "SELECT w.id, w.status, w.start_time, w.end_time, w.guests, w.room_id, r.name AS room_name
                   FROM waitlist_entries w JOIN rooms r ON r.id = w.room_id
                   WHERE w.user_id = :u AND w.status IN ('WAITING','NOTIFIED') AND w.end_time > :n ORDER BY w.start_time", [':u' => $user['id'], ':n' => $nowDb]);
ok(['bookings' => $list, 'waitlist' => $wl, 'policy' => ['grace_minutes' => $grace, 'checkin_early_minutes' => $early],
    'account' => account_info($pdo, (int)$user['id']), 'server_time' => $nowDb]);
