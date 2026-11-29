<?php
// GET /api/bookings/guest_ics.php?token=...     (NO login: this is the guest's personal invite link)
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('GET');
$pdo = db();
$token = (string)($_GET['token'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $token)) { err(404, 'INVITE_NOT_FOUND', 'This invite link is not valid.'); }
$b = q_one($pdo, 'SELECT b.*, r.name AS room_name, r.floor AS room_floor, c.event_uid, c.sequence_no, g.email AS guest_email
                  FROM booking_guests g JOIN bookings b ON b.id = g.booking_id JOIN rooms r ON r.id = b.room_id
                  LEFT JOIN calendar_events c ON c.booking_id = b.id WHERE g.token = :t', [':t' => $token]);
if (!$b) { err(404, 'INVITE_NOT_FOUND', 'This invite link is not valid.'); }
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="invite.ics"');
echo ics_build($b, $b['guest_email']);
exit;
