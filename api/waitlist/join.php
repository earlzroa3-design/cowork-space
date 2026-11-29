<?php
// POST /api/waitlist/join.php   {"room_id":6,"date":"2026-11-23","time":"10:00","hours":2,"guests":4}   (login required)
// Join the waiting list for a slot that is currently taken. When it is freed (cancel / release / reschedule) you are NOTIFIED
// (see bookings/manage.php) and can book it. The first person in line is notified first.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$user = current_user($pdo);
block_if_suspended($pdo, $user);
release_expired($pdo);
$b = body();
$roomId = (int)($b['room_id'] ?? 0); $date = (string)($b['date'] ?? ''); $time = (string)($b['time'] ?? '');
$hours = (int)($b['hours'] ?? 0); $guests = max(1, (int)($b['guests'] ?? 1));
if ($roomId < 1) { err(422, 'INVALID_ROOM', 'Choose a room.'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) { err(422, 'INVALID_TIME', 'Enter a valid date (YYYY-MM-DD) and start time (HH:MM).'); }
if ($hours < 1 || $hours > 12) { err(422, 'INVALID_HOURS', 'Duration must be between 1 and 12 hours.'); }
$start = parse_dt("$date $time:00");
if (!$start || $start < now_dt()) { err(422, 'PAST_TIME', 'Choose a start time in the future.'); }
$end = (clone $start)->modify("+$hours hours");
$room = q_one($pdo, 'SELECT * FROM rooms WHERE id = :id AND is_active = 1', [':id' => $roomId]);
if (!$room) { err(404, 'ROOM_NOT_FOUND', 'Room not found.'); }
if ($guests > (int)$room['seats']) { err(422, 'TOO_MANY_GUESTS', 'This room seats up to ' . (int)$room['seats'] . ' people.'); }
$busy = (int)q_val($pdo, "SELECT COUNT(*) FROM bookings WHERE room_id = :r AND status = 'CONFIRMED' AND start_time < :e AND end_time > :s",
                   [':r' => $roomId, ':e' => db_dt($end), ':s' => db_dt($start)]);
if ($busy === 0) { err(409, 'SLOT_FREE', 'This slot is free right now. You can book it instead of waiting.'); }
$dup = q_val($pdo, "SELECT id FROM waitlist_entries WHERE user_id = :u AND room_id = :r AND status IN ('WAITING','NOTIFIED') AND start_time < :e AND end_time > :s",
             [':u' => $user['id'], ':r' => $roomId, ':e' => db_dt($end), ':s' => db_dt($start)]);
if ($dup) { err(409, 'ALREADY_WAITING', 'You are already on the waiting list for this time.'); }
$pdo->prepare('INSERT INTO waitlist_entries (user_id, room_id, start_time, end_time, guests) VALUES (:u, :r, :s, :e, :g)')
    ->execute([':u' => $user['id'], ':r' => $roomId, ':s' => db_dt($start), ':e' => db_dt($end), ':g' => $guests]);
$id = (int)$pdo->lastInsertId();
$pos = (int)q_val($pdo, "SELECT COUNT(*) FROM waitlist_entries WHERE room_id = :r AND status = 'WAITING' AND start_time < :e AND end_time > :s AND id <= :id",
                  [':r' => $roomId, ':e' => db_dt($end), ':s' => db_dt($start), ':id' => $id]);
audit($pdo, (int)$user['id'], 'waitlist.joined', 'waitlist', (string)$id, ['room_id' => $roomId, 'start' => db_dt($start)]);
ok(['waitlist_id' => $id, 'position' => $pos], 'You are on the waiting list (position ' . $pos . ')', 201);
