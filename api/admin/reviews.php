<?php
// GET /api/admin/reviews.php?status=all|visible|flagged|hidden&rating=&room_id=&q=&page=1&per=15   (admin only)
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
require_admin($pdo);
[$page, $per, $off] = paging(15, 100);

$where = ['1=1']; $par = [];
$status = (string)($_GET['status'] ?? 'all');
if (in_array($status, ['visible', 'flagged', 'hidden'], true)) { $where[] = 'rv.status = :st'; $par[':st'] = $status; }
$rating = (int)($_GET['rating'] ?? 0);
if ($rating >= 1 && $rating <= 5) { $where[] = 'rv.rating = :ra'; $par[':ra'] = $rating; }
if ((int)($_GET['room_id'] ?? 0) > 0) { $where[] = 'rv.room_id = :rid'; $par[':rid'] = (int)$_GET['room_id']; }
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $where[] = '(rv.comment LIKE :q1 OR rv.author_name LIKE :q2 OR u.email LIKE :q3 OR r.name LIKE :q4)';
    foreach (['q1', 'q2', 'q3', 'q4'] as $k) { $par[":$k"] = like_term($q); }
}
$FROM = 'FROM reviews rv LEFT JOIN users u ON u.id = rv.user_id LEFT JOIN rooms r ON r.id = rv.room_id LEFT JOIN bookings b ON b.id = rv.booking_id WHERE ' . implode(' AND ', $where);
$total = (int)q_val($pdo, "SELECT COUNT(*) $FROM", $par);
$rows = q_all($pdo, "SELECT rv.id, rv.user_id, rv.author_name, u.email AS user_email, u.status AS user_status, rv.room_id, r.name AS room_name,
                            b.booking_ref, rv.rating, rv.comment, rv.status, rv.flag_reason, rv.created_at, rv.moderated_at
                     $FROM ORDER BY (rv.status = 'flagged') DESC, rv.id DESC", $par, $per, $off);
foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['rating'] = (int)$r['rating']; }
unset($r);
$counts = ['visible' => 0, 'flagged' => 0, 'hidden' => 0];
foreach (q_all($pdo, 'SELECT status, COUNT(*) AS n FROM reviews GROUP BY status') as $c) { $counts[$c['status']] = (int)$c['n']; }
ok(['page' => page_meta($total, $page, $per), 'counts' => $counts, 'reviews' => $rows]);
