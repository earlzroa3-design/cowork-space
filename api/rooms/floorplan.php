<?php
// GET /api/rooms/floorplan.php?date=2026-11-23&time=10:00&hours=2&guests=1&floor=1F      (login optional)
// Interactive floor plan data: every active space with its floor, position (percent of the plan) and state for the chosen window:
// free | booked | toosmall (seats < guests) | blackout.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('GET');
$pdo = db();
release_expired($pdo);
$hours = (int)($_GET['hours'] ?? 2); if ($hours < 1 || $hours > 12) { $hours = 2; }
$guests = max(1, (int)($_GET['guests'] ?? 1));
$date = (string)($_GET['date'] ?? ''); $time = (string)($_GET['time'] ?? '');
if ($date !== '' && $time !== '') {
    $start = parse_dt("$date $time:00");
    if (!$start) { err(422, 'INVALID_TIME', 'Enter a valid date and start time.'); }
} else { $start = now_dt(); }
$end = (clone $start)->modify("+$hours hours");
$me = current_user($pdo, false);

$rooms = q_all($pdo, 'SELECT r.*, (SELECT COUNT(*) FROM bookings b WHERE b.room_id = r.id AND b.status = \'CONFIRMED\' AND b.start_time < :e AND b.end_time > :s) AS conflicts
                      FROM rooms r WHERE r.is_active = 1 ORDER BY r.floor, r.id', [':e' => db_dt($end), ':s' => db_dt($start)]);
$floors = []; $spaces = [];
foreach ($rooms as $r) {
    $fl = $r['floor'] ?: '1F';
    if (!in_array($fl, $floors, true)) { $floors[] = $fl; }
    $state = 'free';
    if ((int)$r['conflicts'] > 0) { $state = 'booked'; }
    elseif ($guests > (int)$r['seats']) { $state = 'toosmall'; }
    elseif (blackout_reason($pdo, (int)$r['id'], $start, $end) !== null) { $state = 'blackout'; }
    $row = room_row($r);
    $row['floor'] = $fl; $row['state'] = $state;
    $row['x'] = $r['pos_x'] !== null ? (int)$r['pos_x'] : null; $row['y'] = $r['pos_y'] !== null ? (int)$r['pos_y'] : null;
    $row['w'] = $r['pos_w'] !== null ? (int)$r['pos_w'] : 10; $row['h'] = $r['pos_h'] !== null ? (int)$r['pos_h'] : 10;
    $spaces[] = $row;
}
sort($floors);
ok(['window' => ['start' => db_dt($start), 'end' => db_dt($end), 'hours' => $hours], 'floors' => $floors, 'spaces' => $spaces]);
