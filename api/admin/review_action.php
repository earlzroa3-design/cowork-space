<?php
// POST /api/admin/review_action.php   {"review_id":7,"action":"flag"|"hide"|"restore"|"delete","reason":"optional text"}   (admin only)
//  flag    = needs a look (hidden from the public until restored)
//  hide    = removed from the public pages (kept in the database)
//  restore = visible again
//  delete  = removed from the database
// Public pages and rating averages count only reviews with status "visible".
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('POST');
$pdo = db();
$admin = require_admin($pdo);
$b = body();
$id = (int)($b['review_id'] ?? 0);
$action = (string)($b['action'] ?? '');
$reason = substr(trim((string)($b['reason'] ?? '')), 0, 255);
if (!in_array($action, ['flag', 'hide', 'restore', 'delete'], true)) { err(422, 'INVALID_ACTION', 'action must be flag, hide, restore or delete.'); }
if (!q_one($pdo, 'SELECT id FROM reviews WHERE id = :id', [':id' => $id])) { err(404, 'REVIEW_NOT_FOUND', 'Review not found.'); }

if ($action === 'delete') {
    $pdo->prepare('DELETE FROM reviews WHERE id = :id')->execute([':id' => $id]);
    ok(['review_id' => $id, 'deleted' => true], 'Review deleted');
}
$map = ['flag' => 'flagged', 'hide' => 'hidden', 'restore' => 'visible'];
$new = $map[$action];
$pdo->prepare('UPDATE reviews SET status = :s, flag_reason = :fr, moderated_by = :a, moderated_at = :t WHERE id = :id')
    ->execute([':s' => $new, ':fr' => $action === 'restore' ? null : ($reason !== '' ? $reason : ('Marked as ' . $new . ' by admin')),
               ':a' => $admin['id'], ':t' => db_dt(now_dt()), ':id' => $id]);
ok(['review_id' => $id, 'status' => $new], 'Review ' . $new);
