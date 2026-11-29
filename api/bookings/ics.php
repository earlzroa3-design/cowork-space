<?php
// GET /api/bookings/ics.php?booking_ref=SB-XXXXXX   (login required, send the Bearer token)
// Returns the calendar file (.ics) of your booking. Opens in Google Calendar, Outlook and Apple Calendar.
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('GET');
$pdo = db();
$user = current_user($pdo);
$ref = trim((string)($_GET['booking_ref'] ?? ''));
$b = q_one($pdo, 'SELECT b.*, r.name AS room_name, r.floor AS room_floor, c.event_uid, c.sequence_no
                  FROM bookings b JOIN rooms r ON r.id = b.room_id LEFT JOIN calendar_events c ON c.booking_id = b.id
                  WHERE b.booking_ref = :r AND b.user_id = :u', [':r' => $ref, ':u' => $user['id']]);
if (!$b) { err(404, 'BOOKING_NOT_FOUND', 'Booking not found.'); }
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '', $ref) . '.ics"');
echo ics_build($b, $user['email']);
exit;
