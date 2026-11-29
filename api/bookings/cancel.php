<?php
// POST /api/bookings/cancel.php   {"booking_ref":"SB-XXXXXX"}   (login required)
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';   // UPGRADE 2: calendar event, audit log, waitlist
method('POST');
$pdo = db();
$user = current_user($pdo);
$ref = trim((string)(body()['booking_ref'] ?? ''));

$st = $pdo->prepare('SELECT * FROM bookings WHERE booking_ref = :r AND user_id = :u');
$st->execute([':r' => $ref, ':u' => $user['id']]);
$bk = $st->fetch();
if (!$bk) { err(404, 'BOOKING_NOT_FOUND', 'Booking not found.'); }
if ($bk['status'] !== 'CONFIRMED') { err(409, 'NOT_CANCELLABLE', 'This booking is already cancelled.'); }
if ($bk['start_time'] <= db_dt(now_dt())) { err(409, 'ALREADY_STARTED', 'This booking has already started and cannot be cancelled.'); }

$pdo->prepare("UPDATE bookings SET status = 'CANCELLED' WHERE id = :id")->execute([':id' => $bk['id']]);
calendar_sync($pdo, (int)$bk['id'], 'cancel');
audit($pdo, (int)$user['id'], 'booking.cancelled', 'booking', $ref, ['by' => 'member']);
after_slot_freed($pdo, (int)$bk['room_id'], $bk['start_time'], $bk['end_time']);
ok(['booking_ref' => $ref, 'status' => 'CANCELLED'], 'Booking cancelled');
