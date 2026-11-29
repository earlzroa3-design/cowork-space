<?php
// POST /api/admin/user_action.php   {"user_id":5,"action":"suspend"|"unsuspend","reason":"optional text"}   (admin only)
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('POST');
$pdo = db();
$admin = require_admin($pdo);
$b = body();
$id = (int)($b['user_id'] ?? 0);
$action = (string)($b['action'] ?? '');
$reason = substr(trim((string)($b['reason'] ?? '')), 0, 255);
if (!in_array($action, ['suspend', 'unsuspend'], true)) { err(422, 'INVALID_ACTION', 'action must be suspend or unsuspend.'); }
$u = q_one($pdo, 'SELECT id, name, role, status FROM users WHERE id = :id', [':id' => $id]);
if (!$u) { err(404, 'USER_NOT_FOUND', 'User not found.'); }
if ($u['role'] === 'admin') { err(403, 'CANNOT_SUSPEND_ADMIN', 'Administrator accounts cannot be suspended.'); }
if ((int)$u['id'] === (int)$admin['id']) { err(403, 'CANNOT_SUSPEND_SELF', 'You cannot suspend your own account.'); }

if ($action === 'suspend') {
    if ($u['status'] === 'suspended') { err(409, 'ALREADY_SUSPENDED', 'This account is already suspended.'); }
    $pdo->prepare("UPDATE users SET status = 'suspended', suspended_reason = :r, suspended_at = :t WHERE id = :id")
        ->execute([':r' => $reason !== '' ? $reason : null, ':t' => db_dt(now_dt()), ':id' => $id]);
    ok(['user_id' => $id, 'status' => 'suspended'], 'Account suspended');
}
if ($u['status'] !== 'suspended') { err(409, 'NOT_SUSPENDED', 'This account is not suspended.'); }
$pdo->prepare("UPDATE users SET status = 'active', suspended_reason = NULL, suspended_at = NULL WHERE id = :id")->execute([':id' => $id]);
ok(['user_id' => $id, 'status' => 'active'], 'Account reactivated');
