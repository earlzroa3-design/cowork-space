<?php
// GET /api/admin/audit.php?entity=&action=&q=&page=1&per=25      (admin only)   newest first. Logs are kept (retention policy: 24 months).
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/policy.php';
method('GET');
$pdo = db();
require_admin($pdo);
[$page, $per, $off] = paging(25, 100);
$where = ['1=1']; $par = [];
foreach (['entity' => 'a.entity', 'action' => 'a.action'] as $k => $col) {
    $v = trim((string)($_GET[$k] ?? ''));
    if ($v !== '') { $where[] = "$col = :$k"; $par[":$k"] = $v; }
}
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') { $where[] = '(a.entity_ref LIKE :q1 OR a.detail LIKE :q2 OR a.action LIKE :q3)'; $par[':q1'] = $par[':q2'] = $par[':q3'] = like_term($q); }
$W = implode(' AND ', $where);
$total = (int)q_val($pdo, "SELECT COUNT(*) FROM audit_logs a WHERE $W", $par);
$rows = q_all($pdo, "SELECT a.id, a.created_at, a.action, a.entity, a.entity_ref, a.detail, u.name AS actor_name
                     FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id WHERE $W ORDER BY a.id DESC", $par, $per, $off);
ok(['page' => page_meta($total, $page, $per), 'rows' => $rows]);
