<?php
// GET /api/rooms/show.php?id=1
require __DIR__ . '/../includes/bootstrap.php';
method('GET');
$pdo = db();
$st = $pdo->prepare('SELECT * FROM rooms WHERE id = :id AND is_active = 1');
$st->execute([':id' => (int)($_GET['id'] ?? 0)]);
$r = $st->fetch();
if (!$r) { err(404, 'ROOM_NOT_FOUND', 'Room not found.'); }
ok(['room' => room_row($r)]);
