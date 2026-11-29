<?php
// POST /api/bookings/checkin.php   {"booking_ref":"SB-XXXXXX"}   (login required)
// BRD: in-app check-in (no QR). Opens "checkin_early_minutes" before the start and closes after "grace_minutes".
// After the grace period the booking is released automatically (ERR-CW-104, HTTP 410).
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$user = current_user($pdo);
release_expired($pdo);
$ref = trim((string)(body()['booking_ref'] ?? ''));

$bk = q_one($pdo, 'SELECT * FROM bookings WHERE booking_ref = :r AND user_id = :u', [':r' => $ref, ':u' => $user['id']]);
if (!$bk) { err(404, 'BOOKING_NOT_FOUND', 'Booking not found.'); }
if ($bk['status'] === 'RELEASED') { err(410, 'ERR-CW-104', 'This booking was released because it was not checked in on time.'); }
if ($bk['status'] !== 'CONFIRMED') { err(409, 'NOT_CHECKABLE', 'Only a confirmed booking can be checked in.'); }
if ($bk['checked_in_at']) { ok(['booking_ref' => $ref, 'checked_in_at' => $bk['checked_in_at']], 'Already checked in'); }

$now = now_dt();
$start = parse_dt($bk['start_time']);
$opens = (clone $start)->modify('-' . setting($pdo, 'checkin_early_minutes') . ' minutes');
$closes = (clone $start)->modify('+' . setting($pdo, 'grace_minutes') . ' minutes');
if ($now < $opens) { err(409, 'TOO_EARLY', 'Check-in opens at ' . $opens->format('g:i A') . '.', ['opens_at' => db_dt($opens)]); }
if ($now > $closes || $bk['end_time'] <= db_dt($now)) { err(410, 'ERR-CW-104', 'This check-in has expired.'); }

$pdo->prepare('UPDATE bookings SET checked_in_at = :t WHERE id = :id AND checked_in_at IS NULL')->execute([':t' => db_dt($now), ':id' => $bk['id']]);
audit($pdo, (int)$user['id'], 'booking.checked_in', 'booking', $ref);
ok(['booking_ref' => $ref, 'checked_in_at' => db_dt($now)], 'Checked in. Enjoy your space!');
