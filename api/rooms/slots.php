<?php
// GET /api/rooms/slots.php?room_id=1&date=2026-11-20      (login optional)
// Hour-by-hour availability of one room on one day, plus the exact booked time ranges.
// If you send your token, your own bookings are marked "mine". Other people are never named.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/policy.php';
method('GET');
$pdo = db();
release_expired($pdo);   // UPGRADE 2

$roomId = (int)($_GET['room_id'] ?? 0);
$date = (string)($_GET['date'] ?? '');
if ($roomId < 1) { err(422, 'INVALID_ROOM', 'Choose a room.'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { err(422, 'INVALID_TIME', 'Enter a valid date (YYYY-MM-DD).'); }
$dayStart = parse_dt($date . ' 00:00:00');
if (!$dayStart) { err(422, 'INVALID_TIME', 'Enter a valid date (YYYY-MM-DD).'); }
$dayEnd = (clone $dayStart)->modify('+1 day');
if (!q_one($pdo, 'SELECT id FROM rooms WHERE id = :id AND is_active = 1', [':id' => $roomId])) { err(404, 'ROOM_NOT_FOUND', 'Room not found.'); }

$me = current_user($pdo, false);
$rows = q_all($pdo, "SELECT start_time, end_time, user_id FROM bookings
                     WHERE room_id = :r AND status = 'CONFIRMED' AND start_time < :de AND end_time > :ds
                     ORDER BY start_time", [':r' => $roomId, ':de' => db_dt($dayEnd), ':ds' => db_dt($dayStart)]);
$busy = [];
foreach ($rows as $r) {
    $busy[] = ['start' => $r['start_time'], 'end' => $r['end_time'], 'mine' => ($me && (int)$r['user_id'] === (int)$me['id'])];
}

$now = now_dt();
$slots = [];
for ($h = 7; $h <= 21; $h++) {
    $s = parse_dt(sprintf('%s %02d:00:00', $date, $h));
    $e = (clone $s)->modify('+1 hour');
    $state = 'free'; $mine = false;
    foreach ($busy as $b) {
        if ($b['start'] < db_dt($e) && $b['end'] > db_dt($s)) { $state = 'booked'; $mine = $mine || $b['mine']; }
    }
    if ($state === 'free' && $s < $now) { $state = 'past'; }
    $slots[] = ['time' => sprintf('%02d:00', $h), 'state' => $state, 'mine' => $mine];
}
ok(['room_id' => $roomId, 'date' => $date, 'busy' => $busy, 'slots' => $slots, 'server_time' => db_dt($now)]);
