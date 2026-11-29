<?php
// POST /api/bookings/recurring.php   (login required)
// {"room_id":6,"date":"2026-11-23","time":"10:00","hours":2,"guests":4,"repeat":"daily|weekdays|weekly","count":4}
// Creates up to 12 bookings in one series (series_id SR-XXXXXX). Dates that are unavailable are skipped and listed in "skipped".
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$user = current_user($pdo);
block_if_suspended($pdo, $user);
release_expired($pdo);
$b = body();
$roomId = (int)($b['room_id'] ?? 0);
$date = (string)($b['date'] ?? ''); $time = (string)($b['time'] ?? '');
$hours = (int)($b['hours'] ?? 0);
$guests = max(1, (int)($b['guests'] ?? 1));
$repeat = (string)($b['repeat'] ?? 'weekly');
$count = (int)($b['count'] ?? 0);
$notes = substr(trim((string)($b['notes'] ?? '')), 0, 500);
if ($roomId < 1) { err(422, 'INVALID_ROOM', 'Choose a room.'); }
if (!in_array($repeat, ['daily', 'weekdays', 'weekly'], true)) { err(422, 'INVALID_REPEAT', 'repeat must be daily, weekdays or weekly.'); }
if ($count < 2 || $count > 12) { err(422, 'INVALID_COUNT', 'A series needs 2 to 12 occurrences.'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) { err(422, 'INVALID_TIME', 'Enter a valid date (YYYY-MM-DD) and start time (HH:MM).'); }
$first = parse_dt("$date $time:00");
if (!$first) { err(422, 'INVALID_TIME', 'Enter a valid date and start time.'); }

$series = 'SR-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
$created = []; $skipped = [];
$cur = clone $first;
$made = 0; $guard = 0;
while ($made < $count && $guard++ < 60) {
    $dow = (int)$cur->format('N');
    if ($repeat === 'weekdays' && $dow >= 6) { $cur->modify('+1 day'); continue; }
    try {
        $created[] = make_booking($pdo, $user, $roomId, clone $cur, $hours, $guests, $notes, $user['name'], $user['email'], $series);
    } catch (BookingError $e) {
        if (in_array($e->errorCode, ['NOSHOW_RESTRICTED', 'ROOM_NOT_FOUND', 'TOO_MANY_GUESTS', 'INVALID_HOURS'], true)) { booking_fail($e); }
        $skipped[] = ['date' => $cur->format('Y-m-d'), 'error_code' => $e->errorCode, 'message' => $e->getMessage()];
    }
    $made++;
    $cur->modify($repeat === 'weekly' ? '+7 days' : '+1 day');
}
if (!$created) { err(409, 'SERIES_FAILED', 'None of the dates could be booked.', ['skipped' => $skipped]); }
audit($pdo, (int)$user['id'], 'booking.series', 'booking', $series, ['created' => count($created), 'skipped' => count($skipped)]);
ok(['series_id' => $series, 'created' => $created, 'skipped' => $skipped], count($created) . ' of ' . $count . ' bookings confirmed', 201);
