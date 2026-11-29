<?php
// POST /api/bookings/reschedule.php   (login required)
// {"booking_ref":"SB-XXXXXX","date":"2026-11-21","time":"13:00","hours":2,"room_id":6(optional, default = same room)}
// The booking keeps its reference. The old slot is freed (and the waitlist is notified) only if the new slot is available.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$user = current_user($pdo);
block_if_suspended($pdo, $user);
release_expired($pdo);
$b = body();
$ref = trim((string)($b['booking_ref'] ?? ''));
$bk = q_one($pdo, 'SELECT * FROM bookings WHERE booking_ref = :r AND user_id = :u', [':r' => $ref, ':u' => $user['id']]);
if (!$bk) { err(404, 'BOOKING_NOT_FOUND', 'Booking not found.'); }
if ($bk['status'] !== 'CONFIRMED') { err(409, 'NOT_RESCHEDULABLE', 'Only a confirmed booking can be rescheduled.'); }
if ($bk['start_time'] <= db_dt(now_dt())) { err(409, 'ALREADY_STARTED', 'This booking has already started and cannot be rescheduled.'); }

$date = (string)($b['date'] ?? ''); $time = (string)($b['time'] ?? '');
$hours = (int)($b['hours'] ?? $bk['hours']);
$roomId = (int)($b['room_id'] ?? $bk['room_id']);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) { err(422, 'INVALID_TIME', 'Enter a valid date (YYYY-MM-DD) and start time (HH:MM).'); }
$start = parse_dt("$date $time:00");
if (!$start) { err(422, 'INVALID_TIME', 'Enter a valid date and start time.'); }
try {
    $booking = make_booking($pdo, $user, $roomId, $start, $hours, (int)$bk['guests'], (string)$bk['notes'], $bk['contact_name'], $bk['contact_email'], $bk['series_id'], ['id' => (int)$bk['id'], 'ref' => $ref]);
} catch (BookingError $e) { booking_fail($e); }
ok(['booking' => $booking], 'Booking rescheduled');
