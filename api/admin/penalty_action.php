<?php
// POST /api/admin/penalty_action.php   (admin only)
//  {"action":"issue","user_id":5,"type":"MISCONDUCT","reason":"text (3+ chars)","points":2,"fine":500,"booking_ref":"SB-XXXXXX (optional)"}
//  {"action":"waive","penalty_id":12,"note":"optional text"}
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('POST');
$pdo = db();
$admin = require_admin($pdo);
$b = body();
$action = (string)($b['action'] ?? '');
$now = db_dt(now_dt());

if ($action === 'issue') {
    $uid = (int)($b['user_id'] ?? 0);
    $type = (string)($b['type'] ?? 'OTHER');
    $reason = substr(trim((string)($b['reason'] ?? '')), 0, 255);
    $points = (int)($b['points'] ?? 1);
    $fine = (float)($b['fine'] ?? 0);
    $ref = trim((string)($b['booking_ref'] ?? ''));
    if (!in_array($type, ['NO_SHOW', 'LATE_CANCEL', 'DAMAGE', 'MISCONDUCT', 'OTHER'], true)) { err(422, 'INVALID_TYPE', 'Unknown penalty type.'); }
    if (mb_strlen($reason) < 3) { err(422, 'INVALID_REASON', 'Write a reason (at least 3 characters).'); }
    if ($points < 0 || $points > 10) { err(422, 'INVALID_POINTS', 'Points must be from 0 to 10.'); }
    if ($fine < 0 || $fine > 100000) { err(422, 'INVALID_FINE', 'Fine must be from 0 to 100000.'); }
    $u = q_one($pdo, 'SELECT id, role FROM users WHERE id = :id', [':id' => $uid]);
    if (!$u) { err(404, 'USER_NOT_FOUND', 'User not found.'); }
    if ($u['role'] === 'admin') { err(403, 'CANNOT_PENALIZE_ADMIN', 'Administrator accounts cannot receive penalties.'); }
    $bookingId = null;
    if ($ref !== '') {
        $bk = q_one($pdo, 'SELECT id FROM bookings WHERE booking_ref = :r AND user_id = :u', [':r' => $ref, ':u' => $uid]);
        if (!$bk) { err(404, 'BOOKING_NOT_FOUND', 'That booking does not belong to this user.'); }
        $bookingId = (int)$bk['id'];
    }
    $pdo->prepare('INSERT INTO penalties (user_id, booking_id, type, reason, points, fine, created_by) VALUES (:u, :b, :t, :r, :p, :f, :a)')
        ->execute([':u' => $uid, ':b' => $bookingId, ':t' => $type, ':r' => $reason, ':p' => $points, ':f' => $fine, ':a' => $admin['id']]);
    $id = (int)$pdo->lastInsertId();
    $acc = account_info($pdo, $uid);
    ok(['penalty_id' => $id, 'user_penalty_points' => $acc['penalty_points'],
        'suggest_suspend' => (!$acc['suspended'] && $acc['penalty_points'] >= CWS_PENALTY_SUSPEND_AT)], 'Penalty issued', 201);
}

if ($action === 'waive') {
    $id = (int)($b['penalty_id'] ?? 0);
    $note = substr(trim((string)($b['note'] ?? '')), 0, 255);
    $p = q_one($pdo, 'SELECT id, user_id, status FROM penalties WHERE id = :id', [':id' => $id]);
    if (!$p) { err(404, 'PENALTY_NOT_FOUND', 'Penalty not found.'); }
    if ($p['status'] === 'WAIVED') { err(409, 'ALREADY_WAIVED', 'This penalty is already waived.'); }
    $pdo->prepare("UPDATE penalties SET status = 'WAIVED', waived_by = :a, waived_at = :t, waive_note = :n WHERE id = :id")
        ->execute([':a' => $admin['id'], ':t' => $now, ':n' => $note !== '' ? $note : null, ':id' => $id]);
    $acc = account_info($pdo, (int)$p['user_id']);
    ok(['penalty_id' => $id, 'status' => 'WAIVED', 'user_penalty_points' => $acc['penalty_points']], 'Penalty waived');
}
err(422, 'INVALID_ACTION', 'action must be issue or waive.');
