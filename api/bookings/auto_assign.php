<?php
// POST /api/bookings/auto-assign  ->  POST /api/bookings/auto_assign.php      (login required)   SRS section 1
// Accepts the SRS body:
//   {"space_type":"meeting_room|hot_desk|Boardroom|Training|Huddle|Desk|any","start_time":"2026-11-20T09:00:00+08:00","end_time":"2026-11-20T10:00:00+08:00","attendees":4,"equipment":["video_conferencing"]}
// or the simple form:  {"space_type":"meeting_room","date":"2026-11-20","time":"09:00","hours":2,"attendees":4,"equipment":["Projector"]}
// Picks the best-fitting free space (smallest room that fits, then cheapest) and books it instantly.
// 201 -> {status:CONFIRMED, booking_ref, space_id, calendar_event_id, ...}      409 -> {error_code:"ERR-CW-101", alternatives:[...]}
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$user = current_user($pdo);
block_if_suspended($pdo, $user);
release_expired($pdo);
$b = body();

$guests = max(1, (int)($b['attendees'] ?? $b['guests'] ?? 1));
$equip = $b['equipment'] ?? [];
if (is_string($equip)) { $equip = explode(',', $equip); }
$equip = array_values(array_filter(array_map('trim', array_map('strval', (array)$equip)), fn($x) => $x !== ''));

$st = (string)($b['space_type'] ?? 'any');
$map = ['meeting_room' => ['Boardroom', 'Training', 'Huddle'], 'hot_desk' => ['Desk'], 'desk' => ['Desk'], 'any' => ['Boardroom', 'Training', 'Huddle', 'Desk'],
        'boardroom' => ['Boardroom'], 'training' => ['Training'], 'huddle' => ['Huddle']];
$types = $map[strtolower($st)] ?? null;
if (!$types) { err(422, 'INVALID_TYPE', 'space_type must be meeting_room, hot_desk, Boardroom, Training, Huddle, Desk or any.'); }

if (!empty($b['start_time'])) {
    $start = parse_dt((string)$b['start_time']);
    $endIn = !empty($b['end_time']) ? parse_dt((string)$b['end_time']) : null;
    if (!$start || !$endIn || $endIn <= $start) { err(422, 'INVALID_TIME', 'Enter a valid start_time and a later end_time (ISO 8601).'); }
    $hours = (int)ceil(($endIn->getTimestamp() - $start->getTimestamp()) / 3600);
} else {
    $date = (string)($b['date'] ?? ''); $time = (string)($b['time'] ?? ''); $hours = (int)($b['hours'] ?? 0);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) { err(422, 'INVALID_TIME', 'Enter start_time/end_time, or date (YYYY-MM-DD) + time (HH:MM) + hours.'); }
    $start = parse_dt("$date $time:00");
    if (!$start) { err(422, 'INVALID_TIME', 'Enter a valid date and start time.'); }
}
if ($hours < 1 || $hours > 12) { err(422, 'INVALID_HOURS', 'Duration must be between 1 and 12 hours.'); }
$end = (clone $start)->modify("+$hours hours");

$cands = [];
foreach (free_rooms($pdo, $start, $end, $guests, $types) as $r) {
    if (amenities_match(json_decode($r['amenities'] ?: '[]', true) ?: [], $equip)) { $cands[] = $r; }
}
$notes = substr(trim((string)($b['notes'] ?? '')), 0, 500);
$lastErr = null;
foreach ($cands as $r) {
    try {
        $booking = make_booking($pdo, $user, (int)$r['id'], $start, $hours, $guests, $notes, $user['name'], $user['email']);
        $booking['status'] = 'CONFIRMED';
        $booking['space_id'] = (int)$r['id'];
        $booking['timestamp'] = gmdate('Y-m-d\TH:i:s\Z');
        respond(201, ['success' => true, 'message' => 'Booking confirmed', 'data' => ['booking' => $booking],
                      'status' => 'CONFIRMED', 'booking_ref' => $booking['booking_ref'], 'space_id' => $booking['space_id'],
                      'calendar_event_id' => $booking['calendar_event_id'], 'timestamp' => $booking['timestamp']]);
    } catch (BookingError $e) {
        if ($e->errorCode === 'ROOM_UNAVAILABLE' || $e->errorCode === 'BLACKOUT_DATE') { $lastErr = $e; continue; }   // someone took it first: try the next best
        booking_fail($e);
    }
}
if ($lastErr && $lastErr->errorCode === 'BLACKOUT_DATE') { booking_fail($lastErr); }
// nothing matched: ERR-CW-101 with up to 3 alternatives (other spaces ignoring equipment, then later hours)
$alts = find_alternatives($pdo, $start, $end, $guests, $types, null, 3);
respond(409, ['status' => 'FAILED', 'success' => false, 'error_code' => 'ERR-CW-101',
              'message' => $alts ? 'No exact match found. Here are ' . count($alts) . ' nearby alternatives.' : 'No matching space available.',
              'alternatives' => $alts]);
