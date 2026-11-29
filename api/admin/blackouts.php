<?php
// GET  /api/admin/blackouts.php
// POST /api/admin/blackouts.php {"action":"add","date_from":"2026-12-25","date_to":"2026-12-26","reason":"Holiday","room_id":null}
// POST /api/admin/blackouts.php {"action":"delete","id":3}                                              (admin only)
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/policy.php';
method('GET', 'POST');
$pdo = db();
$admin = require_admin($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $b = body();
    $action = (string)($b['action'] ?? '');
    if ($action === 'add') {
        $from = (string)($b['date_from'] ?? ''); $to = (string)($b['date_to'] ?? $from);
        $reason = substr(trim((string)($b['reason'] ?? '')), 0, 255);
        $room = isset($b['room_id']) && $b['room_id'] !== '' && $b['room_id'] !== null ? (int)$b['room_id'] : null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) { err(422, 'INVALID_DATES', 'Enter valid dates (YYYY-MM-DD); the end date cannot be before the start date.'); }
        if (mb_strlen($reason) < 3) { err(422, 'INVALID_REASON', 'Enter a reason (at least 3 characters).'); }
        if ($room !== null && !q_one($pdo, 'SELECT id FROM rooms WHERE id = :id', [':id' => $room])) { err(404, 'ROOM_NOT_FOUND', 'Room not found.'); }
        $pdo->prepare('INSERT INTO blackout_dates (date_from, date_to, room_id, reason, created_by) VALUES (:f, :t, :r, :why, :u)')
            ->execute([':f' => $from, ':t' => $to, ':r' => $room, ':why' => $reason, ':u' => $admin['id']]);
        $id = (int)$pdo->lastInsertId();
        audit($pdo, (int)$admin['id'], 'blackout.added', 'blackout', (string)$id, ['from' => $from, 'to' => $to, 'room_id' => $room, 'reason' => $reason]);
        ok(['id' => $id], 'Blackout period added', 201);
    }
    if ($action === 'delete') {
        $id = (int)($b['id'] ?? 0);
        $st = $pdo->prepare('DELETE FROM blackout_dates WHERE id = :id'); $st->execute([':id' => $id]);
        if ($st->rowCount() === 0) { err(404, 'NOT_FOUND', 'Blackout period not found.'); }
        audit($pdo, (int)$admin['id'], 'blackout.deleted', 'blackout', (string)$id);
        ok(['id' => $id], 'Blackout period removed');
    }
    err(422, 'INVALID_ACTION', 'action must be add or delete.');
}
$rows = q_all($pdo, 'SELECT d.id, d.date_from, d.date_to, d.room_id, d.reason, r.name AS room_name FROM blackout_dates d LEFT JOIN rooms r ON r.id = d.room_id ORDER BY d.date_from DESC');
ok(['blackouts' => $rows]);
