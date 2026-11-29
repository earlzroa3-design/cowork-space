<?php
// GET /api/rooms/list.php?type=All|Boardroom|Training|Huddle&guests=4&date=2026-11-20&time=09:00&hours=2
// Returns every matching room with availability for the chosen window (default: now, for 2 hours).
require __DIR__ . '/../includes/bootstrap.php';
method('GET');
$pdo = db();
require_once __DIR__ . '/../includes/policy.php';   // UPGRADE 2
release_expired($pdo);

$type = (string)($_GET['type'] ?? 'All');
if ($type !== 'All' && !in_array($type, ['Boardroom', 'Training', 'Huddle', 'Desk'], true)) { err(422, 'INVALID_TYPE', 'Unknown room type.'); }
$guests = max(0, (int)($_GET['guests'] ?? 0));
$hours = (int)($_GET['hours'] ?? 2);
if ($hours < 1 || $hours > 8) { $hours = 2; }

$date = (string)($_GET['date'] ?? '');
$time = (string)($_GET['time'] ?? '');
if ($date !== '' && $time !== '') {
    $start = parse_dt($date . ' ' . $time . ':00');
    if (!$start) { err(422, 'INVALID_TIME', 'Enter a valid date and start time.'); }
} else {
    $start = now_dt();
}
$end = (clone $start)->modify("+$hours hours");

$sql = "SELECT r.*,
   (SELECT COUNT(*) FROM bookings b WHERE b.room_id = r.id AND b.status = 'CONFIRMED'
        AND b.start_time < :e1 AND b.end_time > :s1) AS conflicts,
   (SELECT MAX(b.end_time) FROM bookings b WHERE b.room_id = r.id AND b.status = 'CONFIRMED'
        AND b.start_time < :e2 AND b.end_time > :s2) AS busy_until
   FROM rooms r WHERE r.is_active = 1";
$par = [':e1' => db_dt($end), ':s1' => db_dt($start), ':e2' => db_dt($end), ':s2' => db_dt($start)];
if ($type !== 'All') { $sql .= ' AND r.type = :type'; $par[':type'] = $type; }
else { $sql .= " AND r.type <> 'Desk'"; }   // hot desks have their own floor-plan page (book.html)
if ($guests > 0)     { $sql .= ' AND r.seats >= :g';  $par[':g'] = $guests; }
$sql .= ' ORDER BY r.id';
$st = $pdo->prepare($sql);
$st->execute($par);

$rooms = [];
foreach ($st->fetchAll() as $r) {
    $row = room_row($r);
    $row['available'] = ((int)$r['conflicts'] === 0);
    $row['busy_until'] = $row['available'] ? null : $r['busy_until'];
    $rooms[] = $row;
}
ok(['window' => ['start' => db_dt($start), 'end' => db_dt($end), 'hours' => $hours], 'count' => count($rooms), 'rooms' => $rooms]);
