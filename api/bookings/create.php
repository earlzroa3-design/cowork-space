<?php
// POST /api/bookings/create.php   (login required)
// {"room_id":1,"date":"2026-11-20","time":"09:00","hours":2,"guests":4,"notes":"optional","name":"optional","email":"optional"}
// UPGRADE 2: all rules now live in includes/policy.php (make_booking): advance window, duration limit per space type,
// blackout dates, automatic no-show restriction, atomic hold, calendar event, audit log, alternatives on conflict.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$user = current_user($pdo);
block_if_suspended($pdo, $user);
release_expired($pdo);
$b = body();

$roomId = (int)($b['room_id'] ?? 0);
$date   = (string)($b['date'] ?? '');
$time   = (string)($b['time'] ?? '');
$hours  = (int)($b['hours'] ?? 0);
$guests = max(1, (int)($b['guests'] ?? 1));
$notes  = substr(trim((string)($b['notes'] ?? '')), 0, 500);
$name   = trim((string)($b['name'] ?? '')) ?: $user['name'];
$email  = trim((string)($b['email'] ?? '')) ?: $user['email'];

if ($roomId < 1) { err(422, 'INVALID_ROOM', 'Choose a room.'); }
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { err(422, 'INVALID_EMAIL', 'Enter a valid email address.'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) { err(422, 'INVALID_TIME', 'Enter a valid date (YYYY-MM-DD) and start time (HH:MM).'); }
if ($hours < 1 || $hours > 12) { err(422, 'INVALID_HOURS', 'Duration must be between 1 and 12 hours.'); }
$start = parse_dt("$date $time:00");
if (!$start) { err(422, 'INVALID_TIME', 'Enter a valid date and start time.'); }

try {
    $booking = make_booking($pdo, $user, $roomId, $start, $hours, $guests, $notes, $name, $email);
} catch (BookingError $e) { booking_fail($e); }

ok(['booking' => $booking], $booking['calendar_status'] === 'SYNCED' ? 'Booking confirmed' : 'Booking confirmed. Calendar sync is in progress and will update shortly.', 201);
