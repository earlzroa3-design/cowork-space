<?php
// POST /api/admin/booking_action.php   (admin only)
//  {"booking_ref":"SB-XXXXXX","action":"no_show","issue_penalty":true,"points":1,"fine":0,"reason":"optional"}
//  {"booking_ref":"SB-XXXXXX","action":"undo_no_show"}        (puts it back to CONFIRMED and waives its no-show penalty)
//  {"booking_ref":"SB-XXXXXX","action":"cancel"}               (admin cancels an upcoming booking)
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$admin = require_admin($pdo);
$b = body();
$ref = trim((string)($b['booking_ref'] ?? ''));
$action = (string)($b['action'] ?? '');
if (!in_array($action, ['no_show', 'undo_no_show', 'cancel'], true)) { err(422, 'INVALID_ACTION', 'action must be no_show, undo_no_show or cancel.'); }
$now = db_dt(now_dt());

$pdo->beginTransaction();
try {
    $st = $pdo->prepare('SELECT * FROM bookings WHERE booking_ref = :r FOR UPDATE');
    $st->execute([':r' => $ref]);
    $bk = $st->fetch();
    if (!$bk) { $pdo->rollBack(); err(404, 'BOOKING_NOT_FOUND', 'Booking not found.'); }
    $uid = (int)$bk['user_id'];
    $result = ['booking_ref' => $ref];

    if ($action === 'no_show') {
        if ($bk['status'] !== 'CONFIRMED') { $pdo->rollBack(); err(409, 'NOT_CONFIRMED', 'Only a confirmed booking can be marked as a no-show.'); }
        if ($bk['start_time'] > $now) { $pdo->rollBack(); err(409, 'NOT_STARTED', 'A booking can be marked as a no-show only after its start time.'); }
        $pdo->prepare("UPDATE bookings SET status = 'NO_SHOW' WHERE id = :id")->execute([':id' => $bk['id']]);
        $result['status'] = 'NO_SHOW';
        if (($b['issue_penalty'] ?? true) !== false) {
            $points = max(0, min(10, (int)($b['points'] ?? 1)));
            $fine = max(0, min(100000, (float)($b['fine'] ?? 0)));
            $reason = substr(trim((string)($b['reason'] ?? '')), 0, 255) ?: ('No-show for booking ' . $ref);
            $pdo->prepare("INSERT INTO penalties (user_id, booking_id, type, reason, points, fine, created_by) VALUES (:u, :b, 'NO_SHOW', :r, :p, :f, :a)")
                ->execute([':u' => $uid, ':b' => $bk['id'], ':r' => $reason, ':p' => $points, ':f' => $fine, ':a' => $admin['id']]);
            $result['penalty_id'] = (int)$pdo->lastInsertId();
        }
        $msg = 'Booking marked as no-show';
    } elseif ($action === 'undo_no_show') {
        if ($bk['status'] !== 'NO_SHOW') { $pdo->rollBack(); err(409, 'NOT_NO_SHOW', 'This booking is not marked as a no-show.'); }
        $pdo->prepare("UPDATE bookings SET status = 'CONFIRMED' WHERE id = :id")->execute([':id' => $bk['id']]);
        $pdo->prepare("UPDATE penalties SET status = 'WAIVED', waived_by = :a, waived_at = :t, waive_note = 'No-show was undone by an admin'
                       WHERE booking_id = :b AND type = 'NO_SHOW' AND status = 'ACTIVE'")
            ->execute([':a' => $admin['id'], ':t' => $now, ':b' => $bk['id']]);
        $result['status'] = 'CONFIRMED';
        $msg = 'No-show removed';
    } else {
        if ($bk['status'] !== 'CONFIRMED') { $pdo->rollBack(); err(409, 'NOT_CANCELLABLE', 'Only a confirmed booking can be cancelled.'); }
        if ($bk['end_time'] <= $now) { $pdo->rollBack(); err(409, 'ALREADY_FINISHED', 'This booking has already finished.'); }
        $pdo->prepare("UPDATE bookings SET status = 'CANCELLED' WHERE id = :id")->execute([':id' => $bk['id']]);
        calendar_sync($pdo, (int)$bk['id'], 'cancel');
        after_slot_freed($pdo, (int)$bk['room_id'], $bk['start_time'], $bk['end_time']);
        $result['status'] = 'CANCELLED';
        $msg = 'Booking cancelled by admin';
    }
    audit($pdo, (int)$admin['id'], 'booking.' . $action, 'booking', $ref, ['by' => 'admin']);
    $pdo->commit();
} catch (Throwable $t) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    throw $t;
}
$acc = account_info($pdo, $uid);
$result['user_id'] = $uid;
$result['user_penalty_points'] = $acc['penalty_points'];
$result['suggest_suspend'] = (!$acc['suspended'] && $acc['penalty_points'] >= CWS_PENALTY_SUSPEND_AT);
ok($result, $msg);
