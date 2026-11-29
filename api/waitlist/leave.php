<?php
// POST /api/waitlist/leave.php   {"id":3}   (login required)
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$user = current_user($pdo);
$id = (int)(body()['id'] ?? 0);
$st = $pdo->prepare("UPDATE waitlist_entries SET status = 'CANCELLED' WHERE id = :id AND user_id = :u AND status IN ('WAITING','NOTIFIED')");
$st->execute([':id' => $id, ':u' => $user['id']]);
if ($st->rowCount() === 0) { err(404, 'WAITLIST_NOT_FOUND', 'Waiting-list entry not found.'); }
audit($pdo, (int)$user['id'], 'waitlist.left', 'waitlist', (string)$id);
ok(['id' => $id], 'You left the waiting list');
