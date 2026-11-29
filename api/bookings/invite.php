<?php
// POST /api/bookings/invite.php   {"booking_ref":"SB-XXXXXX","emails":["guest@example.com"]}   (login required, booking owner)
// US-CW-104: a guest gets a personal link (no account, no login) that downloads the calendar invite.
// XAMPP has no mail server, so the links are returned for you to send; plug in mail() / SMTP later if you want automatic emails.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$user = current_user($pdo);
$b = body();
$ref = trim((string)($b['booking_ref'] ?? ''));
$bk = q_one($pdo, "SELECT id, status FROM bookings WHERE booking_ref = :r AND user_id = :u", [':r' => $ref, ':u' => $user['id']]);
if (!$bk) { err(404, 'BOOKING_NOT_FOUND', 'Booking not found.'); }
if ($bk['status'] !== 'CONFIRMED') { err(409, 'NOT_CONFIRMED', 'Only a confirmed booking can have guests.'); }
$emails = $b['emails'] ?? [];
if (is_string($emails)) { $emails = preg_split('/[,\s;]+/', $emails); }
$emails = array_values(array_unique(array_filter(array_map(fn($e) => strtolower(trim((string)$e)), (array)$emails))));
if (!$emails || count($emails) > 20) { err(422, 'INVALID_EMAILS', 'Send 1 to 20 guest email addresses.'); }
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/guest_ics.php?token=';
$out = [];
foreach ($emails as $e) {
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) { err(422, 'INVALID_EMAIL', "\"$e\" is not a valid email address."); }
    $row = q_one($pdo, 'SELECT token FROM booking_guests WHERE booking_id = :b AND email = :e', [':b' => $bk['id'], ':e' => $e]);
    $token = $row['token'] ?? bin2hex(random_bytes(16));
    if (!$row) { $pdo->prepare('INSERT INTO booking_guests (booking_id, email, token) VALUES (:b, :e, :t)')->execute([':b' => $bk['id'], ':e' => $e, ':t' => $token]); }
    $out[] = ['email' => $e, 'invite_link' => $base . $token];
}
audit($pdo, (int)$user['id'], 'booking.guests_invited', 'booking', $ref, ['count' => count($out)]);
ok(['booking_ref' => $ref, 'guests' => $out], 'Guest invites created');
