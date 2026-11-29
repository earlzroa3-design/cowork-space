<?php
// GET /api/admin/database.php                              -> list of tables (with row counts and columns)
// GET /api/admin/database.php?table=bookings&q=&filter_col=&filter_val=&sort=id&dir=desc&page=1&per=20
// READ-ONLY viewer of the system database for admins. Only whitelisted tables and columns are shown
// (password hashes and login tokens are never included).   (admin only)
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('GET');
$pdo = db();
require_admin($pdo);

$TABLES = [
    'users'     => ['cols' => ['id', 'name', 'email', 'provider', 'role', 'status', 'suspended_reason', 'suspended_at', 'created_at'],
                    'search' => ['name', 'email'], 'filters' => ['role', 'status', 'provider']],
    'rooms'     => ['cols' => ['id', 'name', 'type', 'seats', 'size_sqm', 'price_per_hour', 'image', 'amenities', 'is_active'],
                    'search' => ['name', 'amenities'], 'filters' => ['type', 'is_active']],
    'bookings'  => ['cols' => ['id', 'booking_ref', 'user_id', 'room_id', 'start_time', 'end_time', 'hours', 'guests', 'total_price', 'notes', 'contact_name', 'contact_email', 'status', 'created_at'],
                    'search' => ['booking_ref', 'contact_name', 'contact_email', 'notes'], 'filters' => ['status', 'room_id', 'user_id']],
    'reviews'   => ['cols' => ['id', 'user_id', 'room_id', 'booking_id', 'author_name', 'author_role', 'rating', 'comment', 'status', 'flag_reason', 'created_at', 'moderated_at'],
                    'search' => ['author_name', 'comment'], 'filters' => ['status', 'rating', 'room_id']],
    'penalties' => ['cols' => ['id', 'user_id', 'booking_id', 'type', 'reason', 'points', 'fine', 'status', 'created_by', 'created_at', 'waived_by', 'waived_at', 'waive_note'],
                    'search' => ['reason', 'waive_note'], 'filters' => ['type', 'status', 'user_id']],
    'audit_logs' => ['cols' => ['id', 'actor_id', 'action', 'entity', 'entity_ref', 'detail', 'created_at'],
                    'search' => ['action', 'entity_ref', 'detail'], 'filters' => ['entity', 'action', 'actor_id']],
    'blackout_dates' => ['cols' => ['id', 'date_from', 'date_to', 'room_id', 'reason', 'created_at'],
                    'search' => ['reason'], 'filters' => ['room_id']],
    'calendar_events' => ['cols' => ['id', 'booking_id', 'event_uid', 'summary', 'location', 'starts_at', 'ends_at', 'event_status', 'sequence_no', 'updated_at'],
                    'search' => ['event_uid', 'summary'], 'filters' => ['event_status']],
    'waitlist_entries' => ['cols' => ['id', 'user_id', 'room_id', 'start_time', 'end_time', 'guests', 'status', 'created_at', 'notified_at'],
                    'search' => ['status'], 'filters' => ['status', 'room_id', 'user_id']],
];

$table = (string)($_GET['table'] ?? '');
if ($table === '') {
    $list = [];
    foreach ($TABLES as $name => $t) {
        $list[] = ['table' => $name, 'rows' => (int)q_val($pdo, "SELECT COUNT(*) FROM `$name`"), 'columns' => $t['cols'], 'filters' => $t['filters']];
    }
    ok(['tables' => $list, 'read_only' => true]);
}
if (!isset($TABLES[$table])) { err(404, 'UNKNOWN_TABLE', 'This table is not available.'); }
$T = $TABLES[$table];
[$page, $per, $off] = paging(20, 100);

$where = ['1=1']; $par = [];
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $parts = [];
    foreach ($T['search'] as $i => $c) { $parts[] = "`$c` LIKE :q$i"; $par[":q$i"] = like_term($q); }
    $where[] = '(' . implode(' OR ', $parts) . ')';
}
$fc = (string)($_GET['filter_col'] ?? ''); $fv = (string)($_GET['filter_val'] ?? '');
if ($fc !== '' && $fv !== '') {
    if (!in_array($fc, $T['filters'], true)) { err(422, 'INVALID_FILTER', 'You cannot filter by that column.'); }
    $where[] = "`$fc` = :fv"; $par[':fv'] = $fv;
}
$sort = (string)($_GET['sort'] ?? 'id');
if (!in_array($sort, $T['cols'], true)) { $sort = 'id'; }
$dir = strtolower((string)($_GET['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
$W = implode(' AND ', $where);
$cols = '`' . implode('`, `', $T['cols']) . '`';

$total = (int)q_val($pdo, "SELECT COUNT(*) FROM `$table` WHERE $W", $par);
$rows = q_all($pdo, "SELECT $cols FROM `$table` WHERE $W ORDER BY `$sort` $dir", $par, $per, $off);
ok(['table' => $table, 'columns' => $T['cols'], 'filters' => $T['filters'], 'read_only' => true,
    'page' => page_meta($total, $page, $per), 'rows' => $rows]);
