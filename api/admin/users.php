<?php
// GET /api/admin/users.php?q=&status=all|active|suspended&role=all|user|admin&page=1&per=15   (admin only)
// GET /api/admin/users.php?id=5   -> one account with its whole booking history, penalties and reviews
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
require_admin($pdo);
$now = db_dt(now_dt());

if (isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $u = q_one($pdo, 'SELECT id, name, email, role, provider, status, suspended_reason, suspended_at, created_at FROM users WHERE id = :id', [':id' => $id]);
    if (!$u) { err(404, 'USER_NOT_FOUND', 'User not found.'); }
    $bookings = q_all($pdo, 'SELECT b.booking_ref, b.start_time, b.end_time, b.hours, b.guests, b.total_price, b.notes, b.created_at,
                                    ' . eff_sql('b', ':n1') . ' AS display_status, r.id AS room_id, r.name AS room_name,
                                    (SELECT COUNT(*) FROM penalties p WHERE p.booking_id = b.id AND p.status = \'ACTIVE\') AS active_penalties
                             FROM bookings b JOIN rooms r ON r.id = b.room_id
                             WHERE b.user_id = :u ORDER BY b.start_time DESC', [':n1' => $now, ':u' => $id], 200, 0);
    $penalties = q_all($pdo, 'SELECT p.id, p.type, p.reason, p.points, p.fine, p.status, p.created_at, p.waived_at, p.waive_note,
                                     b.booking_ref, a.name AS issued_by
                              FROM penalties p LEFT JOIN bookings b ON b.id = p.booking_id LEFT JOIN users a ON a.id = p.created_by
                              WHERE p.user_id = :u ORDER BY p.id DESC', [':u' => $id], 200, 0);
    $reviews = q_all($pdo, 'SELECT rv.id, rv.rating, rv.comment, rv.status, rv.flag_reason, rv.created_at, r.name AS room_name
                            FROM reviews rv LEFT JOIN rooms r ON r.id = rv.room_id WHERE rv.user_id = :u ORDER BY rv.id DESC', [':u' => $id], 100, 0);
    $counts = ['CONFIRMED' => 0, 'COMPLETED' => 0, 'CANCELLED' => 0, 'NO_SHOW' => 0];
    foreach ($bookings as $b) { $counts[$b['display_status']] = ($counts[$b['display_status']] ?? 0) + 1; }
    ok(['user' => $u, 'account' => account_info($pdo, $id), 'booking_counts' => $counts, 'suggest_suspend_at' => CWS_PENALTY_SUSPEND_AT,
        'bookings' => $bookings, 'penalties' => $penalties, 'reviews' => $reviews]);
}

[$page, $per, $off] = paging(15, 100);
$where = ['1=1']; $par = [];
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') { $where[] = '(u.name LIKE :q1 OR u.email LIKE :q2)'; $par[':q1'] = like_term($q); $par[':q2'] = like_term($q); }
$status = (string)($_GET['status'] ?? 'all');
if (in_array($status, ['active', 'suspended'], true)) { $where[] = 'u.status = :st'; $par[':st'] = $status; }
$role = (string)($_GET['role'] ?? 'all');
if (in_array($role, ['user', 'admin'], true)) { $where[] = 'u.role = :ro'; $par[':ro'] = $role; }
$W = implode(' AND ', $where);

$total = (int)q_val($pdo, "SELECT COUNT(*) FROM users u WHERE $W", $par);
$rows = q_all($pdo, "SELECT u.id, u.name, u.email, u.role, u.provider, u.status, u.suspended_reason, u.created_at,
   (SELECT COUNT(*) FROM bookings b WHERE b.user_id = u.id) AS total_bookings,
   (SELECT COUNT(*) FROM bookings b WHERE b.user_id = u.id AND b.status = 'CONFIRMED' AND b.end_time >= :n1) AS upcoming,
   (SELECT COUNT(*) FROM bookings b WHERE b.user_id = u.id AND b.status = 'CONFIRMED' AND b.end_time < :n2) AS completed,
   (SELECT COUNT(*) FROM bookings b WHERE b.user_id = u.id AND b.status = 'CANCELLED') AS cancelled,
   (SELECT COUNT(*) FROM bookings b WHERE b.user_id = u.id AND b.status = 'NO_SHOW') AS no_shows,
   (SELECT COALESCE(SUM(p.points),0) FROM penalties p WHERE p.user_id = u.id AND p.status = 'ACTIVE') AS penalty_points,
   (SELECT COALESCE(SUM(p.fine),0) FROM penalties p WHERE p.user_id = u.id AND p.status = 'ACTIVE') AS penalty_fines
   FROM users u WHERE $W ORDER BY u.id DESC", array_merge($par, [':n1' => $now, ':n2' => $now]), $per, $off);
foreach ($rows as &$r) {
    foreach (['total_bookings', 'upcoming', 'completed', 'cancelled', 'no_shows', 'penalty_points'] as $k) { $r[$k] = (int)$r[$k]; }
    $r['penalty_fines'] = (float)$r['penalty_fines'];
}
unset($r);
ok(['page' => page_meta($total, $page, $per), 'users' => $rows]);
