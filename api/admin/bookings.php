<?php
// GET /api/admin/bookings.php?status=all|CONFIRMED|COMPLETED|CANCELLED|NO_SHOW|RELEASED&q=&room_id=&user_id=&date=YYYY-MM-DD&page=1&per=15   (admin only)
// CONFIRMED here means upcoming / ongoing. COMPLETED = confirmed and already finished.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
require_admin($pdo);
$now = db_dt(now_dt());
[$page, $per, $off] = paging(15, 100);

$where = ['1=1']; $par = [];
$status = (string)($_GET['status'] ?? 'all');
if ($status === 'CONFIRMED')      { $where[] = "b.status = 'CONFIRMED' AND b.end_time >= :f_now"; $par[':f_now'] = $now; }
elseif ($status === 'COMPLETED')  { $where[] = "b.status = 'CONFIRMED' AND b.end_time < :f_now";  $par[':f_now'] = $now; }
elseif (in_array($status, ['CANCELLED', 'NO_SHOW', 'RELEASED'], true)) { $where[] = 'b.status = :f_st'; $par[':f_st'] = $status; }
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $where[] = '(b.booking_ref LIKE :q1 OR b.contact_name LIKE :q2 OR b.contact_email LIKE :q3 OR u.name LIKE :q4 OR u.email LIKE :q5 OR r.name LIKE :q6)';
    foreach (['q1', 'q2', 'q3', 'q4', 'q5', 'q6'] as $k) { $par[":$k"] = like_term($q); }
}
if ((int)($_GET['room_id'] ?? 0) > 0) { $where[] = 'b.room_id = :rid'; $par[':rid'] = (int)$_GET['room_id']; }
if ((int)($_GET['user_id'] ?? 0) > 0) { $where[] = 'b.user_id = :uid'; $par[':uid'] = (int)$_GET['user_id']; }
$date = (string)($_GET['date'] ?? '');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { $where[] = 'DATE(b.start_time) = :dt'; $par[':dt'] = $date; }
$FROM = 'FROM bookings b JOIN users u ON u.id = b.user_id JOIN rooms r ON r.id = b.room_id WHERE ' . implode(' AND ', $where);

$total = (int)q_val($pdo, "SELECT COUNT(*) $FROM", $par);
$rows = q_all($pdo, 'SELECT b.id, b.booking_ref, b.start_time, b.end_time, b.hours, b.guests, b.total_price, b.notes, b.contact_name, b.contact_email,
                            b.created_at, b.status AS stored_status, ' . eff_sql('b', ':s_now') . " AS display_status,
                            u.id AS user_id, u.name AS user_name, u.email AS user_email, r.id AS room_id, r.name AS room_name,
                            (SELECT COUNT(*) FROM penalties p WHERE p.booking_id = b.id AND p.status = 'ACTIVE') AS active_penalties
                     $FROM ORDER BY b.start_time DESC", array_merge($par, [':s_now' => $now]), $per, $off);
foreach ($rows as &$r) {
    $r['hours'] = (int)$r['hours']; $r['guests'] = (int)$r['guests']; $r['total_price'] = (float)$r['total_price'];
    $r['active_penalties'] = (int)$r['active_penalties'];
    $r['can_mark_no_show'] = ($r['stored_status'] === 'CONFIRMED' && $r['start_time'] <= $now);
    $r['can_undo_no_show'] = ($r['stored_status'] === 'NO_SHOW');
    $r['can_cancel'] = ($r['stored_status'] === 'CONFIRMED' && $r['end_time'] > $now);
}
unset($r);
ok(['page' => page_meta($total, $page, $per), 'bookings' => $rows]);
