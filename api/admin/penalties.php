<?php
// GET /api/admin/penalties.php?status=all|ACTIVE|WAIVED&type=&user_id=&q=&page=1&per=15   (admin only)
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
require_admin($pdo);
[$page, $per, $off] = paging(15, 100);

$where = ['1=1']; $par = [];
$status = (string)($_GET['status'] ?? 'all');
if (in_array($status, ['ACTIVE', 'WAIVED'], true)) { $where[] = 'p.status = :st'; $par[':st'] = $status; }
$type = (string)($_GET['type'] ?? 'all');
if (in_array($type, ['NO_SHOW', 'LATE_CANCEL', 'DAMAGE', 'MISCONDUCT', 'OTHER'], true)) { $where[] = 'p.type = :ty'; $par[':ty'] = $type; }
if ((int)($_GET['user_id'] ?? 0) > 0) { $where[] = 'p.user_id = :uid'; $par[':uid'] = (int)$_GET['user_id']; }
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $where[] = '(u.name LIKE :q1 OR u.email LIKE :q2 OR p.reason LIKE :q3 OR b.booking_ref LIKE :q4)';
    foreach (['q1', 'q2', 'q3', 'q4'] as $k) { $par[":$k"] = like_term($q); }
}
$FROM = 'FROM penalties p JOIN users u ON u.id = p.user_id LEFT JOIN bookings b ON b.id = p.booking_id LEFT JOIN users a ON a.id = p.created_by WHERE ' . implode(' AND ', $where);
$total = (int)q_val($pdo, "SELECT COUNT(*) $FROM", $par);
$rows = q_all($pdo, "SELECT p.id, p.user_id, u.name AS user_name, u.email AS user_email, u.status AS user_status, p.type, p.reason, p.points, p.fine,
                            p.status, p.created_at, p.waived_at, p.waive_note, b.booking_ref, a.name AS issued_by
                     $FROM ORDER BY p.id DESC", $par, $per, $off);
foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['user_id'] = (int)$r['user_id']; $r['points'] = (int)$r['points']; $r['fine'] = (float)$r['fine']; }
unset($r);
ok(['page' => page_meta($total, $page, $per), 'penalties' => $rows]);
