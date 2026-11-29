<?php
// POST /api/admin/room_position.php  {"id":4,"floor":"1F","pos_x":32,"pos_y":5,"pos_w":12,"pos_h":16}   (admin only)
// Moves a space on the interactive floor plan. Positions are percentages (0-100) of the plan.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$admin = require_admin($pdo);
$b = body();
$id = (int)($b['id'] ?? 0);
if (!q_one($pdo, 'SELECT id FROM rooms WHERE id = :id', [':id' => $id])) { err(404, 'ROOM_NOT_FOUND', 'Room not found.'); }
$floor = strtoupper(trim((string)($b['floor'] ?? '1F')));
if (!preg_match('/^[A-Z0-9]{1,6}$/', $floor)) { err(422, 'INVALID_FLOOR', 'Floor must be 1-6 letters or digits, like 1F.'); }
$v = [];
foreach (['pos_x' => [0, 99], 'pos_y' => [0, 99], 'pos_w' => [3, 60], 'pos_h' => [3, 60]] as $k => [$lo, $hi]) {
    $n = (int)($b[$k] ?? -1);
    if ($n < $lo || $n > $hi) { err(422, 'INVALID_POSITION', "$k must be from $lo to $hi."); }
    $v[$k] = $n;
}
if ($v['pos_x'] + $v['pos_w'] > 100 || $v['pos_y'] + $v['pos_h'] > 100) { err(422, 'INVALID_POSITION', 'The space must stay inside the plan (x + width and y + height at most 100).'); }
$pdo->prepare('UPDATE rooms SET floor = :f, pos_x = :x, pos_y = :y, pos_w = :w, pos_h = :h WHERE id = :id')
    ->execute([':f' => $floor, ':x' => $v['pos_x'], ':y' => $v['pos_y'], ':w' => $v['pos_w'], ':h' => $v['pos_h'], ':id' => $id]);
audit($pdo, (int)$admin['id'], 'room.moved', 'room', (string)$id, $v + ['floor' => $floor]);
ok(['id' => $id], 'Position saved');
